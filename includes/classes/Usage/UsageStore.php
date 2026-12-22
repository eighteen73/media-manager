<?php
/**
 * Storage for usage scan results.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * One row per place an attachment is used, plus the state of the last scans.
 *
 * Rows belong to a scan. A new scan writes its rows next to the previous ones
 * and only takes over once it finishes, so a scan that fails or is stopped
 * never changes the results.
 */
class UsageStore {

	/**
	 * Table name without the site's prefix.
	 *
	 * @var string
	 */
	public const TABLE = 'media_manager_usage';

	/**
	 * Option holding the scan in progress, or the last one started.
	 *
	 * @var string
	 */
	private const SCAN_OPTION = 'media_manager_usage_scan';

	/**
	 * Option holding the finished scan whose results are in use.
	 *
	 * @var string
	 */
	private const RESULTS_OPTION = 'media_manager_usage_results';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wpmu_drop_tables', [ $this, 'drop_with_site' ], 10, 2 );
	}

	/**
	 * Full table name for the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create or update the table.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			scan_id bigint(20) unsigned NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL,
			strength varchar(20) NOT NULL,
			type varchar(20) NOT NULL,
			object_type varchar(20) NOT NULL,
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			context varchar(191) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY scan_attachment (scan_id,attachment_id)
			) {$charset};"
		);
	}

	/**
	 * Remove the table when its site is deleted from a network.
	 *
	 * @param string[] $tables  Tables to drop.
	 * @param int      $site_id Site ID.
	 * @return string[]
	 */
	public function drop_with_site( $tables, $site_id ): array {
		global $wpdb;

		$tables   = (array) $tables;
		$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . self::TABLE;

		return $tables;
	}

	/**
	 * The scan in progress, or the last one started.
	 *
	 * @return array Empty if there hasn't been one.
	 */
	public function scan(): array {
		// Another request or WP-CLI may have changed it since this one last looked.
		wp_cache_delete( self::SCAN_OPTION, 'options' );
		$scan = get_option( self::SCAN_OPTION );

		return is_array( $scan ) ? $scan : [];
	}

	/**
	 * Save the state of a scan.
	 *
	 * @param array $scan State.
	 * @return void
	 */
	public function save_scan( array $scan ): void {
		update_option( self::SCAN_OPTION, $scan, false );
	}

	/**
	 * Take the lock that lets one request work on a scan at a time.
	 *
	 * The database frees it if the request dies.
	 *
	 * @param int $wait Seconds to wait for it.
	 * @return bool Whether it was free.
	 */
	public function lock( int $wait = 0 ): bool {
		// Null means the database doesn't support locks: carry on without.
		return '0' !== ( Database::column( 'SELECT GET_LOCK( %s, %d )', [ $this->lock_name(), $wait ] )[0] ?? null );
	}

	/**
	 * Free the lock.
	 *
	 * @return void
	 */
	public function unlock(): void {
		Database::column( 'SELECT RELEASE_LOCK( %s )', [ $this->lock_name() ] );
	}

	/**
	 * Lock name. Locks are shared by every database on the server.
	 *
	 * @return string
	 */
	private function lock_name(): string {
		return 'media_manager_' . md5( DB_NAME . '|' . self::table() );
	}

	/**
	 * The finished scan whose results are in use.
	 *
	 * @return array{id: int, finished: int, max_id: int}|null Null before the first scan.
	 */
	public function results(): ?array {
		$results = get_option( self::RESULTS_OPTION );

		return is_array( $results ) && isset( $results['id'], $results['finished'], $results['max_id'] ) ? $results : null;
	}

	/**
	 * Switch to a finished scan's results and remove everything older.
	 *
	 * @param array{id: int, finished: int, max_id: int} $results Results.
	 * @return void
	 */
	public function publish( array $results ): void {
		update_option( self::RESULTS_OPTION, $results, false );
		Database::write( 'DELETE FROM {media_manager_usage} WHERE scan_id <> %d', [ $results['id'] ] );
	}

	/**
	 * Remove rows left by scans that never finished.
	 *
	 * @return void
	 */
	public function discard_unfinished(): void {
		$results = $this->results();
		Database::write( 'DELETE FROM {media_manager_usage} WHERE scan_id <> %d', [ $results['id'] ?? 0 ] );
	}

	/**
	 * Add references.
	 *
	 * @param int     $scan_id    Scan ID.
	 * @param array[] $references References from ReferenceCollection::take().
	 * @return void
	 */
	public function add( int $scan_id, array $references ): void {
		foreach ( array_chunk( $references, 500 ) as $chunk ) {
			$values = [];
			foreach ( $chunk as $reference ) {
				array_push(
					$values,
					$scan_id,
					$reference['attachment_id'],
					$reference['strength'],
					$reference['type'],
					$reference['object_type'],
					$reference['object_id'],
					mb_substr( $reference['context'], 0, 191 )
				);
			}

			Database::write(
				'INSERT INTO {media_manager_usage} (scan_id, attachment_id, strength, type, object_type, object_id, context) VALUES '
				. implode( ',', array_fill( 0, count( $chunk ), '(%d, %d, %s, %s, %s, %d, %s)' ) ),
				$values
			);
		}
	}

	/**
	 * References to some attachments, from a scan.
	 *
	 * @param int   $scan_id        Scan ID.
	 * @param int[] $attachment_ids Attachment IDs.
	 * @param int   $limit          Most references to return.
	 * @return array[] As returned by ReferenceCollection::take().
	 */
	public function references( int $scan_id, array $attachment_ids, int $limit = 200 ): array {
		if ( ! $attachment_ids ) {
			return [];
		}

		$rows = Database::rows(
			'SELECT attachment_id, strength, type, object_type, object_id, context FROM {media_manager_usage}
			WHERE scan_id = %d AND attachment_id IN (' . implode( ',', array_fill( 0, count( $attachment_ids ), '%d' ) ) . ')
			ORDER BY id LIMIT %d',
			array_merge( [ $scan_id ], $attachment_ids, [ $limit ] )
		);

		return array_map(
			static function ( $row ): array {
				$reference                  = (array) $row;
				$reference['attachment_id'] = (int) $reference['attachment_id'];
				$reference['object_id']     = (int) $reference['object_id'];

				return $reference;
			},
			$rows
		);
	}

	/**
	 * Strengths found for each attachment.
	 *
	 * @param int $scan_id Scan ID.
	 * @return array<int, string[]> Strengths keyed by attachment ID.
	 */
	public function strengths( int $scan_id ): array {
		$rows = Database::rows( 'SELECT DISTINCT attachment_id, strength FROM {media_manager_usage} WHERE scan_id = %d', [ $scan_id ] );

		$strengths = [];
		foreach ( $rows as $row ) {
			$strengths[ (int) $row->attachment_id ][] = (string) $row->strength;
		}

		return $strengths;
	}
}
