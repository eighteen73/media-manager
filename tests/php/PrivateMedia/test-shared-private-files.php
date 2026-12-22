<?php
/**
 * Private media on sites where library entries share files, as WPML and Polylang create.
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Admin\Settings;
use Eighteen73\MediaManager\Folders\FolderRepository;
use Eighteen73\MediaManager\Folders\FolderService;
use Eighteen73\MediaManager\Install\Installer;
use Eighteen73\MediaManager\PrivateMedia\TransitionService;

/**
 * Tests files that several attachments point at.
 */
class Test_Shared_Private_Files extends WP_UnitTestCase {

	/**
	 * Private storage.
	 *
	 * @var string
	 */
	private $private_root;

	/**
	 * Service under test.
	 *
	 * @var TransitionService
	 */
	private $transitions;

	/**
	 * Private folder ID.
	 *
	 * @var int
	 */
	private $vault;

	/**
	 * Files made in uploads.
	 *
	 * @var string[]
	 */
	private $made = [];

	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		Installer::activate();
		do_action( 'init' );

		$this->private_root = trailingslashit( sys_get_temp_dir() ) . 'mm-shared-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->private_root );
		update_option( Settings::OPTION, array_merge( Settings::defaults(), [ 'private_storage_path' => $this->private_root ] ), false );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$this->transitions = new TransitionService();
		$this->vault       = $this->folder( 'Vault', true );

