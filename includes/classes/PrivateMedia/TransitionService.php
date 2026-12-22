<?php
/**
 * Private media transition journal and moves.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\PrivateMedia;

use Eighteen73\MediaManager\Bin\AttachmentFiles;
use Eighteen73\MediaManager\Folders\FolderRepository;
use Eighteen73\MediaManager\Folders\UploadAssignment;
use Eighteen73\MediaManager\Permissions\AclCache;
use Eighteen73\MediaManager\Permissions\FolderPolicy;
use Eighteen73\MediaManager\Usage\LinkedMedia;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Moves attachments between public uploads and private storage.
 *
 * Attachments that point at the same file, such as one per language from WPML or
 * Polylang, always move together: there's one file, so it's private for all or none.
 */
class TransitionService {

	/**
	 * Journal post meta key.
	 *
	 * @var string
	 */
	public const META_JOURNAL = '_media_manager_private_transition';

	/**
	 * Attachment private flag meta.
	 *
	 * @var string
	 */
	public const META_IS_PRIVATE = '_media_manager_is_private';

	/**
	 * Opaque delivery token meta.
	 *
	 * @var string
	 */
	public const META_TOKEN = '_media_manager_private_token';

	/**
	 * Private storage.
	 *
	 * @var PrivateStorage
	 */
	private PrivateStorage $storage;

	/**
	 * Folder repository.
	 *
	 * @var FolderRepository
	 */
	private FolderRepository $repository;

	/**
	 * Folder policy.
	 *
	 * @var FolderPolicy
	 */
	private FolderPolicy $policy;

	/**
	 * Constructor.
	 *
	 * @param PrivateStorage|null   $storage    Optional storage.
	 * @param FolderRepository|null $repository Optional repository.
	 * @param FolderPolicy|null     $policy     Optional policy.
	 */
	public function __construct(
		?PrivateStorage $storage = null,
		?FolderRepository $repository = null,
		?FolderPolicy $policy = null
	) {
		$this->storage    = $storage ?? new PrivateStorage();
		$this->repository = $repository ?? new FolderRepository();
		$this->policy     = $policy ?? new FolderPolicy( $this->repository );
	}

	/**
	 * Whether an attachment is currently private.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_private( int $attachment_id ): bool {
		return (bool) get_post_meta( $attachment_id, self::META_IS_PRIVATE, true );
	}

	/**
	 * Get or create a delivery token.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public function token( int $attachment_id ): string {
		$token = (string) get_post_meta( $attachment_id, self::META_TOKEN, true );

		if ( '' === $token ) {
			$token = wp_generate_password( 48, false, false );
			update_post_meta( $attachment_id, self::META_TOKEN, $token );
		}

		return $token;
	}

	/**
	 * Rotate the delivery token.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public function rotate_token( int $attachment_id ): string {
		$token = wp_generate_password( 48, false, false );
		update_post_meta( $attachment_id, self::META_TOKEN, $token );
		return $token;
	}

	/**
	 * Current journal or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|null
	 */
	public function journal( int $attachment_id ) {
		$journal = get_post_meta( $attachment_id, self::META_JOURNAL, true );

		return is_array( $journal ) ? $journal : null;
	}

