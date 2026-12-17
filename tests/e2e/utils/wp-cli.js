/**
 * Run WP-CLI against the tests site from E2E specs.
 */

const { execFileSync } = require( 'child_process' );

/**
 * Run PHP in the tests site via WP-CLI and return the JSON it prints.
 *
 * @param {string} php PHP code that echoes `E2E_JSON` followed by JSON.
 * @return {Object} Decoded JSON.
 */
function wpEvalJson( php ) {
	const output = execFileSync(
		'npx',
		[ 'wp-env', 'run', 'tests-cli', 'wp', 'eval', php ],
		{ cwd: process.cwd(), stdio: 'pipe' }
	).toString();
	const match = output.match( /E2E_JSON(\{.*\})/ );
	if ( ! match ) {
		throw new Error( `No E2E_JSON in WP-CLI output:\n${ output }` );
	}
	return JSON.parse( match[ 1 ] );
}

module.exports = { wpEvalJson };
