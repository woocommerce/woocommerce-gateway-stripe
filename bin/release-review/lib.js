const fs = require( 'fs' );
const path = require( 'path' );

// The workflow script cannot import this file. It receives these through its
// arguments, and the report script uses them to tell which kept suspicions
// were never handed to a verifier.
const CAPS = { reviewers: 15, verifiers: 20 };

function parseArgs( argv ) {
	const options = {};
	for ( const arg of argv ) {
		const match = arg.match( /^--([a-z-]+)=(.*)$/ );
		if ( match ) {
			options[ match[ 1 ] ] = match[ 2 ];
		}
	}
	return options;
}

// Run files are written by agents, so a truncated or malformed one is
// expected now and then. The path goes into the message because a bare
// SyntaxError gives no hint which of a run's many files is at fault.
function readJson( file, fallback = null ) {
	if ( ! fs.existsSync( file ) ) {
		return fallback;
	}
	try {
		return JSON.parse( fs.readFileSync( file, 'utf8' ) );
	} catch ( error ) {
		throw new Error( `Could not read ${ file }: ${ error.message }` );
	}
}

function writeJson( file, data ) {
	fs.mkdirSync( path.dirname( file ), { recursive: true } );
	fs.writeFileSync( file, JSON.stringify( data, null, 2 ) + '\n' );
}

// A failing test is only evidence when the same test also passes somewhere:
// at the base release, or at head with the proposed fix.
function hasControl( verdict ) {
	return (
		verdict.control_passed === true &&
		[ 'base', 'fix' ].includes( verdict.control_kind )
	);
}

module.exports = { CAPS, parseArgs, readJson, writeJson, hasControl };
