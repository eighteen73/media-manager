<?php
/**
 * REST: the bin on the Unused Media screen.
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Rest;

use Eighteen73\MediaManager\Admin\UnusedMedia;
use Eighteen73\MediaManager\Bin\Bin;
use Eighteen73\MediaManager\Permissions\Capabilities;
use Eighteen73\MediaManager\Permissions\MediaAccess;
use Eighteen73\MediaManager\Usage\MediaList;
use Eighteen73\MediaManager\Usage\MediaReport;
use Generator;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the bin, moves files into it, restores them and deletes them permanently.
 */
class BinController extends WP_REST_Controller {

	/**
	 * Seconds to move files for in one request, after checking the site.
	 *
	 * @var float
	 */
	private const STEP = 5.0;

	/**
	 * Bin.
	 *
	 * @var Bin
	 */
	private Bin $bin;

	/**
	 * Constructor.
	 *
	 * @param Bin|null $bin Optional bin.
	 */
	public function __construct( ?Bin $bin = null ) {
		$this->namespace = 'media-manager/v1';
		$this->rest_base = 'bin';
		$this->bin       = $bin ?? new Bin();
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$list = [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'get_items' ],
			'permission_callback' => [ $this, 'permissions_check' ],
			'args'                => $this->get_collection_params(),
		];

