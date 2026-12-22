<?php
/**
 * Usage source: user profiles.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage\Sources;

use Eighteen73\MediaManager\Usage\AcfFieldTypes;
use Eighteen73\MediaManager\Usage\Database;
use Eighteen73\MediaManager\Usage\ReferenceCollection;
use Eighteen73\MediaManager\Usage\ReferenceExtractor;
use Eighteen73\MediaManager\Usage\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Profile pictures and other user fields.
 */
class UserSource implements Source {

	/**
	 * Rows per batch.
	 *
	 * @var int
	 */
	private const BATCH = 1000;

	/**
	 * {@inheritDoc}
	 *
	 * Shops can have millions of user meta rows, so the database picks out the
	 * few that could hold a file.
	 *
	 * @param array               $cursor    Last meta ID read.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		$last   = (int) ( $cursor['id'] ?? 0 );
		$types  = $extractor->acf()->map( 'usermeta' );
		$fields = array_map( 'strval', array_keys( array_filter( $types, [ AcfFieldTypes::class, 'holds_ids' ] ) ) );
		$named  = $fields ? 'OR meta_key IN (' . implode( ',', array_fill( 0, count( $fields ), '%s' ) ) . ')' : '';

		$rows = Database::rows(
			"SELECT umeta_id, user_id, meta_key, meta_value FROM {usermeta}
			WHERE umeta_id > %d AND meta_value <> '' AND meta_value NOT LIKE 'field\\_%%' AND meta_key <> 'session_tokens'
			AND ( meta_value LIKE '%%uploads%%' OR meta_value LIKE '%%/20%%' OR meta_value LIKE '%%wp-image-%%'
				OR meta_key REGEXP 'image|img|media|attachment|file|logo|icon|gallery|photo|picture|video|avatar|banner|cover|thumb' {$named} )
			ORDER BY umeta_id LIMIT %d",
			array_merge( [ $last ], $fields, [ self::BATCH ] )
		);

		foreach ( $rows as $row ) {
			$last = (int) $row->umeta_id;
			$key  = (string) $row->meta_key;
			$found->add( $extractor->from_value( (string) $row->meta_value, $key, $types[ $key ] ?? '' ), 'user', 'user', (int) $row->user_id, $key );
		}

		return count( $rows ) < self::BATCH ? null : [ 'id' => $last ];
	}
}
