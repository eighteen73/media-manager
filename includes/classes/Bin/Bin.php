<?php
/**
 * The bin: takes unused media off the site in a way that can be undone.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Bin;

use Eighteen73\MediaManager\Folders\FolderRepository;
use Eighteen73\MediaManager\Permissions\FolderPolicy;
use Eighteen73\MediaManager\PrivateMedia\PrivateStorage;
use Eighteen73\MediaManager\PrivateMedia\TransitionService;
use Eighteen73\MediaManager\Usage\Database;
use Eighteen73\MediaManager\Usage\MediaReport;
use Eighteen73\MediaManager\Usage\Scanner;
use Generator;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Moves files out of uploads and hides their attachments, puts them back, or deletes them.
 *
 * Attachments that share a file are binned and restored together. What was moved
 * is recorded, and the attachment's status changed, before any file moves. If
 * the server stops halfway, the file is therefore listed in the bin and
 * restoring it puts everything back.
 */
class Bin {

	/**
	 * Status of binned attachments.
	 *
	 * Not 'trash': database clean-up plugins delete everything with that status.
	 *
	 * @var string
	 */
	public const STATUS = 'media-manager-bin';

	/**
	 * Attachment meta: what was moved, by whom and when.
	 *
	 * @var string
	 */
	private const META_RECORD = '_media_manager_bin';

	/**
	 * Attachment meta: ID shared by attachments that were binned together.
	 *
	 * @var string
	 */
	private const META_GROUP = '_media_manager_bin_group';

	/**
	 * Files are being moved to the bin.
	 *
	 * @var string
	 */
	private const MOVING = 'moving';

	/**
	 * Files are all in the bin.
	 *
	 * @var string
	 */
	private const BINNED = 'binned';

	/**
	 * Files are being put back.
	 *
	 * @var string
	 */
	private const RESTORING = 'restoring';

	/**
	 * Seconds to wait for another request to finish.
	 *
	 * @var int
	 */
	private const WAIT = 20;

	/**
	 * Attachments per read.
	 *
	 * @var int
	 */
	private const BATCH = 500;

	/**
	 * Storage.
	 *
	 * @var BinStorage
	 */
	private BinStorage $storage;

	/**
	 * Files of binned attachments being deleted, keyed by attachment ID.
	 *
	 * @var array<int, array{group: int, files: string[]}>
	 */
	private array $deleting = [];

	/**
	 * Paths in uploads that must not be deleted, as path => true.
	 *
	 * @var array<string, bool>
	 */
	private array $not_ours = [];

	/**
	 * Constructor.
	 *
	 * @param BinStorage|null $storage Optional storage.
	 */
	public function __construct( ?BinStorage $storage = null ) {
		$this->storage = $storage ?? new BinStorage();
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', [ $this, 'register_status' ] );
		add_filter( 'wp_insert_attachment_data', [ $this, 'keep_status' ], 10, 2 );
		add_filter( 'wp_unique_filename', [ $this, 'reserve_name' ], 10, 3 );
		add_action( 'delete_attachment', [ $this, 'before_delete' ] );
		add_action( 'deleted_post', [ $this, 'after_delete' ] );
		add_filter( 'wp_delete_file', [ $this, 'leave_uploads_alone' ] );
	}

	/**
	 * Register the status, which hides binned attachments from the Media Library and searches.
	 *
	 * @return void
	 */
	public function register_status(): void {
		register_post_status(
			self::STATUS,
			[
				'label'               => __( 'In the media bin', 'media-manager' ),
				'internal'            => true,
				'exclude_from_search' => true,
			]
		);
	}

	/**
	 * Whether an attachment is in the bin.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function has( int $id ): bool {
		return self::STATUS === get_post_field( 'post_status', $id );
	}

	/**
	 * Number of files in the bin.
	 *
	 * @return int
	 */
	public static function count(): int {
		return (int) Database::column(
			"SELECT COUNT(DISTINCT m.meta_value) FROM {posts} p INNER JOIN {postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_status = %s",
			[ self::META_GROUP, self::STATUS ]
		)[0];
	}

