<?php
/**
 * Tools → Unused Media.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Admin;

use Eighteen73\MediaManager\Bin\Bin;
use Eighteen73\MediaManager\Permissions\Capabilities;
use Eighteen73\MediaManager\Permissions\EffectiveAcl;
use Eighteen73\MediaManager\Rest\UnusedMediaController;
use Eighteen73\MediaManager\Usage\MediaList;
use Eighteen73\MediaManager\Usage\MediaReport;
use Eighteen73\MediaManager\Usage\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Screen that lists media with no use found and the bin, with its CSV export and previews of binned images.
 */
class UnusedMedia {

	/**
	 * Page slug.
	 *
	 * @var string
	 */
	public const PAGE = 'media-manager-unused';

	/**
	 * Export action and nonce name.
	 *
	 * @var string
	 */
	public const EXPORT = 'media_manager_unused_csv';

	/**
	 * Preview action and nonce name.
	 *
	 * @var string
	 */
	private const PREVIEW = 'media_manager_bin_preview';

	/**
	 * Page hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_page' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'admin_post_' . self::EXPORT, [ $this, 'export' ] );
		add_action( 'admin_post_' . self::PREVIEW, [ $this, 'preview' ] );
	}

	/**
	 * Add the page under Tools.
	 *
	 * @return void
	 */
	public function add_page(): void {
		$this->hook = (string) add_management_page(
			__( 'Unused Media', 'media-manager' ),
			__( 'Unused Media', 'media-manager' ),
			Capabilities::CLEANUP,
			self::PAGE,
			[ $this, 'render' ]
		);
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$unavailable = Scanner::unavailable();

		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		if ( $unavailable ) {
			wp_admin_notice( esc_html( $unavailable->get_error_message() ), [ 'type' => 'info' ] );
		} else {
			echo '<div id="media-manager-unused"></div>';
			wp_admin_notice(
				esc_html__( 'This screen needs JavaScript.', 'media-manager' ),
				[
					'type'               => 'error',
					'additional_classes' => [ 'hide-if-js' ],
				]
			);
		}
		echo '</div>';
	}

	/**
	 * Load the screen's script. It's large, so it isn't loaded anywhere else.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ): void {
		$asset_file = MEDIA_MANAGER_PATH . 'build/unused-media.asset.php';
		if ( ! $this->hook || $hook_suffix !== $this->hook || Scanner::unavailable() || ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;
		wp_enqueue_script( 'media-manager-unused', MEDIA_MANAGER_URL . 'build/unused-media.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'media-manager-unused', 'media-manager' );
		wp_add_inline_script(
			'media-manager-unused',
			'window.mediaManagerUnused = ' . wp_json_encode(
				[
					'scan'      => ( new UnusedMediaController() )->scan_state(),
					'binned'    => Bin::count(),
					'exportUrl' => add_query_arg(
						[
							'action'   => self::EXPORT,
							'_wpnonce' => wp_create_nonce( self::EXPORT ),
						],
						admin_url( 'admin-post.php' )
					),
				],
				JSON_HEX_TAG | JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);

		wp_enqueue_style( 'media-manager-unused', MEDIA_MANAGER_URL . 'build/unused-media.css', [ 'wp-components' ], $asset['version'] );
		wp_style_add_data( 'media-manager-unused', 'rtl', 'replace' );
	}

	/**
	 * Address of a binned image's preview. Its file isn't public any more.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function preview_url( int $id ): string {
		return add_query_arg(
			[
				'action'   => self::PREVIEW,
				'id'       => $id,
				'_wpnonce' => wp_create_nonce( self::PREVIEW ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Send a small version of a binned image.
	 *
	 * @return void
	 */
	public function preview(): void {
		check_admin_referer( self::PREVIEW );

		$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$path = current_user_can( Capabilities::CLEANUP ) && ( new EffectiveAcl() )->can_view_attachment( $id ) ? ( new Bin() )->preview( $id ) : '';
		if ( '' === $path ) {
			wp_die( '', '', [ 'response' => 404 ] );
		}

		// The nonce is in the address, so the browser's copy is only used by this person for now.
		header( 'Cache-Control: private, max-age=3600' );
		header( 'Content-Type: ' . wp_check_filetype( $path, wp_get_mime_types() )['type'] );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Sent straight to the browser.
		readfile( $path );
		exit;
	}

