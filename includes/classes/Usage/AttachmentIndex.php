<?php
/**
 * Lookup of attachments by ID, file path and private token.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Eighteen73\MediaManager\PrivateMedia\TransitionService;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves IDs, upload paths and private media tokens to attachments.
 *
 * Holds one entry per attachment rather than one per file: resized copies are
 * matched by removing their size suffix, and only copies whose names can't be
 * worked out that way (e.g. PDF previews) get their own entry.
 */
class AttachmentIndex {

	/**
	 * Attachments read per query.
	 *
	 * @var int
	 */
	private const BATCH = 1000;

	/**
	 * Characters that end a URL in most text. WordPress removes them from uploads,
	 * but imported files can still have them.
	 *
	 * @var string
	 */
	private const UNUSUAL = '/[\s"\'<>?#()\[\]\\\\,;|]/';

	/**
	 * Parent post ID (0 for none) keyed by attachment ID.
	 *
	 * @var array<int, int>
	 */
	private array $parents = [];

	/**
	 * Attachment IDs keyed by path relative to the uploads directory.
	 *
	 * @var array<string, int[]>
	 */
	private array $paths = [];

	/**
	 * Attachment IDs keyed by path without its extension.
	 *
	 * @var array<string, int[]>
	 */
	private array $stems = [];

	/**
	 * Attachment ID keyed by path, for names a URL pattern can't match.
	 *
	 * @var array<string, int>
	 */
	private array $unusual = [];

	/**
	 * Attachment ID keyed by private delivery token.
	 *
	 * @var array<string, int>
	 */
	private array $tokens = [];

