<?php
/**
 * Used and unused media, from the last finished scan.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Eighteen73\MediaManager\Bin\Bin;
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
	 * Why attachments are protected, keyed by ID.
	 *
	 * @var array<int, string>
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
	 * @param array<int, string[]>|null                  $strengths Strengths keyed by attachment ID, if they aren't in the store.
	 */
	public function __construct( array $results, ?UsageStore $store = null, ?array $strengths = null ) {
		$this->results   = $results;
		$this->strengths = $strengths ?? ( $store ?? new UsageStore() )->strengths( $results['id'] );
		$this->protected = ( new Protection() )->ids();
		$this->linked    = LinkedMedia::build();
	}

	/**
	 * Report on some attachments as things are now, without using a scan.
	 *
	 * Reads everything a scan does, so ask for them together.
	 *
	 * @param int[] $ids Attachment IDs. Only ask for the status of these.
	 * @return self
	 * @throws \Throwable When something can't be read.
	 */
	public static function live( array $ids ): self {
		$linked = LinkedMedia::build();
		$check  = $ids;
		foreach ( $ids as $id ) {
			// These can decide the status of the ones asked for.
			foreach ( array_merge( $linked->copies( $id ), $linked->translations( $id ) ) as $other ) {
				$check = array_merge( $check, [ $other ], $linked->copies( $other ) );
			}
		}
		$check = array_values( array_unique( $check ) );

		$usage     = new AttachmentUsage();
		$strengths = [];
		foreach ( $usage->references( $check, UsageSources::all(), true ) as $reference ) {
			$strengths[ $reference['attachment_id'] ][] = $reference['strength'];
		}
		foreach ( $check as $id ) {
			if ( $usage->filter( [], $id ) ) {
				$strengths[ $id ][] = ReferenceCollection::USED;
			}
		}

		return new self(
			[
				'id'       => 0,
				'finished' => time(),
				'max_id'   => PHP_INT_MAX,
			],
			null,
			$strengths
		);
	}

	/**
	 * Other attachments that share a file.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	public function copies( int $id ): array {
		return $this->linked->copies( $id );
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
	 * Why a file is protected.
	 *
	 * @param int $id Attachment ID.
	 * @return string A Protection reason, or '' if it isn't.
	 */
	public function protected_by( int $id ): string {
		$reasons = array_intersect_key( $this->protected, array_flip( array_merge( [ $id ], $this->linked->copies( $id ) ) ) );

		return in_array( Protection::KEEP, $reasons, true ) ? Protection::KEEP : (string) reset( $reasons );
	}

	/**
	 * Attachments whose uses decide this file's status: itself, those sharing its file, and a translation in use.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	public function judged_with( int $id ): array {
		return array_merge( [ $id ], $this->linked->copies( $id ), array_filter( [ $this->used_translation( $id ) ] ) );
	}

	/**
	 * Whether the scan recorded where a file is mentioned.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private function has_mentions( int $id ): bool {
		foreach ( $this->judged_with( $id ) as $other ) {
			if ( isset( $this->strengths[ $other ] ) ) {
				return true;
			}
		}

		return false;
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
	public function used_translation( int $id ): int {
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
	 * @param int[]|null $only Only these attachments. Null for all.
	 * @return Generator<int, array{id: int, status: string, kind: string, title: string, file: string, type: string, size: int, uploaded: string, uploaded_to: int, in_revisions: bool, copies: int[], used_translation: int, protected_by: string, has_mentions: bool}>
	 */
	public function files( ?array $only = null ): Generator {
		if ( [] === $only ) {
			return;
		}

		$last  = 0;
		$where = $only ? 'AND p.ID IN (' . implode( ',', array_map( 'intval', $only ) ) . ')' : '';

		do {
			$rows = Database::rows(
				"SELECT p.ID, p.post_title, p.post_mime_type, p.post_date, p.post_parent, f.meta_value AS file, m.meta_value AS meta
				FROM {posts} p
				LEFT JOIN {postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
				LEFT JOIN {postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata'
				WHERE p.post_type = 'attachment' AND p.post_status NOT IN ( 'trash', %s ) AND p.ID > %d {$where}
				GROUP BY p.ID ORDER BY p.ID LIMIT %d",
				[ Bin::STATUS, $last, self::BATCH ]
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
					'protected_by'     => $this->protected_by( $last ),
					'has_mentions'     => $this->has_mentions( $last ),
				];
			}
		} while ( $more );
	}

	/**
	 * Whether a file is the first of the attachments that share it, so its size is counted once.
	 *
	 * @param array $file File from files().
	 * @return bool
	 */
	public static function is_first_copy( array $file ): bool {
		return ! $file['copies'] || $file['id'] < min( $file['copies'] );
	}

	/**
	 * Things worth knowing about a file.
	 *
	 * @param array $file File from files().
	 * @return string[]
	 */
	public static function notes( array $file ): array {
		$notes = [];
		if ( $file['copies'] ) {
			/* translators: %s: media IDs, e.g. #12, #13. */
			$notes[] = sprintf( __( 'Same file as %s', 'media-manager' ), '#' . implode( ', #', $file['copies'] ) );
		}
		if ( self::USED !== $file['status'] ) {
			if ( $file['used_translation'] ) {
				/* translators: %d: media ID. */
				$notes[] = sprintf( __( 'Translation of #%d, which is in use', 'media-manager' ), $file['used_translation'] );
			}
			if ( $file['in_revisions'] ) {
				$notes[] = __( 'In old revisions', 'media-manager' );
			}
		}

		return $notes;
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
