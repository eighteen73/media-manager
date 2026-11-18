<?php
/**
 * Generated folders are only created for published content.
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Admin\Settings;
use Eighteen73\MediaManager\ContentFolders\ContentFolderRepository;
use Eighteen73\MediaManager\ContentFolders\ContentFolderService;
use Eighteen73\MediaManager\ContentFolders\PostLifecycle;
use Eighteen73\MediaManager\Folders\FolderRepository;
use Eighteen73\MediaManager\Folders\FolderTree;
use Eighteen73\MediaManager\Install\Installer;

/**
 * Drafts, private and pending posts don't get folders; existing ones are kept but marked inactive.
 */
class Test_Folder_Statuses extends WP_UnitTestCase {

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

		$this->user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $this->user_id );
		wp_set_current_user( $this->user_id );

		( new PostLifecycle() )->register();
	}

	/**
	 * Create a page.
	 *
	 * @param string $status Post status.
	 * @param string $title  Title.
	 * @return int
	 */
	private function create_page( string $status, string $title = 'Hero block test' ): int {
		$args = [
			'post_type'   => 'page',
			'post_title'  => $title,
			'post_status' => $status,
			'post_author' => $this->user_id,
		];
		if ( 'future' === $status ) {
			$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		}

		return self::factory()->post->create( $args );
	}

	/**
	 * Create an attachment attached to a post.
	 *
	 * @param int $parent Parent post ID.
	 * @return int
	 */
	private function create_attachment( int $parent ): int {
		return self::factory()->attachment->create_object(
			[
				'file'           => 'upload-' . wp_generate_password( 6, false ) . '.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $parent,
				'post_author'    => $this->user_id,
			]
		);
	}

	/**
	 * Drafts, private and pending pages get no folder.
	 *
	 * @return void
	 */
	public function test_unpublished_pages_get_no_folder() {
		$service = new ContentFolderService();

		foreach ( [ 'draft', 'private', 'pending' ] as $status ) {
			$page = $this->create_page( $status );
			$this->assertSame( 0, $service->folder_id_for_post( $page ), "No folder for a {$status} page." );

			$result = $service->ensure_post_folder( $page );
			$this->assertWPError( $result );
			$this->assertSame( 'media_manager_post_not_published', $result->get_error_code() );
		}
	}

	/**
	 * Published and scheduled pages get a folder.
	 *
	 * @return void
	 */
	public function test_published_and_scheduled_pages_get_folders() {
		$service = new ContentFolderService();

		$this->assertGreaterThan( 0, $service->folder_id_for_post( $this->create_page( 'publish' ) ) );
		$this->assertGreaterThan( 0, $service->folder_id_for_post( $this->create_page( 'future' ) ) );
	}

	/**
	 * Publishing a draft creates its folder and files media uploaded to the draft.
	 *
	 * @return void
	 */
	public function test_publishing_draft_creates_folder_and_files_draft_uploads() {
		$repository = new FolderRepository();
		$page       = $this->create_page( 'draft' );

		$unfiled = $this->create_attachment( $page );
		$filed   = $this->create_attachment( $page );
		$other   = wp_insert_term( 'Manual', 'media_manager_folder' );
		$repository->set_attachment_folders( $filed, [ (int) $other['term_id'] ], false );

		wp_publish_post( $page );

		$folder_id = ( new ContentFolderService() )->folder_id_for_post( $page );
		$this->assertGreaterThan( 0, $folder_id );
		$this->assertSame( [ $folder_id ], $repository->attachment_folder_ids( $unfiled ) );
		$this->assertSame( [ (int) $other['term_id'] ], $repository->attachment_folder_ids( $filed ), 'Media already filed by a user stay put.' );
	}

	/**
	 * A published page moved back to draft or to the trash keeps its folder, marked inactive.
	 *
	 * @return void
	 */
	public function test_existing_folder_kept_but_inactive_when_unpublished() {
		$service = new ContentFolderService();
		$content = new ContentFolderRepository();
		$page    = $this->create_page( 'publish' );
		$folder  = $service->folder_id_for_post( $page );

		$this->assertFalse( $content->is_inactive( $folder ) );

		wp_update_post(
			[
				'ID'          => $page,
				'post_status' => 'draft',
			]
		);
		$this->assertSame( $folder, $service->folder_id_for_post( $page ) );
		$this->assertTrue( $content->is_inactive( $folder ) );

		wp_trash_post( $page );
		$this->assertTrue( $content->is_inactive( $folder ) );

		wp_untrash_post( $page );
		wp_publish_post( $page );
		$this->assertFalse( $content->is_inactive( $folder ) );
	}

	/**
	 * Orphaned folders aren't also reported as inactive.
	 *
	 * @return void
	 */
	public function test_orphaned_folder_is_not_inactive() {
		$service = new ContentFolderService();
		$page    = $this->create_page( 'publish' );
		$folder  = $service->folder_id_for_post( $page );
		wp_delete_post( $page, true );

		$content = new ContentFolderRepository();
		$this->assertTrue( $content->is_orphaned( $folder ) );
		$this->assertFalse( $content->is_inactive( $folder ) );
	}

	/**
	 * The folder tree tells the UI which folders are inactive.
	 *
	 * @return void
	 */
	public function test_tree_includes_inactive_flag() {
		$page   = $this->create_page( 'publish', 'Sections check' );
		$folder = ( new ContentFolderService() )->folder_id_for_post( $page );
		wp_update_post(
			[
				'ID'          => $page,
				'post_status' => 'private',
			]
		);

		$tree  = ( new FolderTree() )->get_tree( true, $this->user_id );
		$found = null;
		$walk  = static function ( array $nodes ) use ( &$walk, $folder, &$found ) {
			foreach ( $nodes as $node ) {
				if ( (int) $node['id'] === $folder ) {
					$found = $node;
				}
				$walk( $node['children'] ?? [] );
			}
		};
		$walk( $tree['folders'] );

		$this->assertIsArray( $found );
		$this->assertTrue( $found['is_inactive'] );
	}

	/**
	 * The statuses are filterable.
	 *
	 * @return void
	 */
	public function test_statuses_filter_allows_drafts() {
		add_filter(
			'media_manager_generated_folder_statuses',
			static fn ( array $statuses ): array => array_merge( $statuses, [ 'draft' ] )
		);

		$page = $this->create_page( 'draft' );

		$this->assertGreaterThan( 0, ( new ContentFolderService() )->folder_id_for_post( $page ) );
	}
}