	/**
	 * Files in the bin, oldest upload first. Attachments sharing a file are one entry.
	 *
	 * @return Generator<array{id: int, title: string, file: string, type: string, uploaded: string, size: int, files: string[], time: int, user: int}>
	 */
	public function entries(): Generator {
		$last = 0;
		$seen = [];

		do {
			$rows = Database::rows(
				"SELECT p.ID, p.post_title, p.post_mime_type, p.post_date, f.meta_value AS file, r.meta_value AS record, g.meta_value AS bin_group
				FROM {posts} p
				INNER JOIN {postmeta} r ON r.post_id = p.ID AND r.meta_key = %s
				INNER JOIN {postmeta} g ON g.post_id = p.ID AND g.meta_key = %s
				LEFT JOIN {postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
				WHERE p.post_type = 'attachment' AND p.post_status = %s AND p.ID > %d
				GROUP BY p.ID ORDER BY p.ID LIMIT %d",
				[ self::META_RECORD, self::META_GROUP, self::STATUS, $last, self::BATCH ]
			);

			foreach ( $rows as $row ) {
				$last = (int) $row->ID;
				if ( isset( $seen[ $row->bin_group ] ) ) {
					continue;
				}
				$seen[ $row->bin_group ] = true;

				$record = self::clean( maybe_unserialize( (string) $row->record ) );
				yield [
					'id'       => $last,
					'title'    => (string) $row->post_title,
					'file'     => (string) $row->file,
					'type'     => (string) $row->post_mime_type,
					'uploaded' => (string) $row->post_date,
					'size'     => array_sum( $record['files'] ),
					'files'    => array_keys( $record['files'] ),
					'time'     => $record['time'],
					'user'     => $record['user'],
				];
			}
			$more = count( $rows ) >= self::BATCH;
		} while ( $more );
	}

	/**
	 * Move unused files to the bin.
	 *
	 * Checks the whole site again first. Files that are used, may be used or are
	 * protected stay where they are.
	 *
	 * @param int[]         $ids Attachment IDs.
	 * @param callable|null $may Whether the user may bin an attachment, given its ID. Null allows all.
	 * @param float|null    $seconds Stop after about this long, not counting the check. Null for no limit.
	 * @return array{done: int[], refused: array<int, string>, left: int[]}|WP_Error IDs moved, one per file, why others weren't, and any there wasn't time for.
	 */
	public function put( array $ids, ?callable $may = null, ?float $seconds = null ) {
		$unavailable = Scanner::unavailable() ?? BinStorage::unsafe();
		if ( $unavailable ) {
			return $unavailable;
		}

		return $this->locked(
			function () use ( $ids, $may, $seconds ): array {
				$ids    = array_map( 'intval', $ids );
				$report = MediaReport::live( $ids );
				$files  = new AttachmentFiles();

				return $this->each(
					$ids,
					static function ( int $id ) use ( $report ): array {
						// A copy that's already binned lost its file, so it isn't part of this one.
						return array_merge( [ $id ], array_filter( $report->copies( $id ), fn( int $copy ): bool => ! self::has( $copy ) ) );
					},
					$may,
					function ( array $group ) use ( $report, $files ): string {
						if ( self::has( $group[0] ) ) {
							return __( 'It’s already in the bin.', 'media-manager' );
						}
						$reason = self::why_not( $report, $group[0] );

						return '' === $reason ? $this->put_group( $group, $files ) : $reason;
					},
					$seconds
				);
			}
		);
	}

	/**
	 * Put files back where they were.
	 *
	 * @param int[]         $ids Attachment IDs.
	 * @param callable|null $may Whether the user may restore an attachment, given its ID. Null allows all.
	 * @param float|null    $seconds Stop after about this long. Null for no limit.
	 * @return array{done: int[], refused: array<int, string>, left: int[]}|WP_Error
	 */
	public function restore( array $ids, ?callable $may = null, ?float $seconds = null ) {
		return $this->locked(
			function () use ( $ids, $may, $seconds ): array {
				return $this->each( $ids, [ __CLASS__, 'group' ], $may, [ $this, 'restore_group' ], $seconds );
			}
		);
	}

	/**
	 * Delete binned files permanently.
	 *
	 * Checks the whole site again first, in case a file has been used since.
	 *
	 * @param int[]         $ids Attachment IDs.
	 * @param callable|null $may Whether the user may delete an attachment, given its ID. Null allows all.
	 * @param float|null    $seconds Stop after about this long, not counting the check. Null for no limit.
	 * @return array{done: int[], refused: array<int, string>, left: int[]}|WP_Error
	 */
	public function delete( array $ids, ?callable $may = null, ?float $seconds = null ) {
		return $this->locked(
			function () use ( $ids, $may, $seconds ): array {
				$ids    = array_map( 'intval', $ids );
				$report = MediaReport::live( $ids );

				return $this->each(
					$ids,
					[ __CLASS__, 'group' ],
					$may,
					function ( array $group ) use ( $report ): string {
						if ( ! self::has( $group[0] ) ) {
							return __( 'It isn’t in the bin.', 'media-manager' );
						}
						if ( MediaReport::USED === $report->status( $group[0] ) || $report->used_translation( $group[0] ) ) {
							return __( 'Something on the site uses it now. Restore it instead, or remove it from there first.', 'media-manager' );
						}

						return $this->delete_group( $group );
					},
					$seconds
				);
			}
		);
	}

	/**
	 * A binned image small enough for a thumbnail.
	 *
	 * @param int $id Attachment ID.
	 * @return string Absolute path, or '' if there isn't one.
	 */
	public function preview( int $id ): string {
		if ( ! self::has( $id ) || $this->storage->open() ) {
			return '';
		}

		$files = array_filter(
			self::record( $id )['files'],
			function ( string $file ): bool {
				// Not SVG: it can hold scripts.
				return preg_match( '/\.(?:jpe?g|png|gif|webp|avif)$/i', $file ) && $this->storage->has( $file );
			},
			ARRAY_FILTER_USE_KEY
		);
		if ( ! $files ) {
			return '';
		}

		$main  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$meta  = get_post_meta( $id, '_wp_attachment_metadata', true );
		$sizes = is_array( $meta ) ? (array) ( $meta['sizes'] ?? [] ) : [];
		foreach ( [ 'medium', 'thumbnail' ] as $size ) {
			$file = path_join( dirname( $main ), (string) ( $sizes[ $size ]['file'] ?? '' ) );
			if ( isset( $files[ $file ] ) ) {
				return $this->storage->path( $file );
			}
		}

		return $this->storage->path( isset( $files[ $main ] ) ? $main : (string) array_key_first( $files ) );
	}

	/**
	 * Stop WordPress changing the status when a binned attachment is saved.
	 *
	 * It only accepts its own statuses for attachments, and would put it back in the library without its file.
	 *
	 * @param array $data    Post data.
	 * @param array $postarr Data passed to wp_insert_attachment().
	 * @return array
	 */
	public function keep_status( $data, $postarr ) {
		$id = (int) ( $postarr['ID'] ?? 0 );
		if ( $id > 0 && self::has( $id ) ) {
			$data['post_status'] = self::STATUS;
		}

		return $data;
	}

	/**
	 * Keep new uploads from taking a binned file's name, so it can be restored.
	 *
	 * @param string $filename Unique file name.
	 * @param string $ext      Extension.
	 * @param string $dir      Folder it will be saved in.
	 * @return string
	 */
	public function reserve_name( $filename, $ext, $dir ) {
		unset( $ext );

		$uploads = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );
		$folder  = trailingslashit( wp_normalize_path( $dir ) );
		if ( 0 !== strpos( $folder, $uploads ) || ! self::count() || $this->storage->open() ) {
			return $filename;
		}

		$folder = substr( $folder, strlen( $uploads ) );
		$parts  = pathinfo( $filename );
		$unique = $filename;
		$number = 0;
		while ( $this->storage->has( $folder . $unique ) || ( $number && file_exists( $uploads . $folder . $unique ) ) ) {
			++$number;
			$unique = $parts['filename'] . '-' . $number . ( isset( $parts['extension'] ) ? '.' . $parts['extension'] : '' );
		}

		return $unique;
	}

