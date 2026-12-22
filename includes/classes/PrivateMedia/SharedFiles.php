<?php
/**
 * Keeps attachments that share a private file private, and unrelated ones from sharing.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\PrivateMedia;

use Eighteen73\MediaManager\Bin\AttachmentFiles;
use Eighteen73\MediaManager\Bin\BinStorage;
use Eighteen73\MediaManager\Folders\UploadAssignment;

defined( 'ABSPATH' ) || exit;

/**
 * Watches for attachments being given a file.
 *
 * Public and private files have the same relative paths, so the path is what ties
 * one language's attachment to another's.
 */
class SharedFiles {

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
		add_action( 'added_post_meta', [ $this, 'on_file_set' ], 10, 3 );
		add_action( 'updated_post_meta', [ $this, 'on_file_set' ], 10, 3 );
		add_action( 'deleted_post_meta', [ $this, 'on_file_unset' ], 10, 3 );
		add_filter( 'wp_unique_filename', [ $this, 'reserve_name' ], 11, 3 );
	}

	/**
	 * Make an attachment private if the file it's been given is.
	 *
	 * @param int    $meta_id  Meta ID.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public function on_file_set( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id );

		if ( '_wp_attached_file' === $meta_key && 'attachment' === get_post_type( (int) $post_id ) ) {
			AttachmentFiles::forget();
			$this->transitions->follow_private_file( (int) $post_id );
		}
	}

	/**
	 * Note that an attachment no longer has a file.
	 *
	 * @param int[]  $meta_ids Meta IDs.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public function on_file_unset( $meta_ids, $post_id, $meta_key ): void {
		unset( $meta_ids, $post_id );

		if ( '_wp_attached_file' === $meta_key ) {
			AttachmentFiles::forget();
		}
	}

	/**
	 * Keep a public upload from taking a private file's name, and the other way round.
	 *
	 * @param string $filename Unique file name.
	 * @param string $ext      Extension.
	 * @param string $dir      Folder it will be saved in.
	 * @return string
	 */
	public function reserve_name( $filename, $ext, $dir ) {
		unset( $ext );

		$private = $this->storage->site_root();
		if ( is_wp_error( $private ) ) {
			return $filename;
		}

		$private = trailingslashit( wp_normalize_path( $private ) );
		$public  = trailingslashit( wp_normalize_path( UploadAssignment::public_basedir() ) );
		$folder  = trailingslashit( wp_normalize_path( $dir ) );

		if ( 0 === strpos( $folder, $private ) ) {
			$folder = substr( $folder, strlen( $private ) );
		} elseif ( 0 === strpos( $folder, $public ) ) {
			$folder = substr( $folder, strlen( $public ) );
		} else {
			return $filename;
		}

		$bin    = new BinStorage( $this->storage );
		$bin    = $bin->open() ? null : $bin;
		$parts  = pathinfo( $filename );
		$unique = $filename;
		$number = 0;
		while ( ( $number || ! file_exists( trailingslashit( $dir ) . $unique ) )
			&& ( file_exists( $public . $folder . $unique ) || file_exists( $private . $folder . $unique ) || ( $bin && $bin->has( $folder . $unique ) ) ) ) {
			++$number;
			$unique = $parts['filename'] . '-' . $number . ( isset( $parts['extension'] ) ? '.' . $parts['extension'] : '' );
		}

		return $unique;
	}
}
