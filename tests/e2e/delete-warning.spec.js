/**
 * @fileoverview Warn before permanently deleting media that is in use.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { wpEvalJson } = require( './utils/wp-cli' );

/*
 * An image used as a page's featured image and in a template part, and an
 * unused one.
 */
const SEED_PHP = `
foreach ( get_posts( array( 'post_type' => array( 'page', 'attachment', 'wp_template_part' ), 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_media_manager_e2e_usage' ) ) as $old ) {
	wp_delete_post( $old->ID, true );
}
$meta = array( '_media_manager_e2e_usage' => 1 );
$image = array( 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'meta_input' => $meta );
$used   = wp_insert_attachment( array_merge( $image, array( 'post_title' => 'Site placeholder' ) ) );
$unused = wp_insert_attachment( array_merge( $image, array( 'post_title' => 'Unused image' ) ) );
$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Home', 'meta_input' => $meta ) );
// set_post_thumbnail() refuses file-less attachments; set the meta directly.
update_post_meta( $page, '_thumbnail_id', $used );
wp_insert_post( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_title' => 'Header', 'post_content' => '<img class="wp-image-' . $used . '"/>', 'meta_input' => $meta ) );
echo 'E2E_JSON' . wp_json_encode( compact( 'used', 'unused', 'page' ) );
`;

/**
 * Answer browser dialogs in order and record their messages.
 *
 * @param {import('@playwright/test').Page} page    Page.
 * @param {boolean[]}                       answers Accept (true) or dismiss (false), in order.
 * @return {string[]} Messages, filled in as dialogs appear.
 */
function answerDialogs( page, answers ) {
	const messages = [];
	page.on( 'dialog', async ( dialog ) => {
		const accept = answers[ messages.length ] ?? false;
		messages.push( dialog.message() );
		await ( accept ? dialog.accept() : dialog.dismiss() );
	} );
	return messages;
}

test.describe( 'Delete warning for media in use', () => {
	let ids;

	test.beforeEach( () => {
		ids = wpEvalJson( SEED_PHP );
	} );

	test( 'list view: warns, and cancelling keeps the file', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const messages = answerDialogs( page, [ false ] );

		await page
			.locator( `a.submitdelete[href*="post=${ ids.used }&"]` )
			.dispatchEvent( 'click' );

		await expect.poll( () => messages.length ).toBe( 1 );
		expect( messages[ 0 ] ).toContain( '“Site placeholder” is used in:' );
		expect( messages[ 0 ] ).toContain( 'Featured image of “Home” (Page)' );
		expect( messages[ 0 ] ).toContain( 'Content of “Header”' );

		await page.waitForTimeout( 500 );
		expect( messages ).toHaveLength( 1 );
		await expect( page.locator( `#post-${ ids.used }` ) ).toBeVisible();
	} );

	test( 'list view: confirming hands over to core’s own confirmation', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const messages = answerDialogs( page, [ true, true ] );

		await Promise.all( [
			page.waitForURL( /upload\.php\?.*deleted=1/ ),
			page
				.locator( `a.submitdelete[href*="post=${ ids.used }&"]` )
				.dispatchEvent( 'click' ),
		] );

		expect( messages ).toHaveLength( 2 );
		expect( messages[ 0 ] ).toContain( 'is used in' );
		expect( messages[ 1 ] ).toContain( 'permanently delete' );
		await expect( page.locator( `#post-${ ids.used }` ) ).toHaveCount( 0 );
	} );

	test( 'list view: an unused file only gets core’s confirmation', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const messages = answerDialogs( page, [ false ] );

		await page
			.locator( `a.submitdelete[href*="post=${ ids.unused }&"]` )
			.dispatchEvent( 'click' );

		await expect.poll( () => messages.length ).toBe( 1 );
		expect( messages[ 0 ] ).not.toContain( 'is used in' );
		expect( messages[ 0 ] ).toContain( 'permanently delete' );
	} );

	test( 'attachment details modal: warns before deleting', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'upload.php', 'mode=grid' );
		const messages = answerDialogs( page, [ false ] );

		await page
			.locator( `.attachments .attachment[data-id="${ ids.used }"]` )
			.click();
		await page.locator( '.media-modal .delete-attachment' ).click();

		await expect.poll( () => messages.length ).toBe( 1 );
		expect( messages[ 0 ] ).toContain( 'Featured image of “Home” (Page)' );
	} );

	test( 'attachment edit screen: warns before deleting', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'post.php', `post=${ ids.used }&action=edit` );
		const messages = answerDialogs( page, [ false ] );

		await page.locator( '#delete-action a.submitdelete' ).click();

		await expect.poll( () => messages.length ).toBe( 1 );
		expect( messages[ 0 ] ).toContain( '“Site placeholder” is used in:' );
		await expect( page ).toHaveURL( /action=edit/ );
	} );

	test( 'list view bulk delete: summarises the files in use', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const messages = answerDialogs( page, [ false ] );

		await page.locator( `#cb-select-${ ids.used }` ).check();
		await page.locator( `#cb-select-${ ids.unused }` ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'delete' );
		await page.locator( '#doaction' ).click();

		await expect.poll( () => messages.length ).toBe( 1 );
		expect( messages[ 0 ] ).toContain( '1 of the selected files is in use:' );
		expect( messages[ 0 ] ).toContain( '“Site placeholder” (used in 2 places)' );
		await expect( page.locator( `#post-${ ids.used }` ) ).toBeVisible();
	} );

	test( 'grid bulk select: warns before deleting', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'upload.php', 'mode=grid' );
		const messages = answerDialogs( page, [ false ] );

		await page.getByRole( 'button', { name: 'Bulk select' } ).click();
		await page
			.locator( `.attachments .attachment[data-id="${ ids.used }"]` )
			.click();
		await page.locator( '.delete-selected-button' ).click();

		await expect.poll( () => messages.length ).toBe( 1 );
		expect( messages[ 0 ] ).toContain( '“Site placeholder” is used in:' );
	} );
} );
