<?php
/**
 * Unused media scan: sources, scanner, protection and report.
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Folders\FolderTaxonomy;
use Eighteen73\MediaManager\Install\Installer;
use Eighteen73\MediaManager\Permissions\FolderPolicy;
use Eighteen73\MediaManager\SharedMedia\NetworkLibrary;
use Eighteen73\MediaManager\Usage\AttachmentUsage;
use Eighteen73\MediaManager\Usage\MediaReport;
use Eighteen73\MediaManager\Usage\Protection;
use Eighteen73\MediaManager\Usage\ReferenceCollection;
use Eighteen73\MediaManager\Usage\ReferenceExtractor;
use Eighteen73\MediaManager\Usage\Scanner;
use Eighteen73\MediaManager\Usage\Source;
use Eighteen73\MediaManager\Usage\UsageStore;

/**
 * Finds used and unused media.
 */
class Test_Usage_Scan extends WP_UnitTestCase {

	/**
	 * Attachment under test.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * Create WPML's table. Creating it inside a test would commit that test's data.
	 *
	 * @return void
	 */
	public static function wpSetUpBeforeClass() {
		global $wpdb;
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}icl_translations (trid bigint, element_id bigint, element_type varchar(60), language_code varchar(7))" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Remove WPML's table.
	 *
	 * @return void
	 */
	public static function wpTearDownAfterClass() {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}icl_translations" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		Installer::activate();
		do_action( 'init' );
		// Otherwise content is cleaned as if a user without unfiltered HTML wrote it.
		kses_remove_filters();

