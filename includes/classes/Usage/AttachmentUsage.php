<?php
/**
 * Finds where attachments are used, to warn before they are deleted.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Live lookup of attachments' uses.
 *
 * Reads the same sources as the unused media scan (see UsageSources), but only
 * reports definite uses. Each source is read once however many attachments are
 * asked for, so ask for them together. Use the `media_manager_attachment_usage`
 * filter, or `media_manager_usage_sources`, to add uses it can't see.
 */
class AttachmentUsage {

	/**
	 * Order uses are listed in.
	 *
	 * @var string[]
	 */
	private const ORDER = [ 'setting', 'featured', 'gallery', 'content', 'field', 'term', 'user', 'theme' ];

	/**
	 * Find uses of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<int, array{type: string, label: string, post_id: int, title: string, post_type: string, trashed: bool}>
	 */
	public function find( int $attachment_id ): array {
		return $this->find_many( [ $attachment_id ] )[ $attachment_id ] ?? [];
	}

	/**
	 * Find uses of several attachments.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @return array<int, array> Uses keyed by attachment ID. IDs that aren't attachments are left out.
	 */
	public function find_many( array $attachment_ids ): array {
		$uses = [];
		foreach ( $attachment_ids as $id ) {
			if ( $id > 0 && 'attachment' === get_post_type( $id ) ) {
				$uses[ $id ] = [];
			}
		}

		if ( ! $uses ) {
			return [];
		}

		$references = array_filter(
			$this->references( array_keys( $uses ), UsageSources::definite() ),
			static function ( array $reference ): bool {
				return ReferenceCollection::USED === $reference['strength'];
			}
		);

		$post_ids = array_column(
			array_filter(
				$references,
				static function ( array $reference ): bool {
					return 'post' === $reference['object_type'];
				}
			),
			'object_id'
		);
		_prime_post_caches( array_values( array_unique( $post_ids ) ), false, false );

		foreach ( $references as $reference ) {
			$use = $this->describe( $reference );
			if ( $use ) {
				// The same post can use a file in several fields; list it once.
				$uses[ $reference['attachment_id'] ][ $use['type'] . '|' . $use['post_id'] . '|' . $use['label'] ] = $use;
			}
		}

		foreach ( $uses as $id => $found ) {
			$uses[ $id ] = $this->filter( $this->sort( array_values( $found ) ), $id );
		}

		return $uses;
	}

	/**
	 * Every reference to some attachments, read live.
	 *
	 * A source that can't be read is skipped with a warning, because showing the
	 * other uses is better than showing none. Before removing files, be strict.
	 *
	 * Uses of another attachment with the same file (e.g. in another language)
	 * are included, because deleting the file would affect them.
	 *
	 * @param int[]                 $attachment_ids Attachment IDs.
	 * @param array<string, Source> $sources        Sources to read.
	 * @param bool                  $strict         Throw if anything can't be read.
	 * @return array[] References, as returned by ReferenceCollection::take().
	 * @throws Throwable When strict and something can't be read.
	 */
	public function references( array $attachment_ids, array $sources, bool $strict = false ): array {
		$owners = [];
		try {
			$linked = LinkedMedia::build();
			foreach ( $attachment_ids as $id ) {
				foreach ( $linked->copies( $id ) as $copy ) {
					$owners[ $copy ][] = $id;
				}
			}
		} catch ( Throwable $error ) {
			if ( $strict ) {
				throw $error;
			}
			wp_trigger_error( __METHOD__, esc_html( "Couldn't check for media sharing a file: {$error->getMessage()}" ), E_USER_WARNING );
		}
		foreach ( $attachment_ids as $id ) {
			$owners[ $id ][] = $id;
		}

		$found     = new ReferenceCollection( array_keys( $owners ) );
		$extractor = new ReferenceExtractor( AttachmentIndex::build() );

		foreach ( $sources as $name => $source ) {
			try {
				$cursor = [];
				do {
					$cursor = $source->read( $cursor, $extractor, $found );
				} while ( null !== $cursor );
			} catch ( Throwable $error ) {
				if ( $strict ) {
					throw $error;
				}
				wp_trigger_error( __METHOD__, esc_html( "Couldn't check {$name} for media: {$error->getMessage()}" ), E_USER_WARNING );
			}
		}

		$references = [];
		foreach ( $found->take() as $reference ) {
			foreach ( $owners[ $reference['attachment_id'] ] as $id ) {
				$reference['attachment_id']               = $id;
				$references[ implode( '|', $reference ) ] = $reference;
			}
		}

		return array_values( $references );
	}

