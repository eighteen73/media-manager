<?php
/**
 * REST: the Unused Media screen.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Rest;

use Eighteen73\MediaManager\Permissions\Capabilities;
use Eighteen73\MediaManager\Permissions\MediaAccess;
use Eighteen73\MediaManager\Usage\AttachmentUsage;
use Eighteen73\MediaManager\Usage\MediaList;
use Eighteen73\MediaManager\Usage\MediaReport;
use Eighteen73\MediaManager\Usage\Protection;
use Eighteen73\MediaManager\Usage\Scanner;
use Eighteen73\MediaManager\Usage\UsageSources;
use Eighteen73\MediaManager\Usage\UsageStore;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Runs scans, lists their results and marks files to keep. Nothing here deletes media: see BinController.
 */
class UnusedMediaController extends WP_REST_Controller {

	/**
	 * Seconds to read for in one request.
	 *
	 * @var int
	 */
	private const STEP = 3;

	/**
	 * Most mentions listed for a file.
	 *
	 * @var int
	 */
	private const MAX_MENTIONS = 100;

	/**
	 * Storage.
	 *
	 * @var UsageStore
	 */
	private UsageStore $store;

	/**
	 * Constructor.
	 *
	 * @param UsageStore|null $store Optional store.
	 */
	public function __construct( ?UsageStore $store = null ) {
		$this->namespace = 'media-manager/v1';
		$this->rest_base = 'unused-media';
		$this->store     = $store ?? new UsageStore();
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$routes = [
			''                        => [ WP_REST_Server::READABLE, 'get_items', $this->get_collection_params() ],
			'/matching'               => [
				WP_REST_Server::READABLE,
				'get_matching',
				array_diff_key(
					$this->get_collection_params(),
					[
						'page'     => 0,
						'per_page' => 0,
					]
				) + [
					'action' => [
						'required' => true,
						'type'     => 'string',
						'enum'     => [ 'bin', 'keep', 'stop-keeping' ],
					],
				],
			],
			'/(?P<id>[\d]+)/mentions' => [ WP_REST_Server::READABLE, 'get_mentions', [] ],
			'/keep'                   => [
				WP_REST_Server::CREATABLE,
				'keep',
				[
					'ids'  => [
						'required' => true,
						'type'     => 'array',
						'items'    => [ 'type' => 'integer' ],
						'minItems' => 1,
						'maxItems' => 500,
					],
					'keep' => [
						'required' => true,
						'type'     => 'boolean',
					],
				],
			],
			'/scan'                   => [
				WP_REST_Server::CREATABLE,
				'start_scan',
				[
					'restart' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			],
			'/scan/step'              => [ WP_REST_Server::CREATABLE, 'continue_scan', [] ],
		];

		foreach ( $routes as $path => list( $methods, $callback, $args ) ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . $path,
				[
					'methods'             => $methods,
					'callback'            => [ $this, $callback ],
					'permission_callback' => [ $this, 'permissions_check' ],
					'args'                => $args,
				]
			);
		}
	}

