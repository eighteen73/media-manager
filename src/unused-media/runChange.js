/**
 * Most files sent at once. The server may stop sooner, and says which are left.
 */
export const BATCH = 500;

/**
 * Change any number of files, a few seconds' worth per request.
 *
 * @param {number[]} ids                  Attachment IDs.
 * @param {Function} change               Request that changes some, returning done, refused and optionally left.
 * @param {Object}   options              Options.
 * @param {Function} [options.shouldStop] Whether to stop before the next request.
 * @param {Function} [options.onProgress] Called after each request with the result so far.
 * @return {Promise<Object>} IDs done, files refused, IDs left, and the error that stopped it, if any. Other values are from the last response.
 */
export async function runChange(
	ids,
	change,
	{ shouldStop = () => false, onProgress = () => {} } = {}
) {
	let result = { done: [], refused: [], left: ids, error: null };

	while ( result.left.length && ! shouldStop() ) {
		try {
			const response = await change( result.left.slice( 0, BATCH ) );
			result = {
				...result,
				...response,
				done: [ ...result.done, ...response.done ],
				refused: [ ...result.refused, ...response.refused ],
				left: [
					...( response.left ?? [] ),
					...result.left.slice( BATCH ),
				],
			};
		} catch ( error ) {
			return { ...result, error };
		}
		onProgress( result );
	}

	return result;
}
