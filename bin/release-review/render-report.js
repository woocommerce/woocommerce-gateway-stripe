#!/usr/bin/env node
const fs = require( 'fs' );
const path = require( 'path' );
const { parseArgs, readJson } = require( './lib' );

const STYLE = `
:root { --bg: #ffffff; --fg: #1d2327; --muted: #646970; --line: #dcdcde; --card: #f6f7f7; --critical: #b32d2e; --high: #996800; --banner: #fcf0f1; }
@media (prefers-color-scheme: dark) { :root { --bg: #101517; --fg: #f0f0f1; --muted: #a7aaad; --line: #3c434a; --card: #1d2327; --critical: #ff8085; --high: #f2d675; --banner: #451313; } }
* { box-sizing: border-box; }
body { margin: 0; padding: 24px 16px 64px; background: var(--bg); color: var(--fg); font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
main { max-width: 860px; margin: 0 auto; }
h1 { font-size: 26px; margin: 0 0 4px; }
h2 { font-size: 20px; margin: 40px 0 12px; }
h3 { font-size: 17px; margin: 0 0 8px; }
.meta, .coverage { color: var(--muted); font-size: 14px; }
.unfinished { border: 1px solid var(--critical); border-radius: 6px; padding: 12px 16px; }
footer { margin-top: 40px; padding-top: 12px; border-top: 1px solid var(--line); }
.banner { background: var(--banner); border: 1px solid var(--critical); border-radius: 6px; padding: 12px 16px; margin: 16px 0; font-weight: 600; }
.finding { background: var(--card); border: 1px solid var(--line); border-radius: 6px; padding: 16px; margin: 0 0 16px; }
.tag { display: inline-block; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; margin-right: 8px; }
.tag.critical { color: var(--critical); }
.tag.high { color: var(--high); }
dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin: 12px 0; }
dt { color: var(--muted); }
dd { margin: 0; overflow-wrap: anywhere; }
@media (max-width: 560px) { dl { grid-template-columns: 1fr; gap: 0; } dd { margin-bottom: 8px; } }
code, pre { font: 13px/1.45 ui-monospace, SFMono-Regular, Menlo, monospace; }
pre { background: var(--bg); border: 1px solid var(--line); border-radius: 4px; padding: 12px; overflow-x: auto; margin: 8px 0 0; }
details { margin-top: 8px; }
summary { cursor: pointer; font-weight: 600; }
`;

function escape( value ) {
	return String( value === undefined || value === null ? '' : value )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' );
}

function plural( count, singular, pluralForm ) {
	return `${ count } ${ count === 1 ? singular : pluralForm }`;
}

function row( label, value ) {
	return `<dt>${ label }</dt><dd>${ escape( value ) }</dd>`;
}

const RUNG_NAMES = { jest: 'Jest', phpunit: 'PHPUnit', browser: 'Browser' };

function rungName( rung ) {
	return RUNG_NAMES[ rung ] || rung;
}

function codeBlock( title, text ) {
	if ( ! text ) {
		return '';
	}
	return `<details>\n<summary>${ title }</summary>\n<pre>${ escape(
		text
	) }</pre>\n</details>`;
}

function heading( finding ) {
	return `<span class="tag ${ escape( finding.severity ) }">${ escape(
		finding.severity
	) } · ${ escape( finding.class ) }</span><span class="meta">${ escape(
		finding.id
	) }</span>\n<h3>${ escape( finding.claim ) }</h3>`;
}

function revertLine( finding ) {
	if ( finding.revert === 'clean' ) {
		return `Reverting ${ escape(
			finding.introducing_pr
		) } applies cleanly.`;
	}
	if ( finding.revert === 'conflicts' ) {
		return `Reverting ${ escape(
			finding.introducing_pr
		) } conflicts with later changes.`;
	}
	return 'Revert was not checked.';
}

function controlLine( finding ) {
	if ( finding.control_kind === 'fix' ) {
		return 'The test passes with the proposed fix applied (the code is new in this release).';
	}
	if ( finding.control_kind === 'base' ) {
		return 'The same test passes on the base release.';
	}
	return 'The control result was not recorded.';
}

function reproducedCard( finding ) {
	return `<section class="finding">
${ heading( finding ) }
<dl>
${ row( 'Trigger', finding.trigger ) }
${ row( 'Code', finding.code_path ) }
${ row( 'Introduced by', finding.introducing_pr ) }
${ row(
	'Run',
	`Apply the reproduction test patch at the head commit first, then run: ${ finding.command }`
) }
${ row( 'Control', controlLine( finding ) ) }
<dt>Way out</dt><dd>${ revertLine( finding ) }${
		finding.fix_patch ? '' : ' No proposed fix was saved for this finding.'
	}</dd>
</dl>
${ codeBlock( 'Failing output', finding.failing_output ) }
${ codeBlock( 'Reproduction test', finding.test_patch ) }
${ codeBlock( 'Proposed fix', finding.fix_patch ) }
</section>`;
}

