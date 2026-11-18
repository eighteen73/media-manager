/**
 * Hide orphaned generated folders from assignment pickers.
 */

/**
 * Remove orphaned generated folders (source post permanently deleted).
 *
 * An orphan is kept when it is in `keepIds` (e.g. the attachment is already
 * in it, so the user can see and remove that) or when it still contains a
 * folder that is kept. Orphans remain visible in the Media Library folder
 * tree, where they are badged and can be tidied up or deleted.
 *
 * @param {Array}    nodes   Folder nodes with optional children.
 * @param {number[]} keepIds Folder IDs to keep even if orphaned.
 * @return {Array} Filtered tree.
 */
export function withoutOrphanedFolders( nodes, keepIds = [] ) {
	const keep = new Set( ( keepIds || [] ).map( Number ) );

	const walk = ( list ) =>
		( list || [] ).reduce( ( result, node ) => {
			if ( ! node || typeof node.id === 'undefined' ) {
				return result;
			}

			const children = walk( node.children || [] );
			if (
				node.is_orphaned &&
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
