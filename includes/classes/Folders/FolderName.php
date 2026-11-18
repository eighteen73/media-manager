<?php
/**
 * Folder name helpers.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Folders;

defined( 'ABSPATH' ) || exit;

/**
 * Compares and converts folder names regardless of HTML entity encoding.
 *
 * WordPress stores term names (and, for users without unfiltered_html, post
 * titles) with special characters encoded, e.g. "Delivery &amp; Returns".
 * Stored values are left as they are; these helpers only make comparisons
 * and non-HTML output (such as file names) treat "&amp;" and "&" as the same.
 */
final class FolderName {

	/**
	 * Plain-text form of a folder name with HTML entities decoded.
	 *
	 * Use for comparisons and non-HTML contexts. Escape the result again
	 * (e.g. esc_html()) before printing it into HTML.
	 *
	 * @param string $name Stored or user-supplied name.
	 * @return string
	 */
	public static function plain( string $name ): string {
		return trim( html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Whether two names look the same once entities are decoded.
	 *
	 * @param string $a First name.
	 * @param string $b Second name.
	 * @return bool
	 */
	public static function equals( string $a, string $b ): bool {
		return self::plain( $a ) === self::plain( $b );
	}
}
