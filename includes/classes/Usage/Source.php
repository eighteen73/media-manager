<?php
/**
 * A place attachments can be used.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one kind of content and reports the attachments it refers to.
 *
 * Read in batches so a scan can run across several requests. Add your own with
 * the `media_manager_usage_sources` filter.
 */
interface Source {

	/**
	 * Read the next batch.
	 *
	 * Throw an exception if something can't be read: the scan then fails and the
	 * previous results are kept, instead of files wrongly showing as unused.
	 *
	 * @param array               $cursor    Where to start: empty for the first batch, then the last return value.
	 * @param ReferenceExtractor  $extractor Finds attachments in text and values.
	 * @param ReferenceCollection $found     Add references here.
	 * @return array|null Cursor for the next batch, or null when finished.
	 */
	public function read( array $cursor, ReferenceExtractor $extractor, ReferenceCollection $found ): ?array;
}