	/**
	 * Whether a transition is incomplete/failed and blocks further transitions.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_blocked( int $attachment_id ): bool {
		$journal = $this->journal( $attachment_id );

		if ( ! $journal ) {
			return false;
		}

		$phase = $journal['phase'] ?? '';

		// Only in-flight phases block. Failed journals must be retryable.
		return in_array( $phase, [ 'queued', 'copying', 'verifying', 'committing' ], true );
	}

	/**
	 * Move an attachment into private storage and assign exclusively to a private folder.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $folder_id     Private folder ID.
	 * @return true|WP_Error
	 */
	public function enter_private( int $attachment_id, int $folder_id ) {
		$policy = $this->policy->get_effective( $folder_id );

		if ( is_wp_error( $policy ) ) {
			return $policy;
		}

		if ( empty( $policy['is_private'] ) ) {
			return new WP_Error(
				'media_manager_not_private_folder',
				__( 'Target folder is not private.', 'media-manager' ),
				[ 'status' => 400 ]
			);
		}

		$main    = $this->repair_attached_file_meta( $attachment_id );
		$group   = array_merge( [ $attachment_id ], $this->linked( $attachment_id ) );
		$private = $this->is_private( $attachment_id );

		foreach ( $private ? [] : $group as $id ) {
			if ( $this->is_blocked( $id ) ) {
				return $this->blocked_error();
			}
		}

		// Retry after a failed attempt: drop the stale journal first.
		$this->clear_completed_journal( $attachment_id );

		$files = $this->public_files( $group );

		if ( ! $private && ! isset( $files[ $main ] ) ) {
			// Files may already live in private storage from a prior partial move.
			if ( '' === $main || is_wp_error( $this->storage->resolve_existing_path( $main ) ) ) {
				return new WP_Error(
					'media_manager_missing_attachment_file',
					__( 'Attachment file is missing.', 'media-manager' ),
					[ 'status' => 404 ]
				);
			}
			$private = true;
		}

		if ( $files ) {
			// When it's private already, this removes public copies that were left behind.
			$moved = $private
				? $this->remove_leftovers( $group, $files )
				: $this->move_to_private( $attachment_id, $group, $files, $main, $folder_id );
			if ( is_wp_error( $moved ) ) {
				return $moved;
			}
		}

		$marked = $this->mark_private( $group, $folder_id );
		if ( is_wp_error( $marked ) ) {
			$this->fail( $attachment_id, $marked->get_error_message() );
			return $marked;
		}

		if ( ! $private ) {
			$this->write_journal(
				$attachment_id,
				[
					'phase'    => 'completed',
					'observed' => 'private',
					'error'    => '',
				]
			);
		}

		return true;
	}

	/**
	 * Move public files into private storage.
	 *
	 * @param int                   $attachment_id Attachment ID.
	 * @param int[]                 $group         It, and the others that share its file.
	 * @param array<string, string> $files         Relative path => absolute path.
	 * @param string                $main          Relative path of the main file.
	 * @param int                   $folder_id     Private folder ID.
	 * @return true|WP_Error
	 */
	private function move_to_private( int $attachment_id, array $group, array $files, string $main, int $folder_id ) {
		$needed = $this->needed_by_others( array_keys( $files ), $group );

		if ( isset( $needed['public'][ $main ] ) ) {
			return new WP_Error(
				'media_manager_file_in_use',
				sprintf(
					/* translators: %d: attachment ID */
					__( 'Another public media item (#%d) uses the same file, so it can’t be made private.', 'media-manager' ),
					$needed['public'][ $main ]
				),
				[ 'status' => 409 ]
			);
		}

		$this->write_journal(
			$attachment_id,
			[
				'requested' => 'private',
				'observed'  => 'public',
				'phase'     => 'copying',
				'lock'      => wp_generate_password( 12, false, false ),
				'folder_id' => $folder_id,
				'files'     => $files,
				'error'     => '',
			]
		);

		$copied = [];
		$error  = null;

		foreach ( $files as $relative => $source ) {
			$existing = $this->storage->resolve_existing_path( $relative );
			$existing = is_wp_error( $existing ) ? '' : $existing;

			if ( '' !== $existing && self::is_identical( $source, $existing ) ) {
				continue;
			}
			if ( '' !== $existing && isset( $needed['private'][ $relative ] ) ) {
				$error = $this->name_taken_error( $needed['private'][ $relative ] );
				break;
			}

			$result = $this->storage->copy_from( $source, $relative );
			if ( is_wp_error( $result ) ) {
				$error = $result;
				break;
			}
			if ( '' === $existing ) {
				$copied[] = $relative;
			}
		}

		if ( ! $error ) {
			$this->write_journal(
				$attachment_id,
				[
					'phase'    => 'committing',
					'observed' => 'mixed',
				]
			);
			$error = $this->remove_public( array_diff_key( $files, $needed['public'] ) );
		}

		if ( $error ) {
			// Only once every public file is known to be back.
			if ( count( $files ) === count( array_filter( $files, 'is_file' ) ) ) {
				array_map( [ $this->storage, 'delete' ], $copied );
			}
			$this->fail( $attachment_id, $error->get_error_message() );
			return $error;
		}

		return true;
	}

