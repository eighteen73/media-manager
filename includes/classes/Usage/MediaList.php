<?php
/**
 * Filtered, sorted lists of media by status.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Eighteen73\MediaManager\Permissions\MediaAccess;
use Generator;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the files in a report that the current user may see.
 */
class MediaList {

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
	 * Folders, and what the user can see.
	 *
	 * @var MediaAccess
	 */
	private MediaAccess $access;

	/**
	 * Constructor.
	 *
	 * @param MediaReport $report Report.
	 */
	public function __construct( MediaReport $report ) {
		$this->report = $report;
		$this->access = new MediaAccess();
	}

	/**
	 * Find files.
	 *
	 * @param array{kind?: string, status?: string, folder?: int, search?: string, orderby?: string, order?: string} $args Filters. Leave one out for any.
	 * @param callable|null                                                                                          $only Optional. Given a file from MediaReport::files(), whether it can match.
	 * @return array{ids: int[], counts: array<string, array<string, array{files: int, bytes: int}>>} Matching files in order, and totals per kind and status before filtering.
	 */
	public function find( array $args, ?callable $only = null ): array {
		$kind    = $args['kind'] ?? '';
		$status  = $args['status'] ?? '';
		$search  = trim( $args['search'] ?? '' );
		$orderby = $args['orderby'] ?? 'size';
		$folders = $this->access->folder_filter( (int) ( $args['folder'] ?? 0 ) );
		$counts  = [];
		$ids     = [];
		$keys    = [];

		foreach ( $this->report->files() as $file ) {
			$id = $file['id'];
			if ( ! $this->access->can_see( $id ) ) {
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
			if ( ! $this->access->is_in( $id, $folders ) ) {
				continue;
			}
			if ( '' !== $search && false === mb_stripos( $file['title'] . "\n" . $file['file'], $search ) ) {
				continue;
			}
			if ( $only && ! $only( $file ) ) {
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
	 * Every file matching some filters that something can be done to, once each.
	 *
	 * @param array  $args   Filters, as for find().
	 * @param string $action bin, keep or stop-keeping.
	 * @return array{ids: int[], entries: int, bytes: int} One ID per file, how many library entries they have, and their size.
	 */
	public function matching( array $args, string $action ): array {
		$sizes = [];
		$found = $this->find(
			$args,
			static function ( array $file ) use ( $action, &$sizes ): bool {
				$sizes[ $file['id'] ] = $file['size'];

				return self::allows( $action, $file );
			}
		);

		$seen   = [];
		$result = [
			'ids'     => [],
			'entries' => 0,
			'bytes'   => 0,
		];
		foreach ( $found['ids'] as $id ) {
			++$result['entries'];
			// Entries that share a file, such as one per language, change together.
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen            += array_fill_keys( array_merge( [ $id ], $this->report->copies( $id ) ), true );
			$result['ids'][]  = $id;
			$result['bytes'] += $sizes[ $id ];
		}

		return $result;
	}

	/**
	 * Whether something can be done to a file.
	 *
	 * @param string $action bin, keep or stop-keeping.
	 * @param array  $file   File from MediaReport::files().
	 * @return bool
	 */
	private static function allows( string $action, array $file ): bool {
		switch ( $action ) {
			case 'bin':
				return MediaReport::UNUSED === $file['status'];
			case 'keep':
				return in_array( $file['status'], [ MediaReport::UNUSED, MediaReport::POSSIBLE, MediaReport::UNCHECKED ], true );
			case 'stop-keeping':
				return MediaReport::PROTECTED === $file['status'] && 'keep' === $file['protected_by'];
		}

		return false;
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
				$file['folders'] = $this->access->folder_names( $id );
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
		return $this->access->can_see( $id );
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
}