		register_rest_route( $this->namespace, '/' . $this->rest_base, [ $list, $this->change_route( 'put' ) ] );
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/matching',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_matching' ],
				'permission_callback' => [ $this, 'permissions_check' ],
				'args'                => array_intersect_key( $this->get_collection_params(), [ 'search' => 0 ] ),
			]
		);
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/restore', $this->change_route( 'restore' ) );
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/delete', $this->change_route( 'delete' ) );
	}

	/**
	 * Route that does something to some files.
	 *
	 * @param string $method Bin method.
	 * @return array
	 */
	private function change_route( string $method ): array {
		return [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => function ( WP_REST_Request $request ) use ( $method ) {
				return $this->change( $method, $request['ids'] );
			},
			'permission_callback' => [ $this, 'permissions_check' ],
			'args'                => [
				'ids' => [
					'required' => true,
					'type'     => 'array',
					'items'    => [ 'type' => 'integer' ],
					'minItems' => 1,
					'maxItems' => 500,
				],
			],
		];
	}

	/**
	 * Permission check for every route.
	 *
	 * @return true|WP_Error
	 */
	public function permissions_check() {
		return current_user_can( Capabilities::CLEANUP )
			? true
			: new WP_Error(
				'media_manager_forbidden',
				__( 'Sorry, you are not allowed to use the media bin.', 'media-manager' ),
				[ 'status' => rest_authorization_required_code() ]
			);
	}

	/**
	 * Filters for the list.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		return [
			'search'   => [
				'type'    => 'string',
				'default' => '',
			],
			'orderby'  => [
				'type'    => 'string',
				'enum'    => [ 'time', 'size', 'title' ],
				'default' => 'time',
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
	 * List binned files.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$access = new MediaAccess();
		$sort   = $request['orderby'];
		$items  = [];
		$keys   = [];
		$count  = 0;
		$bytes  = 0;

		foreach ( $this->visible_entries( $access ) as $entry ) {
			++$count;
			$bytes += $entry['size'];
			if ( ! self::matches( $entry, $request['search'] ) ) {
				continue;
			}

			$entry['no_file'] = ! $entry['files'];
			unset( $entry['files'] );
			$items[] = $entry;
			$keys[]  = $entry[ $sort ];
		}

		$positions = array_keys( $items );
		array_multisort(
			$keys,
			'asc' === $request['order'] ? SORT_ASC : SORT_DESC,
			'title' === $sort ? SORT_NATURAL | SORT_FLAG_CASE : SORT_REGULAR,
			$positions,
			SORT_DESC
		);

		$page = [];
		foreach ( array_slice( $positions, ( $request['page'] - 1 ) * $request['per_page'], $request['per_page'] ) as $position ) {
			$page[] = $this->prepare_entry( $items[ $position ], $access );
		}

		return new WP_REST_Response(
			[
				'items' => $page,
				'total' => count( $items ),
				'count' => $count,
				'size'  => $bytes ? (string) size_format( $bytes, 1 ) : '',
			]
		);
	}

	/**
	 * Every binned file matching a search.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_matching( $request ) {
		$ids   = [];
		$bytes = 0;
		foreach ( $this->visible_entries( new MediaAccess() ) as $entry ) {
			if ( self::matches( $entry, $request['search'] ) ) {
				$ids[]  = $entry['id'];
				$bytes += $entry['size'];
			}
		}

		return new WP_REST_Response(
			[
				'ids'     => $ids,
				'entries' => count( $ids ),
				'size'    => $bytes ? (string) size_format( $bytes, 1 ) : '',
			]
		);
	}

	/**
	 * Entries in the bin that the user can see.
	 *
	 * @param MediaAccess $access Folders.
	 * @return Generator<array>
	 */
	private function visible_entries( MediaAccess $access ): Generator {
		foreach ( $this->bin->entries() as $entry ) {
			if ( $access->can_see( $entry['id'] ) ) {
				$entry['title'] = MediaList::plain( $entry['title'] );
				yield $entry;
			}
		}
	}

	/**
	 * Whether an entry matches a search.
	 *
	 * @param array  $entry  Entry.
	 * @param string $search Search. Empty matches everything.
	 * @return bool
	 */
	private static function matches( array $entry, string $search ): bool {
		$search = trim( $search );

		return '' === $search || false !== mb_stripos( $entry['title'] . "\n" . $entry['file'], $search );
	}

	/**
	 * Bin, restore or delete files.
	 *
	 * @param string $method Bin method.
	 * @param int[]  $ids    Attachment IDs.
	 * @return WP_REST_Response|WP_Error
	 */
	private function change( string $method, array $ids ) {
		$access = new MediaAccess();
		// Read now, because deleted files have no title afterwards.
		_prime_post_caches( $ids, false, true );
		$titles = [];
		foreach ( $ids as $id ) {
			$titles[ $id ] = $access->label( $id );
		}

		$result = $this->bin->$method(
			$ids,
			static function ( int $id ) use ( $access ): bool {
				return $access->can_see( $id ) && current_user_can( 'delete_post', $id );
			},
			self::STEP
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$refused = [];
		foreach ( $result['refused'] as $id => $reason ) {
			$refused[] = [
				'id'     => $id,
				'title'  => $titles[ $id ],
				'reason' => $reason,
			];
		}

		return new WP_REST_Response(
			[
				'done'    => $result['done'],
				'refused' => $refused,
				'left'    => $result['left'],
				'count'   => Bin::count(),
			]
		);
	}

	/**
	 * Prepare an entry for the screen.
	 *
	 * @param array       $entry  Entry from Bin::entries().
	 * @param MediaAccess $access Folders.
	 * @return array
	 */
	private function prepare_entry( array $entry, MediaAccess $access ): array {
		$user    = $entry['user'] ? get_userdata( $entry['user'] ) : false;
		$preview = 'image' === MediaReport::kind( $entry['type'] ) && $this->bin->preview( $entry['id'] );

		return [
			'id'         => $entry['id'],
			'title'      => $entry['title'],
			'filename'   => wp_basename( $entry['file'] ),
			'size'       => $entry['size'],
			'size_label' => $entry['size'] ? (string) size_format( $entry['size'], 1 ) : '',
			'no_file'    => $entry['no_file'],
			'time'       => gmdate( 'c', $entry['time'] ),
			'user'       => $user ? $user->display_name : '',
			'uploaded'   => mysql_to_rfc3339( $entry['uploaded'] ),
			'folders'    => $access->folder_names( $entry['id'] ),
			'can_change' => current_user_can( 'delete_post', $entry['id'] ),
			'thumbnail'  => $preview ? UnusedMedia::preview_url( $entry['id'] ) : (string) wp_mime_type_icon( $entry['id'] ),
			'is_image'   => $preview,
		];
	}
}
