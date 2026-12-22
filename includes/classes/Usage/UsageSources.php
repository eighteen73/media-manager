<?php
/**
 * The places searched for attachments.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the usage sources.
 */
final class UsageSources {

	/**
	 * Sources that don't show a file is definitely in use, so the delete warning skips them.
	 *
	 * @var string[]
	 */
	private const SCAN_ONLY = [ 'revisions', 'tables' ];

	/**
	 * All sources, in the order they're read.
	 *
	 * @return array<string, Source>
	 */
	public static function all(): array {
		$sources = [
			'content'   => new Sources\PostContentSource(),
			'meta'      => new Sources\PostMetaSource(),
			'terms'     => new Sources\TermSource(),
			'users'     => new Sources\UserSource(),
			'options'   => new Sources\OptionSource(),
			'theme'     => new Sources\ThemeFileSource(),
			'revisions' => new Sources\RevisionSource(),
			'tables'    => new Sources\OtherTablesSource(),
		];

		/**
		 * Filter the places searched for attachments.
		 *
		 * Used by the unused media scan and by the warning shown before deleting.
		 *
		 * @param array<string, Source> $sources Sources keyed by name.
		 */
		$sources = (array) apply_filters( 'media_manager_usage_sources', $sources );

		return array_filter(
			$sources,
			static function ( $source ): bool {
				return $source instanceof Source;
			}
		);
	}

	/**
	 * Sources that show definite use.
	 *
	 * @return array<string, Source>
	 */
	public static function definite(): array {
		return array_diff_key( self::all(), array_flip( self::SCAN_ONLY ) );
	}
}
