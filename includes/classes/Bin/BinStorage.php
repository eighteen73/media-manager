<?php
/**
 * Moves files between uploads and the bin's private folder.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Bin;

use Eighteen73\MediaManager\PrivateMedia\PrivateStorage;
use Eighteen73\MediaManager\PrivateMedia\StorageConfig;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The bin's folder has the same layout as uploads, so files can be found and put back by hand.
 */
class BinStorage {

	/**
	 * Folder inside private storage.
	 *
	 * @var string
	 */
	private const FOLDER = 'media-manager-bin';

	/**
	 * Private storage.
	 *
	 * @var PrivateStorage
	 */
	private PrivateStorage $private;

	/**
	 * The bin's folder, once checked.
	 *
	 * @var string
	 */
	private string $root = '';

	/**
	 * Private storage folder that was checked.
	 *
	 * @var string
	 */
	private string $checked = '';

	/**
	 * Constructor.
	 *
	 * @param PrivateStorage|null $private_storage Optional private storage.
	 */
	public function __construct( ?PrivateStorage $private_storage = null ) {
		$this->private = $private_storage ?? new PrivateStorage();
	}

	/**
	 * Check the storage can be used. Call before anything else.
	 *
	 * @return WP_Error|null Why not, if it can't.
	 */
	public function open(): ?WP_Error {
		$path = ( new StorageConfig() )->path() . '|' . get_current_blog_id();
		if ( $this->checked === $path ) {
			return null;
		}

		$root = $this->private->site_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$this->root    = $root . '/' . self::FOLDER;
		$this->checked = $path;

		return null;
	}

	/**
	 * Why files shouldn't be put here, if they shouldn't.
	 *
	 * @return WP_Error|null
	 */
	public static function unsafe(): ?WP_Error {
		return ( new StorageConfig() )->is_lost_on_deploy()
			? new WP_Error(
				'media_manager_bin_not_persistent',
				__( 'The bin is turned off because this site’s private storage folder is replaced each time the site is deployed, so binned files would be lost. Share the folder between releases, or choose another in Settings → Media Manager.', 'media-manager' ),
				[ 'status' => 409 ]
			)
			: null;
	}

	/**
	 * Path of a binned file.
	 *
	 * @param string $file Path relative to uploads.
	 * @return string
	 */
	public function path( string $file ): string {
		return $this->root . '/' . $file;
	}

	/**
	 * Path of a file in uploads.
	 *
	 * @param string $file Path relative to uploads.
	 * @return string
	 */
	public static function uploads_path( string $file ): string {
		return wp_get_upload_dir()['basedir'] . '/' . $file;
	}

	/**
	 * Whether a file is in the bin.
	 *
	 * @param string $file Path relative to uploads.
	 * @return bool
	 */
	public function has( string $file ): bool {
		return is_file( $this->path( $file ) );
	}

	/**
	 * Delete a binned file, and its folders if that empties them.
	 *
	 * @param string $file Path relative to uploads.
	 * @return bool Whether it has gone.
	 */
	public function delete( string $file ): bool {
		$path = $this->path( $file );
		if ( is_file( $path ) ) {
			// Not wp_delete_file(): translation plugins use its filter to stop shared files being deleted.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- The result is checked.
			@unlink( $path );
			clearstatcache( true, $path );
		}
		$this->tidy( $file );

		return ! is_file( $path );
	}

	/**
	 * Remove the folders a file was in, if they're empty.
	 *
	 * @param string $file Path relative to uploads.
	 * @return void
	 */
	public function tidy( string $file ): void {
		$folder = dirname( $file );
		while ( '.' !== $folder && '' !== $folder ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Fails unless empty, which is the point.
			if ( ! @rmdir( $this->path( $folder ) ) ) {
				return;
			}
			$folder = dirname( $folder );
		}
	}

	/**
	 * Move a file. Never overwrites another file.
	 *
	 * @param string $from Absolute path.
	 * @param string $to   Absolute path.
	 * @return WP_Error|null
	 */
	public function move( string $from, string $to ): ?WP_Error {
		clearstatcache();
		$name = wp_basename( $to );

		if ( file_exists( $to ) ) {
			// An earlier attempt stopped between copying this file and removing the original.
			if ( self::is_same( $from, $to ) ) {
				return self::remove( $from ) ? null : self::error( $name );
			}

			return new WP_Error(
				'media_manager_bin_name_taken',
				/* translators: %s: file name. */
				sprintf( __( 'There’s already another file called %s there.', 'media-manager' ), $name ),
				[ 'status' => 409 ]
			);
		}

		$folder = dirname( $to );
		if ( ! wp_mkdir_p( $folder ) ) {
			return self::error( $name );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Local files; every result is checked.
		$from_disk = @stat( $from );
		$to_disk   = @stat( $folder );
		if ( $from_disk && $to_disk && $from_disk['dev'] === $to_disk['dev'] && @rename( $from, $to ) ) {
			return null;
		}

		// On another disk. Copy under a temporary name, so a half-written file is never mistaken for a real one.
		$part = $to . '.media-manager-part';
		if ( ! @copy( $from, $part ) || ! self::is_same( $from, $part ) || ! @rename( $part, $to ) ) {
			@unlink( $part );
			return self::error( $name );
		}
		if ( ! self::remove( $from ) ) {
			@unlink( $to );
			return self::error( $name );
		}
		// phpcs:enable

		return null;
	}

	/**
	 * Whether two files have the same contents.
	 *
	 * @param string $one Absolute path.
	 * @param string $two Absolute path.
	 * @return bool
	 */
	private static function is_same( string $one, string $two ): bool {
		clearstatcache();

		return is_file( $one ) && is_file( $two ) && filesize( $one ) === filesize( $two ) && md5_file( $one ) === md5_file( $two );
	}

	/**
	 * Remove the original after copying it.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private static function remove( string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- The result is checked.
		@unlink( $path );
		clearstatcache( true, $path );

		return ! file_exists( $path );
	}

	/**
	 * Error for a file that couldn't be moved.
	 *
	 * @param string $name File name.
	 * @return WP_Error
	 */
	private static function error( string $name ): WP_Error {
		return new WP_Error(
			'media_manager_bin_move_failed',
			/* translators: %s: file name. */
			sprintf( __( '%s couldn’t be moved. Check the server’s file permissions and free space.', 'media-manager' ), $name ),
			[ 'status' => 500 ]
		);
	}
}
