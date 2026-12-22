<?php
/**
 * Usage source: terms.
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
 * Category, tag and other term images, fields and descriptions.
 */
class TermSource implements Source {

	/**
	 * Rows per batch.
	 *
	 * @var int
	 */
	private const BATCH = 1000;

	/**
	 * {@inheritDoc}
	 *
	 * @param array               $cursor    Part being read and last ID.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		$last = (int) ( $cursor['id'] ?? 0 );

		if ( 'descriptions' === ( $cursor['part'] ?? 'meta' ) ) {
			$rows = Database::rows(
				"SELECT term_taxonomy_id, term_id, description FROM {term_taxonomy} WHERE term_taxonomy_id > %d AND description <> '' ORDER BY term_taxonomy_id LIMIT %d",
				[ $last, self::BATCH ]
			);
			foreach ( $rows as $row ) {
				$last = (int) $row->term_taxonomy_id;
				$found->add( $extractor->from_content( (string) $row->description ), 'term', 'term', (int) $row->term_id, 'description' );
			}

			return count( $rows ) < self::BATCH ? null : [
				'part' => 'descriptions',
				'id'   => $last,
			];
		}

		$types = $extractor->acf()->map( 'termmeta' );
		$rows  = Database::rows(
			"SELECT meta_id, term_id, meta_key, meta_value FROM {termmeta}
			WHERE meta_id > %d AND meta_value <> '' AND meta_value NOT LIKE 'field\\_%%' AND meta_key NOT LIKE 'media\\_manager\\_%%'
			ORDER BY meta_id LIMIT %d",
			[ $last, self::BATCH ]
		);
		foreach ( $rows as $row ) {
			$last = (int) $row->meta_id;
			$key  = (string) $row->meta_key;
			$found->add( $extractor->from_value( (string) $row->meta_value, $key, $types[ $key ] ?? '' ), 'term', 'term', (int) $row->term_id, $key );
		}

		return [
			'part' => count( $rows ) < self::BATCH ? 'descriptions' : 'meta',
			'id'   => count( $rows ) < self::BATCH ? 0 : $last,
		];
	}
}