	/**
	 * Download the files matching the screen's filters.
	 *
	 * @return void
	 */
	public function export(): void {
		check_admin_referer( self::EXPORT );

		$controller = new UnusedMediaController();
		$allowed    = $controller->permissions_check();
		$report     = is_wp_error( $allowed ) ? $allowed : $controller->report();
		if ( is_wp_error( $report ) ) {
			wp_die( esc_html( $report->get_error_message() ), '', [ 'response' => (int) ( $report->get_error_data()['status'] ?? 403 ) ] );
		}

		$args = [];
		foreach ( $controller->get_collection_params() as $name => $schema ) {
			$value         = isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : $schema['default'];
			$args[ $name ] = is_wp_error( rest_validate_value_from_schema( $value, $schema, $name ) ) ? $schema['default'] : rest_sanitize_value_from_schema( $value, $schema, $name );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( sprintf( 'Content-Disposition: attachment; filename="%s"', sanitize_file_name( sprintf( '%s-%s-%s.csv', $args['status'] ? $args['status'] : 'all', $args['kind'], wp_date( 'Y-m-d' ) ) ) ) );

		// phpcs:disable WordPress.WP.AlternativeFunctions -- Written straight to the response.
		$output = fopen( 'php://output', 'w' );
		$this->write_csv( $output, new MediaList( $report ), $args );
		fclose( $output );
		// phpcs:enable
		exit;
	}

	/**
	 * Write files as CSV.
	 *
	 * @param resource  $output Stream.
	 * @param MediaList $files  List.
	 * @param array     $args   Filters for MediaList::find().
	 * @return void
	 */
	public function write_csv( $output, MediaList $files, array $args ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Written straight to the response.
		// Without this mark Excel misreads accented characters.
		fwrite( $output, "\xEF\xBB\xBF" );

		$header = [
			__( 'ID', 'media-manager' ),
			__( 'File', 'media-manager' ),
			__( 'Title', 'media-manager' ),
			__( 'Type', 'media-manager' ),
			__( 'Size (bytes)', 'media-manager' ),
			__( 'Uploaded', 'media-manager' ),
			__( 'Uploaded to', 'media-manager' ),
			__( 'Folders', 'media-manager' ),
			__( 'Status', 'media-manager' ),
			__( 'Notes', 'media-manager' ),
			__( 'Link', 'media-manager' ),
		];
		fputcsv( $output, $header, ',', '"', '' );

		$labels = [
			MediaReport::UNUSED    => __( 'Unused', 'media-manager' ),
			MediaReport::POSSIBLE  => __( 'Possibly used', 'media-manager' ),
			MediaReport::PROTECTED => __( 'Protected', 'media-manager' ),
			MediaReport::USED      => __( 'In use', 'media-manager' ),
			MediaReport::UNCHECKED => __( 'Not checked yet', 'media-manager' ),
		];

		$written = 0;
		foreach ( $files->files( $files->find( $args )['ids'] ) as $file ) {
			$row = [
				$file['id'],
				$file['file'],
				$file['title'],
				$file['type'],
				$file['size'] ? $file['size'] : '',
				substr( $file['uploaded'], 0, 10 ),
				$file['parent'] ? MediaList::plain( $file['parent']->post_title ) : '',
				implode( ', ', $file['folders'] ),
				$labels[ $file['status'] ],
				implode( '; ', $file['notes'] ),
				admin_url( 'post.php?action=edit&post=' . $file['id'] ),
			];
			fputcsv( $output, array_map( [ __CLASS__, 'cell' ], $row ), ',', '"', '' );

			// Posts read for "Uploaded to" would otherwise pile up in memory.
			++$written;
			if ( 0 === $written % 1000 && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
		// phpcs:enable
	}

	/**
	 * Stop spreadsheets running text that starts like a formula.
	 *
	 * @param int|string $value Value.
	 * @return string
	 */
	private static function cell( $value ): string {
		return (string) preg_replace( '/^(?=[=+\-@\t\r])/', "'", (string) $value );
	}
}
