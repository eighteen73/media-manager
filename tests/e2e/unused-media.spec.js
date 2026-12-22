/**
 * @fileoverview Tools → Unused Media: scan, list, keep, mentions and export.
 */

const { readFileSync } = require( 'fs' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { wpEvalJson } = require( './utils/wp-cli' );

const CLEAN_UP = `
	foreach ( get_posts( [ 'post_type' => [ 'attachment', 'page' ], 'post_status' => 'any', 'numberposts' => -1, 's' => 'E2E unused' ] ) as $post ) { wp_delete_post( $post->ID, true ); }
	foreach ( get_terms( [ 'taxonomy' => \\Eighteen73\\MediaManager\\Folders\\FolderTaxonomy::NAME, 'hide_empty' => false, 'name' => 'E2E unused folder' ] ) as $term ) { wp_delete_term( $term->term_id, $term->taxonomy ); }
	delete_option( 'media_manager_usage_scan' );
	delete_option( 'media_manager_usage_results' );
`;

test.describe( 'Unused media', () => {
	test.beforeAll( () => {
		wpEvalJson( `${ CLEAN_UP }
			$add = function ( $name, $type ) {
				$id = wp_insert_attachment( [ 'post_title' => 'E2E unused ' . $name, 'post_mime_type' => $type, 'post_status' => 'inherit' ], '2026/01/e2e-' . $name );
				update_post_meta( $id, '_wp_attachment_metadata', [ 'filesize' => 5000000000 ] );
				return $id;
			};
			$used = $add( 'used.jpg', 'image/jpeg' );
			$add( 'one.jpg', 'image/jpeg' );
			$add( 'two.jpg', 'image/jpeg' );
			$add( 'form.pdf', 'application/pdf' );
			wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'E2E unused page', 'post_content' => '<!-- wp:image {"id":' . $used . '} --><!-- /wp:image -->' ] );
			echo 'E2E_JSON' . wp_json_encode( [ 'used' => $used ] );
		` );
	} );

	test.afterAll( () => {
		wpEvalJson( `${ CLEAN_UP } echo 'E2E_JSON{}';` );
	} );

	test( 'scans, lists, keeps and exports', async ( { admin, page } ) => {
		const row = ( name ) =>
			page.getByRole( 'row' ).filter( { hasText: `e2e-${ name }` } );
		const message = page.getByTestId( 'snackbar' );

		await admin.visitAdminPage( 'tools.php', 'page=media-manager-unused' );
		await page.getByRole( 'button', { name: 'Scan media' } ).click();
		await expect( row( 'one.jpg' ) ).toBeVisible();
		await expect( row( 'two.jpg' ) ).toBeVisible();
		await expect( row( 'used.jpg' ) ).toBeHidden();
		await expect( row( 'form.pdf' ) ).toBeHidden();

		// Keep both, then undo.
		await row( 'one.jpg' ).getByRole( 'checkbox' ).click();
		await row( 'two.jpg' ).getByRole( 'checkbox' ).click();
		await page
			.locator( '.dataviews-bulk-actions' )
			.getByRole( 'button', { name: 'Keep' } )
			.click();
		await expect( message ).toContainText( '2 files kept' );
		await expect( row( 'one.jpg' ) ).toBeHidden();
		await message.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( row( 'one.jpg' ) ).toBeVisible();

		// Keep one from its row.
		await row( 'two.jpg' ).hover();
		await row( 'two.jpg' ).getByRole( 'button', { name: 'Keep' } ).click();
		await expect( row( 'two.jpg' ) ).toBeHidden();

		// The export matches the list.
		const download = page.waitForEvent( 'download' );
		await page.getByRole( 'link', { name: 'Export CSV' } ).click();
		const csv = readFileSync( await ( await download ).path(), 'utf8' );
		expect( csv ).toContain( 'e2e-one.jpg' );
		expect( csv ).not.toContain( 'e2e-two.jpg' );
		expect( csv ).not.toContain( 'e2e-used.jpg' );

		// Without the status filter, used files show where they're mentioned.
		await page.getByText( 'Reset', { exact: true } ).click();
		await expect( row( 'two.jpg' ) ).toContainText( 'Kept' );
		await row( 'used.jpg' ).hover();
		await row( 'used.jpg' )
			.getByRole( 'button', { name: 'Where it’s mentioned' } )
			.click();
		await expect(
			page.getByRole( 'dialog' ).getByRole( 'link', {
				name: 'Content of “E2E unused page” (Page)',
			} )
		).toBeVisible();
		await page.keyboard.press( 'Escape' );

		await page.getByRole( 'tab', { name: /^Documents/ } ).click();
		await expect( row( 'form.pdf' ) ).toBeVisible();
		await expect(
			page.locator( '.components-notice' ).getByText( 'often linked from emails' )
		).toBeVisible();
	} );

	test( 'folders can be left out of the list', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'upload.php' );
		await page.getByRole( 'button', { name: 'Add Folder' } ).click();
		await page.getByLabel( 'Name', { exact: true } ).fill( 'E2E unused folder' );
		// Another spec may have left a folder selected, which would be the default parent.
		await page.getByLabel( 'Parent Folder' ).selectOption( { label: 'None' } );
		await page.getByLabel( 'Never list these files as unused' ).check();
		await page.getByRole( 'button', { name: 'Create folder' } ).click();
		await expect( page.locator( '.media-manager-modal' ) ).toBeHidden();

		await page
			.locator( '#media-manager-folder-root' )
			.getByText( 'E2E unused folder' )
			.click();
		await page.getByRole( 'button', { name: 'Edit folder' } ).click();
		await expect(
			page.getByLabel( 'Never list these files as unused' )
		).toBeChecked();
	} );
} );
