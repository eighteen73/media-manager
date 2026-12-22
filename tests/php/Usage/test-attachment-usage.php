<?php
/**
 * Attachment usage lookup and REST endpoint (delete warning).
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Install\Installer;
use Eighteen73\MediaManager\Usage\AttachmentUsage;

/**
 * Finds where an attachment is used.
 */
class Test_Attachment_Usage extends WP_UnitTestCase {

	/**
	 * Admin user ID.
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Attachment under test.
	 *
	 * @var int
	 */
	private int $attachment_id;

	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		Installer::activate();
		do_action( 'init' );
		do_action( 'rest_api_init' );

		$this->admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $this->admin_id );
		wp_set_current_user( $this->admin_id );

		$this->attachment_id = self::factory()->attachment->create_object(
			[
				'file'           => '2026/11/placeholder.png',
				'post_mime_type' => 'image/png',
				'post_title'     => 'Placeholder',
				'post_author'    => $this->admin_id,
			]
		);
	}

	/**
	 * Create a published page.
	 *
	 * @param string $content Content.
	 * @param array  $extra   Extra post args.
	 * @return int
	 */
	private function page( string $content = '', array $extra = [] ): int {
		return self::factory()->post->create(
			array_merge(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'Home',
					'post_content' => $content,
					'post_author'  => $this->admin_id,
				],
				$extra
			)
		);
	}

	/**
	 * Uses of the attachment as [type => post IDs/labels].
	 *
	 * @return array<string, array>
	 */
	private function uses(): array {
		$grouped = [];
		foreach ( ( new AttachmentUsage() )->find( $this->attachment_id ) as $use ) {
			$grouped[ $use['type'] ][] = $use['post_id'] ? $use['post_id'] : $use['label'];
		}
		return $grouped;
	}

	/**
	 * An unused attachment has no uses.
	 *
	 * @return void
	 */
	public function test_unused_attachment() {
		$this->page( 'Nothing here.' );
		$this->assertSame( [], $this->uses() );
	}

	/**
	 * Featured image.
	 *
	 * @return void
	 */
	public function test_featured_image() {
		$page = $this->page();
		set_post_thumbnail( $page, $this->attachment_id );

		$this->assertSame( [ 'featured' => [ $page ] ], $this->uses() );
	}

	/**
	 * Image block by ID and class.
	 *
	 * @return void
	 */
	public function test_image_block() {
		$id   = $this->attachment_id;
		$page = $this->page( "<!-- wp:image {\"id\":{$id},\"sizeSlug\":\"large\"} --><figure class=\"wp-block-image\"><img class=\"wp-image-{$id}\" alt=\"\"/></figure><!-- /wp:image -->" );

		$this->assertSame( [ 'content' => [ $page ] ], $this->uses() );
	}

	/**
	 * Media & text block.
	 *
	 * @return void
	 */
	public function test_media_text_block() {
		$page = $this->page( '<!-- wp:media-text {"mediaId":' . $this->attachment_id . '} /-->' );

		$this->assertSame( [ 'content' => [ $page ] ], $this->uses() );
	}

	/**
	 * Classic content using a resized copy's URL only.
	 *
	 * @return void
	 */
	public function test_file_url_of_resized_copy() {
		$page = $this->page( '<img src="https://example.com/wp-content/uploads/2026/11/placeholder-300x200.png">' );

		$this->assertSame( [ 'content' => [ $page ] ], $this->uses() );
	}

	/**
	 * Gallery shortcode IDs.
	 *
	 * @return void
	 */
	public function test_gallery_shortcode() {
		$page = $this->page( '[gallery ids="1,' . $this->attachment_id . ',2"]' );

		$this->assertSame( [ 'content' => [ $page ] ], $this->uses() );
	}

	/**
	 * A different ID that starts with the same digits isn't a match.
	 *
	 * @return void
	 */
	public function test_similar_ids_do_not_match() {
		$other = $this->attachment_id . '7';
		$this->page( "<!-- wp:image {\"id\":{$other}} --><img class=\"wp-image-{$other}\"/><!-- /wp:image -->[gallery ids=\"{$other}\"]" );
		$this->page( '<img src="https://example.com/wp-content/uploads/2026/11/placeholder2.png">' );

		$this->assertSame( [], $this->uses() );
	}

	/**
	 * Revisions don't count.
	 *
	 * @return void
	 */
	public function test_revisions_ignored() {
		self::factory()->post->create(
			[
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_content' => '<img class="wp-image-' . $this->attachment_id . '"/>',
			]
		);

		$this->assertSame( [], $this->uses() );
	}

	/**
	 * Trashed posts count, as restoring one would need the file, and say so.
	 *
	 * @return void
	 */
	public function test_trashed_posts_count() {
		$page = $this->page( '', [ 'post_status' => 'trash' ] );
		set_post_thumbnail( $page, $this->attachment_id );

		$uses = ( new AttachmentUsage() )->find( $this->attachment_id );
		$this->assertCount( 1, $uses );
		$this->assertSame( $page, $uses[0]['post_id'] );
		$this->assertTrue( $uses[0]['trashed'] );
	}

	/**
	 * A different file whose name starts the same isn't a match.
	 *
	 * @return void
	 */
	public function test_similar_file_names_do_not_match() {
		$this->page( '<img src="https://example.com/wp-content/uploads/2026/11/placeholder-edited.png">' );

		$this->assertSame( [], $this->uses() );
	}

	/**
	 * Images on terms.
	 *
	 * @return void
	 */
	public function test_term_image() {
		$term = self::factory()->category->create( [ 'name' => 'Stations' ] );
		update_term_meta( $term, 'icon', (string) $this->attachment_id );

		$this->assertSame( [ 'term' => [ '“Stations” (Category)' ] ], $this->uses() );
	}

	/**
	 * Several attachments are looked up together and kept apart.
	 *
	 * @return void
	 */
	public function test_find_many() {
		$other = self::factory()->attachment->create_object(
			[
				'file'           => '2026/11/other.png',
				'post_mime_type' => 'image/png',
			]
		);
		$page  = $this->page();
		set_post_thumbnail( $page, $other );

		$uses = ( new AttachmentUsage() )->find_many( [ $this->attachment_id, $other, $page ] );

		$this->assertSame( [ $this->attachment_id, $other ], array_keys( $uses ), 'The page is not an attachment.' );
		$this->assertSame( [], $uses[ $this->attachment_id ] );
		$this->assertSame( $page, $uses[ $other ][0]['post_id'] );
	}

	/**
	 * Drafts and templates do count: deleting would still break them.
	 *
	 * @return void
	 */
	public function test_drafts_and_template_parts_count() {
		$block = '<img class="wp-image-' . $this->attachment_id . '"/>';
		$draft = $this->page( $block, [ 'post_status' => 'draft' ] );
		$part  = $this->page(
			$block,
			[
				'post_type'  => 'wp_template_part',
				'post_title' => 'Header',
			]
		);

		$uses = $this->uses();
		sort( $uses['content'] );
		$this->assertSame( [ 'content' => [ $draft, $part ] ], $uses );
	}

	/**
	 * Site icon, site logo and WooCommerce placeholder.
	 *
	 * @return void
	 */
	public function test_site_settings() {
		update_option( 'site_icon', $this->attachment_id );
		update_option( 'woocommerce_placeholder_image', (string) $this->attachment_id );
		set_theme_mod( 'custom_logo', $this->attachment_id );

		$this->assertSame(
			[ 'setting' => [ 'Site icon', 'Site logo', 'WooCommerce placeholder image' ] ],
			$this->uses()
		);
	}

	/**
	 * WooCommerce product gallery meta.
	 *
	 * @return void
	 */
	public function test_product_gallery_meta() {
		$page = $this->page();
		update_post_meta( $page, '_product_image_gallery', '5,' . $this->attachment_id . ',9' );

		$this->assertSame( [ 'gallery' => [ $page ] ], $this->uses() );
	}

	/**
	 * The REST endpoint returns the title and uses.
	 *
	 * @return void
	 */
	public function test_rest_returns_usage() {
		$page = $this->page();
		set_post_thumbnail( $page, $this->attachment_id );

		$request = new WP_REST_Request( 'GET', '/media-manager/v1/usage' );
		$request->set_param( 'ids', [ $this->attachment_id ] );
		$data = rest_get_server()->dispatch( $request )->get_data();

		$item = (array) $data['items'];
		$item = $item[ (string) $this->attachment_id ];
		$this->assertSame( 'Placeholder', $item['title'] );
		$this->assertSame( 'featured', $item['uses'][0]['type'] );
		$this->assertSame( $page, $item['uses'][0]['post_id'] );
		$this->assertSame( 'Home', $item['uses'][0]['title'] );
		$this->assertSame( 'Page', $item['uses'][0]['post_type'] );
		$this->assertFalse( $item['uses'][0]['hidden'] );
	}

	/**
	 * Users without upload_files can't call it.
	 *
	 * @return void
	 */
	public function test_rest_requires_upload_files() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$request = new WP_REST_Request( 'GET', '/media-manager/v1/usage' );
		$request->set_param( 'ids', [ $this->attachment_id ] );

		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}

	/**
	 * Attachments the user can't delete are left out, and private posts are anonymised.
	 *
	 * @return void
	 */
	public function test_rest_respects_capabilities() {
		$private = $this->page( '', [ 'post_status' => 'private' ] );
		set_post_thumbnail( $private, $this->attachment_id );

		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$own    = self::factory()->attachment->create_object(
			[
				'file'           => 'mine.png',
				'post_mime_type' => 'image/png',
				'post_author'    => $author,
			]
		);
		set_post_thumbnail( $private, $own );
		wp_set_current_user( $author );

		$request = new WP_REST_Request( 'GET', '/media-manager/v1/usage' );
		$request->set_param( 'ids', [ $this->attachment_id, $own ] );
		$items = (array) rest_get_server()->dispatch( $request )->get_data()['items'];

		$this->assertArrayNotHasKey( (string) $this->attachment_id, $items, 'Admin-owned attachment: author cannot delete it.' );
		$use = $items[ (string) $own ]['uses'][0];
		$this->assertTrue( $use['hidden'] );
		$this->assertSame( '', $use['title'] );
		$this->assertSame( 0, $use['post_id'] );
	}
}
