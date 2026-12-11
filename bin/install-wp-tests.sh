#!/usr/bin/env bash

# shellcheck source=bin/wc-version.sh
. "$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )/wc-version.sh"

if [ $# -lt 3 ] && [ -z $WC_STRIPE_DIR ]; then
	echo "usage: $0 <db-name> <db-user> <db-pass> [db-host] [wp-version] [wc-version] [skip-database-creation]"
	exit 1
fi

DB_NAME=${1-wc_stripe_tests}
DB_USER=${2-root}
DB_PASS=${3-$MYSQL_ROOT_PASSWORD}
DB_HOST=${4-$WORDPRESS_DB_HOST}
WP_VERSION=${5-latest}
WC_VERSION=${6-latest}
SKIP_DB_CREATE=${7-false}

TMPDIR=${TMPDIR-/tmp}
TMPDIR=$(echo $TMPDIR | sed -e "s/\/$//")
WP_TESTS_DIR=${WP_TESTS_DIR-$TMPDIR/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMPDIR/wordpress/}

download() {
    if [ `which curl` ]; then
        curl -s "$1" > "$2";
    elif [ `which wget` ]; then
        wget -nv -O "$2" "$1"
    fi
}

wp() {
	WORKING_DIR="$PWD"
	cd "$WP_CORE_DIR"

	if [ ! -f $TMPDIR/wp-cli.phar ]; then
		download https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar  "$TMPDIR/wp-cli.phar"
	fi

	# wp-cli runs under the container's php CLI memory_limit (128M), which is too
	# low for its Extractor to unpack a current WordPress core archive.
	# So, we remove the cap for the setup commands in this script.
	php -d memory_limit=-1 "$TMPDIR/wp-cli.phar" $@

	cd "$WORKING_DIR"
}

get_db_connection_flags() {
	# parse DB_HOST for port or socket references
	local DB_HOST_PARTS=(${DB_HOST//\:/ })
	local DB_HOSTNAME=${DB_HOST_PARTS[0]};
	local DB_SOCK_OR_PORT=${DB_HOST_PARTS[1]};
	local EXTRA_FLAGS=""

	if ! [ -z $DB_HOSTNAME ] ; then
		if [ $(echo $DB_SOCK_OR_PORT | grep -e '^[0-9]\{1,\}$') ]; then
			EXTRA_FLAGS=" --host=$DB_HOSTNAME --port=$DB_SOCK_OR_PORT --protocol=tcp"
		elif ! [ -z $DB_SOCK_OR_PORT ] ; then
			EXTRA_FLAGS=" --socket=$DB_SOCK_OR_PORT"
		elif ! [ -z $DB_HOSTNAME ] ; then
			EXTRA_FLAGS=" --host=$DB_HOSTNAME --protocol=tcp"
		fi
	fi
	echo "--user=$DB_USER --password=$DB_PASS $EXTRA_FLAGS";
}

wait_db() {
	local MYSQLADMIN_FLAGS=$(get_db_connection_flags)
	local WAITS=0

	set +e
	mysqladmin status $MYSQLADMIN_FLAGS > /dev/null
	while [[ $? -ne 0 ]]; do
		((WAITS++))
		if [ $WAITS -ge 6 ]; then
			echo "Maximum database wait time exceeded"
			exit 1
		fi;
		echo "Waiting until the database is available..."
		sleep 5s
		mysqladmin status $MYSQLADMIN_FLAGS > /dev/null
	done
	set -e
}

if [[ $WP_VERSION == 'beta' ]]; then
	# The beta channel offers the current beta/RC (e.g. 7.3-beta1) while a release
	# cycle is open, and the latest stable release otherwise.
	WP_VERSION=$(curl -s 'https://api.wordpress.org/core/version-check/1.7/?channel=beta' | jq -r '.offers[0].version // empty')
	if [[ -z "$WP_VERSION" ]]; then
		echo "WordPress beta version could not be found"
		exit 1
	fi
	echo "Resolved WordPress beta to $WP_VERSION"
fi

if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+\-(beta|RC)[0-9]+$ ]]; then
	WP_BRANCH=${WP_VERSION%\-*}
	# develop.svn only branches a release around RC1; earlier betas live on trunk.
	if [[ $(curl -s -o /dev/null -w '%{http_code}' "https://develop.svn.wordpress.org/branches/$WP_BRANCH/") == '200' ]]; then
		WP_TESTS_TAG="branches/$WP_BRANCH"
	else
		WP_TESTS_TAG="trunk"
	fi

elif [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
	WP_TESTS_TAG="branches/$WP_VERSION"
elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0-9]+ ]]; then
	if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
		# version x.x.0 means the first release of the major version, so strip off the .0 and download version x.x
		WP_TESTS_TAG="tags/${WP_VERSION%??}"
	else
		WP_TESTS_TAG="tags/$WP_VERSION"
	fi
