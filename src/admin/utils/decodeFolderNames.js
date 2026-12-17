/**
 * Decode HTML entities in folder names for display.
 */

import { decodeEntities } from '@wordpress/html-entities';

/**
 * Return a copy of a folder tree with entity-decoded names.
 *
 * WordPress stores term names encoded ("Delivery &amp; Returns") and the REST
 * API returns them as stored, so core decodes them before display. React
 * escapes text itself, so the plain name is what should be rendered.
 *
 * Call this exactly once, where a tree arrives from the API: decoding twice
 * would turn a folder really named "&amp;" (stored "&amp;amp;") into "&".
 *
 * @param {Array} nodes Folder nodes with optional children.
 * @return {Array} Nodes with decoded names.
 */
export function decodeFolderNames( nodes ) {
	if ( ! Array.isArray( nodes ) ) {
		return [];
	}

	return nodes.map( ( node ) => {
		if ( ! node || typeof node !== 'object' ) {
			return node;
		}

		return {
			...node,
			name: decodeEntities( String( node.name ?? '' ) ),
			children: decodeFolderNames( node.children || [] ),
		};
	} );
}

/**
 * Decode folder names in a folders / shared-folders REST response.
 *
 * @param {Object} response Response with a `folders` tree.
 * @return {Object} Response with decoded names.
 */
export function decodeFolderTreeResponse( response ) {
	if ( ! response || ! Array.isArray( response.folders ) ) {
		return response;
	}

	return { ...response, folders: decodeFolderNames( response.folders ) };
}