	/**
	 * Remove public copies of files that are already private.
	 *
	 * Earlier versions left them behind when a translation plugin refused to let them be deleted.
	 *
	 * @param int[]                 $group Attachments that share the file.
	 * @param array<string, string> $files Relative path => absolute path.
	 * @return true|WP_Error
	 */
	private function remove_leftovers( array $group, array $files ) {
		$files = array_diff_key( $files, $this->needed_by_others( array_keys( $files ), $group )['public'] );

		foreach ( $files as $relative => $source ) {
			$existing = $this->storage->resolve_existing_path( $relative );
			if ( is_wp_error( $existing ) ) {
				$copied = $this->storage->copy_from( $source, $relative );
				if ( is_wp_error( $copied ) ) {
					return $copied;
				}
			} elseif ( ! self::is_identical( $source, $existing ) ) {
				// Something else that has the same name.
				unset( $files[ $relative ] );
			}
		}

		return $this->remove_public( $files ) ?? true;
	}

	/**
	 * Delete public files that have been copied to private storage, or put them all back.
	 *
	 * @param array<string, string> $files Relative path => absolute path.
	 * @return WP_Error|null Null when every one has gone.
	 */
	private function remove_public( array $files ): ?WP_Error {
		$removed = [];

		foreach ( $files as $relative => $path ) {
			if ( ! PrivateStorage::remove( $path ) ) {
				foreach ( $removed as $done ) {
					$this->storage->copy_to_public( $done, $files[ $done ] );
				}
				return new WP_Error(
					'media_manager_public_delete_failed',
					sprintf(
						/* translators: %s: path of a file in uploads */
						__( 'The public file %s couldn’t be deleted, so this media item hasn’t been made private. Check the folder’s permissions.', 'media-manager' ),
						$relative
					),
					[ 'status' => 500 ]
				);
			}
			$removed[] = $relative;
		}

		return null;
	}

