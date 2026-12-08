#!/usr/bin/env node
const { execFileSync } = require( 'child_process' );
const { parseArgs, writeJson } = require( './lib' );

// Ordered: the first matching rule wins, so narrower rules come first.
const AREA_RULES = [
	[ 'ignored', /(^|\/)__tests__\// ],
	[ 'ignored', /^client\/(payment-method-icons|brand-logos)\// ],
	[
		'express-checkout',
		/^client\/express-checkout\/|^client\/entrypoints\/express-checkout|^includes\/payment-methods\/class-wc-stripe-express-checkout/,
	],
	[
		'checkout-sessions',
		/^(includes|client)\/.*(checkout-session|adaptive-pricing)/,
	],
	[
		'blocks-checkout',
		/^client\/blocks\/|^includes\/class-wc-stripe-blocks-support\.php$/,
	],
	[ 'classic-checkout', /^client\/(classic|optimized-checkout)\// ],
	[
		'webhooks-orders',
		/^includes\/class-wc-stripe-(webhook-|order-|event-|intent-controller|duplicate-payment-prevention|action-scheduler-service)/,
	],
	[ 'subscriptions', /^includes\/compat\// ],
	[
		'upgrade',
		/^includes\/migrations\/|^includes\/class-wc-stripe-(update-manager|upe-compatibility)\.php$|^(woocommerce-gateway-stripe|uninstall)\.php$/,
	],
	[ 'agentic-commerce', /^includes\/(agentic-commerce|abilities)\// ],
	[
		'settings-admin',
		/^client\/(settings|data|components)\/|^includes\/(admin|connect|notes)\/|^includes\/class-wc-stripe-(account|rest-gateway-settings-protection|payment-method-configurations)\.php$/,
	],
	[
		'payment-methods',
		/^includes\/(payment-methods|payment-tokens|abstracts)\/|^client\/(stripe-utils|api)\//,
	],
	[ 'core', /^(includes|client|templates)\// ],
];

function areaForPath( file ) {
	for ( const [ area, pattern ] of AREA_RULES ) {
		if ( pattern.test( file ) ) {
			return area;
		}
	}
	return 'ignored';
}

function parseLog( text ) {
	return text
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => {
			const tab = line.indexOf( '\t' );
			const subject = line.slice( tab + 1 );
			const match = subject.match( /\(#(\d+)\)\s*$/ );
			return {
				sha: line.slice( 0, tab ),
				subject,
				pr: match ? Number( match[ 1 ] ) : null,
			};
		} );
}

function buildMap( commits, filesBySha ) {
	const areas = new Map();
	const ignoredFiles = new Set();
	let ignoredFileChanges = 0;

	for ( const commit of commits ) {
		for ( const file of filesBySha[ commit.sha ] || [] ) {
			const id = areaForPath( file );
			if ( id === 'ignored' ) {
				ignoredFileChanges++;
				ignoredFiles.add( file );
				continue;
			}
			if ( ! areas.has( id ) ) {
				areas.set( id, { commits: new Map(), files: new Set() } );
			}
			areas.get( id ).commits.set( commit.sha, commit );
			areas.get( id ).files.add( file );
		}
	}

	return {
		areas: [ ...areas.entries() ]
			.map( ( [ id, area ] ) => ( {
				id,
				commits: [ ...area.commits.values() ],
				files: [ ...area.files ].sort(),
			} ) )
			.sort(
				( a, b ) =>
					b.commits.length - a.commits.length ||
					a.id.localeCompare( b.id )
			),
		ignored_file_changes: ignoredFileChanges,
		// Kept by name so the report can say which shipped files no reviewer
		// was assigned to.
		ignored_files: [ ...ignoredFiles ].sort(),
	};
}

function compareVersions( a, b ) {
	const left = a.split( '.' ).map( Number );
	const right = b.split( '.' ).map( Number );
	for ( let i = 0; i < 3; i++ ) {
		if ( left[ i ] !== right[ i ] ) {
			return left[ i ] - right[ i ];
		}
	}
	return 0;
}

// The previous release tag is not always an ancestor: a patch release can be
// cut after the next minor has branched. Diffing against such a tag would show
// the patch's changes in reverse, so only ancestors qualify as a base.
function resolveBase( tags, headVersion, isAncestor ) {
	const earlier = tags
		.filter(
			( tag ) =>
				/^\d+\.\d+\.\d+$/.test( tag ) &&
				compareVersions( tag, headVersion ) < 0
		)
		.sort( compareVersions )
		.reverse();
	return earlier.find( isAncestor ) || null;
}

function git( repo, gitArgs ) {
	return execFileSync( 'git', [ '-C', repo, ...gitArgs ], {
		encoding: 'utf8',
		maxBuffer: 64 * 1024 * 1024,
	} ).trim();
}

function main( argv ) {
	const options = parseArgs( argv );
	for ( const required of [ 'repo', 'version', 'head', 'out' ] ) {
		if ( ! options[ required ] ) {
			throw new Error( `Missing --${ required }` );
		}
	}

	const { repo, version, head } = options;
	// The base is found by comparing release tags with this version, and any
	// other shape matches no tag, which would surface as a misleading error
	// about ancestry.
	if ( ! /^\d+\.\d+\.\d+$/.test( version ) ) {
		throw new Error(
			`--version must be a release number such as 11.3.0, not "${ version }".`
		);
	}
	const headSha = git( repo, [ 'rev-parse', `${ head }^{commit}` ] );

	let base = options.base;
	if ( ! base ) {
		const tags = git( repo, [ 'tag', '--list' ] ).split( '\n' );
		base = resolveBase( tags, version, ( tag ) => {
			try {
				git( repo, [ 'merge-base', '--is-ancestor', tag, headSha ] );
				return true;
			} catch ( error ) {
				return false;
			}
		} );
		if ( ! base ) {
			throw new Error(
				`No earlier release tag is an ancestor of ${ head }. Pass --base.`
			);
		}
	}
	const baseSha = git( repo, [ 'rev-parse', `${ base }^{commit}` ] );

	const commits = parseLog(
		git( repo, [
			'log',
			'--no-merges',
			'--format=%H%x09%s',
			`${ baseSha }..${ headSha }`,
		] )
	);
	const filesBySha = {};
	for ( const commit of commits ) {
		filesBySha[ commit.sha ] = git( repo, [
			'show',
			'--name-only',
			'--format=',
			commit.sha,
		] )
			.split( '\n' )
			.filter( Boolean );
	}

	writeJson( options.out, {
		version,
		repo,
		base,
		base_sha: baseSha,
		head,
		head_sha: headSha,
		...buildMap( commits, filesBySha ),
	} );
}

if ( require.main === module ) {
	main( process.argv.slice( 2 ) );
}

module.exports = { parseLog, areaForPath, buildMap, resolveBase, main };
