<?php
/**
 * Every file that belongs to an attachment.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Bin;

use Eighteen73\MediaManager\Usage\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Lists attachments' files, leaving out any that another attachment needs.
 *
 * Imported libraries can hold "photo-300x200.jpg" as a file of its own as well as
 * a resized copy of "photo.jpg", so names alone don't show who owns a file.
 */
class AttachmentFiles {

	/**
	 * Attachments that could share files, keyed by folder and name without size or extension.
	 *
	 * @var array<string, int[]>|null
	 */
	private ?array $similar = null;

	/**
	 * Seconds that references() can reuse what it read, so that moving many files doesn't read it for each.
	 *
	 * @var int
	 */
	private const RECENT = 5;

	/**
	 * What references() last read.
	 *
	 * @var array{site: int, time: float, similar: array<string, int[]>}|null
	 */
	private static ?array $recent = null;

	/**
	 * Read paths again next time, because one has changed.
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$recent = null;
	}

	/**
	 * Files that belong to some attachments and no others.
	 *
	 * @param int[] $ids Attachments that share a file.
	 * @return string[] Paths relative to uploads.
	 */
	public function owned( array $ids ): array {
		$files = [];
		foreach ( $ids as $id ) {
			$files = array_merge( $files, self::of( $id ) );
		}

		$others = [];
		foreach ( array_unique( array_map( [ __CLASS__, 'key' ], $files ) ) as $key ) {
			$others = array_merge( $others, $this->similar()[ $key ] ?? [] );
		}

		foreach ( array_diff( array_unique( $others ), $ids ) as $other ) {
			$files = array_diff( $files, self::of( $other ) );
		}

		return array_values( array_unique( $files ) );
	}

	/**
	 * Files an attachment refers to.
	 *
	 * @param int $id Attachment ID.
	 * @return string[] Paths relative to uploads. Empty if its file isn't in uploads.
	 */
	public static function of( int $id ): array {
		$main = get_post_meta( $id, '_wp_attached_file', true );
		if ( ! is_string( $main ) || ! self::is_safe( $main ) ) {
			return [];
		}

		$meta    = get_post_meta( $id, '_wp_attachment_metadata', true );
		$meta    = is_array( $meta ) ? $meta : [];
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$names   = [];

		// The same keys core deletes in wp_delete_attachment_files().
		foreach ( [ 'thumb', 'original_image', 'source_image', 'animated_video', 'animated_video_poster' ] as $key ) {
			$names[] = $meta[ $key ] ?? '';
		}

		$images = array_merge( [ $meta ], array_values( (array) ( $meta['sizes'] ?? [] ) ), is_array( $backups ) ? array_values( $backups ) : [] );
		foreach ( $images as $index => $image ) {
			if ( ! is_array( $image ) ) {
				continue;
			}
			if ( $index > 0 ) {
				$names[] = $image['file'] ?? '';
			}
			// Copies in other formats, from the Modern Image Formats plugin.
			foreach ( (array) ( $image['sources'] ?? [] ) as $source ) {
				$names[] = is_array( $source ) ? ( $source['file'] ?? '' ) : '';
			}
		}

		$folder = dirname( $main );
		$folder = '.' === $folder ? '' : $folder . '/';
		$files  = [ $main ];
		foreach ( $names as $name ) {
			if ( is_string( $name ) && '' !== $name && self::is_safe( $folder . wp_basename( $name ) ) ) {
				$files[] = $folder . wp_basename( $name );
			}
		}

		// Image optimisers add these without recording them.
		foreach ( $files as $file ) {
			if ( preg_match( '/\.(?:jpe?g|png|gif)$/i', $file ) ) {
				array_push( $files, $file . '.webp', $file . '.avif' );
			}
		}

		return array_values( array_unique( $files ) );
	}

	/**
	 * Attachments, other than binned ones, that refer to any of these files.
	 *
	 * @param string[] $files Paths relative to uploads.
	 * @return array<int, string[]> Which of the files each refers to, keyed by attachment ID.
	 */
	public static function references( array $files ): array {
		$site = get_current_blog_id();
		if ( ! self::$recent || self::$recent['site'] !== $site || microtime( true ) - self::$recent['time'] > self::RECENT ) {
			self::$recent = [
				'site'    => $site,
				'time'    => microtime( true ),
				'similar' => self::read_similar(),
			];
		}

		$ids = [];
		foreach ( array_unique( array_map( [ __CLASS__, 'key' ], $files ) ) as $key ) {
			$ids = array_merge( $ids, self::$recent['similar'][ $key ] ?? [] );
		}

		$references = [];
		foreach ( array_unique( $ids ) as $id ) {
			$shared = array_values( array_intersect( $files, self::of( $id ) ) );
			if ( $shared ) {
				$references[ $id ] = $shared;
			}
		}

		return $references;
	}

	/**
	 * Whether a path stays inside the folder it's relative to.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function is_safe( string $path ): bool {
		return '' !== $path && '/' !== $path[0] && 0 === validate_file( $path ) && false === strpos( $path, '://' ) && false === strpos( $path, '\\' );
	}

	/**
	 * Attachments that could share files.
	 *
	 * Binned ones no longer have a claim on what's left in uploads.
	 *
	 * @return array<string, int[]>
	 */
	private function similar(): array {
		if ( null === $this->similar ) {
			$this->similar = self::read_similar();
		}

		return $this->similar;
	}

	/**
	 * Read every attachment's path.
	 *
	 * @return array<string, int[]>
	 */
	private static function read_similar(): array {
		$similar = [];
		$rows    = Database::rows(
			"SELECT m.post_id, m.meta_value FROM {postmeta} m INNER JOIN {posts} p ON p.ID = m.post_id
			WHERE m.meta_key = '_wp_attached_file' AND m.meta_value <> '' AND p.post_type = 'attachment' AND p.post_status <> %s",
			[ Bin::STATUS ]
		);
		foreach ( $rows as $row ) {
			$similar[ self::key( (string) $row->meta_value ) ][] = (int) $row->post_id;
		}

		return $similar;
	}

	/**
	 * Path without its extensions or the suffixes WordPress adds.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function key( string $path ): string {
		$key = (string) preg_replace( '/(?:\.[^.\/]+){1,2}$/', '', $path );
		do {
			$before = $key;
			$key    = (string) preg_replace( '/-(?:\d+x\d+|scaled|rotated|e\d{10,})$/', '', $before );
		} while ( $key !== $before );

		return strtolower( $key );
	}
}