	/**
	 * Note a binned attachment's files while its meta still exists. Runs however it's deleted.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public function before_delete( $id ): void {
		$id = (int) $id;
		if ( ! self::has( $id ) ) {
			return;
		}

		// Anything in uploads with these names was uploaded since, or belongs to another attachment.
		foreach ( AttachmentFiles::of( $id ) as $file ) {
			$this->not_ours[ wp_normalize_path( BinStorage::uploads_path( $file ) ) ] = true;
		}

		if ( $this->storage->open() ) {
			return;
		}

		$record = self::record( $id );
		if ( self::BINNED !== $record['phase'] ) {
			// Only some files moved before the server stopped.
			foreach ( $record['files'] as $file => $size ) {
				$path = BinStorage::uploads_path( $file );
				if ( ! $this->storage->has( $file ) && is_file( $path ) && filesize( $path ) === $size ) {
					$this->storage->move( $path, $this->storage->path( $file ) );
				}
			}
		}

		$this->deleting[ $id ] = [
			'group' => (int) get_post_meta( $id, self::META_GROUP, true ),
			'files' => array_keys( $record['files'] ),
		];
	}

	/**
	 * Delete the files once no attachment needs them.
	 *
	 * @param int $id Post ID.
	 * @return void
	 */
	public function after_delete( $id ): void {
		$deleted = $this->deleting[ (int) $id ] ?? null;
		unset( $this->deleting[ (int) $id ] );

		if ( $deleted && ! array_diff( self::members( $deleted['group'] ), [ (int) $id ] ) ) {
			array_map( [ $this->storage, 'delete' ], $deleted['files'] );
		}
	}

