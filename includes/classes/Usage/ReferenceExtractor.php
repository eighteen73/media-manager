<?php
/**
 * Finds attachments mentioned in text and stored values.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Turns content, block attributes and field values into attachment IDs.
 *
 * Every method returns matches as attachment ID => strength
 * (ReferenceCollection::USED or ReferenceCollection::POSSIBLE).
 */
class ReferenceExtractor {

	/**
	 * Words in a field name that mean its number is an attachment ID.
	 *
	 * @var string
	 */
	private const MEDIA_NAME = '/image|img|media|attachment|(?<!pro)file|logo|icon|gallery|photo|picture|video|audio|poster|thumb|avatar|banner|background|cover|pdf|document|download|brochure|slide/';

	/**
	 * Last words of field names whose number is never an attachment ID.
	 *
	 * @var string
	 */
	private const NUMBER_NAME = '/^(?:amount|angle|author|blog|blur|bottom|brand|cat|categories|category|color|colour|column|columns|cost|count|date|day|days|delay|depth|duration|field|form|gap|h|height|hits|hour|hours|index|latitude|lat|left|length|level|limit|lng|longitude|margin|max|menu|min|minutes|month|number|offset|opacity|order|padding|page|percent|percentage|phone|port|position|postcode|price|priority|quality|quantity|query|radius|rate|rating|ratio|right|rows|sales|scale|score|seconds|site|size|sizes|sku|spacing|speed|stock|tag|taxonomy|term|time|timestamp|top|total|user|version|views|w|weight|width|x|y|year|years|zoom)$/';

	/**
	 * Words that mean the same anywhere in a name, e.g. "_order_number_formatted".
	 *
	 * @var string[]
	 */
	private const NUMBER_WORDS = [ 'count', 'discount', 'lag', 'linkdex', 'net', 'number', 'price', 'score', 'shipping', 'tax', 'total' ];

	/**
	 * Last words of names ending in "Id" that hold the ID of something else.
	 *
	 * @var string
	 */
	private const OTHER_ID = '/^(?:author|blog|brand|cat|categories|category|field|form|menu|order|page|query|site|tag|taxonomy|term|terms|user|version)$/';

	/**
	 * As above, but less certain, so a match still counts as a possible use.
	 *
	 * @var string
	 */
	private const UNSURE_ID = '/^(?:attribute|block|campaign|client|comment|element|event|feed|filter|folder|generated|group|html|item|list|location|matter|member|modal|panel|parent|quiz|tab|tabs|target|trigger|unique|vimeo|widget|youtube)$/';

	/**
	 * Attachments.
	 *
	 * @var AttachmentIndex
	 */
	private AttachmentIndex $index;

	/**
	 * ACF field types.
	 *
	 * @var AcfFieldTypes
	 */
	private AcfFieldTypes $acf;

	/**
	 * Pattern matching upload URLs and paths.
	 *
	 * @var string
	 */
	private string $url_pattern;

	/**
	 * Current site's number in the uploads path ("uploads/sites/3"), or ''.
	 *
	 * @var string
	 */
	private string $site = '';

	/**
	 * Constructor.
	 *
	 * @param AttachmentIndex    $index Attachments.
	 * @param AcfFieldTypes|null $acf   Optional ACF field types.
	 */
	public function __construct( AttachmentIndex $index, ?AcfFieldTypes $acf = null ) {
		$this->index = $index;
		$this->acf   = $acf ?? new AcfFieldTypes();

		$folder = untrailingslashit( wp_normalize_path( (string) wp_get_upload_dir()['basedir'] ) );
		if ( preg_match( '#^(.*)/sites/(\d+)$#', $folder, $match ) ) {
			$folder     = $match[1];
			$this->site = $match[2];
		}

		$folders = implode( '|', array_unique( [ 'uploads', preg_quote( basename( $folder ), '#' ) ] ) );
		$name    = '([^\s"\'<>?\#()\[\]\\\\,;|]+\.[A-Za-z0-9]{1,10})(?![A-Za-z0-9])';

		// A CDN may drop the "uploads" part, leaving 2026/01/photo.jpg. On multisite
		// that doesn't say which site it belongs to, so it's only accepted elsewhere.
		$dated = is_multisite() ? '' : '|(?<![\d.])(?=\d{4}/\d{2}/)';

		$this->url_pattern = "#(?:(?<![\w-])(?:{$folders})/(?:sites/(\d+)/)?{$dated}){$name}#";
	}

