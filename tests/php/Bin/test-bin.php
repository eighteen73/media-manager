<?php
/**
 * Media bin tests, with real files.
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Admin\Settings;
use Eighteen73\MediaManager\Bin\Bin;
use Eighteen73\MediaManager\Bin\BinStorage;
use Eighteen73\MediaManager\Folders\FolderRepository;
use Eighteen73\MediaManager\Folders\FolderService;
use Eighteen73\MediaManager\Folders\FolderTree;
use Eighteen73\MediaManager\Install\Installer;
use Eighteen73\MediaManager\PrivateMedia\PrivateStorage;
use Eighteen73\MediaManager\PrivateMedia\StorageConfig;
use Eighteen73\MediaManager\PrivateMedia\TransitionService;
use Eighteen73\MediaManager\Usage\Protection;
use Eighteen73\MediaManager\Usage\Source;

/**
 * Tests binning, restoring and permanently deleting media.
 */
class Test_Bin extends WP_UnitTestCase {

	/**
	 * Temporary folder holding private storage.
	 *
	 * @var string
	 */
	private $temp;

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
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$this->temp = trailingslashit( get_temp_dir() ) . 'mm-bin-' . wp_generate_password( 8, false );
		$this->use_storage( $this->temp . '/private' );
	}

	/**
	 * Teardown.
	 *
	 * @return void
	 */
	public function tear_down() {
		$this->remove_added_uploads();
		$this->rmdir( $this->temp );
		$this->delete_folders( $this->temp );
		parent::tear_down();
	}

	/**
	 * Choose the private storage folder.
	 *
	 * @param string $path Path.
	 * @return void
	 */
	private function use_storage( string $path ): void {
		wp_mkdir_p( $path );
		update_option( Settings::OPTION, array_merge( Settings::defaults(), [ 'private_storage_path' => $path ] ), false );
	}

	/**
	 * Path in uploads.
	 *
	 * @param string $file Relative path.
	 * @return string
	 */
	private function uploads( string $file ): string {
		return wp_get_upload_dir()['basedir'] . '/' . $file;
	}

	/**
	 * Path in the bin.
	 *
	 * @param string $file Relative path.
	 * @return string
	 */
	private function bin( string $file ): string {
		return ( new PrivateStorage() )->site_root() . '/media-manager-bin/' . $file;
	}

	/**
	 * Write a file.
	 *
	 * @param string $path     Absolute path.
	 * @param string $contents Contents.
	 * @return void
	 */
	private function write( string $path, string $contents ): void {
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $contents );
	}

	/**
	 * Create an image with a large original and two sizes.
	 *
	 * @param string $name Name without extension.
	 * @return int
	 */
	private function image( string $name = 'photo' ): int {
		$file = "2026/01/$name-scaled.jpg";
		$id   = self::factory()->attachment->create_object(
			[
				'file'           => $file,
				'post_title'     => $name,
				'post_mime_type' => 'image/jpeg',
			]
		);
		update_post_meta(
			$id,
			'_wp_attachment_metadata',
			[
				'file'           => $file,
				'original_image' => "$name.jpg",
				'sizes'          => [
					'medium'    => [ 'file' => "$name-300x200.jpg" ],
					'thumbnail' => [ 'file' => "$name-150x150.jpg" ],
				],
			]
		);
		foreach ( $this->files( $name ) as $path ) {
			$this->write( $this->uploads( $path ), "contents of $path" );
		}

		return $id;
	}

	/**
	 * Files image() creates, one of which WordPress has no record of.
	 *
	 * @param string $name Name without extension.
	 * @return string[]
	 */
	private function files( string $name = 'photo' ): array {
		return [ "2026/01/$name-scaled.jpg", "2026/01/$name.jpg", "2026/01/$name-300x200.jpg", "2026/01/$name-150x150.jpg", "2026/01/$name-300x200.jpg.webp" ];
	}

	/**
	 * Assert that files are in uploads, unchanged, and not in the bin.
	 *
	 * @param string $name Name without extension.
	 * @return void
	 */
	private function assert_in_uploads( string $name = 'photo' ): void {
		foreach ( $this->files( $name ) as $file ) {
			$this->assertFileExists( $this->uploads( $file ) );
			$this->assertSame( "contents of $file", file_get_contents( $this->uploads( $file ) ) );
			$this->assertFileDoesNotExist( $this->bin( $file ) );
		}
	}

	/**
	 * Assert that files are in the bin, unchanged, and not in uploads.
	 *
	 * @param string $name Name without extension.
	 * @return void
	 */
	private function assert_in_bin( string $name = 'photo' ): void {
		foreach ( $this->files( $name ) as $file ) {
			$this->assertFileDoesNotExist( $this->uploads( $file ) );
			$this->assertSame( "contents of $file", file_get_contents( $this->bin( $file ) ) );
		}
	}

	/**
	 * Mention an image in a page.
	 *
	 * @param int $id Attachment ID.
	 * @return int Page ID.
	 */
	private function use_in_page( int $id ): int {
		return self::factory()->post->create( [ 'post_content' => '<!-- wp:image {"id":' . $id . '} --><!-- /wp:image -->' ] );
	}

	/**
	 * Bin an image and check that it worked.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	private function put( int $id ): void {
		$this->assertSame(
			[
				'done'    => [ $id ],
				'refused' => [],
				'left'    => [],
			],
			( new Bin() )->put( [ $id ] )
		);
	}

	/**
	 * Every file moves, the image leaves the library, and restoring undoes all of it.
	 *
	 * @return void
	 */
	public function test_bins_and_restores_every_file() {
		$id      = $this->image();
		$service = new FolderService();
		$folder  = $service->create( 'Team' );
		( new FolderRepository() )->set_attachment_folders( $id, [ $folder->term_id ?? $folder['id'] ] );
		$meta = get_post_meta( $id );
		$post = get_post( $id, ARRAY_A );

		$this->put( $id );
		$this->assert_in_bin();
		$this->assertTrue( Bin::has( $id ) );
		$this->assertSame( 1, Bin::count() );
		foreach ( [ 'inherit', 'any', [ 'inherit', 'private', 'trash' ] ] as $status ) {
			$found = get_posts(
				[
					'post_type'   => 'attachment',
					'post_status' => $status,
					'fields'      => 'ids',
				]
			);
			$this->assertSame( [], $found );
		}

		$entry = iterator_to_array( ( new Bin() )->entries(), false )[0];
		$this->assertSame( $id, $entry['id'] );
		$this->assertSame( get_current_user_id(), $entry['user'] );
		$this->assertSame( strlen( 'contents of ' . implode( 'contents of ', $this->files() ) ), $entry['size'] );

		$this->assertSame( [ $id ], ( new Bin() )->restore( [ $id ] )['done'] );
		$this->assert_in_uploads();
		$this->assertSame( $meta, get_post_meta( $id ) );
		$this->assertSame( $post, get_post( $id, ARRAY_A ) );
		$this->assertSame( 0, Bin::count() );
		$this->assertDirectoryDoesNotExist( $this->bin( '2026' ) );
	}

	/**
	 * The site is checked live, whatever the last scan said.
	 *
	 * @return void
	 */
	public function test_refuses_files_that_may_be_needed() {
		$used = $this->image( 'used' );
		$this->use_in_page( $used );
		$kept = $this->image( 'kept' );
		( new Protection() )->keep( [ $kept ], true );
		$reported = $this->image( 'reported' );
		add_filter(
			'media_manager_attachment_usage',
			static function ( $uses, $id ) use ( $reported ) {
				return $id === $reported ? [ [ 'type' => 'other' ] ] : $uses;
			},
			10,
			2
		);
		$unused = $this->image( 'unused' );
		$post   = self::factory()->post->create();

		$result = ( new Bin() )->put( [ $used, $kept, $reported, $unused, $post, 999999 ] );

		$this->assertSame( [ $unused ], $result['done'] );
		$this->assertSame( [ $used, $kept, $reported, $post, 999999 ], array_keys( $result['refused'] ) );
		$this->assertStringContainsString( 'in use', $result['refused'][ $used ] );
		$this->assertStringContainsString( 'keep', $result['refused'][ $kept ] );
		$this->assert_in_uploads( 'used' );
		$this->assert_in_uploads( 'kept' );
		$this->assert_in_uploads( 'reported' );
		$this->assertSame( 'publish', get_post_status( $post ) );
		$this->assertStringContainsString( 'already', ( new Bin() )->put( [ $unused ] )['refused'][ $unused ] );
	}

	/**
	 * If any part of the site can't be read, nothing moves.
	 *
	 * @return void
	 */
	public function test_changes_nothing_when_the_check_fails() {
		$id     = $this->image();
		$broken = $this->createMock( Source::class );
		$broken->method( 'read' )->willThrowException( new RuntimeException( 'table is locked' ) );
		add_filter( 'media_manager_usage_sources', fn( $sources ) => $sources + [ 'broken' => $broken ] );

		$result = ( new Bin() )->put( [ $id ] );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'table is locked', $result->get_error_message() );
		$this->assert_in_uploads();

		remove_all_filters( 'media_manager_usage_sources' );
		$this->put( $id );
		add_filter( 'media_manager_usage_sources', fn( $sources ) => $sources + [ 'broken' => $broken ] );
		$this->assertWPError( ( new Bin() )->delete( [ $id ] ) );
		$this->assert_in_bin();
	}

	/**
	 * Attachments sharing a file, e.g. one per language, are one item in the bin.
	 *
	 * @return void
	 */
	public function test_attachments_sharing_a_file_move_together() {
		$first  = $this->image();
		$second = $this->image();
		$page   = $this->use_in_page( $second );
		$this->assertSame( [ $first ], array_keys( ( new Bin() )->put( [ $first ] )['refused'] ) );
		wp_delete_post( $page, true );

		$denied = ( new Bin() )->put( [ $first ], fn( $id ) => $id !== $second );
		$this->assertStringContainsString( 'permission', $denied['refused'][ $first ] );
		$this->assert_in_uploads();

		$this->put( $first );
		$this->assertTrue( Bin::has( $second ) );
		$this->assertSame( 1, Bin::count() );
		$this->assertCount( 1, iterator_to_array( ( new Bin() )->entries(), false ) );

		( new Bin() )->restore( [ $second ] );
		$this->assertFalse( Bin::has( $first ) );
		$this->assert_in_uploads();

		// Deleting one leaves the file for the other.
		$this->put( $first );
		wp_delete_attachment( $first, true );
		$this->assert_in_bin();
		( new Bin() )->restore( [ $second ] );
		$this->assert_in_uploads();
	}

	/**
	 * A resized copy that is also a file in its own right stays while the other needs it.
	 *
	 * @return void
	 */
	public function test_leaves_files_another_attachment_needs() {
		$large = $this->image();
		$small = self::factory()->attachment->create_object(
			[
				'file'           => '2026/01/photo-300x200.jpg',
				'post_mime_type' => 'image/jpeg',
			]
		);

		$this->put( $large );
		$this->assertFileExists( $this->uploads( '2026/01/photo-300x200.jpg' ) );
		$this->assertFileDoesNotExist( $this->uploads( '2026/01/photo-150x150.jpg' ) );
		$this->assertSame( [ $large ], ( new Bin() )->delete( [ $large ] )['done'] );
		$this->assertFileExists( $this->uploads( '2026/01/photo-300x200.jpg' ) );
		$this->assertSame( 'attachment', get_post_type( $small ) );
	}

	/**
	 * If one file can't be moved, the rest go back.
	 *
	 * @return void
	 */
	public function test_puts_everything_back_when_a_move_fails() {
		$id = $this->image();
		$this->write( $this->bin( '2026/01/photo-150x150.jpg' ), 'someone else’s' );

		$result = ( new Bin() )->put( [ $id ] );
		$this->assertStringContainsString( 'photo-150x150.jpg', $result['refused'][ $id ] );
		$this->assertFalse( Bin::has( $id ) );
		$this->assertSame( '', get_post_meta( $id, '_media_manager_bin', true ) );
		$this->assertSame( 'someone else’s', file_get_contents( $this->bin( '2026/01/photo-150x150.jpg' ) ) );
		unlink( $this->bin( '2026/01/photo-150x150.jpg' ) );
		$this->assert_in_uploads();
	}

	/**
	 * Restoring never overwrites a newer file.
	 *
	 * @return void
	 */
	public function test_restoring_never_overwrites() {
		$id = $this->image();
		$this->put( $id );
		$this->write( $this->uploads( '2026/01/photo-150x150.jpg' ), 'newer' );

		$result = ( new Bin() )->restore( [ $id ] );
		$this->assertStringContainsString( 'photo-150x150.jpg', $result['refused'][ $id ] );
		$this->assertSame( 'newer', file_get_contents( $this->uploads( '2026/01/photo-150x150.jpg' ) ) );
		unlink( $this->uploads( '2026/01/photo-150x150.jpg' ) );
		$this->assert_in_bin();

		$this->assertSame( [ $id ], ( new Bin() )->restore( [ $id ] )['done'] );
		$this->assert_in_uploads();
	}

	/**
	 * If the server stops halfway, the file is in the bin and can be restored or deleted.
	 *
	 * @dataProvider interrupted
	 *
	 * @param string $phase What was happening.
	 * @param string $then  What is done next.
	 * @return void
	 */
	public function test_recovers_from_an_interrupted_move( string $phase, string $then ) {
		$id = $this->image();
		$this->put( $id );
		$record          = get_post_meta( $id, '_media_manager_bin', true );
		$record['phase'] = $phase;
		update_post_meta( $id, '_media_manager_bin', $record );
		foreach ( [ '2026/01/photo-scaled.jpg', '2026/01/photo.jpg' ] as $file ) {
			rename( $this->bin( $file ), $this->uploads( $file ) );
		}
		// Stopped between copying and removing the original.
		copy( $this->bin( '2026/01/photo-150x150.jpg' ), $this->uploads( '2026/01/photo-150x150.jpg' ) );

		$this->assertSame( [ $id ], ( new Bin() )->$then( [ $id ] )['done'] );
		if ( 'restore' === $then ) {
			$this->assert_in_uploads();
			return;
		}
		$this->assertNull( get_post( $id ) );
		$this->assertFileDoesNotExist( $this->bin( '2026/01/photo-scaled.jpg' ) );
		$this->assertFileDoesNotExist( $this->uploads( '2026/01/photo-scaled.jpg' ) );
	}

	/**
	 * Cases for the test above.
	 *
	 * @return array[]
	 */
	public function interrupted(): array {
		return [ [ 'moving', 'restore' ], [ 'moving', 'delete' ], [ 'restoring', 'restore' ], [ 'restoring', 'delete' ] ];
	}

	/**
	 * Files lost from the bin's folder are reported, not ignored.
	 *
	 * @return void
	 */
	public function test_does_not_restore_with_files_missing() {
		$id = $this->image();
		$this->put( $id );
		unlink( $this->bin( '2026/01/photo.jpg' ) );

		$this->assertStringContainsString( 'missing', ( new Bin() )->restore( [ $id ] )['refused'][ $id ] );
		$this->assertTrue( Bin::has( $id ) );
		$this->assertFileDoesNotExist( $this->uploads( '2026/01/photo-scaled.jpg' ) );
	}

	/**
	 * Deleting removes the bin's files and nothing in uploads, whichever way it's done.
	 *
	 * @dataProvider ways_to_delete
	 *
	 * @param callable $delete Deletes an attachment.
	 * @return void
	 */
	public function test_deletes_only_its_own_files( callable $delete ) {
		$id = $this->image();
		$this->put( $id );
		foreach ( $this->files() as $file ) {
			$this->write( $this->uploads( $file ), 'uploaded since' );
		}

		$delete( $id );

		$this->assertNull( get_post( $id ) );
		foreach ( $this->files() as $file ) {
			$this->assertFileDoesNotExist( $this->bin( $file ) );
			$this->assertSame( 'uploaded since', file_get_contents( $this->uploads( $file ) ) );
		}
	}

	/**
	 * Cases for the test above.
	 *
	 * @return array[]
	 */
	public function ways_to_delete(): array {
		return [
			'the bin'      => [ fn( $id ) => ( new Bin() )->delete( [ $id ] ) ],
			'another tool' => [ fn( $id ) => wp_delete_attachment( $id, true ) ],
		];
	}

	/**
	 * A file used since it was binned can't be deleted from the bin.
	 *
	 * @return void
	 */
	public function test_keeps_files_used_since() {
		$id = $this->image();
		$this->put( $id );
		$this->use_in_page( $id );

		$this->assertStringContainsString( 'uses it now', ( new Bin() )->delete( [ $id ] )['refused'][ $id ] );
		$this->assert_in_bin();
		$other = $this->image( 'other' );
		$this->assertStringContainsString( 'isn’t in the bin', ( new Bin() )->delete( [ $other ] )['refused'][ $other ] );
		$this->assert_in_uploads( 'other' );
	}

	/**
	 * Deleting a file doesn't let a translation plugin delete ones that aren't in the bin.
	 *
	 * @return void
	 */
	public function test_does_not_delete_other_attachments_with_it() {
		$id    = $this->image();
		$other = $this->image( 'other' );
		$this->put( $id );
		add_action(
			'delete_attachment',
			static function ( $deleted ) use ( $id, $other ) {
				if ( (int) $deleted === $id ) {
					wp_delete_attachment( $other, true );
				}
			}
		);

		$this->assertSame( [ $id ], ( new Bin() )->delete( [ $id ] )['done'] );
		$this->assertSame( 'attachment', get_post_type( $other ) );
		$this->assert_in_uploads( 'other' );
	}

	/**
	 * New uploads can't take a binned file's name.
	 *
	 * @return void
	 */
	public function test_reserves_names() {
		$id = $this->image();
		$this->put( $id );
		$folder = $this->uploads( '2026/01' );
		$this->write( $folder . '/photo-1.jpg', 'taken' );

		$this->assertSame( 'photo-2.jpg', wp_unique_filename( $folder, 'photo.jpg' ) );
		$this->assertSame( 'photo.png', wp_unique_filename( $folder, 'photo.png' ) );
		( new Bin() )->delete( [ $id ] );
		$this->assertSame( 'photo.jpg', wp_unique_filename( $folder, 'photo.jpg' ) );
	}

	/**
	 * Saving a binned attachment doesn't put it back in the library without its file.
	 *
	 * @return void
	 */
	public function test_saving_keeps_it_in_the_bin() {
		$id = $this->image();
		$this->put( $id );
		wp_update_post(
			[
				'ID'         => $id,
				'post_title' => 'Renamed',
			]
		);
		$this->assertTrue( Bin::has( $id ) );
		$this->assertSame( 'Renamed', get_the_title( $id ) );
	}

	/**
	 * If its folder was made private meanwhile, a restored file goes to private storage.
	 *
	 * @return void
	 */
	public function test_restores_into_a_folder_made_private() {
		$id      = $this->image();
		$service = new FolderService();
		$folder  = $service->create( 'Team' );
		$this->assertNotWPError( $folder );
		$folder_id = (int) ( is_array( $folder ) ? $folder['id'] : $folder->term_id );
		( new FolderRepository() )->set_attachment_folders( $id, [ $folder_id ] );
		$this->put( $id );
		$this->assertSame( [], ( new FolderRepository() )->attachment_ids_in_folder( $folder_id ) );

		update_term_meta( $folder_id, \Eighteen73\MediaManager\Permissions\FolderPolicy::META_IS_PRIVATE, 1 );
		$this->assertTrue( ( new TransitionService() )->sync_folder_privacy( $folder_id, true ) );

		$this->assertSame( [ $id ], ( new Bin() )->restore( [ $id ] )['done'] );
		$this->assertTrue( ( new TransitionService() )->is_private( $id ) );
		$this->assertSame( 'inherit', get_post_field( 'post_status', $id ) );
		foreach ( $this->files() as $file ) {
			$this->assertFileDoesNotExist( $this->uploads( $file ) );
			$this->assertSame( "contents of $file", file_get_contents( ( new PrivateStorage() )->absolute_path( $file ) ) );
		}
	}

	/**
	 * The bin won't use a folder that's replaced on each deployment.
	 *
	 * @return void
	 */
	public function test_refuses_storage_lost_on_deploy() {
		$id = $this->image();
		wp_mkdir_p( $this->temp . '/site/releases/12/private' );
		wp_mkdir_p( $this->temp . '/site/shared/private' );
		$this->use_storage( $this->temp . '/site/releases/12/private' );
		$this->assertTrue( ( new StorageConfig() )->is_lost_on_deploy() );
		$this->assertSame( 'media_manager_bin_not_persistent', ( new Bin() )->put( [ $id ] )->get_error_code() );
		$this->assert_in_uploads();

		// Shared between releases.
		$this->rmdir( $this->temp . '/site/releases/12/private' );
		$this->delete_folders( $this->temp . '/site/releases/12/private' );
		symlink( $this->temp . '/site/shared/private', $this->temp . '/site/releases/12/private' );
		$this->assertFalse( ( new StorageConfig() )->is_lost_on_deploy() );
		$this->put( $id );
		$this->assertFileExists( $this->temp . '/site/shared/private' . substr( $this->bin( '2026/01/photo.jpg' ), strlen( ( new PrivateStorage() )->site_root() ) - ( is_multisite() ? strlen( '/sites/' . get_current_blog_id() ) : 0 ) ) );
		unlink( $this->temp . '/site/releases/12/private' );
	}

	/**
	 * A library entry whose file has already gone can still be tidied away.
	 *
	 * @return void
	 */
	public function test_bins_entries_without_a_file() {
		$id = $this->image();
		array_map( 'unlink', array_map( [ $this, 'uploads' ], $this->files() ) );
		$this->put( $id );
		$this->assertSame( [], iterator_to_array( ( new Bin() )->entries(), false )[0]['files'] );
		$this->assertSame( [ $id ], ( new Bin() )->restore( [ $id ] )['done'] );
		$this->assertSame( 'inherit', get_post_field( 'post_status', $id ) );
	}

	/**
	 * Paths that lead out of uploads are never touched.
	 *
	 * @return void
	 */
	public function test_ignores_paths_outside_uploads() {
		$id = $this->image();
		$this->write( $this->temp . '/secret.txt', 'secret' );
		update_post_meta( $id, '_wp_attached_file', '../../../../../../..' . $this->temp . '/secret.txt' );
		$this->assertStringContainsString( 'uploads folder', ( new Bin() )->put( [ $id ] )['refused'][ $id ] );
		update_post_meta( $id, '_wp_attached_file', $this->temp . '/secret.txt' );
		$this->assertStringContainsString( 'uploads folder', ( new Bin() )->put( [ $id ] )['refused'][ $id ] );
		$this->assertFileExists( $this->temp . '/secret.txt' );
	}

	/**
	 * Moving to another disk copies, checks and then removes.
	 *
	 * @return void
	 */
	public function test_moves_between_disks() {
		if ( ! is_writable( '/dev/shm' ) || stat( '/dev/shm' )['dev'] === stat( get_temp_dir() )['dev'] ) {
			$this->markTestSkipped( 'No second disk.' );
		}
		$this->write( $this->temp . '/a.jpg', 'contents' );
		$to = '/dev/shm/mm-bin-' . wp_generate_password( 8, false ) . '/a.jpg';
		$this->assertNull( ( new BinStorage() )->move( $this->temp . '/a.jpg', $to ) );
		$this->assertSame( 'contents', file_get_contents( $to ) );
		$this->assertFileDoesNotExist( $this->temp . '/a.jpg' );
		$this->assertSame( [ $to ], glob( dirname( $to ) . '/*' ) );
		unlink( $to );
		rmdir( dirname( $to ) );
	}

	/**
	 * Routes need the clean-up capability, and report each file.
	 *
	 * @return void
	 */
	public function test_rest_routes() {
		$send   = static function ( string $method, string $path = '', array $params = [] ) {
			$request = new WP_REST_Request( $method, '/media-manager/v1/bin' . $path );
			foreach ( $params as $name => $value ) {
				$request->set_param( $name, $value );
			}
			return rest_get_server()->dispatch( $request );
		};
		$unused = $this->image( 'unused' );
		$used   = $this->image( 'used' );
		$this->use_in_page( $used );

		$admin = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		foreach ( [ [ 'GET', '' ], [ 'GET', '/matching' ], [ 'POST', '' ], [ 'POST', '/restore' ], [ 'POST', '/delete' ] ] as list( $method, $path ) ) {
			$this->assertSame( 403, $send( $method, $path, [ 'ids' => [ $unused ] ] )->get_status() );
		}
		$this->assert_in_uploads( 'unused' );
		wp_set_current_user( $admin );

		$data = $send( 'POST', '', [ 'ids' => [ $unused, $used ] ] )->get_data();
		$this->assertSame( [ $unused ], $data['done'] );
		$this->assertSame( 'used', $data['refused'][0]['title'] );
		$this->assertSame( 1, $data['count'] );

		$list = $send( 'GET' )->get_data();
		$this->assertSame( [ $unused ], array_column( $list['items'], 'id' ) );
		$this->assertStringContainsString( 'media_manager_bin_preview', $list['items'][0]['thumbnail'] );
		$this->assertStringEndsWith( 'unused-300x200.jpg', ( new Bin() )->preview( $unused ) );
		$this->assertSame( '', ( new Bin() )->preview( $used ) );
		$this->assertSame( [], $send( 'GET', '', [ 'search' => 'nothing' ] )->get_data()['items'] );
		$this->assertSame( [ $unused ], $send( 'GET', '/matching' )->get_data()['ids'] );
		$this->assertSame( [], $send( 'GET', '/matching', [ 'search' => 'nothing' ] )->get_data()['ids'] );

		$this->assertSame( [ $unused ], $send( 'POST', '/restore', [ 'ids' => [ $unused ] ] )->get_data()['done'] );
		$this->put( $unused );
		$data = $send( 'POST', '/delete', [ 'ids' => [ $unused ] ] )->get_data();
		$this->assertSame( [ $unused ], $data['done'] );
		$this->assertSame( 0, $data['count'] );
	}

	/**
	 * A time limit leaves the rest for next time, and always gets through at least one.
	 *
	 * @return void
	 */
	public function test_stops_when_out_of_time() {
		$ids  = [ $this->image( 'a' ), $this->image( 'b' ), $this->image( 'c' ) ];
		$left = $ids;
		foreach ( [ 'put', 'restore' ] as $method ) {
			$left = $ids;
			foreach ( $ids as $position => $id ) {
				$result = ( new Bin() )->$method( $left, null, 0.0 );
				$this->assertSame( [ $id ], $result['done'] );
				$this->assertSame( array_slice( $ids, $position + 1 ), $result['left'] );
				$left = $result['left'];
			}
		}

		// The other entry for a file that moved isn't left over.
		$first  = $this->image( 'shared' );
		$second = $this->image( 'shared' );
		$result = ( new Bin() )->put( [ $first, $second, $ids[0] ], null, 0.0 );
		$this->assertSame( [ $ids[0] ], $result['left'] );
	}

	/**
	 * Binned files aren't counted in folders.
	 *
	 * @return void
	 */
	public function test_folder_counts() {
		$id     = $this->image();
		$folder = ( new FolderService() )->create( 'Team' );
		$folder = (int) ( is_array( $folder ) ? $folder['id'] : $folder->term_id );
		( new FolderRepository() )->set_attachment_folders( $id, [ $folder ] );
		$count = static function () use ( $folder ): int {
			$tree = ( new FolderTree() )->get_tree();
			return (int) wp_list_pluck( $tree['folders'], 'count', 'id' )[ $folder ];
		};
		$this->assertSame( 1, $count() );
		$this->put( $id );
		$this->assertSame( 0, $count() );
		( new Bin() )->restore( [ $id ] );
		$this->assertSame( 1, $count() );
	}
}
