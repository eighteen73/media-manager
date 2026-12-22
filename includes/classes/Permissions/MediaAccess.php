<?php
/**
 * Which media the current user can see, for long lists.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Permissions;

use Eighteen73\MediaManager\Folders\FolderTaxonomy;
use Eighteen73\MediaManager\Usage\Database;
use Eighteen73\MediaManager\Usage\MediaList;

defined( 'ABSPATH' ) || exit;

/**
 * The same rules as EffectiveAcl::can_view_attachment(), without a query per file.
 */
class MediaAccess {

	/**
	 * Folder filter for files that aren't in a folder.
	 *
	 * @var int
	 */
	public const NO_FOLDER = -1;

	/**
	 * Folder IDs keyed by attachment ID.
	 *
	 * @var array<int, int[]>
	 */
	private array $folders = [];

	/**
	 * Folders the user can open, as ID => true. Null when they can see every file.
	 *
	 * @var array<int, bool>|null
	 */
	private ?array $accessible = null;

	/**
	 * Whether the user can see files that aren't in a folder.
	 *
	 * @var bool
	 */
	private bool $sees_loose_files;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$rows = Database::rows(
			'SELECT r.object_id, t.term_id FROM {term_relationships} r INNER JOIN {term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = %s',
			[ FolderTaxonomy::NAME ]
		);
		foreach ( $rows as $row ) {
			$this->folders[ (int) $row->object_id ][] = (int) $row->term_id;
		}

		$access                 = new AccessPolicy();
		$this->sees_loose_files = $access->can_view_folders();
		if ( ! $access->can_edit_folders() ) {
			$this->accessible = array_fill_keys( ( new EffectiveAcl() )->accessible_folder_ids(), true );
		}
	}

	/**
	 * Whether the user can see a file.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public function can_see( int $id ): bool {
		if ( null === $this->accessible ) {
			return true;
		}
		if ( ! isset( $this->folders[ $id ] ) ) {
			return $this->sees_loose_files;
		}

		return (bool) array_intersect_key( array_flip( $this->folders[ $id ] ), $this->accessible );
	}

	/**
	 * Name to show for a file, which doesn't give away one the user can't see.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public function label( int $id ): string {
		if ( ! $this->can_see( $id ) ) {
			return '#' . $id;
		}

		$title = MediaList::plain( (string) get_post_field( 'post_title', $id ) );
		$file  = wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );

		return $title ? $title : ( $file ? $file : '#' . $id );
	}

	/**
	 * Whether a file matches a folder filter.
	 *
	 * @param int        $id      Attachment ID.
	 * @param int[]|null $folders From folder_filter().
	 * @return bool
	 */
	public function is_in( int $id, ?array $folders ): bool {
		return null === $folders || array_intersect( $this->folders[ $id ] ?? [ self::NO_FOLDER ], $folders );
	}

	/**
	 * Folders to match for a folder filter: the folder and those inside it.
	 *
	 * @param int $folder Folder ID, NO_FOLDER, or 0 for any.
	 * @return int[]|null Null for any.
	 */
	public function folder_filter( int $folder ): ?array {
		if ( 0 === $folder ) {
			return null;
		}
		if ( $folder < 0 ) {
			return [ self::NO_FOLDER ];
		}

		$children = get_term_children( $folder, FolderTaxonomy::NAME );
		$folders  = array_merge( [ $folder ], is_array( $children ) ? array_map( 'intval', $children ) : [] );

		// Don't reveal which files are in a folder the user can't open.
		return null === $this->accessible ? $folders : array_values( array_intersect( $folders, array_keys( $this->accessible ) ) );
	}

	/**
	 * Names of a file's folders that the user can open.
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	public function folder_names( int $id ): array {
		$names = [];
		foreach ( $this->folders[ $id ] ?? [] as $folder ) {
			$term = null === $this->accessible || isset( $this->accessible[ $folder ] ) ? get_term( $folder, FolderTaxonomy::NAME ) : null;
			if ( $term instanceof \WP_Term ) {
				$names[] = MediaList::plain( $term->name );
			}
		}

		return $names;
	}
}