	/**
	 * Build the index for the current site.
	 *
	 * @return self
	 */
	public static function build(): self {
		$index = new self();
		$last  = 0;

		do {
			$rows = Database::rows(
				"SELECT p.ID, p.post_parent, f.meta_value AS file, m.meta_value AS meta, b.meta_value AS backups, t.meta_value AS token
				FROM {posts} p
				LEFT JOIN {postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
				LEFT JOIN {postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata'
				LEFT JOIN {postmeta} b ON b.post_id = p.ID AND b.meta_key = '_wp_attachment_backup_sizes'
				LEFT JOIN {postmeta} t ON t.post_id = p.ID AND t.meta_key = %s
				WHERE p.post_type = 'attachment' AND p.ID > %d
				ORDER BY p.ID LIMIT %d",
				[ TransitionService::META_TOKEN, $last, self::BATCH ]
			);
			$more = count( $rows ) >= self::BATCH;

			foreach ( $rows as $row ) {
				$last = (int) $row->ID;
				$index->add(
					$last,
					(int) $row->post_parent,
					(string) $row->file,
					maybe_unserialize( (string) $row->meta ),
					maybe_unserialize( (string) $row->backups ),
					(string) $row->token
				);
			}
		} while ( $more );

		return $index;
	}

	/**
	 * Add one attachment.
	 *
	 * @param int    $id      Attachment ID.
	 * @param int    $post_id Post it was uploaded to.
	 * @param string $file    Path relative to the uploads directory.
	 * @param mixed  $meta    Attachment metadata.
	 * @param mixed  $backups Sizes kept from before the image was edited.
	 * @param string $token   Private delivery token.
	 * @return void
	 */
	private function add( int $id, int $post_id, string $file, $meta, $backups, string $token ): void {
		$this->parents[ $id ] = $post_id;

		if ( '' !== $token ) {
			$this->tokens[ $token ] = $id;
		}

		if ( '' === $file ) {
			return;
		}

		$this->add_path( $file, $id );
		$this->add_path( self::without_scaled( $file ), $id );

		$copies = [];
		if ( is_array( $meta ) ) {
			$copies[] = $meta['original_image'] ?? '';
			foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
				$copies[] = is_array( $size ) ? ( $size['file'] ?? '' ) : '';
			}
		}
		if ( is_array( $backups ) ) {
			foreach ( $backups as $size ) {
				$copies[] = is_array( $size ) ? ( $size['file'] ?? '' ) : '';
			}
		}

		$folder = dirname( $file );
		$folder = '.' === $folder ? '' : $folder . '/';
		foreach ( $copies as $copy ) {
			if ( ! is_string( $copy ) || '' === $copy ) {
				continue;
			}
			// Store the name without its size, so ten sizes cost one entry.
			$this->add_path( self::without_size( $folder . $copy ), $id );
		}
	}

	/**
	 * Record a path and its extensionless form.
	 *
	 * @param string $path Path relative to uploads.
	 * @param int    $id   Attachment ID.
	 * @return void
	 */
	private function add_path( string $path, int $id ): void {
		if ( in_array( $id, $this->paths[ $path ] ?? [], true ) ) {
			return;
		}
		$this->paths[ $path ][] = $id;

		if ( preg_match( self::UNUSUAL, $path ) ) {
			$this->unusual[ $path ] = $id;
		}

		$stem = self::stem( $path );
		if ( ! in_array( $id, $this->stems[ $stem ] ?? [], true ) ) {
			$this->stems[ $stem ][] = $id;
		}
	}

	/**
	 * Whether an ID is an attachment.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	public function has( int $id ): bool {
		return isset( $this->parents[ $id ] );
	}

	/**
	 * All attachment IDs.
	 *
	 * @return int[]
	 */
	public function ids(): array {
		return array_keys( $this->parents );
	}

	/**
	 * Attachments uploaded to a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	public function children( int $post_id ): array {
		return $post_id > 0 ? array_keys( $this->parents, $post_id, true ) : [];
	}

	/**
	 * Attachments a file path belongs to.
	 *
	 * An exact name always wins, so "photo-300x200.jpg" uploaded under that name
	 * isn't mistaken for a resized copy of "photo.jpg".
	 *
	 * @param string $path Path relative to the uploads directory.
	 * @return int[]
	 */
	public function by_path( string $path ): array {
		$candidates = [ $path, self::without_size( $path ) ];

		// Optimisers append their extension: "photo.jpg.webp".
		if ( preg_match( '/^(.+\.[a-z0-9]+)\.(?:webp|avif)$/i', $path, $match ) ) {
			$candidates[] = $match[1];
			$candidates[] = self::without_size( $match[1] );
		}

		foreach ( $candidates as $candidate ) {
			// "photo-scaled.jpg" is the stored name when "photo.jpg" was too large, and vice versa.
			foreach ( [ $candidate, self::without_scaled( $candidate ) ] as $name ) {
				if ( isset( $this->paths[ $name ] ) ) {
					return $this->paths[ $name ];
				}
			}
		}

		// Or they replace it: "photo.webp".
		if ( preg_match( '/\.(?:webp|avif)$/i', $path ) ) {
			return $this->stems[ self::stem( self::without_size( $path ) ) ] ?? [];
		}

		return [];
	}

	/**
	 * Attachment IDs keyed by path, for names a URL pattern can't match.
	 *
	 * @return array<string, int>
	 */
	public function unusual_paths(): array {
		return $this->unusual;
	}

	/**
	 * Attachment a private delivery token belongs to.
	 *
	 * @param string $token Token.
	 * @return int Attachment ID, or 0.
	 */
	public function by_token( string $token ): int {
		return $this->tokens[ $token ] ?? 0;
	}

	/**
	 * Whether any attachment has a private token.
	 *
	 * @return bool
	 */
	public function has_tokens(): bool {
		return [] !== $this->tokens;
	}

	/**
	 * Remove a "-300x200" size suffix.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function without_size( string $path ): string {
		return (string) preg_replace( '/-\d+x\d+(\.[^.\/]+)$/', '$1', $path );
	}

	/**
	 * Remove a "-scaled" or "-rotated" suffix.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function without_scaled( string $path ): string {
		return (string) preg_replace( '/-(?:scaled|rotated)(\.[^.\/]+)$/', '$1', $path );
	}

	/**
	 * Path without its extension, size or scaled suffix.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function stem( string $path ): string {
		return (string) preg_replace( '/\.[^.\/]+$/', '', self::without_scaled( $path ) );
	}
}
