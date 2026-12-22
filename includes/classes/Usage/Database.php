<?php
/**
 * Checked reads for the usage scan.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Reads that fail loudly.
 *
 * $wpdb returns an empty result when a query fails. For a scan that would look
 * like "no references here" and list files as unused that are in use, so every
 * read goes through here and stops the scan instead.
 */
final class Database {

	/**
	 * Rows for a query.
	 *
	 * @param string $sql  SQL. `{posts}` and similar become the site's table names.
	 * @param array  $args Values for placeholders.
	 * @return object[]
	 * @throws RuntimeException When the query fails.
	 */
	public static function rows( string $sql, array $args = [] ): array {
		global $wpdb;

		$sql = self::prepare( $sql, $args );

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$rows = $wpdb->get_results( $sql );
		self::check();

		return (array) $rows;
	}

	/**
	 * First column of a query.
	 *
	 * @param string $sql  SQL.
	 * @param array  $args Values for placeholders.
	 * @return string[]
	 * @throws RuntimeException When the query fails.
	 */
	public static function column( string $sql, array $args = [] ): array {
		global $wpdb;

		$sql = self::prepare( $sql, $args );

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$values = $wpdb->get_col( $sql );
		self::check();

		return (array) $values;
	}

	/**
	 * Run a write.
	 *
	 * @param string $sql  SQL.
	 * @param array  $args Values for placeholders.
	 * @return void
	 * @throws RuntimeException When the query fails.
	 */
	public static function write( string $sql, array $args = [] ): void {
		global $wpdb;

		$sql = self::prepare( $sql, $args );

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$wpdb->query( $sql );
		self::check();
	}

	/**
	 * Take a lock, so that one request at a time does something on this site.
	 *
	 * The database frees it if the request dies.
	 *
	 * @param string $name What it's for.
	 * @param int    $wait Seconds to wait for it.
	 * @return bool Whether it was free.
	 */
	public static function lock( string $name, int $wait = 0 ): bool {
		// Null means the database doesn't support locks: carry on without.
		return '0' !== ( self::column( 'SELECT GET_LOCK( %s, %d )', [ self::lock_name( $name ), $wait ] )[0] ?? null );
	}

	/**
	 * Free a lock.
	 *
	 * @param string $name What it's for.
	 * @return void
	 */
	public static function unlock( string $name ): void {
		self::column( 'SELECT RELEASE_LOCK( %s )', [ self::lock_name( $name ) ] );
	}

	/**
	 * Full lock name. Locks are shared by every database on the server.
	 *
	 * @param string $name What it's for.
	 * @return string
	 */
	private static function lock_name( string $name ): string {
		return 'media_manager_' . md5( DB_NAME . '|' . UsageStore::table() . '|' . $name );
	}

	/**
	 * Fill in table names and placeholders.
	 *
	 * @param string $sql  SQL.
	 * @param array  $args Values.
	 * @return string
	 */
	private static function prepare( string $sql, array $args ): string {
		global $wpdb;

		$sql = (string) preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( array $matches ) use ( $wpdb ): string {
				return UsageStore::TABLE === $matches[1] ? UsageStore::table() : $wpdb->{$matches[1]};
			},
			$sql
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass literal SQL with placeholders.
		return $args ? (string) $wpdb->prepare( $sql, $args ) : $sql;
	}

	/**
	 * Throw when the last query failed.
	 *
	 * @return void
	 * @throws RuntimeException When the last query failed.
	 */
	private static function check(): void {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
			throw new RuntimeException( $wpdb->last_error );
		}
	}
}
