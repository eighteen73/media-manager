<?php
/**
 * WP-CLI commands for the bin.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\CLI;

use Eighteen73\MediaManager\Bin\Bin;
use Eighteen73\MediaManager\Usage\MediaReport;
use Eighteen73\MediaManager\Usage\Scanner;
use Eighteen73\MediaManager\Usage\UsageStore;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Takes unused media off the site, puts it back, or deletes it permanently.
 */
class BinCommands {

	/**
	 * Files to move, restore or delete between checks of the site.
	 *
	 * @var int
	 */
	private const BATCH = 500;

	/**
	 * List files in the bin.
	 *
	 * ## OPTIONS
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
	 * @subcommand list
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function list_( $args, $assoc_args ): void {
		unset( $args );

		$format = $assoc_args['format'] ?? 'table';
		$items  = [];
		foreach ( ( new Bin() )->entries() as $entry ) {
			$user    = $entry['user'] ? get_userdata( $entry['user'] ) : false;
			$items[] = [
				'id'     => $entry['id'],
				'file'   => $entry['file'],
				'title'  => $entry['title'],
				'size'   => 'table' === $format ? (string) size_format( $entry['size'], 1 ) : $entry['size'],
				'binned' => wp_date( 'Y-m-d H:i', $entry['time'] ),
				'by'     => $user ? $user->user_login : '',
			];
		}

		Utils\format_items( $format, 'ids' === $format ? array_column( $items, 'id' ) : $items, [ 'id', 'file', 'title', 'size', 'binned', 'by' ] );
	}

	/**
	 * Move unused files to the bin.
	 *
	 * Takes the files out of the uploads folder and the Media Library, so anything
	 * that still links to them breaks. "restore" puts them back. The site is
	 * checked again first, and files that are or may be in use stay where they are.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs.
	 *
	 * [--all]
	 * : Every file the last scan listed as unused.
	 *
	 * [--type=<type>]
	 * : With --all, only this kind of file. Documents may be linked from emails, search engines or other sites, which a scan can't see.
	 * ---
	 * default: image
	 * options:
	 *   - image
	 *   - document
	 *   - media
	 * ---
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-manager bin add 123 124
	 *     wp media-manager bin add --all --type=image
	 *
	 * @param array $args       Attachment IDs.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function add( $args, $assoc_args ): void {
		$ids = $this->ids(
			$args,
			$assoc_args,
			static function () use ( $assoc_args ): array {
				$unavailable = Scanner::unavailable();
				if ( $unavailable ) {
					WP_CLI::error( $unavailable );
				}
				$store   = new UsageStore();
				$results = $store->results();
				if ( ! $results ) {
					WP_CLI::error( 'This site hasn’t been scanned yet. Run "wp media-manager scan" first.' );
				}

				$ids = [];
				foreach ( ( new MediaReport( $results, $store ) )->files() as $file ) {
					if ( MediaReport::UNUSED === $file['status'] && $file['kind'] === $assoc_args['type'] ) {
						$ids[] = $file['id'];
					}
				}

				return $ids;
			}
		);

		WP_CLI::confirm( sprintf( 'Move %d file(s) to the bin?', count( $ids ) ), $assoc_args );
		$this->run( 'put', $ids, 'Moved %d file(s) to the bin.' );
	}

	/**
	 * Put files back where they were.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs.
	 *
	 * [--all]
	 * : Everything in the bin.
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-manager bin restore 123
	 *
	 * @param array $args       Attachment IDs.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function restore( $args, $assoc_args ): void {
		$this->run( 'restore', $this->ids( $args, $assoc_args, [ $this, 'everything' ] ), 'Restored %d file(s).' );
	}

	/**
	 * Delete binned files permanently. This can't be undone.
	 *
	 * The site is checked again first, and files used since they were binned are kept.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs.
	 *
	 * [--all]
	 * : Everything in the bin.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-manager bin delete 123
	 *
	 * @param array $args       Attachment IDs.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function delete( $args, $assoc_args ): void {
		$ids = $this->ids( $args, $assoc_args, [ $this, 'everything' ] );

		WP_CLI::confirm( sprintf( 'Permanently delete %d file(s)? This can’t be undone.', count( $ids ) ), $assoc_args );
		$this->run( 'delete', $ids, 'Permanently deleted %d file(s).' );
	}

	/**
	 * IDs given, or every one with --all.
	 *
	 * @param string[] $args       Arguments.
	 * @param array    $assoc_args Options.
	 * @param callable $all        Returns every ID.
	 * @return int[]
	 */
	private function ids( array $args, array $assoc_args, callable $all ): array {
		$use_all = (bool) Utils\get_flag_value( $assoc_args, 'all', false );
		if ( $use_all === (bool) $args ) {
			WP_CLI::error( 'Give some attachment IDs, or --all.' );
		}

		$ids = $use_all ? $all() : array_map( 'intval', $args );
		if ( ! $ids ) {
			WP_CLI::success( 'There are no files to do.' );
			exit;
		}

		return $ids;
	}

	/**
	 * Everything in the bin.
	 *
	 * @return int[]
	 */
	private function everything(): array {
		return array_column( iterator_to_array( ( new Bin() )->entries(), false ), 'id' );
	}

	/**
	 * Do something to files in batches.
	 *
	 * @param string $method  Bin method.
	 * @param int[]  $ids     Attachment IDs.
	 * @param string $message Message, with %d for the number done.
	 * @return void
	 */
	private function run( string $method, array $ids, string $message ): void {
		$done    = 0;
		$refused = 0;

		foreach ( array_chunk( $ids, self::BATCH ) as $index => $batch ) {
			$result = ( new Bin() )->$method( $batch );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( ( $done ? sprintf( $message, $done ) . ' Then stopped: ' : '' ) . $result->get_error_message() );
			}

			foreach ( $result['refused'] as $id => $reason ) {
				WP_CLI::warning( sprintf( '#%d: %s', $id, $reason ) );
			}
			$done    += count( $result['done'] );
			$refused += count( $result['refused'] );

			if ( count( $ids ) > self::BATCH ) {
				WP_CLI::log( sprintf( '%d of %d checked.', min( count( $ids ), ( $index + 1 ) * self::BATCH ), count( $ids ) ) );
			}
			if ( wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}

		$message = sprintf( $message, $done );
		if ( $refused ) {
			WP_CLI::warning( sprintf( '%s %d left alone, for the reasons above.', $message, $refused ) );
		} else {
			WP_CLI::success( $message );
		}
	}
}
