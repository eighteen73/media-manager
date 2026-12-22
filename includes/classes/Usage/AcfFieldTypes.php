<?php
/**
 * ACF field types, to tell image fields from other numbers.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Looks up ACF field types.
 *
 * ACF stores an image as a bare number, with the field's key in a second row
 * named after the first with an underscore in front.
 */
class AcfFieldTypes {

	/**
	 * Types whose number is a post ID. An attachment's ID is a post ID, so a
	 * match is always a real reference.
	 *
	 * @var string[]
	 */
	private const POST_TYPES = [ 'image', 'file', 'gallery', 'post_object', 'relationship', 'page_link' ];

	/**
	 * Types found so far, keyed by field key.
	 *
	 * @var array<string, string>
	 */
	private array $types = [];

	/**
	 * Field keys per meta or option name, keyed by table.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $maps = [];

	/**
	 * Types stored in the database, for when ACF isn't active.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $stored = null;

	/**
	 * Whether a value is a field key.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_key( $value ): bool {
		return is_string( $value ) && 0 === strpos( $value, 'field_' );
	}

	/**
	 * Whether numbers in this type of field are attachment (or other post) IDs.
	 *
	 * @param string $type Field type.
	 * @return bool
	 */
	public static function holds_ids( string $type ): bool {
		return in_array( $type, self::POST_TYPES, true )
			|| 1 === preg_match( '/image|file|gallery|media|photo|video|logo|attachment/', $type );
	}

	/**
	 * Type of a field.
	 *
	 * @param string $key Field key.
	 * @return string Type, or '' when unknown.
	 */
	public function type( string $key ): string {
		if ( ! isset( $this->types[ $key ] ) ) {
			$type = $this->look_up( $key );

			// Cloned fields are stored as "field_clone_field_original".
			$last = strrpos( $key, '_field_' );
			if ( '' === $type && false !== $last ) {
				$type = $this->look_up( substr( $key, $last + 1 ) );
			}

			$this->types[ $key ] = $type;
		}

		return $this->types[ $key ];
	}

	/**
	 * Types keyed by meta or option name, for one table.
	 *
	 * If fields in different groups share a name, one that holds IDs wins: that
	 * can only make a file look used, never unused.
	 *
	 * @param string $table 'postmeta', 'termmeta', 'usermeta' or 'options'.
	 * @return array<string, string>
	 */
	public function map( string $table ): array {
		if ( isset( $this->maps[ $table ] ) ) {
			return $this->maps[ $table ];
		}

		$name  = 'options' === $table ? 'option_name' : 'meta_key';
		$value = 'options' === $table ? 'option_value' : 'meta_value';
		$rows  = Database::rows( "SELECT DISTINCT {$name} AS name, {$value} AS field FROM {{$table}} WHERE {$name} LIKE '\\_%' AND {$value} LIKE 'field\\_%'" );

		$map = [];
		foreach ( $rows as $row ) {
			$field = substr( (string) $row->name, 1 );
			$type  = $this->type( (string) $row->field );
			if ( ! isset( $map[ $field ] ) || self::holds_ids( $type ) ) {
				$map[ $field ] = $type;
			}
		}

		$this->maps[ $table ] = $map;

		return $map;
	}

	/**
	 * Look a field up in ACF, or in the database when ACF isn't active.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private function look_up( string $key ): string {
		if ( function_exists( 'acf_get_field' ) ) {
			$field = acf_get_field( $key );

			return is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
		}

		if ( null === $this->stored ) {
			$this->stored = [];
			foreach ( Database::rows( "SELECT post_name, post_content FROM {posts} WHERE post_type = 'acf-field'" ) as $row ) {
				$settings                        = maybe_unserialize( $row->post_content );
				$this->stored[ $row->post_name ] = is_array( $settings ) ? (string) ( $settings['type'] ?? '' ) : '';
			}
		}

		return $this->stored[ $key ] ?? '';
	}
}
