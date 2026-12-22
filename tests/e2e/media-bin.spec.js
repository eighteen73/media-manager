/**
 * @fileoverview The bin on Tools → Unused Media, with real files.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { wpEvalJson } = require( './utils/wp-cli' );

const CLEAN_UP = `
	foreach ( get_posts( [ 'post_type' => [ 'attachment', 'page' ], 'post_status' => [ 'any', \\Eighteen73\\MediaManager\\Bin\\Bin::STATUS ], 'numberposts' => -1, 's' => 'E2E bin' ] ) as $post ) { wp_delete_post( $post->ID, true ); }
	delete_option( 'media_manager_usage_scan' );
	delete_option( 'media_manager_usage_results' );
`;

test.describe( 'Media bin', () => {
	let files;

	test.beforeAll( () => {
		files = wpEvalJson( `${ CLEAN_UP }
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$files = [];
			foreach ( [ 'one', 'two' ] as $name ) {
				$image = imagecreatetruecolor( 800, 600 );
				ob_start();
				imagejpeg( $image );
				$upload = wp_upload_bits( "e2e-bin-$name.jpg", null, ob_get_clean() );
				$id = wp_insert_attachment( [ 'post_title' => "E2E bin $name", 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ], $upload['file'] );
				wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
				$files[ $name ] = [ 'id' => $id, 'url' => $upload['url'] ];
			}
			for ( $i = 1; $i <= 25; $i++ ) {
				wp_insert_attachment( [ 'post_title' => "E2E bin many $i", 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ], "2026/01/e2e-bin-many-$i.jpg" );
			}
			echo 'E2E_JSON' . wp_json_encode( $files );
		` );
	} );

	test.afterAll( () => {
		wpEvalJson( `${ CLEAN_UP } echo 'E2E_JSON{}';` );
	} );

	test( 'bins, restores and permanently deletes files', async ( {
		admin,
		page,
	} ) => {
		const row = ( name ) =>
			page.getByRole( 'row' ).filter( { hasText: `E2E bin ${ name }` } );
		const message = page.getByTestId( 'snackbar' );
		const dialog = page.getByRole( 'dialog' );
		const status = async ( name ) =>
			( await page.request.get( files[ name ].url ) ).status();
		const act = async ( name, action ) => {
			await row( name ).hover();
			await row( name ).getByRole( 'button', { name: action } ).click();
		};

		await admin.visitAdminPage( 'tools.php', 'page=media-manager-unused' );
		await page.getByRole( 'button', { name: 'Scan media' } ).click();
		expect( await status( 'one' ) ).toBe( 200 );

		// One, then undo.
		await act( 'one', 'Move to bin' );
		await dialog.getByRole( 'button', { name: 'Move to bin' } ).click();
		await expect( message ).toContainText( '1 file moved to the bin' );
		await expect( row( 'one' ) ).toBeHidden();
		expect( await status( 'one' ) ).toBe( 404 );
		await message.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( row( 'one' ) ).toBeVisible();
		expect( await status( 'one' ) ).toBe( 200 );

		// Both, but one has been used since the scan.
		const { page: usedOn } = wpEvalJson( `
			$page = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'E2E bin page', 'post_content' => '<!-- wp:image {"id":${ files.two.id }} --><!-- /wp:image -->' ] );
			echo 'E2E_JSON' . wp_json_encode( [ 'page' => $page ] );
		` );
		await row( 'one' ).getByRole( 'checkbox' ).click();
		await row( 'two' ).getByRole( 'checkbox' ).click();
		await page
			.locator( '.dataviews-bulk-actions' )
			.getByRole( 'button', { name: 'Move to bin' } )
			.click();
		await dialog.getByRole( 'button', { name: 'Move to bin' } ).click();
		await expect( dialog ).toContainText( 'Done: 1. Left alone: 1.' );
		await expect( dialog ).toContainText( 'E2E bin two It’s in use.' );
		await dialog
			.locator( '.media-manager-unused__buttons' )
			.getByRole( 'button', { name: 'Close' } )
			.click();
		await expect( row( 'one' ) ).toBeHidden();
		expect( await status( 'two' ) ).toBe( 200 );

		// Previews still work, though the file isn't public.
		await page.getByRole( 'tab', { name: /^Bin \(\d+\)/ } ).click();
		await expect( row( 'one' ) ).toBeVisible();
		await expect( row( 'two' ) ).toBeHidden();
		await expect
			.poll( () =>
				row( 'one' )
					.locator( 'img' )
					.evaluate( ( image ) => image.naturalWidth )
			)
			.toBeGreaterThan( 0 );

		await act( 'one', 'Restore' );
		await expect( message.last() ).toContainText( '1 file restored' );
		await expect( row( 'one' ) ).toBeHidden();
		expect( await status( 'one' ) ).toBe( 200 );

		// Delete one for good.
		await page.getByRole( 'tab', { name: /^Images/ } ).click();
		await act( 'one', 'Move to bin' );
		await dialog.getByRole( 'button', { name: 'Move to bin' } ).click();
		await expect( row( 'one' ) ).toBeHidden();
		await page.getByRole( 'tab', { name: /^Bin/ } ).click();
		await act( 'one', 'Delete permanently' );
		await dialog
			.getByRole( 'button', { name: 'Delete permanently' } )
			.click();
		await expect( row( 'one' ) ).toBeHidden();
		const left = wpEvalJson(
			`echo 'E2E_JSON' . wp_json_encode( [ 'one' => (bool) get_post( ${ files.one.id } ), 'page' => (bool) get_post( ${ usedOn } ) ] );`
		);
		expect( left ).toEqual( { one: false, page: true } );
	} );

	test( 'changes every file matching the filters, not just the page', async ( {
		admin,
		page,
	} ) => {
		const dialog = page.getByRole( 'dialog' );
		const message = page.getByTestId( 'snackbar' ).last();
		const button = ( name ) => page.getByRole( 'button', { name } );
		const binned = () =>
			wpEvalJson( `
				$binned = get_posts( [ 'post_type' => 'attachment', 'post_status' => \\Eighteen73\\MediaManager\\Bin\\Bin::STATUS, 'numberposts' => -1, 's' => 'E2E bin' ] );
				echo 'E2E_JSON' . wp_json_encode( [ 'titles' => wp_list_pluck( $binned, 'post_title' ) ] );
			` ).titles;

		await admin.visitAdminPage( 'tools.php', 'page=media-manager-unused' );
		await button( /^Scan (media|again)$/ ).click();
		await expect( button( /^Move all \d+ to bin$/ ) ).toBeVisible();
		await page.getByRole( 'searchbox' ).fill( 'E2E bin many' );

		await button( 'Move all 25 to bin' ).click();
		await expect( dialog ).toContainText( '25 files' );
		await expect( dialog ).toContainText(
			'Images · Unused · “E2E bin many”'
		);
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		expect( binned() ).toHaveLength( 0 );

		await button( 'Move all 25 to bin' ).click();
		await button( 'Move all to bin' ).click();
		await expect( message ).toContainText( '25 files moved to the bin' );
		const titles = binned();
		expect( titles ).toHaveLength( 25 );
		expect( titles.every( ( title ) => title.includes( 'many' ) ) ).toBe(
			true
		);

		await message.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( message ).toContainText( '25 files restored' );
		await expect( button( 'Keep all 25' ) ).toBeVisible();

		await button( 'Keep all 25' ).click();
		await dialog.getByRole( 'button', { name: 'Keep all' } ).click();
		await expect( message ).toContainText( '25 files kept' );
		await message.getByRole( 'button', { name: 'Undo' } ).click();

		await button( 'Move all 25 to bin' ).click();
		await button( 'Move all to bin' ).click();
		await page.getByRole( 'tab', { name: /^Bin/ } ).click();
		await page.getByRole( 'searchbox' ).fill( 'many 2' );
		// 2 and 20 to 25.
		await button( 'Delete all 7 permanently' ).click();
		await button( 'Delete all permanently' ).click();
		await expect( message ).toContainText( '7 files permanently deleted' );
		expect( binned() ).toHaveLength( 18 );
	} );
} );
