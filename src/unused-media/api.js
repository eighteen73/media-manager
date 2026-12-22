/**
 * Requests for the Unused Media screen.
 */

import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const ROOT = '/media-manager/v1/unused-media';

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
 * @return {Promise<Object>} Updated IDs.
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
