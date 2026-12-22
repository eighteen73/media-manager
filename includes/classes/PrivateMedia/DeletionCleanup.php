<?php
/**
 * Removes private files when their attachment is deleted.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\PrivateMedia;

defined( 'ABSPATH' ) || exit;

/**
 * Finishes core's file deletion for private media.
 *
 * Core only deletes an attachment's main file if it's inside the uploads
 * directory. Private files aren't, so without this the resized copies are
 * deleted and the original stays in private storage for good.
 */
class DeletionCleanup {

	/**
	 * Main file of each private attachment being deleted, relative to private storage.
	 *
	 * @var array<int, string>
	 */
	private array $files = [];

	/**
	 * Files to keep because another attachment shares them, as path => true.
	 *
	 * @var array<string, bool>
	 */
	private array $shared = [];

	/**
	 * Transition service.
	 *
	 * @var TransitionService
	 */
	private TransitionService $transitions;

	/**
	 * Private storage.
	 *
	 * @var PrivateStorage
	 */
	private PrivateStorage $storage;

	/**
	 * Constructor.
	 *
	 * @param TransitionService|null $transitions Optional transitions.
	 * @param PrivateStorage|null    $storage     Optional storage.
	 */
	public function __construct( ?TransitionService $transitions = null, ?PrivateStorage $storage = null ) {
		$this->transitions = $transitions ?? new TransitionService();
		$this->storage     = $storage ?? new PrivateStorage();
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'delete_attachment', [ $this, 'remember_file' ] );
		add_action( 'deleted_post', [ $this, 'delete_file' ] );
		add_filter( 'wp_delete_file', [ $this, 'keep_shared_file' ] );
	}

	/**
	 * Note the file while the attachment's meta still exists.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function remember_file( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;

		if ( ! $this->transitions->is_private( $attachment_id ) ) {
			return;
		}

		$file                          = $this->transitions->repair_attached_file_meta( $attachment_id );
		$this->files[ $attachment_id ] = $file;

		// Core deletes the resized copies itself, whoever else uses them.
		$folder = dirname( (string) get_attached_file( $attachment_id ) );
		$meta   = wp_get_attachment_metadata( $attachment_id );
		$copies = is_array( $meta ) ? array_column( (array) ( $meta['sizes'] ?? [] ), 'file' ) : [];
		if ( ! empty( $meta['original_image'] ) ) {
			$copies[] = $meta['original_image'];
		}
		$paths = [];
		foreach ( $copies as $copy ) {
			$paths[ wp_normalize_path( $folder . '/' . $copy ) ] = true;
		}

		$this->shared = $this->is_shared( $file, $attachment_id )
			? $this->shared + $paths
			: array_diff_key( $this->shared, $paths );
	}

	/**
	 * Stop a file being deleted while another attachment shares it.
	 *
	 * @param string $path Path about to be deleted.
	 * @return string Empty to keep the file.
	 */
	public function keep_shared_file( $path ) {
		return is_string( $path ) && isset( $this->shared[ wp_normalize_path( $path ) ] ) ? '' : $path;
	}

	/**
	 * Delete the file once the attachment itself has gone.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function delete_file( $post_id ): void {
		$file = $this->files[ (int) $post_id ] ?? '';
		unset( $this->files[ (int) $post_id ] );

		if ( '' !== $file && ! $this->is_shared( $file, (int) $post_id ) ) {
			$this->storage->delete( $file );
		}
	}

	/**
	 * Whether another attachment still uses a file. Translation plugins add one per language.
	 *
	 * @param string $file          Relative path.
	 * @param int    $attachment_id Attachment being deleted.
	 * @return bool
	 */
	private function is_shared( string $file, int $attachment_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be current: the file is about to be deleted.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_wp_attached_file' AND m.meta_value = %s AND p.ID <> %d",
				$file,
				$attachment_id
			)
		);

		// Null means the query failed: keep the file rather than guess.
		return null === $count || (int) $count > 0;
	}
}
