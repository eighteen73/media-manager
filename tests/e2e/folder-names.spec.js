/**
 * @fileoverview Folder names with "&" show as "&", not "&amp;", in the Folders UI.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { wpEvalJson } = require( './utils/wp-cli' );

const TITLE = 'Delivery & Returns';

/*
 * Reproduces the reported site: the title is stored encoded, an earlier page
 * with the same title was permanently deleted (leaving an orphaned folder),
 * and a second live page shares the title.
 */
const SEED_PHP = `
$settings = get_option( 'media_manager_settings', array() );
if ( ! is_array( $settings ) ) { $settings = array(); }
$settings['generated_media_folders'] = array( 'page' => true );
update_option( 'media_manager_settings', $settings );

$title = 'Delivery &amp; Returns';
foreach ( get_posts( array( 'post_type' => array( 'page', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_media_manager_e2e' ) ) as $old ) {
	wp_delete_post( $old->ID, true );
}
foreach ( get_terms( array( 'taxonomy' => 'media_manager_folder', 'hide_empty' => false ) ) as $term ) {
	if ( 0 === strpos( html_entity_decode( $term->name ), 'Delivery & Returns' ) ) {
		wp_delete_term( $term->term_id, 'media_manager_folder' );
	}
}

$page = array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'meta_input' => array( '_media_manager_e2e' => 1 ) );
$deleted = wp_insert_post( $page );
wp_delete_post( $deleted, true );
$live   = wp_insert_post( $page );
$second = wp_insert_post( $page );

$attachment = wp_insert_attachment( array(
	'post_title'     => 'Folder names e2e',
	'post_mime_type' => 'image/jpeg',
	'post_status'    => 'inherit',
	'meta_input'     => array( '_media_manager_e2e' => 1 ),
) );

echo 'E2E_JSON' . wp_json_encode( compact( 'deleted', 'live', 'second', 'attachment' ) );
`;

test.describe( 'Folder names with HTML entities', () => {
	let ids;

	test.beforeAll( () => {
		ids = wpEvalJson( SEED_PHP );
	} );

	test( 'attachment Folders metabox shows "&" and hides the orphaned folder', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'post.php',
			`post=${ ids.attachment }&action=edit`
		);
		const metabox = page.locator( '#media-manager-attachment-folders' );

		await expect(
			metabox.getByLabel( TITLE, { exact: true } )
		).toBeVisible();
		await expect(
			metabox.getByLabel( `${ TITLE } (#${ ids.second })`, {
				exact: true,
			} )
		).toBeVisible();
		await expect(
			metabox.getByLabel( `${ TITLE } (#${ ids.deleted })`, {
				exact: true,
			} )
		).toHaveCount( 0 );
		await expect( metabox ).not.toContainText( '&amp;' );
	} );

	test( 'media modal Folders field and folder tree show "&"', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'upload.php', 'mode=grid' );

		// Folder tree: expand the "Pages" system folder.
		const tree = page.locator( '#media-manager-folder-root' );
		await tree
			.locator( '.media-manager-folder-nav', { hasText: 'Pages' } )
			.locator( '.media-manager-folder-nav__open-close' )
			.click();
		await expect(
			tree.getByText( TITLE, { exact: true } )
		).toBeVisible();
		await expect( tree ).not.toContainText( '&amp;' );

		// Attachment details modal › Folders.
		await page
			.locator( `.attachments .attachment[data-id="${ ids.attachment }"]` )
			.click();
		const field = page.locator(
			'.media-modal .media-manager-attachment-folders--modal'
		);
		await expect(
			field.getByLabel( TITLE, { exact: true } )
		).toBeVisible();
		await expect( field ).not.toContainText( '&amp;' );
	} );
} );