function unverifiedCard( finding ) {
	return `<section class="finding">
${ heading( finding ) }
<dl>
${ row( 'Trigger', finding.trigger ) }
${ row( 'Code', finding.code_path ) }
${ row( 'Introduced by', finding.introducing_pr ) }
${ row( 'Not verified because', finding.blocked_by ) }
${ row( 'Manual check', finding.manual_check ) }
</dl>
</section>`;
}

function list( items, limit ) {
	const shown = items.slice( 0, limit ).join( ', ' );
	const more = items.length - Math.min( items.length, limit );
	return more > 0 ? `${ shown } and ${ more } more` : shown;
}

// The stages whose output the rest of the run depends on. When one of them
// did not run, an empty findings list says nothing about the release.
function missingStages( coverage ) {
	const stages = coverage.stages || { map: true, triage: true };
	return [
		stages.map ? null : 'Map',
		stages.triage ? null : 'Triage',
	].filter( Boolean );
}

function unfinishedSentence( coverage ) {
	const missing = missingStages( coverage );
	if ( missing.length === 0 ) {
		return '';
	}
	const stages =
		missing.length === 1
			? `the ${ missing[ 0 ] } stage did not run`
			: `the ${ missing.join( ' and ' ) } stages did not run`;
	const lost =
		coverage.stages && ! coverage.stages.triage
			? ` ${ plural(
					coverage.unaccounted || 0,
					'suspicion was',
					'suspicions were'
			  ) } raised and never triaged or verified.`
			: '';
	const reviewersShort =
		coverage.reviewers_expected > coverage.reviewers_run
			? ` Only ${ coverage.reviewers_run } of ${ coverage.reviewers_expected } reviewers ran.`
			: '';
	return `This run did not finish: ${ stages }.${ reviewersShort }${ lost } Do not read this report as a clean result.`;
}

function coverageLines( findings ) {
	const coverage = findings.coverage;
	const notReviewed = coverage.not_reviewed || [];
	const outside = coverage.files_outside_areas || [];
	const lines = [
		`Areas reviewed: ${ escape(
			coverage.areas_reviewed.join( ', ' ) || 'none'
		) }.`,
	];
	if ( notReviewed.length > 0 ) {
		lines.push( `Not reviewed: ${ escape( notReviewed.join( ', ' ) ) }.` );
	}
	if ( outside.length > 0 ) {
		lines.push(
			`${ plural(
				outside.length,
				'changed file is',
				'changed files are'
			) } outside every area, so no reviewer looked at ${
				outside.length === 1 ? 'it' : 'them'
			}: ${ escape( list( outside, 10 ) ) }.`
		);
	}
	lines.push(
		`${ coverage.reviewers_run } of ${
			coverage.reviewers_planned
		} reviewers ran and raised ${ plural(
			coverage.suspicions_raised,
			'suspicion',
			'suspicions'
		) }.`
	);
	// Without triage these counts would all read 0, which looks like a
	// result rather than the absence of one.
	if (
		( ! coverage.stages || coverage.stages.triage ) &&
		! coverage.nothing_raised
	) {
		lines.push(
			`Below the severity bar: ${
				coverage.dropped_below_bar
			}. Duplicates: ${
				coverage.merged_duplicates
			}. Refuted by the verifier: ${
				findings.counts.refuted
			}. Rejected by the challenger after a reproduction: ${
				findings.counts.rejected_by_challenger || 0
			}.`
		);
	}
	if ( missingStages( coverage ).length === 0 && coverage.unaccounted ) {
		lines.push(
			coverage.unaccounted > 0
				? `Triage's counts do not add up: ${ plural(
						coverage.unaccounted,
						'suspicion is',
						'suspicions are'
				  ) } unaccounted for.`
				: `Triage's counts do not add up: they account for ${ plural(
						-coverage.unaccounted,
						'suspicion',
						'suspicions'
				  ) } more than the reviewers raised.`
		);
	}
	if ( coverage.capped > 0 ) {
		lines.push(
			`${ plural(
				coverage.capped,
				'suspicion was',
				'suspicions were'
			) } left unexamined by the cap.`
		);
	}
	if ( coverage.verifiers_not_finished > 0 ) {
		lines.push(
			`${ plural(
				coverage.verifiers_not_finished,
				'verifier',
				'verifiers'
			) } did not finish.`
		);
	}
	if ( coverage.verifiers_out_of_attempts > 0 ) {
		lines.push(
			`${ plural(
				coverage.verifiers_out_of_attempts,
				'verifier',
				'verifiers'
			) } ran out of attempts.`
		);
	}
	if ( findings.counts.unverified_not_shown > 0 ) {
		lines.push(
			`${ plural(
				findings.counts.unverified_not_shown,
				'further unverified item is',
				'further unverified items are'
			) } in the run directory.`
		);
	}
	if ( coverage.unreadable_files > 0 ) {
		lines.push(
			`${ plural(
				coverage.unreadable_files,
				'result file',
				'result files'
			) } could not be read and ${
				coverage.unreadable_files === 1 ? 'was' : 'were'
			} treated as not run.`
		);
	}
	if ( coverage.orphan_verdicts > 0 ) {
		lines.push(
			`${ plural(
				coverage.orphan_verdicts,
				'verdict file matches',
				'verdict files match'
			) } no suspicion that triage kept, so ${
				coverage.orphan_verdicts === 1 ? 'it was' : 'they were'
			} left out.`
		);
	}
	for ( const rung of coverage.rungs_unavailable ) {
		lines.push(
			`${ escape(
				rungName( rung )
			) } reproduction was unavailable for this run.`
		);
	}
	for ( const rung of coverage.base_control_unavailable || [] ) {
		const name = escape( rungName( rung ) );
		lines.push(
			`No ${ name } test could pass at the base release in this run, so ${ name } suspicions in code that is not new could not be confirmed.`
		);
	}
	return lines;
}

