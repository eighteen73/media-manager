<?php
/**
 * Usage source: site settings.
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
 * Logo and icon, theme settings, widgets, ACF options pages, Yoast and
 * WooCommerce settings.
 *
 * Other options are read too, but could be caches or logs, so a match there
 * only counts as a possible use.
 */
class OptionSource implements Source {

	/**
	 * Options that list files without using them: backups, caches, imports and other media folder plugins.
	 *
	 * @var string
	 */
	private const IGNORED = '/backup|(?:^|_)(?:cache|logs?)(?:_|$)|^(?:filebird|fbv|wpmf|rml|happyfiles|premio_folders|_wpall(?:import|export)_|pmxi_|pmxe_|patchstack_|wpml_translation_services$)/i';

	/**
	 * Options per batch.
	 *
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * {@inheritDoc}
	 *
	 * @param array               $cursor    Last option ID read.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		$last  = (int) ( $cursor['id'] ?? 0 );
		$types = $extractor->acf()->map( 'options' );
		$rows  = Database::rows(
			"SELECT option_id, option_name, option_value FROM {options}
			WHERE option_id > %d AND option_value <> '' AND option_value NOT LIKE 'field\\_%%'
			AND option_name NOT LIKE '\\_transient\\_%%' AND option_name NOT LIKE '\\_site\\_transient\\_%%'
			AND option_name NOT LIKE 'media\\_manager\\_%%' AND option_name NOT IN ( 'cron', 'rewrite_rules' )
			ORDER BY option_id LIMIT %d",
			[ $last, self::BATCH ]
		);

		$themes = [ 'theme_mods_' . get_option( 'stylesheet' ), 'theme_mods_' . get_option( 'template' ) ];

		foreach ( $rows as $row ) {
			$last = (int) $row->option_id;
			$name = (string) $row->option_name;

			if ( preg_match( self::IGNORED, $name ) ) {
				continue;
			}

			if ( in_array( $name, $themes, true ) ) {
				$settings = maybe_unserialize( $row->option_value );
				foreach ( is_array( $settings ) ? $settings : [] as $key => $setting ) {
					$found->add( $extractor->from_value( $setting, (string) $key ), 'setting', 'option', 0, (string) $key );
				}
				continue;
			}

			$matches = $extractor->from_value( (string) $row->option_value, $name, $types[ $name ] ?? '' );

			if ( isset( $types[ $name ] ) || preg_match( '/^(?:site_icon$|site_logo$|widget_|options_|wpseo|woocommerce_|orbit_)/', $name ) ) {
				$found->add( $matches, 'setting', 'option', 0, $name );
			} else {
				$matches = array_filter(
					$matches,
					static function ( string $strength ): bool {
						return ReferenceCollection::USED === $strength;
					}
				);
				$found->add( $matches, 'setting', 'option', 0, $name, ReferenceCollection::POSSIBLE );
			}
		}

		return count( $rows ) < self::BATCH ? null : [ 'id' => $last ];
	}
}
