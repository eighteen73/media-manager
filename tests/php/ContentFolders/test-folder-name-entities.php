<?php
/**
 * Folder names containing HTML entities ("Delivery &amp; Returns").
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Admin\MediaLibrary;
use Eighteen73\MediaManager\Admin\Settings;
use Eighteen73\MediaManager\ContentFolders\ContentFolderRepository;
use Eighteen73\MediaManager\ContentFolders\ContentFolderService;
use Eighteen73\MediaManager\ContentFolders\PostLifecycle;
use Eighteen73\MediaManager\Folders\FolderName;
use Eighteen73\MediaManager\Folders\FolderRepository;
use Eighteen73\MediaManager\Folders\FolderZipService;
use Eighteen73\MediaManager\Install\Installer;

/**
 * Generated folder names compare and display the same whether "&" is stored as "&amp;" or not.
 */
class Test_Folder_Name_Entities extends WP_UnitTestCase {

	/**
	 * Title used throughout, as typed by an editor.
	 *
	 * @var string
	 */
	private const TITLE = 'Delivery & Returns';

	/**
	 * Admin user ID.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		Installer::activate();
		do_action( 'init' );

		$settings                            = Settings::get_settings();
		$settings['generated_media_folders'] = [ 'page' => true ];
		update_option( Settings::OPTION, $settings );

		// Not a super admin, so on multisite kses applies and the title is stored
		// as "Delivery &amp; Returns", as it was on the site where this was found.
		$this->user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->user_id );

		( new PostLifecycle() )->register();
	}

	/**
	 * Create a published page.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function create_page( string $title = self::TITLE ): int {
		return self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_status' => 'publish',
				'post_author' => $this->user_id,
			]
		);
	}

	/**
	 * Stored name of a post's generated folder.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function folder_name( int $post_id ): string {
		$folder_id = ( new ContentFolderService() )->folder_id_for_post( $post_id );
		$this->assertGreaterThan( 0, $folder_id );

		return (string) get_term( $folder_id )->name;
	}

	/**
	 * FolderName treats encoded and plain names as equal.
	 *
	 * @return void
	 */
	public function test_folder_name_helpers() {
		$this->assertTrue( FolderName::equals( 'Delivery &amp; Returns', 'Delivery & Returns' ) );
		$this->assertTrue( FolderName::equals( 'Terms &#038; Conditions', 'Terms & Conditions' ) );
		$this->assertFalse( FolderName::equals( 'Delivery &amp; Returns', 'Delivery and Returns' ) );
		$this->assertSame( 'Delivery & Returns', FolderName::plain( 'Delivery &amp; Returns' ) );
	}

	/**
	 * A page titled "Delivery & Returns" gets a folder that reads "Delivery & Returns".
	 *
	 * WordPress stores the term name encoded; that is left alone and the UI decodes it.
	 *
	 * @return void
	 */
	public function test_ampersand_title_gets_plain_folder_name() {
		$page = $this->create_page();

		$this->assertSame( 'Delivery &amp; Returns', get_post( $page )->post_title, 'Precondition: title stored encoded, as on the client site.' );
		$this->assertSame( 'Delivery &amp; Returns', $this->folder_name( $page ), 'Stored term name is unchanged WordPress behaviour.' );
		$this->assertSame( self::TITLE, FolderName::plain( $this->folder_name( $page ) ) );
		$this->assertStringNotContainsString( '(#', $this->folder_name( $page ) );
	}

	/**
	 * A raw "&" title (e.g. saved by a super admin or WP-CLI) gives the same folder name.
	 *
	 * @return void
	 */
	public function test_unencoded_title_matches_encoded_folder() {
		kses_remove_filters();
		$page = $this->create_page();
		kses_init_filters();

		$this->assertSame( self::TITLE, get_post( $page )->post_title );
		$this->assertTrue( FolderName::equals( $this->folder_name( $page ), self::TITLE ) );
	}

	/**
	 * A second live page with the same title gets "(#ID)", however each title is stored.
	 *
	 * @return void
	 */
	public function test_second_page_with_same_title_gets_id_suffix() {
		$first = $this->create_page();

		kses_remove_filters();
		$second = $this->create_page();
		kses_init_filters();

		$this->assertTrue( FolderName::equals( $this->folder_name( $first ), self::TITLE ) );
		$this->assertTrue(
			FolderName::equals( $this->folder_name( $second ), sprintf( '%s (#%d)', self::TITLE, $second ) )
		);
	}

	/**
	 * Re-saving the second page keeps its suffix rather than duplicating the first page's name.
	 *
	 * Before the fix, "&" vs "&amp;" made the name check miss the first folder and
	 * the rename produced two sibling folders both called "Delivery &amp; Returns".
	 *
	 * @return void
	 */
	public function test_resave_does_not_create_duplicate_sibling_names() {
		$first = $this->create_page();

		kses_remove_filters();
		$second = $this->create_page();
		wp_update_post(
			[
				'ID'           => $second,
				'post_content' => 'Updated',
			]
		);
		kses_init_filters();

		$this->assertTrue( FolderName::equals( $this->folder_name( $first ), self::TITLE ) );
		$this->assertTrue(
			FolderName::equals( $this->folder_name( $second ), sprintf( '%s (#%d)', self::TITLE, $second ) )
		);
	}

