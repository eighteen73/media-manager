<?php
/**
 * Attachments that belong together: copies sharing one file, and translations.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Finds attachments that can't be judged on their own.
 *
 * WPML and Polylang add one attachment per language, usually all pointing at the
 * same file. Content only mentions one of them, but the file is in use for all.
 */
class LinkedMedia {

	/**
	 * Rows per batch.
	 *
	 * @var int
	 */
	private const BATCH = 5000;

	/**
	 * Attachments with the same file, keyed by attachment ID. Includes itself.
	 *
	 * @var array<int, int[]>
	 */
	private array $copies = [];

	/**
	 * Attachments linked as translations, keyed by attachment ID. Includes itself.
	 *
	 * @var array<int, int[]>
	 */
	private array $translations = [];

	/**
	 * Read the current site's links.
	 *
	 * @return self
	 */
	public static function build(): self {
		$linked = new self();
		$linked->read_copies();
		$linked->read_wpml();
		$linked->read_polylang();

		return $linked;
	}

	/**
	 * Other attachments that share an attachment's file.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	public function copies( int $id ): array {
		return array_values( array_diff( $this->copies[ $id ] ?? [], [ $id ] ) );
	}

	/**
	 * An attachment's translations.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	public function translations( int $id ): array {
		return array_values( array_diff( $this->translations[ $id ] ?? [], [ $id ] ) );
	}

	/**
	 * Find attachments with the same file.
	 *
	 * @return void
	 */
	private function read_copies(): void {
		$files = [];
		$last  = 0;

		do {
			$rows = Database::rows(
				"SELECT m.meta_id, m.post_id, m.meta_value FROM {postmeta} m INNER JOIN {posts} p ON p.ID = m.post_id
				WHERE m.meta_key = '_wp_attached_file' AND m.meta_value <> '' AND p.post_type = 'attachment' AND m.meta_id > %d
				ORDER BY m.meta_id LIMIT %d",
				[ $last, self::BATCH ]
			);
			foreach ( $rows as $row ) {
				$last                                 = (int) $row->meta_id;
				$files[ (string) $row->meta_value ][] = (int) $row->post_id;
			}
			$more = count( $rows ) >= self::BATCH;
		} while ( $more );

		foreach ( $files as $ids ) {
			self::link( $this->copies, $ids );
		}
	}

	/**
	 * Read WPML's translations.
	 *
	 * @return void
	 */
	private function read_wpml(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'icl_translations';
		if ( ! Database::column( 'SHOW TABLES LIKE %s', [ $wpdb->esc_like( $table ) ] ) ) {
			return;
		}

		$groups = [];
		foreach ( Database::rows( "SELECT trid, element_id FROM `{$table}` WHERE element_type = 'post_attachment' AND element_id > 0" ) as $row ) {
			$groups[ (int) $row->trid ][] = (int) $row->element_id;
		}
		foreach ( $groups as $ids ) {
			self::link( $this->translations, $ids );
		}
	}

	/**
	 * Read Polylang's translations: a term per group, with post IDs keyed by language in its description.
	 *
	 * @return void
	 */
	private function read_polylang(): void {
		foreach ( Database::column( "SELECT description FROM {term_taxonomy} WHERE taxonomy = 'post_translations' AND description <> ''" ) as $description ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Classes are not created; damaged data is skipped.
			$ids = is_serialized( $description ) ? @unserialize( $description, [ 'allowed_classes' => false ] ) : null;
			if ( is_array( $ids ) ) {
				self::link( $this->translations, array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) );
			}
		}
	}

	/**
	 * Record a group under each of its members.
	 *
	 * @param array<int, int[]> $groups Groups to add to.
	 * @param int[]             $ids    Attachment IDs.
	 * @return void
	 */
	private static function link( array &$groups, array $ids ): void {
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) < 2 ) {
			return;
		}
		foreach ( $ids as $id ) {
			$groups[ $id ] = $ids;
		}
	}
}
