<?php
/**
 * Preferences REST controller tests.
 *
 * @package Eighteen73\MediaManager
 */

use Eighteen73\MediaManager\Install\Installer;

/**
 * Tests saved Media Library preferences.
 */
class Test_Preferences_Controller extends WP_UnitTestCase {

	/**
	 * Save preferences.
	 *
	 * @param array $data Preferences.
	 * @return array Saved preferences.
	 */
	private function save( array $data ): array {
		$request = new WP_REST_Request( 'POST', '/media-manager/v1/preferences' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );

		return rest_get_server()->dispatch( $request )->get_data();
	}

	/**
	 * The last folder is remembered until "All files" is chosen.
	 *
	 * @return void
	 */
	public function test_previous_folder() {
		Installer::activate();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertSame( 12, $this->save( [ 'previous_folder' => 12 ] )['previous_folder'] );
		$this->assertSame( 12, $this->save( [ 'sidebar_width' => 300 ] )['previous_folder'] );
		$this->assertNull( $this->save( [ 'previous_folder' => null ] )['previous_folder'] );
	}
}
