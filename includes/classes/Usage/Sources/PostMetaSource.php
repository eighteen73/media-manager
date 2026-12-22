<?php
/**
 * Usage source: post meta.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage\Sources;

use Eighteen73\MediaManager\Usage\Database;
use Eighteen73\MediaManager\Usage\ReferenceCollection;
use Eighteen73\MediaManager\Usage\ReferenceExtractor;
use Eighteen73\MediaManager\Usage\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Featured images, WooCommerce galleries and downloads, ACF and other custom
 * fields, SEO images and menu links.
 */
class PostMetaSource implements Source {

	/**
	 * Meta that never refers to another file.
	 *
	 * @var string[]
	 */
	private const IGNORED_KEYS = [
		'_edit_lock',
		'_edit_last',
		'_wp_page_template',
		'_wp_old_slug',
		'_wp_old_date',
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_backup_sizes',
		'_wp_attachment_image_alt',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		// Where an import plugin fetched the file from.
		'_wt_attachment_source',
		// WPML's counts and lists of posts.
		'_wpml_word_count',
		'_wpml_media_usage',
	];

	/**
	 * Rows per batch.
	 *
	 * @var int
	 */
	private const BATCH = 1000;

	/**
	 * {@inheritDoc}
	 *
	 * @param array               $cursor    Last meta ID read.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		$last  = (int) ( $cursor['id'] ?? 0 );
		$types = $extractor->acf()->map( 'postmeta' );
		$keys  = implode( ',', array_fill( 0, count( self::IGNORED_KEYS ), '%s' ) );
		$rows  = Database::rows(
			"SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value, p.post_type, p.post_parent
			FROM {postmeta} m INNER JOIN {posts} p ON p.ID = m.post_id
			WHERE m.meta_id > %d AND m.meta_value <> '' AND m.meta_value NOT LIKE 'field\\_%%'
			AND m.meta_key NOT IN ({$keys})
			AND m.meta_key NOT LIKE '\\_oembed\\_%%' AND m.meta_key NOT LIKE '\\_media\\_manager\\_%%'
			AND p.post_status <> 'auto-draft'
			ORDER BY m.meta_id LIMIT %d",
			array_merge( [ $last ], self::IGNORED_KEYS, [ self::BATCH ] )
		);

		foreach ( $rows as $row ) {
			$last    = (int) $row->meta_id;
			$key     = (string) $row->meta_key;
			$matches = $extractor->from_value( (string) $row->meta_value, $key, $types[ $key ] ?? '' );
			if ( ! $matches ) {
				continue;
			}

			$type = 'field';
			if ( '_thumbnail_id' === $key ) {
				$type = 'featured';
			} elseif ( '_product_image_gallery' === $key ) {
				$type = 'gallery';
			}

			if ( 'attachment' === $row->post_type && 'featured' !== $type && ! isset( $types[ $key ] ) ) {
				// Plugins keep records about files here, such as the URL a copy was made from.
				$found->add( $matches, $type, 'post', (int) $row->post_id, $key, ReferenceCollection::POSSIBLE );
			} elseif ( 'revision' === $row->post_type ) {
				$found->add( $matches, $type, 'post', (int) $row->post_parent, $key, ReferenceCollection::REVISION );
			} else {
				$found->add( $matches, $type, 'post', (int) $row->post_id, $key );
			}
		}

		return count( $rows ) < self::BATCH ? null : [ 'id' => $last ];
	}
}
