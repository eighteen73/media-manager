/**
 * Hide generated folders that aren't for live content from assignment pickers.
 */

/**
 * Remove orphaned folders (source post permanently deleted) and inactive
 * folders (source post is a draft, private, pending or in the trash).
 *
 * A hidden folder is kept when it is in `keepIds` (e.g. the attachment is
 * already in it, so the user can see and remove that) or when it still
 * contains a folder that is kept. They all remain in the Media Library
 * folder tree, where they can be browsed, tidied up or deleted.
 *
 * @param {Array}    nodes   Folder nodes with optional children.
 * @param {number[]} keepIds Folder IDs to keep even if orphaned.
 * @return {Array} Filtered tree.
 */
export function withoutInactiveFolders( nodes, keepIds = [] ) {
	const keep = new Set( ( keepIds || [] ).map( Number ) );

	const walk = ( list ) =>
		( list || [] ).reduce( ( result, node ) => {
			if ( ! node || typeof node.id === 'undefined' ) {
				return result;
			}

			const children = walk( node.children || [] );
			if (
				( node.is_orphaned || node.is_inactive ) &&
				! keep.has( Number( node.id ) ) &&
				! children.length
			) {
				return result;
			}

			result.push( { ...node, children } );
			return result;
		}, [] );

	return walk( nodes );
}