	/**
	 * Attachments index.
	 *
	 * @return AttachmentIndex
	 */
	public function index(): AttachmentIndex {
		return $this->index;
	}

	/**
	 * ACF field types.
	 *
	 * @return AcfFieldTypes
	 */
	public function acf(): AcfFieldTypes {
		return $this->acf;
	}

	/**
	 * Attachments in post content, blocks included.
	 *
	 * @param string $text    Content.
	 * @param int    $post_id Post the content belongs to, for galleries of everything uploaded to it.
	 * @return array<int, string>
	 */
	public function from_content( string $text, int $post_id = 0 ): array {
		if ( '' === $text ) {
			return [];
		}

		$found = $this->from_text( $text );

		if ( false !== strpos( $text, '<!-- wp:' ) ) {
			$found = self::merge( $found, $this->from_blocks( parse_blocks( $text ) ) );
		}

		// Without a list of images, these show everything uploaded to the post.
		if ( preg_match_all( '/\[(?:gallery|playlist)\b([^\]]*)\]/', $text, $matches ) ) {
			foreach ( $matches[1] as $attributes ) {
				if ( preg_match( '/\b(?:ids|include)\s*=/', $attributes ) ) {
					continue;
				}
				$owner = preg_match( '/\bid\s*=\s*["\']?(\d+)/', $attributes, $match ) ? (int) $match[1] : $post_id;
				$found = self::merge( $found, array_fill_keys( $this->index->children( $owner ), ReferenceCollection::USED ) );
			}
		}

		return $found;
	}