		$this->id = $this->attachment( '2026/01/photo.jpg' );
	}

	/**
	 * Create an attachment without a real file.
	 *
	 * @param string $file File relative to uploads.
	 * @param array  $meta Attachment metadata.
	 * @param array  $args Extra post fields.
	 * @return int
	 */
	private function attachment( string $file, array $meta = [], array $args = [] ): int {
		$id = self::factory()->attachment->create_object(
			array_merge(
				[
					'file'           => $file,
					'post_mime_type' => wp_check_filetype( $file )['type'],
				],
				$args
			)
		);
		if ( $meta ) {
			update_post_meta( $id, '_wp_attachment_metadata', $meta );
		}

		return $id;
	}

	/**
	 * Create a page.
	 *
	 * @param string $content Content.
	 * @param string $status  Status.
	 * @return int
	 */
	private function page( string $content, string $status = 'publish' ): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_content' => wp_slash( $content ),
			]
		);
	}

	/**
	 * URL of an upload on this site.
	 *
	 * @param string $file File relative to uploads.
	 * @return string
	 */
	private function url( string $file ): string {
		return 'https://www.example.com/wp-content/uploads/' . $file;
	}

	/**
	 * Register an ACF field in the database, as ACF does.
	 *
	 * @param string $key  Field key.
	 * @param string $type Field type.
	 * @return void
	 */
	private function acf_field( string $key, string $type ): void {
		self::factory()->post->create(
			[
				'post_type'    => 'acf-field',
				'post_name'    => $key,
				'post_content' => maybe_serialize( [ 'type' => $type ] ),
			]
		);
	}

	/**
	 * Run a whole scan.
	 *
	 * @return array|WP_Error
	 */
	private function scan() {
		$scanner = new Scanner();
		$scan    = $scanner->start();
		while ( ! is_wp_error( $scan ) && 'running' === $scan['status'] ) {
			// A new instance each time, as when a scan spans several requests.
			$scan = ( new Scanner() )->step();
		}

		return $scan;
	}

	/**
	 * Scan and return an attachment's status.
	 *
	 * @param int|null $id Attachment ID.
	 * @return string
	 */
	private function status( ?int $id = null ): string {
		$scan = $this->scan();
		$this->assertIsArray( $scan, is_wp_error( $scan ) ? $scan->get_error_message() : '' );

		return $this->report()->status( $id ?? $this->id );
	}

	/**
	 * Report on the last scan.
	 *
	 * @return MediaReport
	 */
	private function report(): MediaReport {
		return new MediaReport( ( new UsageStore() )->results() );
	}

	/**
	 * Nothing refers to the file.
	 *
	 * @return void
	 */
	public function test_unused() {
		$this->page( 'Nothing here.' );
		$this->assertSame( 'unused', $this->status() );
	}

	/**
	 * Content that uses the attachment.
	 *
	 * @return array<string, string[]>
	 */
	public function used_content(): array {
		return [
			'image block'           => [ '<!-- wp:image {"id":%d} --><img src="x"/><!-- /wp:image -->' ],
			'nested custom block'   => [ '<!-- wp:group --><!-- wp:acme/hero {"settings":{"heroImage":{"value":%d}}} /--><!-- /wp:group -->' ],
			'list of IDs'           => [ '<!-- wp:acme/slider {"images":["1","%d"]} /-->' ],
			'old gallery block'     => [ '<!-- wp:gallery {"ids":[%d]} /-->' ],
			'image class'           => [ '<img class="size-full wp-image-%d">' ],
			'gallery shortcode'     => [ '[gallery columns="2" ids="1, %d"]' ],
			'builder shortcode'     => [ '[vc_single_image image="%d" img_size="large"]' ],
			'attachment page link'  => [ '<a href="/?attachment_id=%d">Photo</a>' ],
			'original URL'          => [ '<a href="https://old.example.com/wp-content/uploads/2026/01/photo.jpg">' ],
			'relative URL'          => [ '<img src="/app/uploads/2026/01/photo.jpg?w=200">' ],
			'resized URL'           => [ '<img src="/wp-content/uploads/2026/01/photo-300x200.jpg">' ],
			'scaled URL'            => [ '<img src="/wp-content/uploads/2026/01/photo-scaled.jpg">' ],
			'srcset'                => [ '<img srcset="/a.jpg 1x, /wp-content/uploads/2026/01/photo-300x200.jpg 2x">' ],
			'CSS'                   => [ '<div style="background:url(/wp-content/uploads/2026/01/photo.jpg)">' ],
			'CSS in an attribute'   => [ '<div style="background:url(&quot;/wp-content/uploads/2026/01/photo.jpg&quot;)">' ],
			'escaped JSON'          => [ '<div data-x="{\"u\":\"https:\/\/a.com\/wp-content\/uploads\/2026\/01\/photo.jpg\"}">' ],
			'percent-encoded'       => [ '[box link="url:https%%3A%%2F%%2Fa.com%%2Fwp-content%%2Fuploads%%2F2026%%2F01%%2Fphoto.jpg|"]' ],
			'WebP copy'             => [ '<img src="/wp-content/uploads/2026/01/photo-300x200.webp">' ],
			'WebP copy, appended'   => [ '<img src="/wp-content/uploads/2026/01/photo.jpg.webp">' ],
			'ID named by position'  => [ '<!-- wp:acme/split {"leftId":%d} /-->' ],
			'ID named by its place' => [ '<!-- wp:acme/portraits {"columns":[{"portraitTopId":"%d"}]} /-->' ],
			'list of named IDs'     => [ '<!-- wp:acme/logos {"partnerIds":[1,%d]} /-->' ],
			'global styles'         => [ '{"styles":{"background":{"backgroundImage":{"id":%d}}}}' ],
		];
	}

	/**
	 * Each way of using a file in content is found.
	 *
	 * @dataProvider used_content
	 *
	 * @param string $content Content, with %d for the attachment ID.
	 * @return void
	 */
	public function test_used_in_content( string $content ) {
		$this->page( sprintf( $content, $this->id ) );
		$this->assertSame( 'used', $this->status() );
	}

	/**
	 * Content that only looks like it uses the attachment.
	 *
	 * @return array<string, string[]>
	 */
	public function unrelated_content(): array {
		return [
			'longer ID'            => [ '<!-- wp:image {"id":%d99} --><img class="wp-image-%1$d99"><!-- /wp:image -->' ],
			'number, not an ID'    => [ '<!-- wp:acme/hero {"imageWidth":%d,"columns":%1$d} /-->' ],
			'ID of something else' => [ '<!-- wp:acme/list {"queryId":%d,"formId":%1$d,"termIds":[%1$d]} /-->' ],
			'form shortcode'       => [ '[gravityform id="%d"]' ],
			'edited copy'          => [ '<img src="/wp-content/uploads/2026/01/photo-edited.jpg">' ],
			'longer name'          => [ '<img src="/wp-content/uploads/2026/01/my-photo.jpg">' ],
			'same name, new month' => [ '<img src="/wp-content/uploads/2026/02/photo.jpg">' ],
			'another site'         => [ '<img src="/wp-content/uploads/sites/99/2026/01/photo.jpg">' ],
		];
	}

	/**
	 * Similar IDs, numbers and file names don't count.
	 *
	 * @dataProvider unrelated_content
	 *
	 * @param string $content Content, with %d for the attachment ID.
	 * @return void
	 */
	public function test_unrelated_content( string $content ) {
		$this->page( sprintf( $content, $this->id ) );
		$this->assertSame( 'unused', $this->status() );
	}

	/**
	 * Drafts, private and trashed posts count; revisions are only noted.
	 *
	 * @return void
	 */
	public function test_post_statuses() {
		foreach ( [ 'draft', 'private', 'trash' ] as $status ) {
			$page = $this->page( "<img class='wp-image-{$this->id}'>", $status );
			$this->assertSame( 'used', $this->status(), $status );
			wp_delete_post( $page, true );
		}

		$page = $this->page( 'Now without the image.' );
		self::factory()->post->create(
			[
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $page,
				'post_content' => "<img class='wp-image-{$this->id}'>",
			]
		);
		$this->assertSame( 'unused', $this->status() );
		$files = array_column( iterator_to_array( $this->report()->files(), false ), 'in_revisions', 'id' );
		$this->assertTrue( $files[ $this->id ] );
	}

	/**
	 * A gallery without IDs shows everything uploaded to its post.
	 *
	 * @return void
	 */
	public function test_gallery_of_uploaded_files() {
		$page  = $this->page( '[gallery]' );
		$child = $this->attachment( '2026/01/child.jpg', [], [ 'post_parent' => $page ] );

		$this->assertSame( 'used', $this->status( $child ) );
		$this->assertSame( 'unused', $this->report()->status( $this->id ) );
	}

	/**
	 * An upload whose own name looks like a resized copy isn't mixed up with the original.
	 *
	 * @return void
	 */
	public function test_exact_name_wins_over_resized_copy() {
		$own = $this->attachment( '2026/01/photo-300x200.jpg' );
		$this->page( '<img src="' . $this->url( '2026/01/photo-300x200.jpg' ) . '">' );

		$this->assertSame( 'used', $this->status( $own ) );
		$this->assertSame( 'unused', $this->report()->status( $this->id ) );
	}

	/**
	 * Copies whose names don't follow from the original's.
	 *
	 * @return void
	 */
	public function test_other_copies() {
		$pdf    = $this->attachment( '2026/01/plan.pdf', [ 'sizes' => [ 'medium' => [ 'file' => 'plan-pdf-212x300.jpg' ] ] ] );
		$scaled = $this->attachment( '2026/01/big-scaled.jpg', [ 'original_image' => 'big.jpg' ] );
		$edited = $this->attachment( '2026/01/crop-e1700000000000.jpg' );
		update_post_meta( $edited, '_wp_attachment_backup_sizes', [ 'full-orig' => [ 'file' => 'crop.jpg' ] ] );
		$spaced = $this->attachment( '2026/01/my photo (1).jpg' );
		// The factory cleans file names, as uploading does. An import may not.
		update_post_meta( $spaced, '_wp_attached_file', '2026/01/my photo (1).jpg' );

		$this->page(
			$this->url( '2026/01/plan-pdf-212x300.jpg' ) . ' ' . $this->url( '2026/01/big-1024x768.jpg' ) . ' '
			. $this->url( '2026/01/crop-150x150.jpg' ) . ' ' . $this->url( '2026/01/my%20photo%20(1)-300x200.jpg' )
		);

		$this->assertSame( 'used', $this->status( $pdf ), 'PDF preview' );
		$this->assertSame( 'used', $this->report()->status( $scaled ), 'Copy of a scaled image' );
		$this->assertSame( 'used', $this->report()->status( $edited ), 'Copy from before an edit' );
		$this->assertSame( 'used', $this->report()->status( $spaced ), 'Unusual characters' );
	}

	/**
	 * ACF fields are judged by their type, not by the number they hold.
	 *
	 * @return void
	 */
	public function test_acf_fields() {
		$this->acf_field( 'field_image', 'image' );
		$this->acf_field( 'field_gallery', 'gallery' );
		$this->acf_field( 'field_number', 'number' );

		$gallery = $this->attachment( '2026/01/gallery.jpg' );
		$number  = $this->attachment( '2026/01/number.jpg' );
		$option  = $this->attachment( '2026/01/option.jpg' );
		$block   = $this->attachment( '2026/01/block.jpg' );

		$page = $this->page( '<!-- wp:acf/hero {"data":{"rows_0_pic":' . $block . ',"_rows_0_pic":"field_image","image":' . $number . ',"_image":"field_number"}} /-->' );
		update_post_meta( $page, 'rows_0_pic', $this->id );
		update_post_meta( $page, '_rows_0_pic', 'field_image' );
		update_post_meta( $page, 'pics', [ '1', (string) $gallery ] );
		update_post_meta( $page, '_pics', 'field_clone_field_gallery' );
		update_post_meta( $page, 'image_total', $number );
		update_post_meta( $page, '_image_total', 'field_number' );
		update_option( 'options_footer', $option );
		update_option( '_options_footer', 'field_image' );

		$this->assertSame( 'used', $this->status(), 'Image in a repeater' );
		$report = $this->report();
		$this->assertSame( 'used', $report->status( $gallery ), 'Cloned gallery' );
		$this->assertSame( 'used', $report->status( $option ), 'Options page' );
		$this->assertSame( 'used', $report->status( $block ), 'Block' );
		$this->assertSame( 'unused', $report->status( $number ), 'Number fields' );
	}

	/**
	 * Other custom fields are judged by name. Unclear ones are only possible uses.
	 *
	 * @return void
	 */
	public function test_other_custom_fields() {
		$unclear = $this->attachment( '2026/01/unclear.jpg' );
		$score   = $this->attachment( '2026/01/score.jpg' );
		$file    = $this->attachment( '2026/01/download.pdf' );

		$page = $this->page( '' );
		update_post_meta( $page, '_homepage_hero_image_id', $this->id );
		update_post_meta( $page, '_downloadable_files', [ 'abc' => [ 'file' => $this->url( '2026/01/download.pdf' ) ] ] );
		update_post_meta( $page, 'mystery', $unclear );
		update_post_meta( $page, '_order_number_formatted', $score );
		update_post_meta( $page, '_yoast_wpseo_primary_product_cat', $score );
		update_post_meta( $page, '_yoast_wpseo_seo_title_score', $score );

		$this->assertSame( 'used', $this->status() );
		$report = $this->report();
		$this->assertSame( 'used', $report->status( $file ) );
		$this->assertSame( 'possible', $report->status( $unclear ) );
		$this->assertSame( 'unused', $report->status( $score ) );
	}

	/**
	 * Lists of IDs with spaces, stray commas or only one ID.
	 *
	 * @return void
	 */
	public function test_untidy_id_lists() {
		foreach ( [ '%d', '%d,', ',%d', '1,%d,', '1, %d , 2', '1,,%d', '1|%d|' ] as $list ) {
			$page = $this->page( '' );
			update_post_meta( $page, '_product_image_gallery', sprintf( $list, $this->id ) );
			$this->assertSame( 'used', $this->status(), $list );
			wp_delete_post( $page, true );
		}
	}

	/**
	 * A video's cover image is used; an import plugin's note of a file's source isn't a use.
	 *
	 * @return void
	 */
	public function test_attachment_meta() {
		$copy  = $this->attachment( '2026/01/copy.jpg' );
		$other = $this->attachment( '2026/01/other.jpg' );
		update_post_meta( $copy, '_thumbnail_id', $this->id );
		update_post_meta( $copy, '_wt_attachment_source', $this->url( '2026/01/other.jpg' ) );

		$this->assertSame( 'used', $this->status() );
		$this->assertSame( 'unused', $this->report()->status( $other ) );

		update_post_meta( $copy, 'some_plugin_source', $this->url( '2026/01/other.jpg' ) );
		$this->assertSame( 'possible', $this->status( $other ) );
	}

	/**
	 * Terms, users, settings and widgets.
	 *
	 * @return void
	 */
	public function test_terms_users_and_settings() {
		$ids = [];
		foreach ( [ 'description', 'avatar', 'widget', 'seo', 'background', 'unknown', 'transient', 'backup', 'order' ] as $name ) {
			$ids[ $name ] = $this->attachment( "2026/01/{$name}.jpg" );
		}

		$term = self::factory()->category->create();
		update_term_meta( $term, 'thumbnail_id', $this->id );
		// Terms lose images in descriptions when saved without unfiltered HTML.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->term_taxonomy, [ 'description' => '<img src="' . $this->url( '2026/01/description.jpg' ) . '">' ], [ 'term_id' => $term ] );
		update_user_meta( self::factory()->user->create(), 'wp_user_avatar', $ids['avatar'] );
		update_option( 'widget_block', [ 2 => [ 'content' => '<!-- wp:image {"id":' . $ids['widget'] . '} /-->' ] ] );
		update_option( 'wpseo_social', [ 'og_default_image_id' => $ids['seo'] ] );
		set_theme_mod( 'background_image', $this->url( '2026/01/background.jpg' ) );
		update_option( 'some_plugin', [ 'html' => $this->url( '2026/01/unknown.jpg' ) ] );
		update_option( 'filebird_backup_2026_11_26', [ [ 'attachment' => $ids['backup'] ] ] );
		update_option( 'woocommerce_gateway_order', [ 'bacs' => $ids['order'] ] );
		set_transient( 'cached', $this->url( '2026/01/transient.jpg' ) );

		$this->assertSame( 'used', $this->status(), 'Term image' );
		$report = $this->report();
		foreach ( [ 'description', 'avatar', 'widget', 'seo', 'background' ] as $name ) {
			$this->assertSame( 'used', $report->status( $ids[ $name ] ), $name );
		}
		$this->assertSame( 'possible', $report->status( $ids['unknown'] ) );
		foreach ( [ 'transient', 'backup', 'order' ] as $name ) {
			$this->assertSame( 'unused', $report->status( $ids[ $name ] ), $name );
		}
	}

	/**
	 * Uploads written into theme files.
	 *
	 * @return void
	 */
	public function test_theme_files() {
		$ignored = $this->attachment( '2026/01/ignored.jpg' );
		$folder  = get_temp_dir() . 'mm-theme-' . wp_generate_password( 8, false );
		wp_mkdir_p( $folder . '/node_modules' );
		// phpcs:disable WordPress.WP.AlternativeFunctions
		file_put_contents( $folder . '/hero.php', '<?php echo "/wp-content/uploads/2026/01/photo.jpg";' );
		file_put_contents( $folder . '/node_modules/a.js', '"/wp-content/uploads/2026/01/ignored.jpg"' );
		add_filter(
			'media_manager_usage_code_folders',
			static function () use ( $folder ) {
				return [ $folder ];
			}
		);

		$this->assertSame( 'used', $this->status() );
		$this->assertSame( 'unused', $this->report()->status( $ignored ) );

		unlink( $folder . '/hero.php' );
		unlink( $folder . '/node_modules/a.js' );
		rmdir( $folder . '/node_modules' );
		rmdir( $folder );
		// phpcs:enable
	}

	/**
	 * A mention in a table the plugin doesn't know is a possible use.
	 *
	 * @return void
	 */
	public function test_other_tables() {
		self::factory()->comment->create( [ 'comment_content' => $this->url( '2026/01/photo.jpg' ) ] );

		$this->assertSame( 'possible', $this->status() );
	}

	/**
	 * Uses reported by the existing filter and by custom sources count.
	 *
	 * @return void
	 */
	public function test_extension_points() {
		$custom = $this->attachment( '2026/01/custom.jpg' );

		add_filter(
			'media_manager_attachment_usage',
			function ( $uses, $id ) {
				return $id === $this->id ? [ [ 'type' => 'builder', 'label' => 'Page builder' ] ] : $uses; // phpcs:ignore WordPress.Arrays
			},
			10,
			2
		);
		add_filter(
			'media_manager_usage_sources',
			static function ( $sources ) use ( $custom ) {
				$sources['acme'] = new class( $custom ) implements Source {
					/**
					 * Attachment ID.
					 *
					 * @var int
					 */
					private int $id;

					/**
					 * Constructor.
					 *
					 * @param int $id Attachment ID.
					 */
					public function __construct( int $id ) {
						$this->id = $id;
					}

					/**
					 * Read.
					 *
					 * @param array               $cursor    Cursor.
					 * @param ReferenceExtractor  $extractor Extractor.
					 * @param ReferenceCollection $found     Collection.
					 * @return array|null
					 */
					public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
						// Two batches, to check the cursor comes back.
						if ( ! $cursor ) {
							return [ 'page' => 2 ];
						}
						$found->add( [ $this->id => ReferenceCollection::USED ], 'acme', 'acme', 0, 'Acme' );
						return null;
					}
				};
				return $sources;
			}
		);

		$this->assertSame( 'used', $this->status() );
		$this->assertSame( 'used', $this->report()->status( $custom ) );
	}

	/**
	 * Keep, private and protected folders, subfolders included.
	 *
	 * @return void
	 */
	public function test_protection() {
		$private   = self::factory()->term->create( [ 'taxonomy' => FolderTaxonomy::NAME ] );
		$inside    = self::factory()->term->create(
			[
				'taxonomy' => FolderTaxonomy::NAME,
				'parent'   => $private,
			]
		);
		$protected = self::factory()->term->create( [ 'taxonomy' => FolderTaxonomy::NAME ] );
		$ordinary  = self::factory()->term->create( [ 'taxonomy' => FolderTaxonomy::NAME ] );
		update_term_meta( $private, FolderPolicy::META_IS_PRIVATE, 1 );
		update_term_meta( $protected, Protection::META_FOLDER, 1 );
		update_term_meta( $ordinary, FolderPolicy::META_IS_PRIVATE, 0 );

		$expected = [];
		foreach ( [ $private, $inside, $protected ] as $folder ) {
			$id = $this->attachment( "2026/01/folder-{$folder}.jpg" );
			wp_set_object_terms( $id, [ $folder ], FolderTaxonomy::NAME );
			$expected[ $id ] = 'protected';
		}
		$plain = $this->attachment( '2026/01/plain.jpg' );
		wp_set_object_terms( $plain, [ $ordinary ], FolderTaxonomy::NAME );
		$expected[ $plain ] = 'unused';
		update_post_meta( $this->id, Protection::META_KEEP, 1 );
		$expected[ $this->id ] = 'protected';

		$this->scan();
		$report = $this->report();
		foreach ( $expected as $id => $status ) {
			$this->assertSame( $status, $report->status( $id ) );
		}
	}

	/**
	 * Files added after the scan aren't called unused.
	 *
	 * @return void
	 */
	public function test_new_uploads_are_unchecked() {
		$this->scan();
		$new = $this->attachment( '2026/01/new.jpg' );

		$this->assertSame( 'unchecked', $this->report()->status( $new ) );
		$this->assertSame( 'unused', $this->report()->status( $this->id ) );
	}

	/**
	 * A failed scan keeps the previous results.
	 *
	 * @return void
	 */
	public function test_failed_scan_keeps_results() {
		$page = $this->page( "<img class='wp-image-{$this->id}'>" );
		$this->assertSame( 'used', $this->status() );
		$before = ( new UsageStore() )->results();
		wp_delete_post( $page, true );

		// Break one query part-way through, as a lost connection would.
		$break = static function ( $query ) {
			return false !== strpos( $query, 'option_name NOT LIKE' ) ? 'SELECT broken' : $query;
		};
		add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );
		$scan = $this->scan();
		$GLOBALS['wpdb']->suppress_errors( false );
		remove_filter( 'query', $break );

		$this->assertWPError( $scan );
		$this->assertSame( $before, ( new UsageStore() )->results() );
		$this->assertSame( 'used', $this->report()->status( $this->id ), 'Still the old result.' );
		$this->assertSame( 'unused', $this->status(), 'The next scan works.' );
	}

	/**
	 * Only one scan runs at a time, and an abandoned one doesn't block for good.
	 *
	 * @return void
	 */
	public function test_one_scan_at_a_time() {
		$store = new UsageStore();
		$first = ( new Scanner() )->start();
		$this->assertSame( 'running', $first['status'] );
		$this->assertWPError( ( new Scanner() )->start() );

		$first['updated'] = time() - HOUR_IN_SECONDS;
		$store->save_scan( $first );
		$second = ( new Scanner() )->start();
		$this->assertIsArray( $second );
		$this->assertGreaterThan( $first['id'], $second['id'] );
	}

	/**
	 * The shared library's files are used on other sites, so it refuses to scan.
	 *
	 * @return void
	 */
	public function test_library_site_refuses() {
		NetworkLibrary::update_library_id( get_current_blog_id() );
		$scan = ( new Scanner() )->start();
		NetworkLibrary::update_library_id( 0 );

		$this->assertWPError( $scan );
		$this->assertSame( 'media_manager_library_site', $scan->get_error_code() );
	}

	/**
	 * Another site in the network has its own files, paths and results.
	 *
	 * @return void
	 */
	public function test_other_network_site() {
		$this->page( '<img src="/wp-content/uploads/2026/01/theirs.jpg">' );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );

		$used   = $this->attachment( '2026/01/ours.jpg' );
		$unused = $this->attachment( '2026/01/theirs.jpg' );
		$this->page( '<img src="/wp-content/uploads/sites/' . $site . '/2026/01/ours.jpg"><img src="/wp-content/uploads/2026/01/theirs.jpg">' );

		$this->assertSame( 'used', $this->status( $used ) );
		$this->assertSame( 'unused', $this->report()->status( $unused ) );
		restore_current_blog();

		$this->assertNull( ( new UsageStore() )->results(), 'The main site has not been scanned.' );
	}

	/**
	 * The report describes each file.
	 *
	 * @return void
	 */
	public function test_report_files() {
		$page = $this->page( '' );
		$pdf  = $this->attachment(
			'2026/01/plan.pdf',
			[
				'filesize' => 1000,
				'sizes'    => [
					'medium' => [
						'file'     => 'plan-pdf-212x300.jpg',
						'filesize' => 200,
					],
				],
			],
			[ 'post_parent' => $page ]
		);
		$this->scan();

		$files = array_column( iterator_to_array( $this->report()->files(), false ), null, 'id' );
		$this->assertSame( 'image', $files[ $this->id ]['kind'] );
		$this->assertSame( 'document', $files[ $pdf ]['kind'] );
		$this->assertSame( 1200, $files[ $pdf ]['size'] );
		$this->assertSame( $page, $files[ $pdf ]['uploaded_to'] );
		$this->assertFalse( $files[ $pdf ]['in_revisions'] );
		$this->assertSame( 'media', MediaReport::kind( 'video/mp4' ) );
	}

	/**
	 * Attachments sharing a file, as translation plugins create, share a status.
	 *
	 * @return void
	 */
	public function test_copies_share_a_status() {
		$welsh = $this->attachment( '2026/01/photo.jpg' );
		$other = $this->attachment( '2026/01/other.jpg' );
		$this->assertSame( 'unused', $this->status() );
		$this->assertSame( 'unused', $this->status( $welsh ) );

		$page = $this->page( "<!-- wp:image {\"id\":{$welsh}} /-->" );
		$this->assertSame( 'used', $this->status() );
		$this->assertSame( 'used', $this->status( $welsh ) );
		$this->assertSame( 'unused', $this->status( $other ) );

		// The delete warning says so too.
		$uses = ( new AttachmentUsage() )->find_many( [ $this->id, $other ] );
		$this->assertSame( [ $page ], array_column( $uses[ $this->id ], 'post_id' ) );
		$this->assertSame( [], $uses[ $other ] );

		wp_delete_post( $page, true );
		update_post_meta( $welsh, Protection::META_KEEP, 1 );
		$this->assertSame( 'protected', $this->status() );

		$files = array_column( iterator_to_array( $this->report()->files(), false ), 'copies', 'id' );
		$this->assertSame( [ $welsh ], $files[ $this->id ] );
		$this->assertSame( [], $files[ $other ] );
	}

	/**
	 * A translation with its own file may be shown in place of the one in use.
	 *
	 * @dataProvider translation_plugins
	 *
	 * @param string $plugin Plugin.
	 * @return void
	 */
	public function test_translations_of_used_files( string $plugin ) {
		global $wpdb;

		$welsh = $this->attachment( '2026/01/llun.jpg' );

		if ( 'wpml' === $plugin ) {
			// phpcs:disable WordPress.DB -- WPML's own table.
			$wpdb->query( "INSERT INTO {$wpdb->prefix}icl_translations VALUES (7, {$this->id}, 'post_attachment', 'en'), (7, {$welsh}, 'post_attachment', 'cy'), (8, 1, 'post_page', 'en')" );
		} else {
			$wpdb->insert(
				$wpdb->term_taxonomy,
				[
					'term_id'     => 999999,
					'taxonomy'    => 'post_translations',
					'description' => maybe_serialize(
						[
							'en' => $this->id,
							'cy' => $welsh,
						]
					),
				]
			);
			// phpcs:enable
		}

		$this->assertSame( 'unused', $this->status( $welsh ) );

		$this->page( "<!-- wp:image {\"id\":{$this->id}} /-->" );
		$this->assertSame( 'used', $this->status() );
		$this->assertSame( 'possible', $this->status( $welsh ) );

		$files = array_column( iterator_to_array( $this->report()->files(), false ), 'used_translation', 'id' );
		$this->assertSame( $this->id, $files[ $welsh ] );
	}

	/**
	 * Supported translation plugins.
	 *
	 * @return array<string, string[]>
	 */
	public function translation_plugins(): array {
		return [
			'WPML'     => [ 'wpml' ],
			'Polylang' => [ 'polylang' ],
		];
	}
}