		add_filter( 'wp_delete_file', [ $this, 'refuse_shared_files' ] );
	}

	/**
	 * Teardown.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'wp_delete_file', [ $this, 'refuse_shared_files' ] );
		foreach ( $this->made as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		if ( is_dir( $this->public_path( 'locked' ) ) ) {
			rmdir( $this->public_path( 'locked' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		if ( is_dir( $this->private_root ) ) {
			$this->rmdir( $this->private_root );
			$this->delete_folders( $this->private_root );
		}
		parent::tear_down();
	}

	/**
	 * What WPML and Polylang do: refuse while any attachment points at the file or the image it was resized from.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public function refuse_shared_files( $path ) {
		global $wpdb;

		$name = preg_replace( '/-\d+x\d+(\.\w+)$/', '$1', wp_basename( $path ) );

		return $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s", '%' . $wpdb->esc_like( $name ) ) ) ? '' : $path;
	}

	/**
	 * Every copy leaves uploads, and every language's entry becomes private.
	 *
	 * @return void
	 */
	public function test_enter_private_moves_the_file_for_every_language() {
		list( $english, $welsh ) = $this->translated( 'enter.jpg' );
		$this->put( 'enter-150x150.jpg.webp' );

		$this->assertTrue( $this->transitions->enter_private( $english, $this->vault ) );

		foreach ( [ 'enter.jpg', 'enter-150x150.jpg', 'enter-150x150.jpg.webp' ] as $file ) {
			$this->assertFileDoesNotExist( $this->public_path( $file ) );
			$this->assertFileExists( $this->private_path( $file ) );
		}
		foreach ( [ $english, $welsh ] as $id ) {
			$this->assertTrue( $this->transitions->is_private( $id ) );
			$this->assertSame( [ $this->vault ], $this->folders( $id ) );
			$this->assertStringContainsString( $this->transitions->token( $id ), wp_get_attachment_url( $id ) );
			$this->assertFileExists( get_attached_file( $id ) );
		}
		$this->assertNotSame( $this->transitions->token( $english ), $this->transitions->token( $welsh ) );
	}

	/**
	 * Leaving works too, for every language.
	 *
	 * @return void
	 */
	public function test_leave_private_moves_the_file_back_for_every_language() {
		list( $english, $welsh ) = $this->translated( 'leave.jpg' );
		$public                  = $this->folder( 'Public', false );

		$this->assertTrue( $this->transitions->enter_private( $english, $this->vault ) );
		$this->assertTrue( $this->transitions->leave_private( $welsh, [ $public ] ) );

		foreach ( [ 'leave.jpg', 'leave-150x150.jpg' ] as $file ) {
			$this->assertFileExists( $this->public_path( $file ) );
			$this->assertFileDoesNotExist( $this->private_path( $file ) );
		}
		foreach ( [ $english, $welsh ] as $id ) {
			$this->assertFalse( $this->transitions->is_private( $id ) );
			$this->assertSame( [ $public ], $this->folders( $id ) );
		}
	}

	/**
	 * Languages can't end up in private folders with different access.
	 *
	 * @return void
	 */
	public function test_moving_between_private_folders_moves_every_language() {
		list( $english, $welsh ) = $this->translated( 'between.jpg' );
		$stricter                = $this->folder( 'Stricter', true );

		$this->transitions->enter_private( $english, $this->vault );
		$this->assertTrue( $this->transitions->enter_private( $english, $stricter ) );

		$this->assertSame( [ $stricter ], $this->folders( $welsh ) );
	}

	/**
	 * Nothing is marked private if its public file can't be removed.
	 *
	 * @return void
	 */
	public function test_enter_private_is_undone_when_a_public_file_stays() {
		if ( function_exists( 'posix_getuid' ) && 0 === posix_getuid() ) {
			$this->markTestSkipped( 'Root ignores folder permissions.' );
		}

		$folder = $this->public_path( 'locked' );
		wp_mkdir_p( $folder );
		list( $english, $welsh ) = $this->translated( 'locked/stuck.jpg' );
		chmod( $folder, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		$result = $this->transitions->enter_private( $english, $this->vault );
		chmod( $folder, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		$this->assertWPError( $result );
		$this->assertSame( 'media_manager_public_delete_failed', $result->get_error_code() );
		$this->assertFalse( $this->transitions->is_private( $english ) );
		$this->assertFalse( $this->transitions->is_private( $welsh ) );
		$this->assertFileExists( $this->public_path( 'locked/stuck.jpg' ) );
		$this->assertFileDoesNotExist( $this->private_path( 'locked/stuck.jpg' ) );
		$this->assertTrue( $this->transitions->enter_private( $english, $this->vault ), 'It can be tried again.' );
	}

	/**
	 * Files that an earlier version left public are cleaned up when the folder is next saved.
	 *
	 * @return void
	 */
	public function test_public_copies_left_by_an_earlier_version_are_removed() {
		list( $english, $welsh ) = $this->translated( 'left.jpg' );
		$this->link_as_translations( $english, $welsh );
		foreach ( [ 'left.jpg', 'left-150x150.jpg' ] as $file ) {
			copy( $this->public_path( $file ), $this->private_path( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		}
		update_post_meta( $english, TransitionService::META_IS_PRIVATE, 1 );
		( new FolderRepository() )->set_attachment_folders( $english, [ $this->vault ] );

		$this->assertTrue( $this->transitions->sync_folder_privacy( $this->vault, true ) );

		$this->assertFileDoesNotExist( $this->public_path( 'left.jpg' ) );
		$this->assertFileDoesNotExist( $this->public_path( 'left-150x150.jpg' ) );
		$this->assertTrue( $this->transitions->is_private( $welsh ) );
		$this->assertSame( [ $this->vault ], $this->folders( $welsh ) );
	}

	/**
	 * A different public file that happens to have a private file's path is left alone.
	 *
	 * @return void
	 */
	public function test_unrelated_file_with_the_same_path_is_left_alone() {
		$private = $this->attachment( 'clash.jpg' );
		$this->assertTrue( $this->transitions->enter_private( $private, $this->vault ) );
		$secret = file_get_contents( $this->private_path( 'clash.jpg' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$public = $this->attachment( 'clash.jpg', 'something else' );

		$this->assertTrue( $this->transitions->sync_folder_privacy( $this->vault, true ) );
		$this->assertFalse( $this->transitions->is_private( $public ) );
		$this->assertFileExists( $this->public_path( 'clash.jpg' ) );

		$this->assertWPError( $this->transitions->enter_private( $public, $this->vault ), 'It would overwrite the private file.' );
		$this->assertWPError( $this->transitions->leave_private( $private, [] ), 'It would overwrite the public file.' );
		$this->assertStringEqualsFile( $this->private_path( 'clash.jpg' ), $secret );
		$this->assertStringEqualsFile( $this->public_path( 'clash.jpg' ), 'something else' );
	}

	/**
	 * A resized copy that's also a public library entry of its own stays public.
	 *
	 * @return void
	 */
	public function test_file_needed_by_another_public_entry_stays() {
		list( $english ) = $this->translated( 'big.jpg' );
		$small           = $this->attachment( 'big-150x150.jpg' );

		$this->assertTrue( $this->transitions->enter_private( $english, $this->vault ) );
		$this->assertFileExists( $this->public_path( 'big-150x150.jpg' ) );
		$this->assertFileExists( $this->private_path( 'big-150x150.jpg' ) );

		$this->assertTrue( $this->transitions->enter_private( $small, $this->vault ) );
		$this->assertFileDoesNotExist( $this->public_path( 'big-150x150.jpg' ) );
	}

	/**
	 * An entry added for another language once the file is private is private as well.
	 *
	 * @return void
	 */
	public function test_language_added_later_is_private() {
		$english = $this->attachment( 'later.jpg' );
		$this->assertTrue( $this->transitions->enter_private( $english, $this->vault ) );

		$welsh = self::factory()->attachment->create_object( [ 'post_mime_type' => 'image/jpeg' ] );
		update_attached_file( $welsh, get_attached_file( $english, true ) );

		$this->assertTrue( $this->transitions->is_private( $welsh ) );
		$this->assertSame( [ $this->vault ], $this->folders( $welsh ) );
	}

	/**
	 * Entries added before a direct private upload is marked are marked with it.
	 *
	 * @return void
	 */
	public function test_private_upload_marks_every_language() {
		$this->put_private( 'direct.jpg' );
		$english = self::factory()->attachment->create_object( [ 'post_mime_type' => 'image/jpeg' ] );
		$welsh   = self::factory()->attachment->create_object( [ 'post_mime_type' => 'image/jpeg' ] );
		update_post_meta( $english, '_wp_attached_file', 'direct.jpg' );
		update_post_meta( $welsh, '_wp_attached_file', 'direct.jpg' );

		$_REQUEST['media_manager_folder'] = (string) $this->vault;
		$this->assertTrue( $this->transitions->mark_uploaded_private( $english, $this->vault ) );
		unset( $_REQUEST['media_manager_folder'] );

		$this->assertTrue( $this->transitions->is_private( $welsh ) );
		$this->assertSame( [ $this->vault ], $this->folders( $welsh ) );
	}

	/**
	 * An upload to a private folder fails if it would end up public.
	 *
	 * @return void
	 */
	public function test_private_upload_is_refused_without_private_storage() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$upload = static function (): array {
			$temp = wp_tempnam( 'refused.txt' );
			file_put_contents( $temp, 'secret' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$file = [
				'name'     => 'refused.txt',
				'tmp_name' => $temp,
			];
			return wp_handle_sideload( $file, [ 'test_form' => false ] );
		};

		$_REQUEST['media_manager_folder'] = (string) $this->vault;
		$saved                            = $upload();
		$this->assertStringStartsWith( realpath( $this->private_root ), $saved['file'] );

		$blocked = $this->private_root . '/blocked';
		touch( $blocked ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		update_option( Settings::OPTION, array_merge( Settings::defaults(), [ 'private_storage_path' => $blocked ] ), false );
		$refused = $upload();
		unset( $_REQUEST['media_manager_folder'] );

		$this->assertStringContainsString( 'private storage', $refused['error'] );

		$other        = $upload();
		$this->made[] = $other['file'];
		$this->assertArrayNotHasKey( 'error', $other, 'Other uploads still work.' );
	}

	/**
	 * New uploads can't take a private file's path, nor private uploads a public one's.
	 *
	 * @return void
	 */
	public function test_uploads_avoid_names_used_on_the_other_side() {
		$this->put_private( 'taken.jpg' );
		$this->put_private( 'taken-1.jpg' );
		$this->put( 'open.jpg' );

		$this->assertSame( 'taken-2.jpg', wp_unique_filename( $this->public_path( '' ), 'taken.jpg' ) );
		$this->assertSame( 'open-1.jpg', wp_unique_filename( dirname( $this->private_path( 'x' ) ), 'open.jpg' ) );
		$this->assertSame( 'free.jpg', wp_unique_filename( $this->public_path( '' ), 'free.jpg' ) );
	}

	/**
	 * The assignments route won't move another language's entry that the user can't edit.
	 *
	 * @return void
	 */
	public function test_route_needs_permission_for_every_language() {
		list( $english, $welsh ) = $this->translated( 'route.jpg' );
		$refuse                  = static function ( $caps, $cap, $user, $args ) use ( $welsh ) {
			return 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $welsh ? [ 'do_not_allow' ] : $caps;
		};

		$request = new WP_REST_Request( 'POST', '/media-manager/v1/assignments' );
		$request->set_body_params(
			[
				'attachment_ids' => [ $english ],
				'folder_id'      => $this->vault,
				'mode'           => 'move',
				'confirm'        => true,
			]
		);

		add_filter( 'map_meta_cap', $refuse, 10, 4 );
		$this->assertSame( 409, rest_do_request( $request )->get_status() );
		remove_filter( 'map_meta_cap', $refuse, 10 );
		$this->assertFalse( $this->transitions->is_private( $english ) );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertTrue( $this->transitions->is_private( $welsh ) );
	}

	/**
	 * An image with a resized copy, and a second entry for the same file.
	 *
	 * @param string $file Path relative to uploads.
	 * @return int[]
	 */
	private function translated( string $file ): array {
		$small = str_replace( '.jpg', '-150x150.jpg', $file );
		$this->put( $small );
		$ids = [ $this->attachment( $file ), self::factory()->attachment->create_object( [ 'post_mime_type' => 'image/jpeg' ] ) ];
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_wp_attached_file', $file );
			update_post_meta( $id, '_wp_attachment_metadata', [ 'sizes' => [ 'thumbnail' => [ 'file' => wp_basename( $small ) ] ] ] );
		}

		return $ids;
	}

	/**
	 * Record two entries as translations, the way Polylang does.
	 *
	 * @param int $english First entry.
	 * @param int $welsh   Second entry.
	 * @return void
	 */
	private function link_as_translations( int $english, int $welsh ): void {
		register_taxonomy( 'post_translations', 'attachment' );
		wp_insert_term(
			'pll_' . $english,
			'post_translations',
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Polylang's format.
			[ 'description' => serialize( [ 'en' => $english, 'cy' => $welsh ] ) ]
		);
	}

	/**
	 * Create an attachment and its file.
	 *
	 * @param string $file     Path relative to uploads.
	 * @param string $contents Contents.
	 * @return int
	 */
	private function attachment( string $file, string $contents = '' ): int {
		$this->put( $file, $contents );
		$id = self::factory()->attachment->create_object( [ 'post_mime_type' => 'image/jpeg' ] );
		update_post_meta( $id, '_wp_attached_file', $file );

		return $id;
	}

	/**
	 * Create a folder.
	 *
	 * @param string $name    Name.
	 * @param bool   $private Whether it's private.
	 * @return int
	 */
	private function folder( string $name, bool $private ): int {
		return (int) ( new FolderService() )->create( $name . ' ' . wp_generate_password( 8, false ), 0, [ 'is_private' => $private ] )->term_id;
	}

	/**
	 * An attachment's folders.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	private function folders( int $id ): array {
		return array_map( 'intval', ( new FolderRepository() )->attachment_folder_ids( $id ) );
	}

	/**
	 * Create a file in uploads.
	 *
	 * @param string $file     Path relative to uploads.
	 * @param string $contents Contents.
	 * @return void
	 */
	private function put( string $file, string $contents = '' ): void {
		$this->made[] = $this->public_path( $file );
		file_put_contents( $this->public_path( $file ), '' === $contents ? "contents of $file" : $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Create a file in private storage.
	 *
	 * @param string $file Path.
	 * @return void
	 */
	private function put_private( string $file ): void {
		file_put_contents( $this->private_path( $file ), "contents of $file" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Path in uploads.
	 *
	 * @param string $file Path relative to uploads.
	 * @return string
	 */
	private function public_path( string $file ): string {
		return wp_get_upload_dir()['basedir'] . '/' . $file;
	}

	/**
	 * Path in private storage.
	 *
	 * @param string $file Path relative to uploads.
	 * @return string
	 */
	private function private_path( string $file ): string {
		$path = ( new Eighteen73\MediaManager\PrivateMedia\PrivateStorage() )->absolute_path( $file );
		wp_mkdir_p( dirname( $path ) );

		return $path;
	}
}