	/**
	 * Move an attachment from private storage back to public uploads.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param int[] $folder_ids    Public folder IDs to assign (may be empty).
	 * @return true|WP_Error
	 */
	public function leave_private( int $attachment_id, array $folder_ids = [] ) {
		$main = $this->repair_attached_file_meta( $attachment_id );

		if ( ! $this->is_private( $attachment_id ) ) {
			$this->clear_completed_journal( $attachment_id );
			$result = $this->repository->set_attachment_folders( $attachment_id, $folder_ids, false );
			return is_wp_error( $result ) ? $result : true;
		}

		$group = array_merge( [ $attachment_id ], $this->linked( $attachment_id ) );

		foreach ( $group as $id ) {
			if ( $this->is_blocked( $id ) ) {
				return $this->blocked_error();
			}
		}

		foreach ( $folder_ids as $folder_id ) {
			$policy = $this->policy->get_effective( (int) $folder_id );
			if ( is_wp_error( $policy ) ) {
				return $policy;
			}
			if ( ! empty( $policy['is_private'] ) ) {
				return new WP_Error(
					'media_manager_still_private_folder',
					__( 'Leaving private storage requires a public folder target (or Uncategorized).', 'media-manager' ),
					[ 'status' => 400 ]
				);
			}
		}

		$source = $this->storage->resolve_existing_path( $main );
		if ( is_wp_error( $source ) ) {
			$this->fail( $attachment_id, $source->get_error_message() );
			return $source;
		}

		$basedir = UploadAssignment::public_basedir();
		$files   = $this->private_files( $group );
		$needed  = $this->needed_by_others( array_keys( $files ), $group );

		$this->write_journal(
			$attachment_id,
			[
				'requested'  => 'public',
				'observed'   => 'private',
				'phase'      => 'copying',
				'lock'       => wp_generate_password( 12, false, false ),
				'folder_ids' => $folder_ids,
				'files'      => array_keys( $files ),
				'error'      => '',
			]
		);

		$copied = [];

		foreach ( $files as $relative => $source ) {
			$dest   = $basedir . '/' . $relative;
			$exists = is_file( $dest );

			if ( $exists && self::is_identical( $source, $dest ) ) {
				continue;
			}

			$result = $exists && isset( $needed['public'][ $relative ] )
				? $this->name_taken_error( $needed['public'][ $relative ] )
				: $this->storage->copy_to_public( $relative, $dest );

			if ( is_wp_error( $result ) ) {
				array_map( [ PrivateStorage::class, 'remove' ], $copied );
				$this->fail( $attachment_id, $result->get_error_message() );
				return $result;
			}
			if ( ! $exists ) {
				$copied[] = $dest;
			}
		}

		foreach ( $group as $id ) {
			delete_post_meta( $id, self::META_IS_PRIVATE );
			$this->rotate_token( $id );

			$assigned = $this->repository->set_attachment_folders( $id, $folder_ids, false );
			if ( is_wp_error( $assigned ) ) {
				$this->fail( $attachment_id, $assigned->get_error_message() );
				return $assigned;
			}
		}

		// The files are public now, so a private copy that can't be deleted does no harm.
		foreach ( array_keys( array_diff_key( $files, $needed['private'] ) ) as $relative ) {
			$this->storage->delete( $relative );
		}

		$this->write_journal(
			$attachment_id,
			[
				'phase'    => 'completed',
				'observed' => 'public',
				'error'    => '',
			]
		);

		AclCache::invalidate_site();

		return true;
	}

	/**
	 * Mark an attachment as private after a direct private upload (no public source).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $folder_id     Private folder ID.
	 * @return true|WP_Error
	 */
	public function mark_uploaded_private( int $attachment_id, int $folder_id ) {
		$file = $this->repair_attached_file_meta( $attachment_id );
		if ( is_file( UploadAssignment::public_basedir() . '/' . $file ) && is_wp_error( $this->storage->resolve_existing_path( $file ) ) ) {
			// It was saved in uploads after all.
			return $this->enter_private( $attachment_id, $folder_id );
		}

		// Before looking for the others: only then can they be told from public files.
		update_post_meta( $attachment_id, self::META_IS_PRIVATE, 1 );

		return $this->mark_private( array_merge( [ $attachment_id ], $this->linked( $attachment_id ) ), $folder_id );
	}