	/**
	 * Attachments in any text: URLs, image classes and shortcodes.
	 *
	 * @param string $text Text, HTML, CSS, JSON or serialised data.
	 * @return array<int, string>
	 */
	public function from_text( string $text ): array {
		if ( '' === $text ) {
			return [];
		}

		$ids  = [];
		$text = self::unescape( $text );

		if ( preg_match_all( '/\b(?:wp-image-|wp-att-|attachment_id=|attachment_)(\d+)/', $text, $matches ) ) {
			$ids = $matches[1];
		}

		// Block attributes, for text that isn't parsed as blocks (revisions, theme files).
		$named = [];
		if ( preg_match_all( '/"(ids?|\w+I[dD]s?)"\s*:\s*(?:"?(\d+)\b|\[([\d\s,"]+)\])/', $text, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				foreach ( (array) preg_split( '/\D+/', $match[2] . ( $match[3] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $number ) {
					$named = self::merge( $named, $this->from_number( (int) $number, $match[1], '', '' ) );
				}
			}
		}

		if ( preg_match_all( '/\bwp_get_attachment_\w+\(\s*(\d+)/', $text, $matches ) ) {
			$ids = array_merge( $ids, $matches[1] );
		}

		$ids   = array_filter( array_map( 'intval', $ids ), [ $this->index, 'has' ] );
		$found = array_fill_keys( $ids, ReferenceCollection::USED );
		$found = self::merge( $found, $named );
		$found = self::merge( $found, $this->from_shortcodes( $text ) );

		return self::merge( $found, array_fill_keys( $this->from_urls( $text ), ReferenceCollection::USED ) );
	}

	/**
	 * Attachments in a stored value: a number, list, array, JSON, serialised data or text.
	 *
	 * @param mixed  $value  Value.
	 * @param string $name   Field or attribute name, used to judge bare numbers.
	 * @param string $type   ACF field type, when known.
	 * @param string $within Name of the value this one is inside.
	 * @param int    $depth  Nesting depth.
	 * @return array<int, string>
	 */
	public function from_value( $value, string $name = '', string $type = '', string $within = '', int $depth = 0 ): array {
		if ( $depth > 30 || null === $value || is_bool( $value ) || '' === $value ) {
			return [];
		}

		if ( is_string( $value ) ) {
			return $this->from_string( $value, $name, $type, $within, $depth );
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return $this->from_number( (int) $value, $name, $type, $within );
		}

		$found = [];
		$items = (array) $value;
		foreach ( $items as $key => $item ) {
			// Items in a list belong to the field that holds the list.
			if ( is_int( $key ) ) {
				$matches = $this->from_value( $item, $name, $type, $within, $depth + 1 );
			} else {
				$field   = $items[ '_' . $key ] ?? null;
				$matches = $this->from_value( $item, $key, AcfFieldTypes::is_key( $field ) ? $this->acf->type( $field ) : '', trim( $name . ' ' . $type ), $depth + 1 );
			}
			$found = self::merge( $found, $matches );
		}

		return $found;
	}

	/**
	 * Combine matches, keeping the stronger of each.
	 *
	 * @param array<int, string> $first  Matches.
	 * @param array<int, string> $second Matches.
	 * @return array<int, string>
	 */
	public static function merge( array $first, array $second ): array {
		foreach ( $second as $id => $strength ) {
			if ( ! isset( $first[ $id ] ) || ReferenceCollection::USED === $strength ) {
				$first[ $id ] = $strength;
			}
		}

		return $first;
	}

	/**
	 * Attachments in block attributes.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array<int, string>
	 */
	private function from_blocks( array $blocks ): array {
		$found = [];

		foreach ( $blocks as $block ) {
			if ( ! empty( $block['attrs'] ) ) {
				$found = self::merge( $found, $this->from_value( $block['attrs'] ) );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = self::merge( $found, $this->from_blocks( $block['innerBlocks'] ) );
			}
		}

		return $found;
	}

	/**
	 * Attachments in a string value.
	 *
	 * @param string $value  Value.
	 * @param string $name   Field name.
	 * @param string $type   ACF field type.
	 * @param string $within Name of the value this one is inside.
	 * @param int    $depth  Nesting depth.
	 * @return array<int, string>
	 */
	private function from_string( string $value, string $name, string $type, string $within, int $depth ): array {
		$trimmed = trim( $value );

		if ( ctype_digit( $trimmed ) ) {
			return $this->from_number( (int) $trimmed, $name, $type, $within );
		}

		// A list of IDs. Stray separators are common: imports often leave a trailing comma.
		if ( preg_match( '/^[\d\s,|]*\d[\d\s,|]*$/', $trimmed ) && preg_match( '/[,|]/', $trimmed ) ) {
			$found = [];
			foreach ( (array) preg_split( '/[\s,|]+/', $trimmed, -1, PREG_SPLIT_NO_EMPTY ) as $number ) {
				$found = self::merge( $found, $this->from_number( (int) $number, $name, $type, $within ) );
			}
			return $found;
		}

		if ( is_serialized( $trimmed ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Classes are not created; damaged data falls back to a text search.
			$data = @unserialize( $trimmed, [ 'allowed_classes' => false ] );
			if ( is_array( $data ) || is_object( $data ) ) {
				return $this->from_value( $data, $name, $type, $within, $depth + 1 );
			}
		}

		if ( '' !== $trimmed && ( '{' === $trimmed[0] || '[' === $trimmed[0] ) ) {
			$data = json_decode( $trimmed, true );
			if ( is_array( $data ) ) {
				return $this->from_value( $data, $name, $type, $within, $depth + 1 );
			}
		}

		return $this->from_content( $value );
	}

	/**
	 * Judge whether a bare number is an attachment ID.
	 *
	 * @param int    $number Number.
	 * @param string $name   Field name.
	 * @param string $type   ACF field type.
	 * @param string $within Name of the value this one is inside.
	 * @return array<int, string>
	 */
	private function from_number( int $number, string $name, string $type, string $within ): array {
		if ( ! $this->index->has( $number ) ) {
			return [];
		}

		if ( '' !== $type ) {
			return AcfFieldTypes::holds_ids( $type ) ? [ $number => ReferenceCollection::USED ] : [];
		}

		$words = self::words( $name );
		if ( [] === $words && preg_match( '/^(?:ids?|ID)$/', $name ) ) {
			return [ $number => ReferenceCollection::USED ];
		}

		// In "rightId", "right" says which image, not how much space.
		$last  = (string) end( $words );
		$is_id = (bool) preg_match( '/(?:[a-z0-9]I[dD]s?|[_-]ids?)$/', $name );
		if ( preg_match( $is_id ? self::OTHER_ID : self::NUMBER_NAME, $last ) ) {
			return [];
		}

		$is_media = preg_match( self::MEDIA_NAME, strtolower( $name ) ) || preg_match( self::MEDIA_NAME, strtolower( $within ) );

		if ( $is_media ) {
			return [ $number => ReferenceCollection::USED ];
		}

		// Blocks name their image attributes freely: "portraitTopId".
		if ( $is_id && preg_match( '/I[dD]s?$/', $name ) && ! preg_match( self::UNSURE_ID, $last ) ) {
			return [ $number => ReferenceCollection::USED ];
		}

		// Settings like "gateway_order" hold a number for each of many names.
		$outer = self::words( $within );
		if ( ( ! $is_id && preg_match( self::NUMBER_NAME, (string) end( $outer ) ) ) || array_intersect( self::NUMBER_WORDS, $words ) ) {
			return [];
		}

		return [ $number => ReferenceCollection::POSSIBLE ];
	}

	/**
	 * Split a field name into words, leaving out numbers and "id".
	 *
	 * @param string $name Name, e.g. "imageWidth_2".
	 * @return string[] Words, e.g. image, width.
	 */
	private static function words( string $name ): array {
		$spaced = (string) preg_replace( '/([a-z])([A-Z])/', '$1 $2', $name );
		$words  = (array) preg_split( '/[^a-z]+/', strtolower( $spaced ), -1, PREG_SPLIT_NO_EMPTY );

		return array_values( array_diff( $words, [ 'id', 'ids' ] ) );
	}

	/**
	 * Attachments listed in shortcode attributes, e.g. [gallery ids="1,2"] or [vc_single_image image="1"].
	 *
	 * @param string $text Text.
	 * @return array<int, string>
	 */
	private function from_shortcodes( string $text ): array {
		if ( false === strpos( $text, '[' ) || ! preg_match_all( '/\[[a-z][\w-]*\s([^\[\]]*=[^\[\]]*)\]/i', $text, $shortcodes ) ) {
			return [];
		}

		$found = [];
		foreach ( $shortcodes[1] as $attributes ) {
			preg_match_all( '/([\w-]+)\s*=\s*(["\']?)([\d,\s]+)\2/', $attributes, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				// "id" is usually the ID of a form or slider, not of a file.
				if ( 'id' === $match[1] ) {
					continue;
				}
				$name = in_array( $match[1], [ 'include', 'ids' ], true ) ? 'ids' : $match[1];
				foreach ( explode( ',', $match[3] ) as $number ) {
					$number = trim( $number );
					if ( '' !== $number ) {
						$found = self::merge( $found, $this->from_number( (int) $number, $name, '', '' ) );
					}
				}
			}
		}

		return $found;
	}

	/**
	 * Attachments whose files are linked in the text.
	 *
	 * @param string $text Unescaped text.
	 * @return int[]
	 */
	private function from_urls( string $text ): array {
		$ids = $this->match_urls( $text );

		// Page builders store whole URLs percent-encoded.
		if ( false !== stripos( $text, '%2F' ) ) {
			$ids = array_merge( $ids, $this->match_urls( rawurldecode( $text ) ) );
		}

		$unusual = $this->index->unusual_paths();
		if ( $unusual ) {
			$decoded = rawurldecode( $text );
			foreach ( $unusual as $path => $id ) {
				// Without the extension, to match resized copies too.
				if ( false !== strpos( $decoded, (string) preg_replace( '/\.[^.\/]+$/', '', (string) $path ) ) ) {
					$ids[] = $id;
				}
			}
		}

		if ( $this->index->has_tokens() && preg_match_all( '/\b[A-Za-z0-9]{48}\b/', $text, $matches ) ) {
			$ids = array_merge( $ids, array_filter( array_map( [ $this->index, 'by_token' ], $matches[0] ) ) );
		}

		return $ids;
	}

	/**
	 * Attachments for the upload URLs in some text.
	 *
	 * @param string $text Text.
	 * @return int[]
	 */
	private function match_urls( string $text ): array {
		if ( ! preg_match_all( $this->url_pattern, $text, $matches, PREG_SET_ORDER ) ) {
			return [];
		}

		$ids = [];
		foreach ( $matches as $match ) {
			// Another site's file, on a multisite network.
			if ( $match[1] !== $this->site ) {
				continue;
			}
			$ids[] = $this->index->by_path( rawurldecode( $match[2] ) );
		}

		return $ids ? array_merge( ...$ids ) : [];
	}

	/**
	 * Undo HTML and JSON escaping, so URLs look the same wherever they were stored.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function unescape( string $text ): string {
		if ( false !== strpos( $text, '\\' ) ) {
			$text = str_replace( [ '\u002d', '\u002D', '\u0026', '\u0022' ], [ '-', '-', '&', '"' ], $text );
			$text = (string) preg_replace( '#\\\\+([/"])#', '$1', $text );
		}

		return false !== strpos( $text, '&' ) ? html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $text;
	}
}
