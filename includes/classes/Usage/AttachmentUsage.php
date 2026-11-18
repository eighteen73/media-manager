<?php
/**
 * Finds where an attachment is used, to warn before it is deleted.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Best-effort lookup of an attachment's uses.
 *
 * Checks featured images, WooCommerce product galleries, post/template/pattern
 * content (block IDs, wp-image-N classes, gallery shortcodes and file URLs) and
 * site settings (site icon, site logo, WooCommerce placeholder). It cannot see
 * everything, e.g. images referenced only in page-builder meta or theme options;
 * use the `media_manager_attachment_usage` filter to add those.
 */
class AttachmentUsage {

	/**
	 * Post statuses that don't count as a use.
	 *
	 * @var string[]
	 */
	private const IGNORED_STATUSES = [ 'trash', 'auto-draft', 'inherit' ];

	/**
	 * Post types that don't count as a use.
	 *
	 * @var string[]
	 */
	private const IGNORED_TYPES = [ 'revision', 'attachment', 'customize_changeset', 'oembed_cache', 'user_request' ];

	/**
	 * Find uses of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<int, array{type: string, label: string, post_id: int, title: string, post_type: string}>
	 */
	public function find( int $attachment_id ): array {
		if ( $attachment_id < 1 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return [];
		}

		$uses = array_merge(
			$this->setting_uses( $attachment_id ),
			$this->post_uses( 'featured', $this->featured_post_ids( $attachment_id ) ),
			$this->post_uses( 'gallery', $this->product_gallery_post_ids( $attachment_id ) ),
			$this->post_uses( 'content', $this->content_post_ids( $attachment_id ) )
		);

		/**
		 * Filter where an attachment is used, shown as a warning before it is deleted.
		 *
		 * Each use is an array with `type` ('featured', 'gallery', 'content',
		 * 'setting' or your own), `label` (shown for settings), and for posts
		 * `post_id`, `title` and `post_type`.
		 *
		 * @param array $uses          Uses found.
		 * @param int   $attachment_id Attachment ID.
		 */
		$uses = apply_filters( 'media_manager_attachment_usage', $uses, $attachment_id );

		return is_array( $uses ) ? array_values( $uses ) : [];
	}

	/**
	 * Site-wide settings that point at the attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array
	 */
	private function setting_uses( int $attachment_id ): array {
		$settings = [
			[ (int) get_option( 'site_icon' ), __( 'Site icon', 'media-manager' ) ],
			[ (int) get_option( 'site_logo' ), __( 'Site logo', 'media-manager' ) ],
			[ (int) get_theme_mod( 'custom_logo' ), __( 'Site logo', 'media-manager' ) ],
			[ (int) get_option( 'woocommerce_placeholder_image' ), __( 'WooCommerce placeholder image', 'media-manager' ) ],
		];

		$uses = [];
		foreach ( $settings as [ $id, $label ] ) {
			if ( $id === $attachment_id && ! isset( $uses[ $label ] ) ) {
				$uses[ $label ] = [
					'type'      => 'setting',
					'label'     => $label,
					'post_id'   => 0,
					'title'     => '',
					'post_type' => '',
				];
			}
		}

		return array_values( $uses );
	}

	/**
	 * Posts using the attachment as their featured image.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	private function featured_post_ids( int $attachment_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
					(string) $attachment_id
				)
			)
		);
	}

	/**
	 * WooCommerce products with the attachment in their gallery.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	private function product_gallery_post_ids( int $attachment_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_product_image_gallery' AND FIND_IN_SET( %s, meta_value ) > 0",
					(string) $attachment_id
				)
			)
		);
	}

	/**
	 * Posts, templates and patterns whose content references the attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	private function content_post_ids( int $attachment_id ): array {
		global $wpdb;

		$id    = (string) $attachment_id;
		$likes = [
			'wp-image-' . $id . '"',
			'wp-image-' . $id . ' ',
			'"id":' . $id . ',',
			'"id":' . $id . '}',
			'"mediaId":' . $id . ',',
			'"mediaId":' . $id . '}',
		];
		$file  = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' !== $file ) {
			// Match the original and resized copies ("photo.jpg", "photo-300x200.jpg").
			$stem    = preg_replace( '/\.[^.\/]+$/', '', $file );
			$likes[] = '/' . $stem . '.';
			$likes[] = '/' . $stem . '-';
		}

		$where = [];
		$args  = [];
		foreach ( $likes as $like ) {
			$where[] = 'post_content LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $like ) . '%';
		}

		// Gallery shortcode: an ids attribute listing this ID.
		$where[] = 'post_content REGEXP %s';
		$args[]  = 'ids="([0-9]+,)*' . $id . '(,[0-9]+)*"';

		$sql = "SELECT ID FROM {$wpdb->posts} WHERE ( " . implode( ' OR ', $where ) . ' )'
			. ' AND post_status NOT IN (' . implode( ',', array_fill( 0, count( self::IGNORED_STATUSES ), '%s' ) ) . ')'
			. ' AND post_type NOT IN (' . implode( ',', array_fill( 0, count( self::IGNORED_TYPES ), '%s' ) ) . ')';

		// $sql contains only %s placeholders; every value is passed to prepare().
		$query = $wpdb->prepare( $sql, array_merge( $args, self::IGNORED_STATUSES, self::IGNORED_TYPES ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', $wpdb->get_col( $query ) );
	}

	/**
	 * Turn post IDs into uses, skipping trashed/draft-placeholder/revision posts.
	 *
	 * @param string $type     Use type.
	 * @param int[]  $post_ids Post IDs.
	 * @return array
	 */
	private function post_uses( string $type, array $post_ids ): array {
		$uses = [];

		foreach ( array_unique( $post_ids ) as $post_id ) {
			$post = get_post( $post_id );
			if (
				! $post instanceof \WP_Post
				|| in_array( $post->post_status, self::IGNORED_STATUSES, true )
				|| in_array( $post->post_type, self::IGNORED_TYPES, true )
			) {
				continue;
			}

			$type_object = get_post_type_object( $post->post_type );
			$uses[]      = [
				'type'      => $type,
				'label'     => '',
				'post_id'   => (int) $post->ID,
				'title'     => (string) $post->post_title,
				'post_type' => $type_object ? (string) $type_object->labels->singular_name : $post->post_type,
			];
		}

		return $uses;
	}
}
