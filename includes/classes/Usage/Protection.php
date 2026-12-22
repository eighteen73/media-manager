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
	 * Protected attachments.
	 *
	 * @return array<int, bool> Attachment ID => true.
	 */
	public function ids(): array {
		$ids = Database::column(
			"SELECT post_id FROM {postmeta} WHERE meta_key IN ( %s, %s ) AND meta_value NOT IN ( '', '0' )",
			[ self::META_KEEP, TransitionService::META_IS_PRIVATE ]
		);

		$folders = $this->folders();
		if ( $folders ) {
			$ids = array_merge(
				$ids,
				Database::column(
					'SELECT r.object_id FROM {term_relationships} r INNER JOIN {term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id
					WHERE t.taxonomy = %s AND t.term_id IN (' . implode( ',', array_fill( 0, count( $folders ), '%d' ) ) . ')',
					array_merge( [ FolderTaxonomy::NAME ], $folders )
				)
			);
		}

		return array_fill_keys( array_map( 'intval', $ids ), true );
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