elif [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
	WP_TESTS_TAG="trunk"
else
	# http serves a single offer, whereas https serves multiple. we only want one
	download http://api.wordpress.org/core/version-check/1.7/ /tmp/wp-latest.json
	grep '[0-9]+\.[0-9]+(\.[0-9]+)?' /tmp/wp-latest.json
	LATEST_VERSION=$(grep -o '"version":"[^"]*' /tmp/wp-latest.json | sed 's/"version":"//')
	if [[ -z "$LATEST_VERSION" ]]; then
		echo "Latest WordPress version could not be found"
		exit 1
	fi
	WP_TESTS_TAG="tags/$LATEST_VERSION"
fi
set -e

install_wp() {
	# Only treat the install as present when WP core files actually exist.
	if [ -f "$WP_CORE_DIR/wp-load.php" ]; then
		patch_ixr_casts
		return;
	fi

	# Start from a clean directory so a partial/aborted download don't trigger a files are already present error.
	rm -rf "$WP_CORE_DIR"
	mkdir -p "$WP_CORE_DIR"

	wp core download --version=$WP_VERSION

	download https://raw.github.com/markoheijnen/wp-mysqli/master/db.php $WP_CORE_DIR/wp-content/db.php

	patch_ixr_casts
}

# Replace pre-PHP-8.5 (double)/(boolean) casts in WP core's IXR XML-RPC
# parser with their canonical (float)/(bool) equivalents. WP <= 6.8 ships
# the non-canonical form; PHP 8.5 emits E_DEPRECATED on every call, which
# paratest captures as 25 spurious test errors across the REST/ECE Ajax
# suites. Idempotent: when the file already uses canonical casts (WP >= 6.9
# or a previously-patched cache), sed is a no-op. Remove once the matrix's
# WP=L version reliably ships the upstream fix in cached builds.
patch_ixr_casts() {
	local ixr_file="$WP_CORE_DIR/wp-includes/IXR/class-IXR-message.php"
	if [ ! -f "$ixr_file" ]; then
		return
	fi
	if [[ $(uname -s) == 'Darwin' ]]; then
		local ioption='-i.bak'
	else
		local ioption='-i'
	fi
	sed $ioption -e 's/(double)trim/(float)trim/g' -e 's/(boolean)trim/(bool)trim/g' "$ixr_file"
	rm -f "${ixr_file}.bak"
}

configure_wp() {
	WP_SITE_URL="http://local.wordpress.test"
	wait_db

	if [[ ! -f "$WP_CORE_DIR/wp-config.php" ]]; then
		wp core config --dbname=$DB_NAME --dbuser=$DB_USER --dbpass=$DB_PASS --dbhost=$DB_HOST --dbprefix=wptests_
	fi
	wp core install --url="$WP_SITE_URL" --title="Example" --admin_user=admin --admin_password=password --admin_email=info@example.com --skip-email
}

install_test_suite() {
	# portable in-place argument for both GNU sed and Mac OSX sed
	if [[ $(uname -s) == 'Darwin' ]]; then
		local ioption='-i.bak'
	else
		local ioption='-i'
	fi

	# set up testing suite if it doesn't yet exist
	if [ ! -d $WP_TESTS_DIR ]; then
		# set up testing suite
		mkdir -p $WP_TESTS_DIR
		svn co --quiet https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/includes/ $WP_TESTS_DIR/includes
		svn co --quiet https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/data/ $WP_TESTS_DIR/data
	fi

	if [ ! -f wp-tests-config.php ]; then
		download https://develop.svn.wordpress.org/${WP_TESTS_TAG}/wp-tests-config-sample.php "$WP_TESTS_DIR"/wp-tests-config.php
		# remove all forward slashes in the end
		WP_CORE_DIR=$(echo $WP_CORE_DIR | sed "s:/\+$::")
		sed $ioption "s:dirname( __FILE__ ) . '/src/':'$WP_CORE_DIR/':" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/youremptytestdbnamehere/$DB_NAME/" "$WP_TESTS_DIR"/wp-tests-config.php
		# Make DB_NAME dynamic for parallel test execution: when paratest sets TEST_TOKEN,
		# each worker uses its own database (e.g. wc_stripe_tests_1) to avoid conflicts.
		sed $ioption "s/define( 'DB_NAME', '$DB_NAME' );/define( 'DB_NAME', getenv( 'TEST_TOKEN' ) !== false ? '${DB_NAME}_' . getenv( 'TEST_TOKEN' ) : '${DB_NAME}' );/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/yourusernamehere/$DB_USER/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/yourpasswordhere/$DB_PASS/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s|localhost|${DB_HOST}|" "$WP_TESTS_DIR"/wp-tests-config.php

		# Isolate wp-content/uploads per paratest worker. Without this, workers share
		# /tmp/wordpress/wp-content/uploads and race against WP_UnitTestCase::remove_added_uploads()
		# (which rmdirs the entire uploads tree in tearDown), producing flaky failures
		# like "chmod: No such file or directory" in WP_Image_Editor_Imagick::save()
		# and "exif_imagetype: failed to open stream" from wp_getimagesize().
		cat >> "$WP_TESTS_DIR"/wp-tests-config.php <<'PHP'

if ( getenv( 'TEST_TOKEN' ) !== false ) {
	define( 'UPLOADS', 'wp-content/uploads-' . getenv( 'TEST_TOKEN' ) );
}
PHP
	fi

}

install_db() {
	if [ ${SKIP_DB_CREATE} = "true" ]; then
		return 0
	fi

	wait_db
	local MYSQLADMIN_FLAGS=$(get_db_connection_flags)

	# drop database if exists
	set +e
	mysqladmin drop --force $DB_NAME $MYSQLADMIN_FLAGS &> /dev/null
	set -e

	# create database
	mysqladmin create $DB_NAME $MYSQLADMIN_FLAGS
}

install_worker_dbs() {
	if [ ${SKIP_DB_CREATE} = "true" ]; then
		return 0
	fi

	wait_db
	local MYSQLADMIN_FLAGS=$(get_db_connection_flags)
	# Create one database per potential paratest worker. Default to nproc so the
	# number scales with the container's CPU count; fall back to 8 if nproc is
	# unavailable.
	local NUM_WORKERS=$(nproc 2>/dev/null || echo 8)

	echo "Creating $NUM_WORKERS paratest worker databases..."
	for i in $(seq 1 $NUM_WORKERS); do
		set +e
		mysqladmin drop --force "${DB_NAME}_${i}" $MYSQLADMIN_FLAGS &> /dev/null
		set -e
		mysqladmin create "${DB_NAME}_${i}" $MYSQLADMIN_FLAGS
	done
}

install_woocommerce() {
	WC_INSTALL_EXTRA=''
	INSTALLED_WC_VERSION=$(wp plugin get woocommerce --field=version)

	if [[ $WC_VERSION == 'beta' ]]; then
		# Get the latest non-trunk version number from the .org repo. This will usually be the latest release, beta, or rc.
		WC_VERSION=$(curl -s https://api.wordpress.org/plugins/info/1.0/woocommerce.json | \
			jq -r '.versions | keys[] | select(match("beta|rc";"i"))' | \
			php -r '$v = array_filter( array_map( "trim", file( "php://stdin" ) ) ); usort( $v, "version_compare" ); echo end( $v ) ?: "";')

		if [[ -z "$WC_VERSION" ]]; then
			echo "No WooCommerce pre-release version found, using latest stable."
			WC_VERSION="latest"
		fi
	fi

	WC_DOWNLOAD_URL=$(resolve_wc_download_url "$WC_VERSION")

	if [[ -n $WC_DOWNLOAD_URL ]]; then
		# --force because these tags are rebuilt in place: a cached test environment
		# (see the wp-testenv-* cache in php-tests.yml) can hold an older build of the
		# same version string, and without it wp-cli would keep that stale copy.
		wp plugin install "$WC_DOWNLOAD_URL" --activate --force
		return
	fi

	if [[ -n $INSTALLED_WC_VERSION ]] && [[ $WC_VERSION == 'latest' ]]; then
		# WooCommerce is already installed, we just must update it to the latest stable version
		wp plugin update woocommerce
		wp plugin activate woocommerce
	else
		if [[ $INSTALLED_WC_VERSION != $WC_VERSION ]]; then
			# WooCommerce is installed but it's the wrong version, overwrite the installed version
			WC_INSTALL_EXTRA+=" --force"
		fi
		if [[ $WC_VERSION != 'latest' ]] && [[ $WC_VERSION != 'beta' ]]; then
			WC_INSTALL_EXTRA+=" --version=$WC_VERSION"
		fi
		wp plugin install woocommerce --activate$WC_INSTALL_EXTRA
	fi
}

install_wp
install_db
if [ "${PARATEST:-false}" = "true" ]; then
	install_worker_dbs
fi
configure_wp
install_test_suite
install_woocommerce
