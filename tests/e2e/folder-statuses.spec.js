/**
 * @fileoverview Folders for unpublished pages are hidden from the Folders picker.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { wpEvalJson } = require( './utils/wp-cli' );

const SEED_PHP = `
$settings = get_option( 'media_manager_settings', array() );
if ( ! is_array( $settings ) ) { $settings = array(); }
$settings['generated_media_folders'] = array( 'page' => true );
update_option( 'media_manager_settings', $settings );

foreach ( get_posts( array( 'post_type' => array( 'page', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_media_manager_e2e_status' ) ) as $old ) {
	wp_delete_post( $old->ID, true );
}
foreach ( get_terms( array( 'taxonomy' => 'media_manager_folder', 'hide_empty' => false ) ) as $term ) {
	if ( in_array( $term->name, array( 'Live page', 'Style check', 'Hero block test' ), true ) ) {
		wp_delete_term( $term->term_id, 'media_manager_folder' );
	}
}

$meta = array( '_media_manager_e2e_status' => 1 );
$page = array( 'post_type' => 'page', 'post_status' => 'publish', 'meta_input' => $meta );
$live  = wp_insert_post( array_merge( $page, array( 'post_title' => 'Live page' ) ) );
$draft = wp_insert_post( array_merge( $page, array( 'post_title' => 'Style check' ) ) );
wp_update_post( array( 'ID' => $draft, 'post_status' => 'draft' ) );
$never = wp_insert_post( array_merge( $page, array( 'post_title' => 'Hero block test', 'post_status' => 'draft' ) ) );

$attachment = wp_insert_attachment( array( 'post_title' => 'Status e2e', 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'meta_input' => $meta ) );
echo 'E2E_JSON' . wp_json_encode( compact( 'live', 'draft', 'never', 'attachment' ) );
`;

test.describe( 'Folders for unpublished pages', () => {
	let ids;

	test.beforeAll( () => {
		ids = wpEvalJson( SEED_PHP );
	} );

	test( 'only published pages are offered in the Folders metabox', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'post.php',
			`post=${ ids.attachment }&action=edit`
		);
		const metabox = page.locator( '#media-manager-attachment-folders' );

		await expect(
			metabox.getByLabel( 'Live page', { exact: true } )
		).toBeVisible();
		// Published then moved back to draft: folder kept but hidden.
		await expect(
			metabox.getByLabel( 'Style check', { exact: true } )
		).toHaveCount( 0 );
		// Never published: no folder at all.
		await expect(
			metabox.getByLabel( 'Hero block test', { exact: true } )
		).toHaveCount( 0 );
	} );
} );
