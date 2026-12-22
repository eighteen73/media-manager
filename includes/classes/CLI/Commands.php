<?php
/**
 * WP-CLI commands.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\CLI;

use Eighteen73\MediaManager\Usage\AttachmentUsage;
use Eighteen73\MediaManager\Usage\MediaReport;
use Eighteen73\MediaManager\Usage\ReferenceCollection;
use Eighteen73\MediaManager\Usage\Scanner;
use Eighteen73\MediaManager\Usage\UsageSources;
use Eighteen73\MediaManager\Usage\UsageStore;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Finds media that isn't used anywhere on the site.
 */
class Commands {

	/**
	 * Check the whole site for media in use.
	 *
	 * Reads content, custom fields, settings and theme files, and saves what it
	 * finds for `wp media-manager unused`. It doesn't change or delete any media.
	 * Results from the previous scan are kept until this one finishes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-manager scan
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function scan( $args, $assoc_args ): void {
		unset( $args, $assoc_args );

		$scanner = new Scanner();
		$scan    = $scanner->start();
		$started = microtime( true );
		$current = 0;

		while ( ! is_wp_error( $scan ) && 'running' === $scan['status'] ) {
			$scan = $scanner->step();
			if ( ! is_wp_error( $scan ) && count( $scan['done'] ) > $current ) {
				$current = count( $scan['done'] );
				WP_CLI::log( sprintf( 'Checked %s.', end( $scan['done'] ) ) );
			}
		}

		if ( is_wp_error( $scan ) ) {
			WP_CLI::error( $scan );
		}

		$totals = [];
		foreach ( $this->report()->files() as $file ) {
			$row = &$totals[ $file['kind'] ];
			if ( null === $row ) {
				$row = array_fill_keys( [ 'used', 'possible', 'protected', 'unused', 'unchecked', 'bytes' ], 0 );
			}
			++$row[ $file['status'] ];
			// Attachments can share a file, so count its size once.
			if ( MediaReport::UNUSED === $file['status'] && ( ! $file['copies'] || $file['id'] < min( $file['copies'] ) ) ) {
				$row['bytes'] += $file['size'];
			}
			unset( $row );
		}

		$rows = [];
		foreach ( $totals as $kind => $row ) {
			$rows[] = [
				'type'           => $kind,
				'used'           => $row['used'],
				'possibly used'  => $row['possible'],
				'protected'      => $row['protected'],
				'unused'         => $row['unused'],
				'size of unused' => size_format( $row['bytes'], 1 ),
			];
		}
		if ( $rows ) {
			Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
		}

		WP_CLI::success( sprintf( 'Scan finished in %.1f seconds.', microtime( true ) - $started ) );
	}

	/**
	 * List media with no use found by the last scan.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Kind of file. Documents may be linked from emails, search engines or other sites, which a scan can't see.
	 * ---
	 * default: image
	 * options:
	 *   - image
	 *   - document
	 *   - media
	 *   - all
	 * ---
	 *
	 * [--status=<status>]
	 * : List files with another status instead. "possible" means mentioned somewhere that may or may not be a real use.
	 * ---
	 * default: unused
	 * options:
	 *   - unused
	 *   - possible
	 *   - protected
	 *   - used
	 *   - unchecked
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Columns to show.
	 * ---
	 * default: id,file,title,type,size,uploaded,uploaded_to,note
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Unused images as a spreadsheet
	 *     wp media-manager unused --format=csv > unused.csv
	 *
	 *     # Unused documents
	 *     wp media-manager unused --type=document
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function unused( $args, $assoc_args ): void {
		unset( $args );

		$kind   = $assoc_args['type'] ?? 'image';
		$status = $assoc_args['status'] ?? MediaReport::UNUSED;
		$format = $assoc_args['format'] ?? 'table';
		$report = $this->report();

		$items     = [];
		$unchecked = 0;
		foreach ( $report->files() as $file ) {
			if ( 'all' !== $kind && $kind !== $file['kind'] ) {
				continue;
			}
			$unchecked += MediaReport::UNCHECKED === $file['status'] ? 1 : 0;
			if ( $status !== $file['status'] ) {
				continue;
			}

			$parent  = $file['uploaded_to'] ? get_post( $file['uploaded_to'] ) : null;
			$items[] = [
				'id'          => $file['id'],
				'file'        => $file['file'],
				'title'       => $file['title'],
				'type'        => $file['type'],
				'size'        => 'table' === $format ? (string) size_format( $file['size'], 1 ) : $file['size'],
				'uploaded'    => substr( $file['uploaded'], 0, 10 ),
				'uploaded_to' => $parent ? sprintf( '%s (#%d)', $parent->post_title, $parent->ID ) : '',
				'note'        => $this->note( $file ),
			];
		}

		if ( 'ids' === $format ) {
			$items = array_column( $items, 'id' );
		}
		Utils\format_items( $format, $items, $assoc_args['fields'] ?? 'id,file,title,type,size,uploaded,uploaded_to,note' );

		// Warnings go to STDERR, so they don't end up in a CSV.
		if ( $items && MediaReport::UNUSED === $status && in_array( $kind, [ 'document', 'all' ], true ) ) {
			WP_CLI::warning( 'Documents may still be linked from emails, search engines or other sites. Check before removing any.' );
		}
		if ( $unchecked && MediaReport::UNCHECKED !== $status ) {
			WP_CLI::warning( sprintf( '%d file(s) uploaded since the last scan are not included. Run "wp media-manager scan" to check them.', $unchecked ) );
		}
	}

	/**
	 * Show where files are used, checked live.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Attachment IDs.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-manager usage 123
	 *
	 * @param array $args       Attachment IDs.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function usage( $args, $assoc_args ): void {
		$ids = [];
		foreach ( $args as $arg ) {
			if ( 'attachment' !== get_post_type( (int) $arg ) ) {
				WP_CLI::error( sprintf( '%s is not the ID of a media file.', $arg ) );
			}
			$ids[] = (int) $arg;
		}

		$usage   = new AttachmentUsage();
		$certain = [
			ReferenceCollection::USED     => 'used',
			ReferenceCollection::POSSIBLE => 'possibly used',
			ReferenceCollection::REVISION => 'old revision',
		];

		$rows = [];
		foreach ( $usage->references( $ids, UsageSources::all() ) as $reference ) {
			$use = $usage->describe( $reference );
			if ( ! $use ) {
				continue;
			}
			$rows[] = [
				'id'     => $reference['attachment_id'],
				'status' => ( $certain[ $reference['strength'] ] ?? $reference['strength'] ) . ( $use['trashed'] ? ', in the Trash' : '' ),
				'where'  => $use['post_id'] ? sprintf( '%s “%s” (#%d)', $use['post_type'], $use['title'], $use['post_id'] ) : $use['label'],
				'how'    => $reference['type'],
				'field'  => in_array( $reference['object_type'], [ 'file', 'table' ], true ) ? '' : $reference['context'],
			];
		}
		foreach ( $ids as $id ) {
			foreach ( $usage->filter( [], $id ) as $use ) {
				$rows[] = [
					'id'     => $id,
					'status' => 'used',
					'where'  => (string) ( ( $use['label'] ?? '' ) ? $use['label'] : ( $use['title'] ?? '' ) ),
					'how'    => (string) ( $use['type'] ?? '' ),
					'field'  => '',
				];
			}
		}

		if ( ! $rows ) {
			WP_CLI::success( 'No use found.' );
			return;
		}

		Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'id', 'status', 'where', 'how', 'field' ] );
	}

	/**
	 * Extra information about a listed file.
	 *
	 * @param array $file File from MediaReport::files().
	 * @return string
	 */
	private function note( array $file ): string {
		$notes = [];
		if ( $file['copies'] ) {
			$notes[] = 'Same file as #' . implode( ', #', $file['copies'] );
		}
		if ( MediaReport::USED !== $file['status'] ) {
			if ( $file['used_translation'] ) {
				$notes[] = sprintf( 'Translation of #%d, which is in use', $file['used_translation'] );
			}
			if ( $file['in_revisions'] ) {
				$notes[] = 'In old revisions';
			}
		}

		return implode( '; ', $notes );
	}

	/**
	 * Report on the last finished scan, or stop if there isn't one.
	 *
	 * @return MediaReport
	 */
	private function report(): MediaReport {
		$unavailable = Scanner::unavailable();
		if ( $unavailable ) {
			WP_CLI::error( $unavailable );
		}

		$store   = new UsageStore();
		$results = $store->results();
		if ( ! $results ) {
			WP_CLI::error( 'This site hasn’t been scanned yet. Run "wp media-manager scan" first.' );
		}

		return new MediaReport( $results, $store );
	}
}