	/**
	 * Make an attachment private if it was given a file that's private already.
	 *
	 * Translation plugins do this when they add a language to a private media item.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function follow_private_file( int $attachment_id ): void {
		$file = $this->normalize_relative_path( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );

		if ( '' === $file
			|| $this->is_private( $attachment_id )
			|| is_wp_error( $this->storage->resolve_existing_path( $file ) )
			|| is_file( UploadAssignment::public_basedir() . '/' . $file ) ) {
			return;
		}

		foreach ( $this->linked( $attachment_id ) as $id ) {
			if ( $this->is_private( $id ) ) {
				update_post_meta( $attachment_id, self::META_IS_PRIVATE, 1 );
				$this->token( $attachment_id );
				$this->repository->set_attachment_folders( $attachment_id, $this->repository->attachment_folder_ids( $id ), false );
				AclCache::invalidate_site();
				return;
			}
		}
	}

	/**
	 * Other attachments that share an attachment's file, and so move with it.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	public function linked( int $attachment_id ): array {
		$file = $this->normalize_relative_path( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
		if ( '' === $file ) {
			return [];
		}

		$private = $this->is_private( $attachment_id );
		$linked  = [];

		foreach ( array_keys( AttachmentFiles::references( [ $file ] ) ) as $id ) {
			if ( $id !== $attachment_id
				&& get_post_meta( $id, '_wp_attached_file', true ) === $file
				&& ( $this->is_private( $id ) === $private || $this->is_one_file( $file, $attachment_id, $id ) ) ) {
				$linked[] = $id;
			}
		}

		return $linked;
	}

	/**
	 * Whether a private attachment and a public one with the same path mean the same file.
	 *
	 * They might not: a public upload could take the name of a file that had been made private.
	 *
	 * @param string $file Relative path.
	 * @param int    $one  Attachment ID.
	 * @param int    $two  Attachment ID.
	 * @return bool
	 */
	private function is_one_file( string $file, int $one, int $two ): bool {
		$public  = UploadAssignment::public_basedir() . '/' . $file;
		$private = $this->storage->resolve_existing_path( $file );

		if ( is_wp_error( $private ) || ! is_file( $public ) ) {
			return true;
		}

		return self::is_identical( $public, $private ) && in_array( $two, LinkedMedia::build()->translations( $one ), true );
	}

	/**
	 * Mark attachments as private, in one folder.
	 *
	 * @param int[] $ids       Attachment IDs.
	 * @param int   $folder_id Private folder ID.
	 * @return true|WP_Error
	 */
	private function mark_private( array $ids, int $folder_id ) {
		foreach ( $ids as $id ) {
			update_post_meta( $id, self::META_IS_PRIVATE, 1 );
			$this->token( $id );

			$assigned = $this->repository->set_attachment_folders( $id, [ $folder_id ], false );
			if ( is_wp_error( $assigned ) ) {
				return $assigned;
			}
		}

		AclCache::invalidate_site();

		return true;
	}

	/**
	 * Transition every attachment in a folder when the folder's private flag changes.
	 *
	 * @param int  $folder_id    Folder ID.
	 * @param bool $make_private Whether the folder is becoming private.
	 * @return true|WP_Error
	 */
	public function sync_folder_privacy( int $folder_id, bool $make_private ) {
		$attachment_ids = $this->repository->attachment_ids_in_folder( $folder_id );
		$errors         = [];

		foreach ( $attachment_ids as $attachment_id ) {
			if ( $make_private ) {
				$result = $this->enter_private( $attachment_id, $folder_id );
			} else {
				$result = $this->is_kept_private( $attachment_id, $folder_id )
					? new WP_Error( 'media_manager_still_private_folder', __( 'Another media item that uses this file is in a different private folder.', 'media-manager' ) )
					: $this->leave_private( $attachment_id, [ $folder_id ] );
			}

			if ( is_wp_error( $result ) ) {
				$errors[ $attachment_id ] = $result->get_error_message();
			}
		}

		if ( ! empty( $errors ) ) {
			$first_id      = (int) array_key_first( $errors );
			$first_message = (string) $errors[ $first_id ];
			$message       = sprintf(
				/* translators: 1: attachment ID, 2: error message */
				__( 'Some media items could not be moved with the folder privacy change. First error (#%1$d): %2$s', 'media-manager' ),
				$first_id,
				$first_message
			);

			return new WP_Error(
				'media_manager_folder_privacy_partial',
				$message,
				[
					'status' => 409,
					'errors' => $errors,
				]
			);
		}

		return true;
	}

