<?php
/**
 * Usage source: every other database table.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage\Sources;

use Eighteen73\MediaManager\Usage\Database;
use Eighteen73\MediaManager\Usage\ReferenceCollection;
use Eighteen73\MediaManager\Usage\ReferenceExtractor;
use Eighteen73\MediaManager\Usage\Source;
use Eighteen73\MediaManager\Usage\UsageStore;

defined( 'ABSPATH' ) || exit;

/**
 * Searches tables that no other source reads for upload URLs.
 *
 * There's no telling what a plugin's table is for, so a match here only counts
 * as a possible use.
 */
class OtherTablesSource implements Source {

	/**
	 * Tables other sources read.
	 *
	 * @var string[]
	 */
	private const READ_ELSEWHERE = [ 'posts', 'postmeta', 'termmeta', 'term_taxonomy', 'terms', 'term_relationships', 'options' ];

	/**
	 * Tables that belong to the network or its users, not to a site.
	 *
	 * @var string[]
	 */
	private const GLOBAL_TABLES = [ 'users', 'usermeta', 'blogs', 'blogmeta', 'signups', 'site', 'sitemeta', 'sitecategories', 'registration_log' ];

	/**
	 * Search indexes, caches, logs and lists of imported files: copies of content, or records of the past.
	 *
	 * @var string
	 */
	private const IGNORED = '/^(?:searchwp_|swp_|relevanssi|facetwp_|yoast_|actionscheduler_|blc_|pmxi_|pmxe_|wf|itsec_|simple_history|stream|statistics_|wpmcleaner|mclean_|redirection_(?:404|logs)|litespeed_|wpr_|smush|imagify|shortpixel|ewwwio)|_(?:logs?|sessions|cache|index)$/';

	/**
	 * Rows per batch.
	 *
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * {@inheritDoc}
	 *
	 * @param array               $cursor    Table being read and number of rows done.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		global $wpdb;

		$tables = $this->tables();
		$table  = (string) ( $cursor['table'] ?? ( $tables[0] ?? '' ) );
		$offset = (int) ( $cursor['offset'] ?? 0 );

		if ( '' === $table ) {
			return null;
		}

		$text = [];
		$keys = [];
		foreach ( Database::rows( "SHOW COLUMNS FROM `{$table}`" ) as $column ) {
			if ( preg_match( '/char|text|json|blob/i', (string) $column->Type ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's name.
				$text[] = $column->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's name.
			}
			if ( 'PRI' === $column->Key ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's name.
				$keys[] = "`{$column->Field}`"; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's name.
			}
		}

		$rows = [];
		if ( $text ) {
			$folder  = basename( (string) preg_replace( '#/sites/\d+$#', '', untrailingslashit( wp_get_upload_dir()['basedir'] ) ) );
			$columns = '`' . implode( '`,`', $text ) . '`';
			$where   = '`' . implode( '` LIKE %s OR `', $text ) . '` LIKE %s';
			$order   = $keys ? 'ORDER BY ' . implode( ',', $keys ) : '';
			$rows    = Database::rows(
				"SELECT {$columns} FROM `{$table}` WHERE {$where} {$order} LIMIT %d, %d",
				array_merge( array_fill( 0, count( $text ), '%' . $wpdb->esc_like( $folder ) . '%' ), [ $offset, self::BATCH ] )
			);
		}

		foreach ( $rows as $row ) {
			foreach ( (array) $row as $value ) {
				$found->add( $extractor->from_text( (string) $value ), 'text', 'table', 0, $table, ReferenceCollection::POSSIBLE );
			}
		}

		if ( count( $rows ) >= self::BATCH ) {
			return [
				'table'  => $table,
				'offset' => $offset + self::BATCH,
			];
		}

		foreach ( $tables as $next ) {
			if ( strcmp( $next, $table ) > 0 ) {
				return [ 'table' => $next ];
			}
		}

		return null;
	}

	/**
	 * Tables to search, in order.
	 *
	 * @return string[]
	 */
	private function tables(): array {
		global $wpdb;

		$tables = [];
		foreach ( Database::column( 'SHOW TABLES LIKE %s', [ $wpdb->esc_like( $wpdb->prefix ) . '%' ] ) as $table ) {
			$name = substr( $table, strlen( $wpdb->prefix ) );

			// The main site's prefix also matches every other site's tables ("wp_2_posts").
			if ( is_multisite() && $wpdb->prefix === $wpdb->base_prefix && preg_match( '/^\d+_/', $name ) ) {
				continue;
			}

			if (
				UsageStore::TABLE === $name
				|| in_array( $name, self::READ_ELSEWHERE, true )
				|| in_array( $name, self::GLOBAL_TABLES, true )
				|| preg_match( self::IGNORED, $name )
			) {
				continue;
			}

			$tables[] = $table;
		}

		/**
		 * Filter the database tables searched for upload URLs.
		 *
		 * @param string[] $tables Full table names.
		 */
		$tables = array_filter( (array) apply_filters( 'media_manager_usage_tables', $tables ), 'is_string' );
		sort( $tables, SORT_STRING );

		return $tables;
	}
}
