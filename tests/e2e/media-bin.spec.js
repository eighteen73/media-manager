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

		const toolbar = page.locator( '.dataviews-bulk-actions' );
		// The same text is also announced to screen readers.
		const bar = page.locator( '.media-manager-unused__selection' );
		const selectAll = async ( count ) => {
			await page
				.getByRole( 'columnheader' )
				.getByRole( 'checkbox', { name: 'Select all' } )
				.click();
			await button( `Select all ${ count } matching files` ).click();
			await expect(
				bar
			).toContainText( `All ${ count } matching files are selected.` );
		};
		const choose = ( name ) =>
			toolbar.getByRole( 'button', { name } ).click();
		const confirm = ( name ) =>
			dialog.getByRole( 'button', { name } ).click();

		await admin.visitAdminPage( 'tools.php', 'page=media-manager-unused' );
		await button( /^Scan (media|again)$/ ).click();
		await expect( page.getByText( /^\d+ unused files/ ) ).toBeVisible();
		await page.getByRole( 'searchbox' ).fill( 'E2E bin many' );
		await expect( page.getByText( '20 of 25 items' ) ).toBeVisible();

		// Selecting part of a page doesn't offer the rest, and nor does changing your mind.
		const rows = page.locator( 'tbody' ).getByRole( 'checkbox' );
		await rows.first().click();
		await expect( button( /^Select all \d+/ ) ).toBeHidden();
		await rows.first().click();
		await selectAll( 25 );
		await rows.first().click();
		await expect( bar ).toBeHidden();
		await rows.first().click();
		await expect( button( 'Select all 25 matching files' ) ).toBeVisible();
		await button( 'Select all 25 matching files' ).click();

		// A row's own button still means that row.
		const row = page.getByRole( 'row' ).filter( { hasText: 'many 25' } );
		await row.hover();
		await row.getByRole( 'button', { name: 'Move to bin' } ).click();
		await expect( dialog ).toContainText( '1 file' );
		await confirm( 'Cancel' );

		await choose( 'Move to bin' );
		await expect( dialog ).toContainText( '25 files' );
		await expect( dialog ).toContainText(
			'Images · Unused · “E2E bin many”'
		);
		await confirm( 'Cancel' );
		expect( binned() ).toHaveLength( 0 );

		await choose( 'Move to bin' );
		await confirm( 'Move all to bin' );
		await expect( message ).toContainText( '25 files moved to the bin' );
		const titles = binned();
		expect( titles ).toHaveLength( 25 );
		expect( titles.every( ( title ) => title.includes( 'many' ) ) ).toBe(
			true
		);

		await message.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( message ).toContainText( '25 files restored' );

		await selectAll( 25 );
		await choose( 'Keep' );
		await confirm( 'Keep all' );
		await expect( message ).toContainText( '25 files kept' );
		await message.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( message ).toContainText( 'no longer kept' );

		// Going to another page starts again.
		await selectAll( 25 );
		await button( 'Next page' ).click();
		await expect( page.getByText( 'E2E bin many 1', { exact: true } ) ).toBeVisible();
		await expect( bar ).toBeHidden();
		await button( 'Previous page' ).click();
		await expect( page.getByText( 'E2E bin many 25', { exact: true } ) ).toBeVisible();

		await selectAll( 25 );
		await choose( 'Move to bin' );
		await confirm( 'Move all to bin' );
		await expect( message ).toContainText( '25 files moved to the bin' );
		await page.getByRole( 'tab', { name: /^Bin/ } ).click();
		await expect( page.getByText( '20 of 25 items' ) ).toBeVisible();
		await selectAll( 25 );
		await choose( 'Delete permanently' );
		await expect( dialog ).toContainText( '25 files' );
		await confirm( 'Delete all permanently' );
		await expect( message ).toContainText( '25 files permanently deleted' );
		expect( binned() ).toHaveLength( 0 );
	} );
} );
