<?php
/**
 * Files that are never listed as unused.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Eighteen73\MediaManager\Folders\FolderTaxonomy;
use Eighteen73\MediaManager\Permissions\FolderPolicy;
use Eighteen73\MediaManager\PrivateMedia\TransitionService;

defined( 'ABSPATH' ) || exit;

/**
 * Finds attachments marked "keep", private, or in a private or protected folder.
 */
class Protection {

	/**
	 * Attachment meta: keep this file, even if it looks unused.
	 *
	 * @var string
	 */
	public const META_KEEP = '_media_manager_keep';

	/**
	 * Folder term meta: never list the folder's files as unused.
	 *
	 * @var string
	 */
	public const META_FOLDER = 'media_manager_never_unused';

	/**
	 * Marked to keep.
	 *
	 * @var string
	 */
	public const KEEP = 'keep';

	/**
	 * In a private or protected folder.
	 *
	 * @var string
	 */
	public const FOLDER = 'folder';

	/**
	 * Stored privately.
	 *
	 * @var string
	 */
	public const PRIVATE = 'private';

	/**
	 * Protected attachments and why. A mark to keep comes first, because it can be removed.
	 *
	 * @return array<int, string> Reason keyed by attachment ID.
	 */
	public function ids(): array {
		$reasons = [];

		$folders = $this->folders();
		if ( $folders ) {
			$ids     = Database::column(
				'SELECT r.object_id FROM {term_relationships} r INNER JOIN {term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id
				WHERE t.taxonomy = %s AND t.term_id IN (' . implode( ',', array_fill( 0, count( $folders ), '%d' ) ) . ')',
				array_merge( [ FolderTaxonomy::NAME ], $folders )
			);
			$reasons = array_fill_keys( array_map( 'intval', $ids ), self::FOLDER );
		}

		foreach ( [
			TransitionService::META_IS_PRIVATE => self::PRIVATE,
			self::META_KEEP                    => self::KEEP,
		] as $key => $reason ) {
			$ids     = Database::column( "SELECT post_id FROM {postmeta} WHERE meta_key = %s AND meta_value NOT IN ( '', '0' )", [ $key ] );
			$reasons = array_fill_keys( array_map( 'intval', $ids ), $reason ) + $reasons;
		}

		return $reasons;
	}

	/**
	 * Mark files to keep, or remove the mark.
	 *
	 * Attachments sharing a file share a status, so removing it covers them too.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @param bool  $keep           Whether to keep them.
	 * @return void
	 */
	public function keep( array $attachment_ids, bool $keep ): void {
		if ( $keep ) {
			foreach ( $attachment_ids as $id ) {
				update_post_meta( $id, self::META_KEEP, 1 );
			}
			return;
		}

		$linked = LinkedMedia::build();
		foreach ( $attachment_ids as $id ) {
			foreach ( array_merge( [ $id ], $linked->copies( $id ) ) as $copy ) {
				delete_post_meta( $copy, self::META_KEEP );
			}
		}
	}

	/**
	 * Private and protected folders, with the folders inside them.
	 *
	 * @return int[]
	 */
	private function folders(): array {
		$folders = array_map(
			'intval',
			Database::column(
				"SELECT m.term_id FROM {termmeta} m INNER JOIN {term_taxonomy} t ON t.term_id = m.term_id
				WHERE t.taxonomy = %s AND m.meta_key IN ( %s, %s ) AND m.meta_value NOT IN ( '', '0' )",
				[ FolderTaxonomy::NAME, FolderPolicy::META_IS_PRIVATE, self::META_FOLDER ]
			)
		);

		$all = $folders;
		foreach ( $folders as $folder ) {
			$children = get_term_children( $folder, FolderTaxonomy::NAME );
			if ( is_array( $children ) ) {
				$all = array_merge( $all, array_map( 'intval', $children ) );
			}
		}

		return array_values( array_unique( $all ) );
	}
}
