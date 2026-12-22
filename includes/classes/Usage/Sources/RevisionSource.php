<?php
/**
 * Usage source: post revisions.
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
 * Old versions of posts. These don't count as a use, but restoring one would
 * need the file, so it's worth knowing.
 */
class RevisionSource implements Source {

	/**
	 * Revisions per batch.
	 *
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * {@inheritDoc}
	 *
	 * @param array               $cursor    Last revision ID read.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		$last = (int) ( $cursor['id'] ?? 0 );
		$rows = Database::rows(
			"SELECT ID, post_parent, post_content FROM {posts} WHERE ID > %d AND post_type = 'revision' ORDER BY ID LIMIT %d",
			[ $last, self::BATCH ]
		);

		foreach ( $rows as $row ) {
			$last = (int) $row->ID;
			$found->add( $extractor->from_text( (string) $row->post_content ), 'content', 'post', (int) $row->post_parent, '', ReferenceCollection::REVISION );
		}

		return count( $rows ) < self::BATCH ? null : [ 'id' => $last ];
	}
}