	/**
	 * Permission check for every route.
	 *
	 * @return true|WP_Error
	 */
	public function permissions_check() {
		if ( ! current_user_can( Capabilities::CLEANUP ) ) {
			return new WP_Error(
				'media_manager_forbidden',
				__( 'Sorry, you are not allowed to look for unused media.', 'media-manager' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return Scanner::unavailable() ?? true;
	}

	/**
	 * Filters for the list, also used by the CSV export.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		return [
			'kind'     => [
				'type'    => 'string',
				'enum'    => [ 'image', 'document', 'media' ],
				'default' => 'image',
			],
			'status'   => [
				'type'    => 'string',
				'enum'    => [ '', MediaReport::UNUSED, MediaReport::POSSIBLE, MediaReport::PROTECTED, MediaReport::USED, MediaReport::UNCHECKED ],
				'default' => '',
			],
			'folder'   => [
				'type'    => 'integer',
				'default' => 0,
			],
			'search'   => [
				'type'    => 'string',
				'default' => '',
			],
			'orderby'  => [
				'type'    => 'string',
				'enum'    => [ 'size', 'uploaded', 'title' ],
				'default' => 'size',
			],
			'order'    => [
				'type'    => 'string',
				'enum'    => [ 'asc', 'desc' ],
				'default' => 'desc',
			],
			'page'     => [
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			],
			'per_page' => [
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			],
		];
	}

	/**
	 * List files from the last finished scan.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$report = $this->report();
		if ( is_wp_error( $report ) ) {
			return $report;
		}

		$list  = new MediaList( $report );
		$found = $list->find( $request->get_params() );
		$ids   = array_slice( $found['ids'], ( $request['page'] - 1 ) * $request['per_page'], $request['per_page'] );
		_prime_post_caches( $ids, false, true );

		return new WP_REST_Response(
			[
				'items'  => array_map( [ $this, 'prepare_file' ], iterator_to_array( $list->files( $ids ), false ) ),
				'total'  => count( $found['ids'] ),
				'counts' => array_map(
					static function ( array $statuses ): array {
						return array_map(
							static function ( array $count ): array {
								return [
									'files' => $count['files'],
									'size'  => $count['bytes'] ? (string) size_format( $count['bytes'], 1 ) : '',
								];
							},
							$statuses
						);
					},
					$found['counts']
				),
			]
		);
	}

	/**
	 * Every file matching the filters that something can be done to.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_matching( $request ) {
		$report = $this->report();
		if ( is_wp_error( $report ) ) {
			return $report;
		}

		$found = ( new MediaList( $report ) )->matching( $request->get_params(), $request['action'] );

		return new WP_REST_Response(
			[
				'ids'     => $found['ids'],
				'entries' => $found['entries'],
				'size'    => $found['bytes'] ? (string) size_format( $found['bytes'], 1 ) : '',
			]
		);
	}

	/**
	 * Where the last scan found a file mentioned.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_mentions( $request ) {
		$id     = (int) $request['id'];
		$report = $this->report();
		if ( is_wp_error( $report ) ) {
			return $report;
		}
		if ( 'attachment' !== get_post_type( $id ) || ! ( new MediaList( $report ) )->can_see( $id ) ) {
			return new WP_Error( 'media_manager_not_found', __( 'That file no longer exists.', 'media-manager' ), [ 'status' => 404 ] );
		}

		$results    = $this->store->results();
		$references = $this->store->references( $results['id'], $report->judged_with( $id ), self::MAX_MENTIONS + 1 );
		$usage      = new AttachmentUsage();
		$mentions   = [];
		foreach ( array_slice( $references, 0, self::MAX_MENTIONS ) as $reference ) {
			$use = $usage->describe( $reference );
			if ( ! $use ) {
				continue;
			}

			$use                  = AttachmentUsage::hide_unreadable( $use );
			$use['title']         = MediaList::plain( $use['title'] );
			$use['strength']      = $reference['strength'];
			$use['attachment_id'] = $reference['attachment_id'];
			$use['edit_link']     = $use['post_id'] ? (string) get_edit_post_link( $use['post_id'], 'raw' ) : '';

			$mentions[ implode( '|', array_map( 'strval', $use ) ) ] = $use;
		}

		return new WP_REST_Response(
			[
				'mentions' => array_values( $mentions ),
				'more'     => count( $references ) > self::MAX_MENTIONS,
			]
		);
	}

	/**
	 * Mark files to keep, or remove the mark.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function keep( $request ) {
		$report = $this->report();
		if ( is_wp_error( $report ) ) {
			return $report;
		}

		$access  = new MediaAccess();
		$ids     = [];
		$refused = [];
		_prime_post_caches( $request['ids'], false, true );
		foreach ( array_unique( $request['ids'] ) as $id ) {
			if ( 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) && $access->can_see( $id ) ) {
				$ids[] = $id;
				continue;
			}
			$refused[] = [
				'id'     => $id,
				'title'  => $access->label( $id ),
				'reason' => __( 'You don’t have permission to change it.', 'media-manager' ),
			];
		}

		( new Protection() )->keep( $ids, $request['keep'] );

		return new WP_REST_Response(
			[
				'done'    => $ids,
				'refused' => $refused,
			]
		);
	}

	/**
	 * Start a scan.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_scan( $request ) {
		$scan = ( new Scanner( $this->store ) )->start( $request['restart'] );

		return is_wp_error( $scan ) ? $scan : new WP_REST_Response( $this->scan_state() );
	}

	/**
	 * Continue the running scan for a few seconds.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function continue_scan() {
		$scan = ( new Scanner( $this->store ) )->step( self::STEP );

		return is_wp_error( $scan ) ? $scan : new WP_REST_Response( $this->scan_state() );
	}

	/**
	 * Progress of the current scan, and when the results shown were found.
	 *
	 * @return array{status: string, done: int, total: int, step: string, error: string, finished: string}
	 */
	public function scan_state(): array {
		$scan    = $this->store->scan();
		$results = $this->store->results();
		$sources = array_keys( UsageSources::all() );
		$done    = array_intersect( $sources, (array) ( $scan['done'] ?? [] ) );
		$steps   = [
			'content'   => __( 'Checking pages, posts and other content', 'media-manager' ),
			'meta'      => __( 'Checking custom fields', 'media-manager' ),
			'terms'     => __( 'Checking categories and tags', 'media-manager' ),
			'users'     => __( 'Checking user profiles', 'media-manager' ),
			'options'   => __( 'Checking settings', 'media-manager' ),
			'theme'     => __( 'Checking theme files', 'media-manager' ),
			'revisions' => __( 'Checking old revisions', 'media-manager' ),
			'tables'    => __( 'Checking other database tables', 'media-manager' ),
		];
		$next    = (string) current( array_diff( $sources, $done ) );

		return [
			'status'   => (string) ( $scan['status'] ?? 'none' ),
			'done'     => count( $done ),
			// Working out the results is the last step.
			'total'    => count( $sources ) + 1,
			'step'     => $next ? $steps[ $next ] ?? __( 'Checking other places', 'media-manager' ) : __( 'Finishing', 'media-manager' ),
			'error'    => (string) ( $scan['error'] ?? '' ),
			'finished' => $results ? gmdate( 'c', $results['finished'] ) : '',
		];
	}

	/**
	 * Report on the last finished scan.
	 *
	 * @return MediaReport|WP_Error
	 */
	public function report() {
		$results = $this->store->results();

		return $results
			? new MediaReport( $results, $this->store )
			: new WP_Error( 'media_manager_not_scanned', __( 'This site hasn’t been scanned yet.', 'media-manager' ), [ 'status' => 409 ] );
	}

	/**
	 * Prepare a file for the screen.
	 *
	 * @param array $file File from MediaList::files().
	 * @return array
	 */
	private function prepare_file( array $file ): array {
		$can_edit = current_user_can( 'edit_post', $file['id'] );

		return [
			'id'           => $file['id'],
			'title'        => $file['title'],
			'filename'     => wp_basename( $file['file'] ),
			'status'       => $file['status'],
			'protected_by' => $file['protected_by'],
			'size'         => $file['size'],
			'size_label'   => $file['size'] ? (string) size_format( $file['size'], 1 ) : '',
			'uploaded'     => mysql_to_rfc3339( $file['uploaded'] ),
			'uploaded_to'  => $file['parent'] ? MediaList::plain( $file['parent']->post_title ) : '',
			'parent_link'  => $file['parent'] ? (string) get_edit_post_link( $file['parent'], 'raw' ) : '',
			'folders'      => $file['folders'],
			'notes'        => $file['notes'],
			'has_mentions' => $file['has_mentions'],
			'can_edit'     => $can_edit,
			'edit_link'    => $can_edit ? (string) get_edit_post_link( $file['id'], 'raw' ) : '',
			'thumbnail'    => (string) wp_get_attachment_image_url( $file['id'], 'medium', true ),
			'is_image'     => 'image' === $file['kind'],
		];
	}
}
