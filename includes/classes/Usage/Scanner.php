<?php
/**
 * Runs the unused media scan.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Usage;

use Eighteen73\MediaManager\SharedMedia\NetworkLibrary;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads every source and stores the attachments each one refers to.
 *
 * Works in steps with its progress saved in between, so it can run in one go
 * from the command line or across several requests.
 */
class Scanner {

	/**
	 * Seconds without progress after which a running scan counts as abandoned.
	 *
	 * @var int
	 */
	private const ABANDONED = 10 * MINUTE_IN_SECONDS;

	/**
	 * Seconds to wait for another request's step to finish before starting a scan.
	 *
	 * @var int
	 */
	private const WAIT = 15;

	/**
	 * Storage.
	 *
	 * @var UsageStore
	 */
	private UsageStore $store;

	/**
	 * Extractor, kept between steps in the same request.
	 *
	 * @var ReferenceExtractor|null
	 */
	private ?ReferenceExtractor $extractor = null;

	/**
	 * Constructor.
	 *
	 * @param UsageStore|null $store Optional store.
	 */
	public function __construct( ?UsageStore $store = null ) {
		$this->store = $store ?? new UsageStore();
	}

	/**
	 * Why this site can't be scanned, if it can't.
	 *
	 * @return WP_Error|null
	 */
	public static function unavailable(): ?WP_Error {
		if ( ! NetworkLibrary::is_library_site() ) {
			return null;
		}

		return new WP_Error(
			'media_manager_library_site',
			__( 'This site is the network’s shared media library. Its files can be used on any site in the network, which can’t be checked yet, so unused media isn’t available here.', 'media-manager' ),
			[ 'status' => 409 ]
		);
	}

	/**
	 * Start a scan.
	 *
	 * @param bool $restart Replace a scan that is already running.
	 * @return array|WP_Error Scan state.
	 */
	public function start( bool $restart = false ) {
		$unavailable = self::unavailable();
		if ( $unavailable ) {
			return $unavailable;
		}

		try {
			if ( ! $this->store->lock( self::WAIT ) ) {
				return $this->already_running();
			}

			return $this->create( $restart );
		} catch ( Throwable $error ) {
			return $this->error( $error );
		} finally {
			$this->store->unlock();
		}
	}

	/**
	 * Create a scan. Only call while holding the lock.
	 *
	 * @param bool $restart Replace a scan that is already running.
	 * @return array|WP_Error Scan state.
	 */
	private function create( bool $restart ) {
		$previous = $this->store->scan();
		if ( ! $restart && 'running' === ( $previous['status'] ?? '' ) && time() - (int) ( $previous['updated'] ?? 0 ) < self::ABANDONED ) {
			return $this->already_running();
		}

		UsageStore::install();
		$this->store->discard_unfinished();
		$max_id = (int) ( Database::column( "SELECT MAX(ID) FROM {posts} WHERE post_type = 'attachment'" )[0] ?? 0 );

		$scan = [
			'id'      => (int) ( $previous['id'] ?? 0 ) + 1,
			'status'  => 'running',
			'started' => time(),
			'updated' => time(),
			// Files added after this point weren't checked, so they can't be called unused.
			'max_id'  => $max_id,
			'done'    => [],
			'cursor'  => [],
			'error'   => '',
		];
		$this->store->save_scan( $scan );
		$this->extractor = null;

		return $scan;
	}

	/**
	 * Error for a scan that can't start because of another.
	 *
	 * @return WP_Error
	 */
	private function already_running(): WP_Error {
		return new WP_Error(
			'media_manager_scan_running',
			__( 'A scan is already running. If it was stopped, you can start another 10 minutes after its last progress.', 'media-manager' ),
			[ 'status' => 409 ]
		);
	}

	/**
	 * Continue the running scan.
	 *
	 * If another request is working on it, waits briefly and returns its progress.
	 *
	 * @param float $seconds Stop after about this long. 0 reads one batch.
	 * @return array|WP_Error Scan state. The status is 'running', or 'complete' when finished.
	 */
	public function step( float $seconds = 0 ) {
		try {
			$locked = $this->store->lock();
		} catch ( Throwable $error ) {
			return $this->error( $error );
		}

		if ( ! $locked ) {
			usleep( 500000 );

			return $this->store->scan();
		}

		try {
			return $this->read( $this->store->scan(), $seconds );
		} finally {
			$this->store->unlock();
		}
	}