function render( findings ) {
	const banner = findings.security_banner
		? '<p class="banner">This report contains a credential or data exposure finding. Do not post this report publicly.</p>'
		: '';
	const unfinished = unfinishedSentence( findings.coverage );
	let reproduced = findings.reproduced.map( reproducedCard ).join( '\n' );
	if ( ! reproduced ) {
		reproduced = unfinished
			? `<p class="unfinished"><strong>${ escape(
					unfinished
			  ) }</strong></p>`
			: `<p>${
					findings.coverage.nothing_raised
						? 'The reviewers raised no suspicions, so nothing went to triage or verification.'
						: 'No critical or high severity findings were reproduced.'
			  } Read the coverage section before relying on that.</p>`;
	}
	// The page shows only the top few unverified items, so the header and the
	// section heading count all of them: a reader must not take the shown
	// items for the whole list.
	const unverifiedTotal =
		findings.unverified.length + findings.counts.unverified_not_shown;
	const shownNote =
		findings.counts.unverified_not_shown > 0
			? ` (${ findings.unverified.length } of ${ unverifiedTotal } shown)`
			: '';
	const unverified = findings.unverified.length
		? `<h2>Could not verify${ shownNote }</h2>\n${ findings.unverified
				.map( unverifiedCard )
				.join( '\n' ) }`
		: '';

	return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Release review: ${ escape( findings.version ) }</title>
<style>${ STYLE }</style>
</head>
<body>
<main>
<h1>Release review: ${ escape( findings.version ) }</h1>
<p class="meta">${ escape( findings.head ) } at <code>${ escape(
		findings.head_sha
	) }</code>, compared with ${ escape( findings.base ) }.</p>
<p${ unfinished ? ' class="unfinished"' : '' }><strong>${
		unfinished
			? escape( unfinished )
			: `${ findings.reproduced.length } reproduced, ${ unverifiedTotal } unverified.`
	}</strong></p>
${ banner }
<h2>Reproduced findings</h2>
${ reproduced }
${ unverified }
<h2>Coverage</h2>
<ul class="coverage">
${ coverageLines( findings )
	.map( ( line ) => `<li>${ line }</li>` )
	.join( '\n' ) }
</ul>
<footer class="meta">Private. Do not post this report or attach it anywhere.</footer>
</main>
</body>
</html>
`;
}

function main( argv ) {
	const runDir = parseArgs( argv )[ 'run-dir' ];
	if ( ! runDir ) {
		throw new Error( 'Missing --run-dir' );
	}
	const findings = readJson( path.join( runDir, 'findings.json' ) );
	if ( ! findings ) {
		throw new Error(
			`No findings.json in ${ runDir }. Run assemble-findings.js first.`
		);
	}
	const html = render( findings );
	fs.writeFileSync( path.join( runDir, 'report.html' ), html );
	return html;
}

if ( require.main === module ) {
	main( process.argv.slice( 2 ) );
}

module.exports = { render, main };