	/**
	 * Let other code add or remove uses.
	 *
	 * @param array $uses          Uses found.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function filter( array $uses, int $attachment_id ): array {
		/**
		 * Filter where an attachment is used.
		 *
		 * Shown as a warning before it is deleted, and anything returned here also
		 * stops the file being listed as unused.
		 *
		 * Each use is an array with `type` ('featured', 'gallery', 'content',
		 * 'field', 'setting', 'term', 'user', 'theme' or your own), `label` (shown
		 * for anything that isn't a post), and for posts `post_id`, `title`,
		 * `post_type` and `trashed`.
		 *
		 * @param array $uses          Uses found.
		 * @param int   $attachment_id Attachment ID.
		 */
		$uses = apply_filters( 'media_manager_attachment_usage', $uses, $attachment_id );

		return is_array( $uses ) ? array_values( array_filter( $uses, 'is_array' ) ) : [];
	}

	/**
	 * Turn a reference into a use people can read.
	 *
	 * @param array $reference Reference.
	 * @return array|null Null when what used it no longer exists.
	 */
	public function describe( array $reference ): ?array {
		$use = [
			'type'      => $reference['type'],
			'label'     => '',
			'post_id'   => 0,
			'title'     => '',
			'post_type' => '',
			'trashed'   => false,
		];

		if ( 'post' === $reference['object_type'] ) {
			$post = get_post( $reference['object_id'] );
			if ( ! $post instanceof \WP_Post ) {
				return null;
			}

			$type_object = get_post_type_object( $post->post_type );

			$use['post_id']   = (int) $post->ID;
			$use['title']     = (string) $post->post_title;
			$use['post_type'] = $type_object ? (string) $type_object->labels->singular_name : $post->post_type;
			$use['trashed']   = 'trash' === $post->post_status;

			return $use;
		}

		$use['label'] = $this->label( $reference );

		return $use;
	}

	/**
	 * Hide post details the current user can't read.
	 *
	 * @param array $usage One use.
	 * @return array The use, with `hidden` set.
	 */
	public static function hide_unreadable( array $usage ): array {
		$post_id = (int) ( $usage['post_id'] ?? 0 );
		$hidden  = $post_id > 0 && ! current_user_can( 'read_post', $post_id );

		return [
			'type'      => (string) ( $usage['type'] ?? '' ),
			'label'     => (string) ( $usage['label'] ?? '' ),
			'post_id'   => $hidden ? 0 : $post_id,
			'title'     => $hidden ? '' : (string) ( $usage['title'] ?? '' ),
			'post_type' => $hidden ? '' : (string) ( $usage['post_type'] ?? '' ),
			'trashed'   => ! $hidden && ! empty( $usage['trashed'] ),
			'hidden'    => $hidden,
		];
	}

	/**
	 * Label for a use that isn't a post.
	 *
	 * @param array $reference Reference.
	 * @return string
	 */
	private function label( array $reference ): string {
		$context = (string) $reference['context'];

		switch ( $reference['object_type'] ) {
			case 'option':
				$names = [
					'site_icon'                     => __( 'Site icon', 'media-manager' ),
					'site_logo'                     => __( 'Site logo', 'media-manager' ),
					'custom_logo'                   => __( 'Site logo', 'media-manager' ),
					'woocommerce_placeholder_image' => __( 'WooCommerce placeholder image', 'media-manager' ),
				];
				if ( isset( $names[ $context ] ) ) {
					return $names[ $context ];
				}
				if ( 0 === strpos( $context, 'widget_' ) ) {
					return __( 'Widget', 'media-manager' );
				}
				/* translators: %s: setting name, e.g. options_header_image. */
				return sprintf( __( 'Setting “%s”', 'media-manager' ), $context );

			case 'term':
				$term = get_term( (int) $reference['object_id'] );
				if ( ! $term instanceof \WP_Term ) {
					return __( 'A deleted category or tag', 'media-manager' );
				}
				$taxonomy = get_taxonomy( $term->taxonomy );
				/* translators: 1: term name, 2: taxonomy, e.g. Category. */
				return sprintf( __( '“%1$s” (%2$s)', 'media-manager' ), $term->name, $taxonomy ? $taxonomy->labels->singular_name : $term->taxonomy );

			case 'user':
				return __( 'A user’s profile', 'media-manager' );

			case 'file':
				/* translators: %s: file name. */
				return sprintf( __( 'Theme file %s', 'media-manager' ), $context );

			case 'table':
				/* translators: %s: database table name. */
				return sprintf( __( 'Database table %s', 'media-manager' ), $context );
		}

		return $context;
	}

	/**
	 * Sort uses by type, then label.
	 *
	 * @param array[] $uses Uses.
	 * @return array[]
	 */
	private function sort( array $uses ): array {
		$order = array_flip( self::ORDER );

		usort(
			$uses,
			static function ( array $a, array $b ) use ( $order ): int {
				return [ $order[ $a['type'] ] ?? 99, $a['label'], $a['post_id'] ] <=> [ $order[ $b['type'] ] ?? 99, $b['label'], $b['post_id'] ];
			}
		);

		return $uses;
	}
}
