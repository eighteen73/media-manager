<?php
/**
 * Usage source: theme files.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage\Sources;

use Eighteen73\MediaManager\Usage\ReferenceCollection;
use Eighteen73\MediaManager\Usage\ReferenceExtractor;
use Eighteen73\MediaManager\Usage\Source;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

defined( 'ABSPATH' ) || exit;

/**
 * Uploads hard-coded in the active theme and its parent.
 */
class ThemeFileSource implements Source {

	/**
	 * Folders without code that runs on the site.
	 *
	 * @var string[]
	 */
	private const IGNORED_FOLDERS = [ 'node_modules', 'vendor', '.git' ];

	/**
	 * Largest file read, in bytes.
	 *
	 * @var int
	 */
	private const MAX_SIZE = 2 * MB_IN_BYTES;

	/**
	 * {@inheritDoc}
	 *
	 * @param array               $cursor    Unused: themes are read in one go.
	 * @param ReferenceExtractor  $extractor Extractor.
	 * @param ReferenceCollection $found     Collection.
	 * @return array|null
	 * @throws RuntimeException When a file can't be read.
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array {
		unset( $cursor );

		/**
		 * Filter the folders searched for hard-coded uploads.
		 *
		 * Add a plugin's folder if it has uploads written into its code.
		 *
		 * @param string[] $folders Absolute paths. Default: the active theme and its parent.
		 */
		$folders = (array) apply_filters( 'media_manager_usage_code_folders', array_unique( [ get_stylesheet_directory(), get_template_directory() ] ) );

		foreach ( $folders as $folder ) {
			if ( ! is_string( $folder ) || ! is_dir( $folder ) ) {
				continue;
			}

			foreach ( $this->files( $folder ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
				$text = file_get_contents( $file );
				if ( false === $text ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
					throw new RuntimeException( "Can't read {$file}" );
				}

				$name = basename( $folder ) . substr( $file, strlen( $folder ) );
				$found->add( $extractor->from_text( $text ), 'theme', 'file', 0, $name );
			}
		}

		return null;
	}

	/**
	 * Code files in a folder.
	 *
	 * @param string $folder Absolute path.
	 * @return string[]
	 */
	private function files( string $folder ): array {
		$tree = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ),
				static function ( SplFileInfo $file ): bool {
					return ! in_array( $file->getFilename(), self::IGNORED_FOLDERS, true );
				}
			)
		);

		$files = [];
		foreach ( $tree as $file ) {
			if (
				$file->isFile()
				&& $file->getSize() <= self::MAX_SIZE
				&& preg_match( '/^(?:php|html?|twig|json|css|scss|jsx?|tsx?|svg)$/i', $file->getExtension() )
			) {
				$files[] = $file->getPathname();
			}
		}

		return $files;
	}
}
