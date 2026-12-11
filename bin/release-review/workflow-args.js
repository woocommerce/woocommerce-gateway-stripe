const fs = require( 'fs' );
const path = require( 'path' );
const { CAPS, parseArgs, readJson, hasControl } = require( './lib' );

// A verdict is settled when running its verifier again could not change the
// report. Any other verdict is left out of the resume data, which makes the
// workflow verify that suspicion again.
function isSettled( verdict, challenge, browserAvailable ) {
	if ( verdict.outcome === 'needs_browser' ) {
		return ! browserAvailable;
	}
	if ( verdict.outcome === 'reproduced' ) {
		// The workflow never asks for a challenge of a reproduction that has
		// no control, so there is no challenge to wait for.
		if ( ! hasControl( verdict ) ) {
			return true;
		}
		// A challenger that could not run the test, or whose file is
		// unreadable, decided nothing, so the suspicion is worth another try.
		return Boolean(
			challenge && [ 'holds', 'artefact' ].includes( challenge.result )
		);
	}
	return true;
}

function buildArgs( input ) {
	const { options, run, base, map, hypotheses, triage, verdicts } = input;

	if ( options.lanes.length === 0 ) {
		throw new Error( 'At least one lane is needed' );
	}
	if (
		options.browserLane &&
		! options.lanes.includes( options.browserLane )
	) {
		throw new Error( 'The browser lane must be one of the lanes' );
	}

	const lanes = options.lanes.map( ( lanePath ) => ( {
		path: lanePath,
		browser: lanePath === options.browserLane,
	} ) );
	const browserAvailable = lanes.some( ( lane ) => lane.browser );

	// Verdicts are named after triage's ids. Without the triage file a new
	// triage may number the suspicions differently, and the old verdicts and
	// patches would be attached to the wrong claims.
	const verdictFiles =
		input.verdictFiles === undefined
			? Object.keys( verdicts ).length
			: input.verdictFiles;
	if ( ! triage && verdictFiles > 0 ) {
		throw new Error(
			`${ options.runDir } has verdicts but no readable triage.json, so the earlier verdicts cannot be matched to suspicions. Move the run directory aside and start the run again.`
		);
	}

	const challenges = input.challenges || {};
	const settled = {};
	for ( const [ id, verdict ] of Object.entries( verdicts ) ) {
		if ( isSettled( verdict, challenges[ id ], browserAvailable ) ) {
			// The workflow only needs to know which suspicions are finished,
			// and the full verdicts would make its arguments very large.
			settled[ id ] = { outcome: verdict.outcome };
		}
	}

	return {
		version: base.version,
		repo: options.repo,
		base_sha: base.base_sha,
		head_sha: run.head_sha,
		runDir: options.runDir,
		skillDir: options.skillDir,
		toolsDir: options.toolsDir,
		mode: run.mode,
		areas: base.areas.map( ( area ) => ( {
			id: area.id,
			commits: area.commits.length,
		} ) ),
		lanes,
		caps: CAPS,
		resume: {
			map,
			// Triage has already read the hypotheses, and the workflow does
			// not run reviewers again once triage exists.
			hypotheses: triage ? {} : hypotheses,
			triage,
			verdicts: settled,
		},
	};
}

function listJson( dir ) {
	if ( ! fs.existsSync( dir ) ) {
		return [];
	}
	return fs
		.readdirSync( dir )
		.filter( ( file ) => file.endsWith( '.json' ) )
		.sort();
}

function isObject( value ) {
	return Boolean( value ) && typeof value === 'object';
}

// An agent-written file that cannot be read is treated as if it had not been
// written, so the stage that writes it runs again on resume.
function readOptional( file, isValid = isObject ) {
	try {
		const value = readJson( file );
		return isValid( value ) ? value : null;
	} catch ( error ) {
		return null;
	}
}

function readRequired( file ) {
	const value = readJson( file );
	if ( ! isObject( value ) ) {
		throw new Error(
			`${ file } is missing. Start the run and map the release first.`
		);
	}
	return value;
}

function main( argv ) {
	const options = parseArgs( argv );
	for ( const required of [ 'run-dir', 'repo', 'skill-dir', 'lanes' ] ) {
		if ( ! options[ required ] ) {
			throw new Error( `Missing --${ required }` );
		}
	}
	const runDir = path.resolve( options[ 'run-dir' ] );

	const run = readRequired( path.join( runDir, 'run.json' ) );
	const base = readRequired( path.join( runDir, 'map-base.json' ) );

	const hypotheses = {};
	for ( const file of listJson( path.join( runDir, 'hypotheses' ) ) ) {
		const hypothesis = readOptional(
			path.join( runDir, 'hypotheses', file ),
			( value ) => isObject( value ) && Array.isArray( value.suspicions )
		);
		if ( hypothesis ) {
			hypotheses[ path.basename( file, '.json' ) ] = hypothesis;
		}
	}

	const verdicts = {};
	const challenges = {};
	let verdictFiles = 0;
	for ( const file of listJson( path.join( runDir, 'verdicts' ) ) ) {
		verdictFiles++;
		const value = readOptional( path.join( runDir, 'verdicts', file ) );
		if ( ! value ) {
			continue;
		}
		if ( file.endsWith( '.challenge.json' ) ) {
			challenges[ path.basename( file, '.challenge.json' ) ] = value;
		} else {
			verdicts[ path.basename( file, '.json' ) ] = value;
		}
	}

	const args = buildArgs( {
		options: {
			repo: path.resolve( options.repo ),
			runDir,
			skillDir: path.resolve( options[ 'skill-dir' ] ),
			toolsDir: __dirname,
			lanes: options.lanes.split( ',' ).filter( Boolean ),
			browserLane: options[ 'browser-lane' ] || '',
		},
		run,
		base,
		map: readOptional(
			path.join( runDir, 'map.json' ),
			( value ) => isObject( value ) && Array.isArray( value.areas )
		),
		hypotheses,
		triage: readOptional(
			path.join( runDir, 'triage.json' ),
			( value ) => isObject( value ) && Array.isArray( value.kept )
		),
		verdicts,
		verdictFiles,
		challenges,
	} );
	return args;
}

if ( require.main === module ) {
	process.stdout.write(
		JSON.stringify( main( process.argv.slice( 2 ) ), null, 2 ) + '\n'
	);
}

module.exports = { buildArgs, main };
