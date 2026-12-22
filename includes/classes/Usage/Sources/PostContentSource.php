<?php
/**
 * Usage source: post content.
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
 * Content and excerpts of every post type, including templates, patterns and
 * global styles, and including drafts, private and trashed posts.
 */
class PostContentSource implements Source {

	/**
	 * Post types that aren't content.
	 *
	 * @var string[]
	 */
	public const IGNORED_TYPES = [ 'revision', 'attachment', 'customize_changeset', 'oembed_cache', 'user_request' ];

	/**
	 * Posts per batch.
	 *
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * {@inheritDoc}
	 *
	 * @param array               $cursor    Last post ID read.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		$last  = (int) ( $cursor['id'] ?? 0 );
		$types = implode( ',', array_fill( 0, count( self::IGNORED_TYPES ), '%s' ) );
		$rows  = Database::rows(
			"SELECT ID, post_content, post_excerpt, post_content_filtered FROM {posts}
			WHERE ID > %d AND post_type NOT IN ({$types}) AND post_status <> 'auto-draft'
			ORDER BY ID LIMIT %d",
			array_merge( [ $last ], self::IGNORED_TYPES, [ self::BATCH ] )
		);

		foreach ( $rows as $row ) {
			$last = (int) $row->ID;
			foreach ( [ $row->post_content, $row->post_excerpt, $row->post_content_filtered ] as $text ) {
				// Global styles are stored as JSON.
				$matches = 0 === strpos( (string) $text, '{' )
					? $extractor->from_value( (string) $text )
					: $extractor->from_content( (string) $text, $last );
				$found->add( $matches, 'content', 'post', $last );
			}
		}

		return count( $rows ) < self::BATCH ? null : [ 'id' => $last ];
	}
}