	/**
	 * Normalise an attached-file path to uploads-relative form.
	 *
	 * Image edits against private storage can persist absolute private paths into
	 * `_wp_attached_file`; transitions must read the relative key instead.
	 *
	 * @param string $path Absolute or relative path.
	 * @return string Relative path (YYYY/MM/file.ext) when recognised, else original.
	 */
	public function normalize_relative_path( string $path ): string {
		$path = str_replace( '\\', '/', trim( $path ) );
		if ( '' === $path ) {
			return '';
		}

		$prefixes = [];

		$site_root = $this->storage->site_root();
		if ( ! is_wp_error( $site_root ) ) {
			$prefixes[] = untrailingslashit( str_replace( '\\', '/', (string) $site_root ) );
		}

		$prefixes[] = untrailingslashit( str_replace( '\\', '/', $this->storage->legacy_site_root() ) );

		$config_path = ( new StorageConfig() )->path();
		if ( is_string( $config_path ) && '' !== $config_path ) {
			$prefixes[] = untrailingslashit( str_replace( '\\', '/', $config_path ) );
		}

		$uploads = wp_upload_dir();
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$prefixes[] = untrailingslashit( str_replace( '\\', '/', (string) $uploads['basedir'] ) );
		}

		foreach ( $prefixes as $prefix ) {
			if ( '' === $prefix ) {
				continue;
			}

			$candidates = array_unique(
				[
					$prefix,
					ltrim( $prefix, '/' ),
				]
			);

			foreach ( $candidates as $candidate ) {
				if ( '' === $candidate ) {
					continue;
				}
				if ( $path === $candidate ) {
					return '';
				}
				if ( str_starts_with( $path, $candidate . '/' ) ) {
					return $this->strip_private_site_prefix(
						ltrim( substr( $path, strlen( $candidate ) ), '/' )
					);
				}
			}
		}

		// Already relative (no leading slash / drive letter): still strip site prefixes.
		if ( ! str_starts_with( $path, '/' ) && ! preg_match( '#^[A-Za-z]:/#', $path ) ) {
			return $this->strip_private_site_prefix( $path );
		}