	/**
	 * Stop WordPress deleting files in uploads that have a binned file's name.
	 *
	 * @param string $path Path about to be deleted.
	 * @return string Empty to keep it.
	 */
	public function leave_uploads_alone( $path ) {
		return is_string( $path ) && isset( $this->not_ours[ wp_normalize_path( $path ) ] ) ? '' : $path;
	}

	/**
	 * Run something while no other request is changing the bin.
	 *
	 * @param callable $work Work.
	 * @return mixed|WP_Error What it returns.
	 */
	private function locked( callable $work ) {
		$unavailable = $this->storage->open();
		if ( $unavailable ) {
			return $unavailable;
		}

		wp_raise_memory_limit( 'admin' );

		try {
			if ( ! Database::lock( 'bin', self::WAIT ) ) {
				return new WP_Error( 'media_manager_bin_busy', __( 'The bin is being changed by someone else. Try again in a moment.', 'media-manager' ), [ 'status' => 409 ] );
			}

			return $work();
		} catch ( Throwable $error ) {
			return new WP_Error(
				'media_manager_bin_failed',
				/* translators: %s: technical reason. */
				sprintf( __( 'The site couldn’t be checked, so nothing was changed. Reason: %s', 'media-manager' ), $error->getMessage() ),
				[ 'status' => 500 ]
			);
		} finally {
			Database::unlock( 'bin' );
		}
	}