	/**
	 * An orphaned folder with the same name does not force "(#ID)" onto a live page.
	 *
	 * The orphan takes the suffix of its own (deleted) source post instead.
	 *
	 * @return void
	 */
	public function test_orphaned_folder_does_not_force_suffix() {
		$deleted   = $this->create_page();
		$orphan_id = ( new ContentFolderService() )->folder_id_for_post( $deleted );
		wp_delete_post( $deleted, true );

		$content = new ContentFolderRepository();
		$this->assertTrue( $content->is_orphaned( $orphan_id ) );

		$live = $this->create_page();

		$this->assertTrue( FolderName::equals( $this->folder_name( $live ), self::TITLE ) );
		$this->assertTrue(
			FolderName::equals( get_term( $orphan_id )->name, sprintf( '%s (#%d)', self::TITLE, $deleted ) )
		);
		$this->assertTrue( $content->is_orphaned( $orphan_id ), 'Orphan stays orphaned.' );
	}

	/**
	 * Renaming the orphan does not touch its media.
	 *
	 * @return void
	 */
	public function test_orphan_rename_keeps_media() {
		$deleted   = $this->create_page();
		$orphan_id = ( new ContentFolderService() )->folder_id_for_post( $deleted );

		$attachment = self::factory()->attachment->create_object(
			[
				'file'           => 'returns.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Returns',
				'post_author'    => $this->user_id,
			]
		);
		( new FolderRepository() )->set_attachment_folders( $attachment, [ $orphan_id ], false );
		wp_delete_post( $deleted, true );

		$this->create_page();

		$this->assertSame( [ $orphan_id ], ( new FolderRepository() )->attachment_folder_ids( $attachment ) );
	}

	/**
	 * A site already in the reported state is fixed the next time the live page is saved.
	 *
	 * Reported state: orphan "Delivery &amp; Returns", live folder "Delivery &amp; Returns (#9)".
	 *
	 * @return void
	 */
	public function test_existing_suffixed_folder_is_renamed_on_next_save() {
		$deleted   = $this->create_page();
		$orphan_id = ( new ContentFolderService() )->folder_id_for_post( $deleted );
		wp_delete_post( $deleted, true );

		$live      = $this->create_page();
		$folder_id = ( new ContentFolderService() )->folder_id_for_post( $live );

		// Recreate the pre-fix state.
		wp_update_term( $orphan_id, 'media_manager_folder', [ 'name' => self::TITLE ] );
		wp_update_term( $folder_id, 'media_manager_folder', [ 'name' => sprintf( '%s (#%d)', self::TITLE, $live ) ] );

		wp_update_post(
			[
				'ID'           => $live,
				'post_content' => 'Updated',
			]
		);

		$this->assertTrue( FolderName::equals( get_term( $folder_id )->name, self::TITLE ) );
		$this->assertTrue(
			FolderName::equals( get_term( $orphan_id )->name, sprintf( '%s (#%d)', self::TITLE, $deleted ) )
		);
	}

	/**
	 * A manually created folder with the same name still counts as taken.
	 *
	 * @return void
	 */
	public function test_manual_sibling_still_forces_suffix() {
		$service = new ContentFolderService();
		$root    = $service->ensure_system_root( 'page' );
		$this->assertNotWPError( $root );
		wp_insert_term( self::TITLE, 'media_manager_folder', [ 'parent' => (int) $root->term_id ] );

		$page = $this->create_page();

		$this->assertTrue(
			FolderName::equals( $this->folder_name( $page ), sprintf( '%s (#%d)', self::TITLE, $page ) )
		);
	}

	/**
	 * Zip download file names don't contain "amp".
	 *
	 * @return void
	 */
	public function test_zip_filename_decodes_entities() {
		$zip = new FolderZipService();

		$this->assertSame( 'Delivery-Returns.zip', $zip->archive_filename( 'Delivery &amp; Returns', 5 ) );
	}

	/**
	 * The list-view folder filter prints the name escaped exactly once.
	 *
	 * @return void
	 */
	public function test_list_view_filter_escapes_name_once() {
		$page = $this->create_page();
		$this->folder_name( $page );

		add_filter(
			'media_manager_folder_ui',
			static function ( array $ui ): array {
				$ui['show_list_view'] = true;
				return $ui;
			}
		);
		grant_super_admin( $this->user_id );

		ob_start();
		( new MediaLibrary() )->render_list_filter( 'attachment', 'bar' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '>— Delivery &amp; Returns</option>', $html );
		$this->assertStringNotContainsString( '&amp;amp;', $html );
	}
}