		return $path;
	}

	/**
	 * Repair `_wp_attached_file` when it stores an absolute private/uploads path.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Normalised relative path.
	 */
	public function repair_attached_file_meta( int $attachment_id ): string {
		$raw = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}

		$normalized = $this->normalize_relative_path( $raw );
		if ( '' !== $normalized && $normalized !== $raw ) {
			update_post_meta( $attachment_id, '_wp_attached_file', $normalized );
		}

		return $normalized;
	}

	/**
	 * Resolve an attachment ID from an opaque delivery token.
	 *
	 * @param string $token Opaque token.
	 * @return int
	 */
	public function attachment_id_from_token( string $token ): int {
		$token = sanitize_text_field( $token );
		if ( '' === $token ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$attachment_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				self::META_TOKEN,
				$token
			)
		);

		return absint( $attachment_id );
	}

	/**
	 * Strip multisite private site prefixes from a relative path.
	 *
	 * @param string $relative Relative path.
	 * @return string
	 */
	private function strip_private_site_prefix( string $relative ): string {
		if ( preg_match( '#^sites/\d+/(.*)$#', $relative, $matches ) ) {
			return $matches[1];
		}
		if ( preg_match( '#^site-\d+/(.*)$#', $relative, $matches ) ) {
			return $matches[1];
		}

		return $relative;
	}

	/**
	 * Attachments' files that are in uploads.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<string, string> Relative path => absolute path.
	 */
	private function public_files( array $ids ): array {
		$basedir = UploadAssignment::public_basedir();
		$files   = [];

		foreach ( $ids as $id ) {
			foreach ( AttachmentFiles::of( $id ) as $file ) {
				if ( is_file( $basedir . '/' . $file ) ) {
					$files[ $file ] = $basedir . '/' . $file;
				}
			}
		}

		return $files;
	}

	/**
	 * Attachments' files that are in private storage.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<string, string> Relative path => absolute path.
	 */
	private function private_files( array $ids ): array {
		$files = [];

		foreach ( $ids as $id ) {
			foreach ( AttachmentFiles::of( $id ) as $file ) {
				$path = $this->storage->resolve_existing_path( $file );
				if ( ! is_wp_error( $path ) ) {
					$files[ $file ] = $path;
				}
			}
		}

		return $files;
	}

	/**
	 * Which files attachments outside a group refer to, such as a resized copy that's also in the library itself.
	 *
	 * @param string[] $files Relative paths.
	 * @param int[]    $group Attachment IDs.
	 * @return array{public: array<string, int>, private: array<string, int>} Relative path => attachment ID.
	 */
	private function needed_by_others( array $files, array $group ): array {
		$needed = [
			'public'  => [],
			'private' => [],
		];

		foreach ( AttachmentFiles::references( $files ) as $id => $shared ) {
			if ( ! in_array( $id, $group, true ) ) {
				$needed[ $this->is_private( $id ) ? 'private' : 'public' ] += array_fill_keys( $shared, $id );
			}
		}

		return $needed;
	}

	/**
	 * Whether an attachment's file has to stay private when a folder becomes public.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $folder_id     Folder that's now public.
	 * @return bool
	 */
	private function is_kept_private( int $attachment_id, int $folder_id ): bool {
		foreach ( $this->linked( $attachment_id ) as $id ) {
			foreach ( $this->repository->attachment_folder_ids( $id ) as $other ) {
				$policy = (int) $other === $folder_id ? [] : $this->policy->get_effective( (int) $other );
				if ( is_wp_error( $policy ) || ! empty( $policy['is_private'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether two files have the same contents.
	 *
	 * @param string $one Absolute path.
	 * @param string $two Absolute path.
	 * @return bool
	 */
	private static function is_identical( string $one, string $two ): bool {
		return filesize( $one ) === filesize( $two ) && hash_file( 'sha256', $one ) === hash_file( 'sha256', $two );
	}

	/**
	 * Error for a move that would overwrite another attachment's file.
	 *
	 * @param int $attachment_id Attachment that has the name.
	 * @return WP_Error
	 */
	private function name_taken_error( int $attachment_id ): WP_Error {
		return new WP_Error(
			'media_manager_name_taken',
			sprintf(
				/* translators: %d: attachment ID */
				__( 'A different file with the same name (#%d) is already there. Upload this one again under another name.', 'media-manager' ),
				$attachment_id
			),
			[ 'status' => 409 ]
		);
	}

	/**
	 * Error for an attachment that's part-way through a move.
	 *
	 * @return WP_Error
	 */
	private function blocked_error(): WP_Error {
		return new WP_Error(
			'media_manager_transition_blocked',
			__( 'This media item has an incomplete private transition and cannot be moved yet.', 'media-manager' ),
			[ 'status' => 409 ]
		);
	}

	/**
	 * Merge journal updates.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $patch         Patch.
	 * @return void
	 */
	private function write_journal( int $attachment_id, array $patch ): void {
		$current             = $this->journal( $attachment_id );
		$current             = is_array( $current ) ? $current : [];
		$patch['updated_at'] = $patch['updated_at'] ?? time();
		update_post_meta( $attachment_id, self::META_JOURNAL, array_merge( $current, $patch ) );
	}

	/**
	 * Mark transition failed.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $message       Error message.
	 * @return void
	 */
	private function fail( int $attachment_id, string $message ): void {
		$this->write_journal(
			$attachment_id,
			[
				'phase' => 'failed',
				'error' => $message,
			]
		);
	}

	/**
	 * Drop a completed/stale journal so later saves are not blocked.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function clear_completed_journal( int $attachment_id ): void {
		$journal = $this->journal( $attachment_id );
		if ( ! $journal ) {
			return;
		}

		$phase = $journal['phase'] ?? '';
		if ( in_array( $phase, [ 'completed', 'failed', '' ], true ) ) {
			delete_post_meta( $attachment_id, self::META_JOURNAL );
		}
	}
}