	/**
	 * Do something to each file, and collect what happened.
	 *
	 * @param int[]         $ids      Attachment IDs.
	 * @param callable      $group_of Returns the attachments that share an attachment's file, itself first.
	 * @param callable|null $may      Permission check for one attachment.
	 * @param callable      $action   Given a group, returns '' or why it was refused.
	 * @param float|null    $seconds  Stop after the file that passes this many seconds. Null for no limit.
	 * @return array{done: int[], refused: array<int, string>, left: int[]}
	 */
	private function each( array $ids, callable $group_of, ?callable $may, callable $action, ?float $seconds ): array {
		$result  = [
			'done'    => [],
			'refused' => [],
			'left'    => [],
		];
		$seen    = [];
		$started = microtime( true );

		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			// Always gets through at least one, so repeating this for what's left ends.
			if ( null !== $seconds && ( $result['done'] || $result['refused'] ) && microtime( true ) - $started >= $seconds ) {
				$result['left'][] = $id;
				continue;
			}
			if ( 'attachment' !== get_post_type( $id ) ) {
				$result['refused'][ $id ] = __( 'It no longer exists.', 'media-manager' );
				continue;
			}

			$group = $group_of( $id );
			$seen += array_fill_keys( $group, true );

			if ( $may && array_filter( $group, $may ) !== $group ) {
				$result['refused'][ $id ] = __( 'You don’t have permission to change it.', 'media-manager' );
				continue;
			}

			try {
				$reason = $action( $group );
			} catch ( Throwable $error ) {
				$reason = $error->getMessage();
			}

			if ( '' === $reason ) {
				$result['done'][] = $id;
			} else {
				$result['refused'][ $id ] = $reason;
			}
		}

