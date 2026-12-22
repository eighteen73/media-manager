<?php
/**
 * Used and unused media, from the last finished scan.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Generator;

defined( 'ABSPATH' ) || exit;

/**
 * Gives every file one status.
 */
class MediaReport {

	/**
	 * In use.
	 *
	 * @var string
	 */
	public const USED = 'used';

	/**
	 * No definite use, but marked to keep or in a private or protected folder.
	 *
	 * @var string
	 */
	public const PROTECTED = 'protected';

	/**
	 * No definite use, but mentioned somewhere that may matter.
	 *
	 * @var string
	 */
	public const POSSIBLE = 'possible';

	/**
	 * No use found.
	 *
	 * @var string
	 */
	public const UNUSED = 'unused';

	/**
	 * Added since the scan, so not checked.
	 *
	 * @var string
	 */
	public const UNCHECKED = 'unchecked';

	/**
	 * Files per query.
	 *
	 * @var int
	 */
	private const BATCH = 500;

	/**
	 * Results being reported on.
	 *
	 * @var array{id: int, finished: int, max_id: int}
	 */
	private array $results;

	/**
	 * Strengths keyed by attachment ID.
	 *
	 * @var array<int, string[]>
	 */
	private array $strengths;

	/**
	 * Protected attachments, as ID => true.
	 *
	 * @var array<int, bool>
	 */
	private array $protected;

	/**
	 * Copies and translations.
	 *
	 * @var LinkedMedia
	 */
	private LinkedMedia $linked;

	/**
	 * Constructor.
	 *
	 * @param array{id: int, finished: int, max_id: int} $results Results from UsageStore::results().
	 * @param UsageStore|null                            $store   Optional store.
	 */
	public function __construct( array $results, ?UsageStore $store = null ) {
		$this->results   = $results;
		$this->strengths = ( $store ?? new UsageStore() )->strengths( $results['id'] );
		$this->protected = ( new Protection() )->ids();
		$this->linked    = LinkedMedia::build();
	}

	/**
	 * Status of a file.
	 *
	 * Attachments that share a file share a status, because removing the file
	 * affects them all.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public function status( int $id ): string {
		$statuses = array_map( [ $this, 'own_status' ], array_merge( [ $id ], $this->linked->copies( $id ) ) );

		foreach ( [ self::USED, self::PROTECTED, self::UNCHECKED, self::POSSIBLE ] as $status ) {
			if ( in_array( $status, $statuses, true ) ) {
				return $status;
			}
		}

		return $this->used_translation( $id ) ? self::POSSIBLE : self::UNUSED;
	}

	/**
	 * A translation of this file that is in use.
	 *
	 * Translation plugins can swap one for the other when a page is shown, which
	 * leaves no trace in the content.
	 *
	 * @param int $id Attachment ID.
	 * @return int Attachment ID, or 0.
	 */
	private function used_translation( int $id ): int {
		$copies = $this->linked->copies( $id );

		foreach ( array_diff( $this->linked->translations( $id ), $copies ) as $translation ) {
			foreach ( array_merge( [ $translation ], $this->linked->copies( $translation ) ) as $other ) {
				if ( self::USED === $this->own_status( $other ) ) {
					return $translation;
				}
			}
		}

		return 0;
	}

	/**
	 * Status of an attachment, ignoring its copies and translations.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private function own_status( int $id ): string {
		$strengths = $this->strengths[ $id ] ?? [];

		if ( in_array( ReferenceCollection::USED, $strengths, true ) ) {
			return self::USED;
		}
		if ( isset( $this->protected[ $id ] ) ) {
			return self::PROTECTED;
		}
		if ( $id > $this->results['max_id'] ) {
			return self::UNCHECKED;
		}

		return in_array( ReferenceCollection::POSSIBLE, $strengths, true ) ? self::POSSIBLE : self::UNUSED;
	}

	/**
	 * Kind of file: 'image', 'media' (audio and video) or 'document'.
	 *
	 * @param string $mime MIME type.
	 * @return string
	 */
	public static function kind( string $mime ): string {
		if ( 0 === strpos( $mime, 'image/' ) ) {
			return 'image';
		}

		return preg_match( '#^(?:audio|video)/#', $mime ) ? 'media' : 'document';
	}

	/**
	 * Every file with its status, oldest first.
	 *
	 * @return Generator<int, array{id: int, status: string, kind: string, title: string, file: string, type: string, size: int, uploaded: string, uploaded_to: int, in_revisions: bool, copies: int[], used_translation: int}>
	 */
	public function files(): Generator {
		$last = 0;

		do {
			$rows = Database::rows(
				"SELECT p.ID, p.post_title, p.post_mime_type, p.post_date, p.post_parent, f.meta_value AS file, m.meta_value AS meta
				FROM {posts} p
				LEFT JOIN {postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
				LEFT JOIN {postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata'
				WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
				GROUP BY p.ID ORDER BY p.ID LIMIT %d",
				[ $last, self::BATCH ]
			);
			$more = count( $rows ) >= self::BATCH;

			foreach ( $rows as $row ) {
				$last = (int) $row->ID;

				yield [
					'id'               => $last,
					'status'           => $this->status( $last ),
					'kind'             => self::kind( (string) $row->post_mime_type ),
					'title'            => (string) $row->post_title,
					'file'             => (string) $row->file,
					'type'             => (string) $row->post_mime_type,
					'size'             => self::size( maybe_unserialize( (string) $row->meta ) ),
					'uploaded'         => (string) $row->post_date,
					'uploaded_to'      => (int) $row->post_parent,
					'in_revisions'     => in_array( ReferenceCollection::REVISION, $this->strengths[ $last ] ?? [], true ),
					// Other attachments with the same file, e.g. one per language.
					'copies'           => $this->linked->copies( $last ),
					'used_translation' => $this->used_translation( $last ),
				];
			}
		} while ( $more );
	}

	/**
	 * Size of a file and its resized copies, from its metadata.
	 *
	 * @param mixed $meta Attachment metadata.
	 * @return int Bytes, or 0 when not recorded.
	 */
	private static function size( $meta ): int {
		if ( ! is_array( $meta ) ) {
			return 0;
		}

		$size = (int) ( $meta['filesize'] ?? 0 );
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $copy ) {
			$size += is_array( $copy ) ? (int) ( $copy['filesize'] ?? 0 ) : 0;
		}

		return $size;
	}
}
