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
	}

	/**
	 * Note the file while the attachment's meta still exists.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function remember_file( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;

		if ( $this->transitions->is_private( $attachment_id ) ) {
			$this->files[ $attachment_id ] = $this->transitions->repair_attached_file_meta( $attachment_id );
		}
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

		if ( '' !== $file ) {
			$this->storage->delete( $file );
		}
	}
}
