<?php
/**
 * REST: where attachments are used (for the delete warning).
 *
 * @package Eighteen73\MediaManager
 */

namespace Eighteen73\MediaManager\Rest;

use Eighteen73\MediaManager\Usage\AttachmentUsage;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * GET media-manager/v1/usage?ids=1,2,3
 */
class UsageController extends WP_REST_Controller {

	/**
	 * Most attachments looked up per request.
	 *
	 * @var int
	 */
	private const MAX_IDS = 100;

	/**
	 * Usage finder.
	 *
	 * @var AttachmentUsage
	 */
	private AttachmentUsage $usage;

	/**
	 * Constructor.
	 *
	 * @param AttachmentUsage|null $usage Optional usage finder.
	 */
	public function __construct( ?AttachmentUsage $usage = null ) {
		$this->namespace = 'media-manager/v1';
		$this->rest_base = 'usage';
		$this->usage     = $usage ?? new AttachmentUsage();
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => [ $this, 'get_items_permissions_check' ],
					'args'                => [
						'ids' => [
							'required' => true,
							'type'     => 'array',
							'items'    => [ 'type' => 'integer' ],
						],
					],
				],
			]
		);
	}

	/**
	 * Permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		unset( $request );

		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error(
				'media_manager_forbidden',
				__( 'Sorry, you are not allowed to view media usage.', 'media-manager' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Title and uses per attachment, keyed by attachment ID.
	 *
	 * Only attachments the user may delete are included. Uses in posts the user
	 * can't read are returned without a title (`hidden: true`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$ids = array_slice(
			array_values( array_unique( array_filter( array_map( 'absint', (array) $request->get_param( 'ids' ) ) ) ) ),
			0,
			self::MAX_IDS
		);

		$ids = array_filter(
			$ids,
			static function ( int $id ): bool {
				return 'attachment' === get_post_type( $id ) && current_user_can( 'delete_post', $id );
			}
		);

		$items = [];
		foreach ( $this->usage->find_many( $ids ) as $id => $uses ) {
			$items[ (string) $id ] = [
				'title' => (string) get_the_title( $id ),
				'uses'  => array_map( [ $this, 'prepare_use' ], $uses ),
			];
		}

		return new WP_REST_Response( [ 'items' => (object) $items ], 200 );
	}

	/**
	 * Hide post details the current user can't read.
	 *
	 * @param array $usage One use.
	 * @return array
	 */
	private function prepare_use( array $usage ): array {
		$post_id = (int) ( $usage['post_id'] ?? 0 );
		$hidden  = $post_id > 0 && ! current_user_can( 'read_post', $post_id );

		return [
			'type'      => (string) ( $usage['type'] ?? '' ),
			'label'     => (string) ( $usage['label'] ?? '' ),
			'post_id'   => $hidden ? 0 : $post_id,
			'title'     => $hidden ? '' : (string) ( $usage['title'] ?? '' ),
			'post_type' => $hidden ? '' : (string) ( $usage['post_type'] ?? '' ),
			'trashed'   => ! $hidden && ! empty( $usage['trashed'] ),
			'hidden'    => $hidden,
		];
	}
}
