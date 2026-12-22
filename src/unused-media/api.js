/**
 * Requests for the Unused Media screen.
 */

import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const ROOT = '/media-manager/v1/unused-media';
const BIN = '/media-manager/v1/bin';

/**
 * Turn a DataViews view into filters the server understands.
 *
 * @param {string} kind Kind of file: image, document or media.
 * @param {Object} view DataViews view.
 * @return {Object} Filters.
 */
export function filtersFromView( kind, view ) {
	const valueOf = ( field ) =>
		view.filters?.find( ( filter ) => filter.field === field )?.value;

	return {
		kind,
		status: valueOf( 'status' ) ?? '',
		folder: valueOf( 'folder' ) ?? 0,
		search: view.search || '',
		orderby: view.sort?.field ?? 'size',
		order: view.sort?.direction ?? 'desc',
	};
}

/**
 * List files.
 *
 * @param {Object} query Filters, page and per_page.
 * @return {Promise<Object>} Items, total and counts.
 */
export function fetchFiles( query ) {
	return apiFetch( { path: addQueryArgs( ROOT, query ) } );
}

/**
 * Look up every file matching the filters, whatever page it's on.
 *
 * @param {Object} filters Filters.
 * @param {string} action  What will be done to them: bin, keep or stop-keeping.
 * @return {Promise<Object>} One ID per file, the number of library entries, and their size.
 */
export function fetchMatching( filters, action ) {
	return apiFetch( {
		path: addQueryArgs( `${ ROOT }/matching`, { ...filters, action } ),
	} );
}

/**
 * Where the last scan found a file mentioned.
 *
 * @param {number} id Attachment ID.
 * @return {Promise<Object>} Mentions.
 */
export function fetchMentions( id ) {
	return apiFetch( { path: `${ ROOT }/${ id }/mentions` } );
}

/**
 * Mark files to keep, or remove the mark.
 *
 * @param {number[]} ids  Attachment IDs.
 * @param {boolean}  keep Whether to keep them.
 * @return {Promise<Object>} IDs done, and files refused with a reason.
 */
export function keepFiles( ids, keep ) {
	return apiFetch( {
		path: `${ ROOT }/keep`,
		method: 'POST',
		data: { ids, keep },
	} );
}

/**
 * Start a scan.
 *
 * @param {boolean} restart Replace a scan that is already running.
 * @return {Promise<Object>} Scan state.
 */
export function startScan( restart ) {
	return apiFetch( {
		path: `${ ROOT }/scan`,
		method: 'POST',
		data: { restart },
	} );
}

/**
 * Continue the running scan for a few seconds.
 *
 * @return {Promise<Object>} Scan state.
 */
export function continueScan() {
	return apiFetch( { path: `${ ROOT }/scan/step`, method: 'POST' } );
}

/**
 * List files in the bin.
 *
 * @param {Object} query Search, order, page and per_page.
 * @return {Promise<Object>} Items, total, and the count and size of everything in the bin.
 */
export function fetchBin( query ) {
	return apiFetch( { path: addQueryArgs( BIN, query ) } );
}

/**
 * Look up every file in the bin matching a search.
 *
 * @param {string} search Search.
 * @return {Promise<Object>} IDs, the number of entries, and their size.
 */
export function fetchMatchingBin( search ) {
	return apiFetch( { path: addQueryArgs( `${ BIN }/matching`, { search } ) } );
}

/**
 * Change files in the bin.
 *
 * @param {string}   path Path after the bin's address.
 * @param {number[]} ids  Attachment IDs.
 * @return {Promise<Object>} IDs done, files refused with a reason, IDs there wasn't time for, and the number now in the bin.
 */
function changeBin( path, ids ) {
	return apiFetch( { path: BIN + path, method: 'POST', data: { ids } } );
}

/**
 * Move files to the bin.
 *
 * @param {number[]} ids Attachment IDs.
 * @return {Promise<Object>} Result.
 */
export function binFiles( ids ) {
	return changeBin( '', ids );
}

/**
 * Put files back.
 *
 * @param {number[]} ids Attachment IDs.
 * @return {Promise<Object>} Result.
 */
export function restoreFiles( ids ) {
	return changeBin( '/restore', ids );
}

/**
 * Delete binned files permanently.
 *
 * @param {number[]} ids Attachment IDs.
 * @return {Promise<Object>} Result.
 */
export function deleteFiles( ids ) {
	return changeBin( '/delete', ids );
}