		return $result;
	}

	/**
	 * Why a file can't be binned.
	 *
	 * @param MediaReport $report Live report.
	 * @param int         $id     Attachment ID.
	 * @return string '' if it can.
	 */
	private static function why_not( MediaReport $report, int $id ): string {
		switch ( $report->status( $id ) ) {
			case MediaReport::UNUSED:
				return '';
			case MediaReport::USED:
				return __( 'It’s in use.', 'media-manager' );
			case MediaReport::PROTECTED:
				return __( 'It’s marked to keep, private or in a protected folder.', 'media-manager' );
		}

		return $report->used_translation( $id )
			? __( 'It’s a translation of a file that’s in use.', 'media-manager' )
			: __( 'It’s mentioned somewhere that may be a real use.', 'media-manager' );
	}

	/**
	 * Move a file to the bin.
	 *
	 * @param int[]           $group Attachments that share it.
	 * @param AttachmentFiles $files File lists.
	 * @return string '' or why it wasn't moved.
	 */
	private function put_group( array $group, AttachmentFiles $files ): string {
		if ( ! AttachmentFiles::of( $group[0] ) ) {
			return __( 'Its file isn’t in the uploads folder.', 'media-manager' );
		}

		$sizes = [];
		foreach ( $files->owned( $group ) as $file ) {
			$path = BinStorage::uploads_path( $file );
			if ( is_file( $path ) ) {
				$sizes[ $file ] = (int) filesize( $path );
			}
		}

		foreach ( $group as $id ) {
			update_post_meta( $id, self::META_GROUP, min( $group ) );
			update_post_meta(
				$id,
				self::META_RECORD,
				[
					'files'  => $sizes,
					'status' => get_post_field( 'post_status', $id ),
					'time'   => time(),
					'user'   => get_current_user_id(),
					'phase'  => self::MOVING,
				]
			);
			if ( array_keys( self::record( $id )['files'] ) !== array_keys( $sizes ) ) {
				$this->forget( $group );
				return __( 'What to restore couldn’t be recorded, so it was left where it is.', 'media-manager' );
			}
		}
		$this->set_status( $group );

		$error = $this->move_all(
			array_keys( $sizes ),
			[ BinStorage::class, 'uploads_path' ],
			[ $this->storage, 'path' ],
			$undone
		);
		if ( $error ) {
			if ( $undone ) {
				$this->set_status( $group, true );
				$this->forget( $group );
			}
			return $error->get_error_message();
		}

		$this->set_phase( $group, self::BINNED );

		return '';
	}

	/**
	 * Put a file back.
	 *
	 * @param int[] $group Attachments that share it.
	 * @return string '' or why it wasn't restored.
	 */
	private function restore_group( array $group ): string {
		if ( ! self::has( $group[0] ) ) {
			return __( 'It isn’t in the bin.', 'media-manager' );
		}

		// Its folder may have been made private since, and then its file mustn't become public again.
		$private = $this->private_folders( $group );
		$storage = new PrivateStorage();
		$to      = static function ( string $file ) use ( $private, $storage ): string {
			$path = $private ? $storage->absolute_path( $file ) : BinStorage::uploads_path( $file );

			return is_wp_error( $path ) ? '' : $path;
		};

		$record  = self::record( $group[0] );
		$move    = [];
		$missing = 0;
		foreach ( $record['files'] as $file => $size ) {
			if ( '' === $to( $file ) ) {
				return __( 'Private storage isn’t available.', 'media-manager' );
			}
			if ( $this->storage->has( $file ) ) {
				$move[] = $file;
			} elseif ( self::BINNED === $record['phase'] || ! is_file( $to( $file ) ) || filesize( $to( $file ) ) !== $size ) {
				++$missing;
			}
		}
		if ( $missing ) {
			return sprintf(
				/* translators: 1: number of files, 2: folder path. */
				_n(
					'%1$d of its files is missing from the bin’s folder. Copy it back from a backup of %2$s, then try again.',
					'%1$d of its files are missing from the bin’s folder. Copy them back from a backup of %2$s, then try again.',
					$missing,
					'media-manager'
				),
				$missing,
				$this->storage->path( '' )
			);
		}

		$this->set_phase( $group, self::RESTORING );
		$error = $this->move_all( $move, [ $this->storage, 'path' ], $to, $undone );
		if ( $error ) {
			if ( $undone && self::BINNED === $record['phase'] ) {
				$this->set_phase( $group, self::BINNED );
			}
			return $error->get_error_message();
		}
		array_map( [ $this->storage, 'tidy' ], $move );

		if ( $private ) {
			$transitions = new TransitionService();
			foreach ( $group as $id ) {
				update_post_meta( $id, TransitionService::META_IS_PRIVATE, 1 );
				$transitions->token( $id );
				// They share one file, so they can't be in folders with different access.
				$transitions->mark_uploaded_private( $id, $private[ $id ] ?? reset( $private ) );
			}
		}

		$this->set_status( $group, true );
		$this->forget( $group );

		return '';
	}

	/**
	 * Delete a file permanently.
	 *
	 * @param int[] $group Attachments that share it.
	 * @return string '' or what went wrong.
	 */
	private function delete_group( array $group ): string {
		$files = array_keys( self::record( $group[0] )['files'] );

		// Translation plugins can delete a file's translations with it, and those may not be in the bin.
		$only_these = static function ( $delete, $post ) use ( $group ) {
			return in_array( (int) $post->ID, $group, true ) ? $delete : false;
		};
		add_filter( 'pre_delete_attachment', $only_these, 10, 2 );
		try {
			foreach ( $group as $id ) {
				wp_delete_attachment( $id, true );
			}
		} finally {
			remove_filter( 'pre_delete_attachment', $only_these );
		}

		if ( array_filter( $group, 'get_post' ) ) {
			return __( 'Another plugin stopped it being deleted.', 'media-manager' );
		}

		$left = array_filter( $files, [ $this->storage, 'has' ] );

		return $left
			/* translators: %s: file paths. */
			? sprintf( __( 'It was removed from the site, but these files couldn’t be deleted from the server: %s', 'media-manager' ), implode( ', ', array_map( [ $this->storage, 'path' ], $left ) ) )
			: '';
	}

	/**
	 * Move files, or none of them.
	 *
	 * @param string[]  $files  Paths relative to uploads.
	 * @param callable  $from   Returns where a file is.
	 * @param callable  $to     Returns where it goes.
	 * @param bool|null $undone Set to whether everything is back where it was after an error.
	 * @return WP_Error|null
	 */
	private function move_all( array $files, callable $from, callable $to, ?bool &$undone = null ): ?WP_Error {
		$moved  = [];
		$undone = true;

		foreach ( $files as $file ) {
			$error = $this->storage->move( $from( $file ), $to( $file ) );
			if ( ! $error ) {
				$moved[] = $file;
				continue;
			}

			foreach ( $moved as $done ) {
				if ( $this->storage->move( $to( $done ), $from( $done ) ) ) {
					$undone = false;
				}
			}

			return $error;
		}

		return null;
	}

	/**
	 * Private folders that attachments are in.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int, int> Folder ID keyed by attachment ID.
	 */
	private function private_folders( array $ids ): array {
		$repository = new FolderRepository();
		$policy     = new FolderPolicy( $repository );
		$private    = [];

		foreach ( $ids as $id ) {
			foreach ( $repository->attachment_folder_ids( $id ) as $folder ) {
				$rules = $policy->get_effective( $folder );
				if ( is_wp_error( $rules ) || ! empty( $rules['is_private'] ) ) {
					$private[ $id ] = $folder;
				}
			}
		}

		return $private;
	}

	/**
	 * Attachments binned together with one, itself first.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	private static function group( int $id ): array {
		$group = (int) get_post_meta( $id, self::META_GROUP, true );

		return array_values( array_unique( array_merge( [ $id ], $group ? self::members( $group ) : [] ) ) );
	}

	/**
	 * Attachments in a group.
	 *
	 * @param int $group Group ID.
	 * @return int[]
	 */
	private static function members( int $group ): array {
		return array_map(
			'intval',
			Database::column(
				'SELECT p.ID FROM {postmeta} m INNER JOIN {posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_status = %s ORDER BY p.ID',
				[ self::META_GROUP, (string) $group, self::STATUS ]
			)
		);
	}

	/**
	 * What was moved for an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array{files: array<string, int>, status: string, time: int, user: int, phase: string}
	 */
	private static function record( int $id ): array {
		return self::clean( get_post_meta( $id, self::META_RECORD, true ) );
	}

	/**
	 * Fill gaps in a record.
	 *
	 * @param mixed $record Stored value.
	 * @return array{files: array<string, int>, status: string, time: int, user: int, phase: string}
	 */
	private static function clean( $record ): array {
		$record = is_array( $record ) ? $record : [];

		return [
			'files'  => array_map( 'intval', (array) ( $record['files'] ?? [] ) ),
			'status' => (string) ( $record['status'] ?? 'inherit' ),
			'time'   => (int) ( $record['time'] ?? 0 ),
			'user'   => (int) ( $record['user'] ?? 0 ),
			'phase'  => (string) ( $record['phase'] ?? self::BINNED ),
		];
	}

	/**
	 * Note how far a move has got.
	 *
	 * @param int[]  $group Attachment IDs.
	 * @param string $phase Phase.
	 * @return void
	 */
	private function set_phase( array $group, string $phase ): void {
		foreach ( $group as $id ) {
			update_post_meta( $id, self::META_RECORD, array_merge( self::record( $id ), [ 'phase' => $phase ] ) );
		}
	}

	/**
	 * Remove the records of restored attachments.
	 *
	 * @param int[] $group Attachment IDs.
	 * @return void
	 */
	private function forget( array $group ): void {
		foreach ( $group as $id ) {
			delete_post_meta( $id, self::META_RECORD );
			delete_post_meta( $id, self::META_GROUP );
		}
	}

	/**
	 * Hide attachments, or give them their old status back.
	 *
	 * Not wp_update_post(): it only accepts WordPress's own statuses for attachments.
	 *
	 * @param int[] $group    Attachment IDs.
	 * @param bool  $previous Whether to put the old status back.
	 * @return void
	 */
	private function set_status( array $group, bool $previous = false ): void {
		foreach ( $group as $id ) {
			$old = (string) get_post_field( 'post_status', $id );
			$new = $previous ? self::record( $id )['status'] : self::STATUS;

			Database::write( 'UPDATE {posts} SET post_status = %s WHERE ID = %d', [ $new, $id ] );
			clean_post_cache( $id );
			// Tells search and caching plugins.
			wp_transition_post_status( $new, $old, get_post( $id ) );
		}

		AttachmentFiles::forget();
	}
}