	/**
	 * Read batches. Only call while holding the lock.
	 *
	 * @param array $scan    Scan state.
	 * @param float $seconds Stop after about this long.
	 * @return array|WP_Error Scan state.
	 */
	private function read( array $scan, float $seconds ) {
		// Another request may just have finished it.
		if ( 'complete' === ( $scan['status'] ?? '' ) ) {
			return $scan;
		}
		if ( 'running' !== ( $scan['status'] ?? '' ) ) {
			return new WP_Error( 'media_manager_no_scan', __( 'No scan is running.', 'media-manager' ), [ 'status' => 409 ] );
		}

		$until = microtime( true ) + $seconds;

		try {
			do {
				$scan = $this->read_batch( $scan );
			} while ( 'running' === $scan['status'] && microtime( true ) < $until );
		} catch ( Throwable $error ) {
			$scan['status'] = 'failed';
			$scan['error']  = $error->getMessage();
			$this->store->save_scan( $scan );

			return $this->error( $error );
		}

		return $scan;
	}

	/**
	 * Read one batch from the current source, or finish when there are none left.
	 *
	 * @param array $scan Scan state.
	 * @return array Scan state.
	 */
	private function read_batch( array $scan ): array {
		$sources = array_diff_key( UsageSources::all(), array_flip( $scan['done'] ) );

		if ( ! $sources ) {
			$this->add_filtered_uses( $scan );

			$scan['status']  = 'complete';
			$scan['updated'] = time();
			$this->store->publish(
				[
					'id'       => $scan['id'],
					'finished' => $scan['updated'],
					'max_id'   => $scan['max_id'],
				]
			);
			$this->store->save_scan( $scan );

			return $scan;
		}

		$name   = (string) array_key_first( $sources );
		$found  = new ReferenceCollection();
		$cursor = $sources[ $name ]->read( $scan['cursor'], $this->extractor(), $found );
		$this->store->add( $scan['id'], $found->take() );

		if ( null === $cursor ) {
			$scan['done'][] = $name;
		}
		$scan['cursor']  = $cursor ?? [];
		$scan['updated'] = time();
		$this->store->save_scan( $scan );

		return $scan;
	}

	/**
	 * Ask the `media_manager_attachment_usage` filter about files with no known use.
	 *
	 * Sites already use it to report uses the plugin can't see, so it has to
	 * count here too.
	 *
	 * @param array $scan Scan state.
	 * @return void
	 */
	private function add_filtered_uses( array $scan ): void {
		if ( ! has_filter( 'media_manager_attachment_usage' ) ) {
			return;
		}

		$strengths = $this->store->strengths( $scan['id'] );
		$usage     = new AttachmentUsage();
		$found     = new ReferenceCollection();

		foreach ( $this->extractor()->index()->ids() as $id ) {
			if ( in_array( ReferenceCollection::USED, $strengths[ $id ] ?? [], true ) ) {
				continue;
			}
			foreach ( $usage->filter( [], $id ) as $use ) {
				$post_id = (int) ( $use['post_id'] ?? 0 );
				$found->add(
					[ $id => ReferenceCollection::USED ],
					(string) ( $use['type'] ?? 'other' ),
					$post_id > 0 ? 'post' : 'other',
					$post_id,
					(string) ( $use['label'] ?? '' )
				);
			}
		}

		$this->store->add( $scan['id'], $found->take() );
	}

	/**
	 * Extractor for this site.
	 *
	 * @return ReferenceExtractor
	 */
	private function extractor(): ReferenceExtractor {
		if ( null === $this->extractor ) {
			$this->extractor = new ReferenceExtractor( AttachmentIndex::build() );
		}

		return $this->extractor;
	}

	/**
	 * Error for a scan that couldn't continue.
	 *
	 * @param Throwable $error Cause.
	 * @return WP_Error
	 */
	private function error( Throwable $error ): WP_Error {
		return new WP_Error(
			'media_manager_scan_failed',
			sprintf(
				/* translators: %s: technical reason. */
				__( 'The scan stopped before it finished, so the previous results were kept. Reason: %s', 'media-manager' ),
				$error->getMessage()
			),
			[ 'status' => 500 ]
		);
	}
}
