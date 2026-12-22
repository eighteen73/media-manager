<?php
/**
 * Filtered, sorted lists of media by status.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Eighteen73\MediaManager\Folders\FolderTaxonomy;
use Eighteen73\MediaManager\Permissions\AccessPolicy;
use Eighteen73\MediaManager\Permissions\EffectiveAcl;
use Generator;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the files in a report that the current user may see.
 */
class MediaList {

	/**
	 * Folder filter for files that aren't in a folder.
	 *
	 * @var int
	 */
	public const NO_FOLDER = -1;

	/**
	 * Files per read.
	 *
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * Report being listed.
	 *
	 * @var MediaReport
	 */
	private MediaReport $report;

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
	 *
	 * @param MediaReport $report Report.
	 */
	public function __construct( MediaReport $report ) {
		$this->report = $report;

		$rows = Database::rows(
			'SELECT r.object_id, t.term_id FROM {term_relationships} r INNER JOIN {term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = %s',
			[ FolderTaxonomy::NAME ]
		);
		foreach ( $rows as $row ) {
			$this->folders[ (int) $row->object_id ][] = (int) $row->term_id;
		}

		// The same rules as EffectiveAcl::can_view_attachment(), without a query per file.
		$access                 = new AccessPolicy();
		$this->sees_loose_files = $access->can_view_folders();
		if ( ! $access->can_edit_folders() ) {
			$this->accessible = array_fill_keys( ( new EffectiveAcl() )->accessible_folder_ids(), true );
		}
	}

	/**
	 * Find files.
	 *
	 * @param array{kind?: string, status?: string, folder?: int, search?: string, orderby?: string, order?: string} $args Filters. Leave one out for any.
	 * @return array{ids: int[], counts: array<string, array<string, array{files: int, bytes: int}>>} Matching files in order, and totals per kind and status before filtering.
	 */
	public function find( array $args ): array {
		$kind    = $args['kind'] ?? '';
		$status  = $args['status'] ?? '';
		$search  = trim( $args['search'] ?? '' );
		$orderby = $args['orderby'] ?? 'size';
		$folders = $this->folder_filter( (int) ( $args['folder'] ?? 0 ) );
		$counts  = [];
		$ids     = [];
		$keys    = [];

		foreach ( $this->report->files() as $file ) {
			$id = $file['id'];
			if ( ! $this->can_see( $id ) ) {
				continue;
			}

			$count = $counts[ $file['kind'] ][ $file['status'] ] ?? [
				'files' => 0,
				'bytes' => 0,
			];
			++$count['files'];
			// Attachments can share a file, so count its size once.
			$count['bytes'] += MediaReport::is_first_copy( $file ) ? $file['size'] : 0;

			$counts[ $file['kind'] ][ $file['status'] ] = $count;

			if ( ( $kind && $kind !== $file['kind'] ) || ( $status && $status !== $file['status'] ) ) {
				continue;
			}
			if ( null !== $folders && ! array_intersect( $this->folders[ $id ] ?? [ self::NO_FOLDER ], $folders ) ) {
				continue;
			}
			if ( '' !== $search && false === mb_stripos( $file['title'] . "\n" . $file['file'], $search ) ) {
				continue;
			}

			$ids[]  = $id;
			$keys[] = 'title' === $orderby ? self::plain( $file['title'] ) : $file[ $orderby ];
		}

		array_multisort(
			$keys,
			'asc' === ( $args['order'] ?? 'desc' ) ? SORT_ASC : SORT_DESC,
			'title' === $orderby ? SORT_NATURAL | SORT_FLAG_CASE : SORT_REGULAR,
			$ids,
			SORT_DESC
		);

		return [
			'ids'    => $ids,
			'counts' => $counts,
		];
	}

	/**
	 * Details of files, in the order given.
	 *
	 * @param int[] $ids Attachment IDs from find().
	 * @return Generator<int, array> As returned by MediaReport::files(), with `folders`, `parent` (what it was uploaded to, if the user can read it) and `notes`.
	 */
	public function files( array $ids ): Generator {
		foreach ( array_chunk( $ids, self::BATCH ) as $batch ) {
			$files = [];
			foreach ( $this->report->files( $batch ) as $file ) {
				$files[ $file['id'] ] = $file;
			}
			_prime_post_caches( array_filter( array_unique( array_column( $files, 'uploaded_to' ) ) ), false, false );

			foreach ( $batch as $id ) {
				if ( ! isset( $files[ $id ] ) ) {
					continue;
				}

				$file            = $files[ $id ];
				$file['title']   = self::plain( $file['title'] );
				$file['folders'] = $this->folder_names( $id );
				$file['parent']  = $file['uploaded_to'] && current_user_can( 'read_post', $file['uploaded_to'] ) ? get_post( $file['uploaded_to'] ) : null;
				$file['notes']   = MediaReport::notes( $file );

				yield $file;
			}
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
	 * Text without HTML entities, which WordPress stores in some titles and folder names.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function plain( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Folders to match for a folder filter: the folder and those inside it.
	 *
	 * @param int $folder Folder ID, NO_FOLDER, or 0 for any.
	 * @return int[]|null Null for any.
	 */
	private function folder_filter( int $folder ): ?array {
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
	private function folder_names( int $id ): array {
		$names = [];
		foreach ( $this->folders[ $id ] ?? [] as $folder ) {
			$term = null === $this->accessible || isset( $this->accessible[ $folder ] ) ? get_term( $folder, FolderTaxonomy::NAME ) : null;
			if ( $term instanceof \WP_Term ) {
				$names[] = self::plain( $term->name );
			}
		}

		return $names;
	}
}
