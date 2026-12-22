<?php
/**
 * References found by usage sources.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Collects references to attachments, without duplicates.
 */
class ReferenceCollection {

	/**
	 * Definitely in use.
	 *
	 * @var string
	 */
	public const USED = 'used';

	/**
	 * Mentioned somewhere that may or may not be a real use.
	 *
	 * @var string
	 */
	public const POSSIBLE = 'possible';

	/**
	 * Only in an old version of a post.
	 *
	 * @var string
	 */
	public const REVISION = 'revision';

	/**
	 * Only keep references to these attachments, as ID => true. Null keeps all.
	 *
	 * @var array<int, bool>|null
	 */
	private ?array $only;

	/**
	 * References, keyed to drop duplicates.
	 *
	 * @var array<string, array>
	 */
	private array $references = [];

	/**
	 * Constructor.
	 *
	 * @param int[]|null $only Limit to these attachments.
	 */
	public function __construct( ?array $only = null ) {
		$this->only = null === $only ? null : array_fill_keys( $only, true );
	}

	/**
	 * Add matches from the extractor.
	 *
	 * @param array<int, string> $matches     Strength keyed by attachment ID.
	 * @param string             $type        How it's used: 'featured', 'gallery', 'content', 'field', 'setting', 'term', 'user', 'theme', 'text' or your own.
	 * @param string             $object_type What uses it: 'post', 'term', 'user', 'option', 'file' or 'table'.
	 * @param int                $object_id   ID of what uses it, or 0.
	 * @param string             $context     Field, option, file or table name.
	 * @param string|null        $strength    Override the strength of every match.
	 * @return void
	 */
	public function add( array $matches, string $type, string $object_type, int $object_id = 0, string $context = '', ?string $strength = null ): void {
		foreach ( $matches as $attachment_id => $matched ) {
			if ( null !== $this->only && ! isset( $this->only[ $attachment_id ] ) ) {
				continue;
			}

			// A file mentioning itself (e.g. in its own description) isn't a use.
			if ( 'post' === $object_type && $object_id === $attachment_id ) {
				continue;
			}

			$reference = [
				'attachment_id' => (int) $attachment_id,
				'strength'      => $strength ?? $matched,
				'type'          => $type,
				'object_type'   => $object_type,
				'object_id'     => $object_id,
				'context'       => $context,
			];

			$this->references[ implode( '|', $reference ) ] = $reference;
		}
	}

	/**
	 * Number collected.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->references );
	}

	/**
	 * Return everything collected and empty the collection.
	 *
	 * @return array[]
	 */
	public function take(): array {
		$references       = array_values( $this->references );
		$this->references = [];

		return $references;
	}
}
