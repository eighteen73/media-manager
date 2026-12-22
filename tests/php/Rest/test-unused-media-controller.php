<?php
/**
 * Unused Media screen: REST routes, export and folder option.
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Admin\UnusedMedia;
use Eighteen73\MediaManager\Folders\FolderService;
use Eighteen73\MediaManager\Folders\FolderTaxonomy;
use Eighteen73\MediaManager\Install\Installer;
use Eighteen73\MediaManager\Permissions\Capabilities;
use Eighteen73\MediaManager\Permissions\MediaAccess;
use Eighteen73\MediaManager\Rest\UnusedMediaController;
use Eighteen73\MediaManager\SharedMedia\NetworkLibrary;
use Eighteen73\MediaManager\Usage\Database;
use Eighteen73\MediaManager\Usage\MediaList;
use Eighteen73\MediaManager\Usage\Protection;
use Eighteen73\MediaManager\Usage\Scanner;
use Eighteen73\MediaManager\Usage\UsageStore;

/**
 * Tests the REST endpoints behind Tools → Unused Media.
 */
class Test_Unused_Media_Controller extends WP_UnitTestCase {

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
	}

	/**
	 * Create an attachment without a real file.
	 *
	 * @param string $file File relative to uploads.
	 * @param int    $size Bytes.
	 * @param array  $args Extra post fields.
	 * @return int
	 */
	private function attachment( string $file, int $size = 100, array $args = [] ): int {
		$id = self::factory()->attachment->create_object(
			array_merge(
				[
					'file'           => $file,
					'post_title'     => pathinfo( $file, PATHINFO_FILENAME ),
					'post_mime_type' => wp_check_filetype( $file )['type'],
				],
				$args
			)
		);
		update_post_meta( $id, '_wp_attachment_metadata', [ 'filesize' => $size ] );

		return $id;
	}

	/**
	 * Send a request.
	 *
	 * @param string $method Method.
	 * @param string $path   Path after unused-media.
	 * @param array  $params Parameters.
	 * @return WP_REST_Response
	 */
	private function request( string $method, string $path = '', array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/media-manager/v1/unused-media' . $path );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Scan the site through the API.
	 *
	 * @return array Final state.
	 */
	private function scan(): array {
		$state = $this->request( 'POST', '/scan' )->get_data();
		$this->assertSame( 'running', $state['status'] );
		while ( 'running' === $state['status'] ) {
			$state = $this->request( 'POST', '/scan/step' )->get_data();
		}
		$this->assertSame( 'complete', $state['status'] );

		return $state;
	}

	/**
	 * IDs listed for some filters.
	 *
	 * @param array $params Filters.
	 * @return int[]
	 */
	private function listed( array $params = [] ): array {
		return array_column( $this->request( 'GET', '', $params )->get_data()['items'], 'id' );
	}

	/**
	 * Only people who can manage unused media can use any route.
	 *
	 * @return void
	 */
	public function test_permissions() {
		$id = $this->attachment( '2026/01/a.jpg' );

		foreach ( [
			0        => 401,
			'editor' => 403,
		] as $role => $status ) {
			wp_set_current_user( $role ? self::factory()->user->create( [ 'role' => $role ] ) : 0 );
			$this->assertSame( $status, $this->request( 'GET' )->get_status() );
			$this->assertSame( $status, $this->request( 'GET', '/matching', [ 'action' => 'bin' ] )->get_status() );
			$this->assertSame( $status, $this->request( 'POST', '/scan' )->get_status() );
			$this->assertSame( $status, $this->request( 'POST', '/scan/step' )->get_status() );
			$this->assertSame( $status, $this->request( 'GET', "/{$id}/mentions" )->get_status() );
			$keep = [
				'ids'  => [ $id ],
				'keep' => true,
			];
			$this->assertSame( $status, $this->request( 'POST', '/keep', $keep )->get_status() );
		}

		$this->assertSame( '', get_post_meta( $id, Protection::META_KEEP, true ) );
		$this->assertSame( [], ( new UsageStore() )->scan() );
	}

	/**
	 * The list says so when there hasn't been a scan.
	 *
	 * @return void
	 */
	public function test_not_scanned() {
		$this->assertSame( 409, $this->request( 'GET' )->get_status() );
		$this->assertSame( 'none', ( new UnusedMediaController() )->scan_state()['status'] );
		$this->assertSame( 409, $this->request( 'POST', '/scan/step' )->get_status() );
	}

	/**
	 * A scan runs over several requests, and can be restarted.
	 *
	 * @return void
	 */
	public function test_scan() {
		$this->assertSame( 'running', $this->request( 'POST', '/scan' )->get_data()['status'] );
		$this->assertSame( 409, $this->request( 'POST', '/scan' )->get_status() );
		$this->assertSame( 200, $this->request( 'POST', '/scan', [ 'restart' => true ] )->get_status() );

		do {
			$state = $this->request( 'POST', '/scan/step' )->get_data();
		} while ( 'running' === $state['status'] );
		$this->assertSame( 'complete', $state['status'] );
		$this->assertNotSame( '', $state['finished'] );

		// A second browser that asks after it has finished isn't told off.
		$this->assertSame( 'complete', $this->request( 'POST', '/scan/step' )->get_data()['status'] );
	}

	/**
	 * Only one request works on a scan at a time.
	 *
	 * @return void
	 */
	public function test_scan_lock() {
		( new Scanner() )->start();
		$before = ( new UsageStore() )->scan();

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = ( new ReflectionMethod( Database::class, 'lock_name' ) );
		$name->setAccessible( true );
		$name = $name->invoke( null, 'scan' );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) ) );

		$this->assertSame( $before, ( new Scanner() )->step() );

		$other->query( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		$this->assertNotSame( $before, ( new Scanner() )->step() );
	}

	/**
	 * Filters, sorting, paging and totals.
	 *
	 * @return void
	 */
	public function test_list() {
		$small  = $this->attachment( '2026/01/small.jpg', 100 );
		$big    = $this->attachment( '2026/01/big.jpg', 900 );
		$middle = $this->attachment( '2026/01/middle.jpg', 500 );
		$used   = $this->attachment( '2026/01/used.jpg', 700 );
		$pdf    = $this->attachment( '2026/01/form.pdf', 300 );
		self::factory()->post->create( [ 'post_content' => sprintf( '<!-- wp:image {"id":%d} --><!-- /wp:image -->', $used ) ] );
		$this->scan();
		$later = $this->attachment( '2026/01/later.jpg', 200 );

		$unused = [ 'status' => 'unused' ];
		$this->assertSame( [ $big, $middle, $small ], $this->listed( $unused ) );
		$this->assertSame( [ $small, $middle, $big ], $this->listed( $unused + [ 'order' => 'asc' ] ) );
		$this->assertSame(
			[ $big, $middle, $small ],
			$this->listed(
				$unused + [
					'orderby' => 'title',
					'order'   => 'asc',
				]
			)
		);
		$this->assertSame( [ $big, $used, $middle, $later, $small ], $this->listed() );
		$this->assertSame( [ $used ], $this->listed( [ 'status' => 'used' ] ) );
		$this->assertSame( [ $later ], $this->listed( [ 'status' => 'unchecked' ] ) );
		$this->assertSame( [ $pdf ], $this->listed( $unused + [ 'kind' => 'document' ] ) );
		$this->assertSame( [ $middle ], $this->listed( $unused + [ 'search' => 'MIDD' ] ) );
		$this->assertSame(
			[ $small ],
			$this->listed(
				$unused + [
					'page'     => 2,
					'per_page' => 2,
				]
			)
		);

		$data = $this->request( 'GET', '', $unused + [ 'per_page' => 1 ] )->get_data();
		$this->assertSame( 3, $data['total'] );
		$this->assertSame( 3, $data['counts']['image']['unused']['files'] );
		$this->assertSame( size_format( 1500, 1 ), $data['counts']['image']['unused']['size'] );
		$this->assertSame( 1, $data['counts']['document']['unused']['files'] );

		$this->assertSame( 400, $this->request( 'GET', '', [ 'orderby' => 'post_password' ] )->get_status() );
	}

	/**
	 * Folder filter includes the folders inside, and files in folders someone can't open are left out.
	 *
	 * @return void
	 */
	public function test_folders() {
		$folders = new FolderService();
		$parent  = $folders->create( 'Parent &amp; more', 0 );
		$child   = $folders->create( 'Child', $parent->term_id );
		$locked  = $folders->create(
			'Locked',
			0,
			[
				'access_mode'   => 'roles',
				'allowed_roles' => [ 'administrator' ],
			]
		);

		$loose  = $this->attachment( '2026/01/loose.jpg', 400 );
		$inside = $this->attachment( '2026/01/inside.jpg', 300 );
		$hidden = $this->attachment( '2026/01/hidden.jpg', 200 );
		$top    = $this->attachment( '2026/01/top.jpg', 100 );
		wp_set_object_terms( $inside, [ $child->term_id ], FolderTaxonomy::NAME );
		wp_set_object_terms( $hidden, [ $locked->term_id ], FolderTaxonomy::NAME );
		wp_set_object_terms( $top, [ $parent->term_id ], FolderTaxonomy::NAME );
		$this->scan();

		$this->assertSame( [ $inside, $top ], $this->listed( [ 'folder' => $parent->term_id ] ) );
		$this->assertSame( [ $loose ], $this->listed( [ 'folder' => MediaAccess::NO_FOLDER ] ) );
		$items = $this->request( 'GET', '', [ 'search' => 'top' ] )->get_data()['items'];
		$this->assertSame( [ 'Parent & more' ], $items[0]['folders'] );

		$editor = self::factory()->user->create_and_get( [ 'role' => 'editor' ] );
		$editor->add_cap( Capabilities::CLEANUP );
		wp_set_current_user( $editor->ID );

		$this->assertSame( [ $loose, $inside, $top ], $this->listed() );
		$this->assertSame( [], $this->listed( [ 'folder' => $locked->term_id ] ) );
		$this->assertSame( 3, $this->request( 'GET' )->get_data()['counts']['image']['unused']['files'] );
		$this->assertSame( 404, $this->request( 'GET', "/{$hidden}/mentions" )->get_status() );
		$response = $this->request(
			'POST',
			'/keep',
			[
				'ids'  => [ $hidden, $loose ],
				'keep' => true,
			]
		);
		$this->assertSame( [ $loose ], $response->get_data()['done'] );
		$this->assertSame( '#' . $hidden, $response->get_data()['refused'][0]['title'] );
		$matching = $this->request( 'GET', '/matching', [ 'action' => 'keep' ] )->get_data();
		$this->assertSame( [ $inside, $top ], $matching['ids'] );
		$this->assertSame( '', get_post_meta( $hidden, Protection::META_KEEP, true ) );
	}

	/**
	 * Keeping a file takes it off the list, and can be undone from any copy.
	 *
	 * @return void
	 */
	public function test_keep() {
		$a = $this->attachment( '2026/01/shared.jpg' );
		$b = $this->attachment( '2026/01/shared.jpg' );
		$c = $this->attachment( '2026/01/other.jpg' );
		$this->scan();
		$this->assertCount( 3, $this->listed( [ 'status' => 'unused' ] ) );

		$this->request(
			'POST',
			'/keep',
			[
				'ids'  => [ $a ],
				'keep' => true,
			]
		);
		$this->assertSame( [ $c ], $this->listed( [ 'status' => 'unused' ] ) );
		$kept = $this->request( 'GET', '', [ 'status' => 'protected' ] )->get_data()['items'];
		$this->assertSame( [ 'keep', 'keep' ], array_column( $kept, 'protected_by' ) );

		$this->request(
			'POST',
			'/keep',
			[
				'ids'  => [ $b ],
				'keep' => false,
			]
		);
		$this->assertCount( 3, $this->listed( [ 'status' => 'unused' ] ) );
	}

	/**
	 * Matching lists every file that can be changed, once each, whatever page is showing.
	 *
	 * @return void
	 */
	public function test_matching() {
		$big    = $this->attachment( '2026/01/big.jpg', 3000 );
		$shared = $this->attachment( '2026/01/shared.jpg', 2000 );
		$copy   = $this->attachment( '2026/01/shared.jpg', 2000 );
		$kept   = $this->attachment( '2026/01/kept.jpg', 1000 );
		$used   = $this->attachment( '2026/01/used.jpg', 500 );
		self::factory()->post->create( [ 'post_content' => "<!-- wp:image {\"id\":{$used}} --><!-- /wp:image -->" ] );
		$folder = ( new FolderService() )->create( 'Protected', 0 );
		update_term_meta( $folder->term_id, Protection::META_FOLDER, 1 );
		$in_folder = $this->attachment( '2026/01/in-folder.jpg', 100 );
		wp_set_object_terms( $in_folder, [ $folder->term_id ], FolderTaxonomy::NAME );
		( new Protection() )->keep( [ $kept ], true );
		$this->scan();

		$matching = function ( string $action, array $params = [] ): array {
			return $this->request( 'GET', '/matching', [ 'action' => $action ] + $params )->get_data();
		};

		// Whatever the filters, only files the action applies to.
		$found = $matching( 'bin' );
		$this->assertSame( $big, $found['ids'][0] );
		$this->assertCount( 2, $found['ids'] );
		$this->assertContains( $found['ids'][1], [ $shared, $copy ] );
		$this->assertSame( 3, $found['entries'] );
		$this->assertSame( size_format( 5000, 1 ), $found['size'] );

		$this->assertSame( [ $big ], $matching( 'bin', [ 'search' => 'big' ] )['ids'] );
		$this->assertSame( [], $matching( 'bin', [ 'kind' => 'document' ] )['ids'] );
		$this->assertSame( [], $matching( 'bin', [ 'status' => 'used' ] )['ids'] );
		$this->assertSame( [ $kept ], $matching( 'stop-keeping', [ 'status' => 'protected' ] )['ids'] );
		$this->assertSame( 400, $this->request( 'GET', '/matching' )->get_status() );
	}

	/**
	 * Mentions come from the scan, and don't reveal posts the user can't read.
	 *
	 * @return void
	 */
	public function test_mentions() {
		$id   = $this->attachment( '2026/01/a.jpg' );
		$post = self::factory()->post->create(
			[
				'post_title'   => 'Secret plans',
				'post_status'  => 'private',
				'post_content' => sprintf( '<!-- wp:image {"id":%d} --><!-- /wp:image -->', $id ),
			]
		);
		$this->scan();

		$mentions = $this->request( 'GET', "/{$id}/mentions" )->get_data()['mentions'];
		$this->assertCount( 1, $mentions );
		$this->assertSame( $post, $mentions[0]['post_id'] );
		$this->assertSame( 'Secret plans', $mentions[0]['title'] );
		$this->assertSame( 'used', $mentions[0]['strength'] );
		$this->assertStringContainsString( 'post.php', $mentions[0]['edit_link'] );

		$author = self::factory()->user->create_and_get( [ 'role' => 'author' ] );
		$author->add_cap( Capabilities::CLEANUP );
		$author->add_cap( Capabilities::VIEW );
		wp_set_current_user( $author->ID );
		$mentions = $this->request( 'GET', "/{$id}/mentions" )->get_data()['mentions'];
		$this->assertTrue( $mentions[0]['hidden'] );
		$this->assertStringNotContainsString( 'Secret', wp_json_encode( $mentions ) );
		$this->assertSame( '', $mentions[0]['edit_link'] );

		$this->assertSame( 404, $this->request( 'GET', "/{$post}/mentions" )->get_status() );
	}

	/**
	 * CSV has the filtered files and can't run formulas.
	 *
	 * @return void
	 */
	public function test_csv() {
		$parent = self::factory()->post->create( [ 'post_title' => 'Fish &amp; chips' ] );
		$id     = $this->attachment(
			'2026/01/a.jpg',
			1234,
			[
				'post_title'  => '=HYPERLINK("https://example.com","Click, me")',
				'post_parent' => $parent,
			]
		);
		$this->attachment( '2026/01/b.pdf' );
		$this->scan();

		$output = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		( new UnusedMedia() )->write_csv(
			$output,
			new MediaList( ( new UnusedMediaController() )->report() ),
			[
				'kind'   => 'image',
				'status' => 'unused',
			]
		);
		rewind( $output );
		$this->assertSame( "\xEF\xBB\xBF", fread( $output, 3 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$rows = [];
		while ( true ) {
			$row = fgetcsv( $output, 0, ',', '"', '' );
			if ( ! $row ) {
				break;
			}
			$rows[] = $row;
		}

		$this->assertCount( 2, $rows );
		$this->assertSame( (string) $id, $rows[1][0] );
		$this->assertSame( '2026/01/a.jpg', $rows[1][1] );
		$this->assertSame( '\'=HYPERLINK("https://example.com","Click, me")', $rows[1][2] );
		$this->assertSame( '1234', $rows[1][4] );
		$this->assertSame( 'Fish & chips', $rows[1][6] );
		$this->assertSame( 'Unused', $rows[1][8] );
	}

	/**
	 * Folders can be left out of the list by people who manage unused media.
	 *
	 * @return void
	 */
	public function test_folder_option() {
		$id     = $this->attachment( '2026/01/a.jpg' );
		$create = new WP_REST_Request( 'POST', '/media-manager/v1/folders' );
		$create->set_param( 'name', 'Brand' );
		$create->set_param( 'never_unused', true );
		$folder = rest_get_server()->dispatch( $create )->get_data();
		$this->assertTrue( $folder['never_unused'] );
		wp_set_object_terms( $id, [ $folder['id'] ], FolderTaxonomy::NAME );
		$this->scan();
		$this->assertSame( [], $this->listed( [ 'status' => 'unused' ] ) );
		$this->assertSame( 'folder', $this->request( 'GET' )->get_data()['items'][0]['protected_by'] );

		$tree = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/media-manager/v1/folders' ) )->get_data();
		$this->assertTrue( $tree['folders'][0]['never_unused'] );

		$update = new WP_REST_Request( 'POST', '/media-manager/v1/folders/' . $folder['id'] );
		$update->set_param( 'name', 'Branding' );
		$this->assertTrue( rest_get_server()->dispatch( $update )->get_data()['never_unused'] );

		$editor = self::factory()->user->create_and_get( [ 'role' => 'editor' ] );
		$editor->add_cap( Capabilities::EDIT );
		$admin = get_current_user_id();
		wp_set_current_user( $editor->ID );
		$this->assertSame( 200, rest_get_server()->dispatch( $update )->get_status() );
		$update->set_param( 'never_unused', false );
		$this->assertSame( 403, rest_get_server()->dispatch( $update )->get_status() );

		wp_set_current_user( $admin );
		$this->assertFalse( rest_get_server()->dispatch( $update )->get_data()['never_unused'] );
		$this->assertSame( [ $id ], $this->listed( [ 'status' => 'unused' ] ) );
	}

	/**
	 * The network's shared library explains why it can't be checked.
	 *
	 * @return void
	 */
	public function test_library_site() {
		NetworkLibrary::update_library_id( get_current_blog_id() );
		$scan = $this->request( 'POST', '/scan' )->get_status();
		$list = $this->request( 'GET' )->get_status();
		ob_start();
		( new UnusedMedia() )->render();
		$html = ob_get_clean();
		NetworkLibrary::update_library_id( 0 );

		$this->assertSame( [ 409, 409 ], [ $scan, $list ] );
		$this->assertStringContainsString( 'shared media library', $html );
		$this->assertStringNotContainsString( 'id="media-manager-unused"', $html );
	}
}
