<?php
/**
 * Admin REST routes for connection settings, event history and contact lookup.
 *
 * @package CodexaWP\RestCrmBridge
 */

declare(strict_types=1);

namespace CodexaWP\RestCrmBridge;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;
use WP_User_Query;

final class Admin_Controller extends WP_REST_Controller {

	private Auth_Verifier $auth;
	private Event_Store $events;
	private Contact_Sync $sync;

	public function __construct( Auth_Verifier $auth, Event_Store $events, Contact_Sync $sync ) {
		$this->namespace = Rest_Controller::NAMESPACE;
		$this->auth      = $auth;
		$this->events    = $events;
		$this->sync      = $sync;
	}

	public function register_routes(): void {
		$permission = array( $this->auth, 'verify_admin_request' );
		register_rest_route(
			$this->namespace,
			'/events',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'events' ),
				'permission_callback' => $permission,
				'args'                => array(
					'direction' => array(
						'type'    => 'string',
						'enum'    => array( '', 'inbound', 'outbound' ),
						'default' => '',
					),
					'status'    => array(
						'type'    => 'string',
						'enum'    => array( '', 'processed', 'failed', 'retrying' ),
						'default' => '',
					),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100000,
						'default' => 1,
					),
					'per_page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/events/(?P<id>\d+)/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			$this->namespace,
			'/users',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'users' ),
				'permission_callback' => $permission,
				'args'                => array(
					'search' => array(
						'type'      => 'string',
						'minLength' => 2,
						'maxLength' => 80,
						'required'  => true,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'settings' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => $permission,
				),
			)
		);
	}

	public function events( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->events->page(
			(string) $request->get_param( 'direction' ),
			(string) $request->get_param( 'status' ),
			(int) $request->get_param( 'page' ),
			(int) $request->get_param( 'per_page' )
		);
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	public function retry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->sync->retry( Rest_Controller::route_id( $request ) );
	}

	public function users( WP_REST_Request $request ): WP_REST_Response {
		$term = trim( str_replace( '*', '', sanitize_text_field( (string) $request->get_param( 'search' ) ) ) );
		if ( strlen( $term ) < 2 ) {
			return new WP_REST_Response( array() );
		}

		$query = new WP_User_Query(
			array(
				'search'         => '*' . $term . '*',
				'search_columns' => array( 'user_login', 'display_name', 'user_email' ),
				'orderby'        => 'display_name',
				'number'         => 20,
				'count_total'    => false,
			)
		);

		$users = array();
		foreach ( $query->get_results() as $user ) {
			if ( $user instanceof WP_User ) {
				$users[] = array(
					'id'           => $user->ID,
					'display_name' => $user->display_name,
					'login'        => $user->user_login,
				);
			}
		}
		return new WP_REST_Response( $users );
	}

	public function settings(): WP_REST_Response {
		$response = new WP_REST_Response( Settings::public_view() );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public function save_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$input = $request->is_json_content_type() && strlen( $request->get_body() ) <= 16384
			? json_decode( $request->get_body(), false, 16 ) : null;
		if ( ! $input instanceof \stdClass ) {
			return new WP_Error( 'wprb_invalid_settings', __( 'Send the settings as a JSON object.', 'wp-rest-crm-sync-bridge' ), array( 'status' => 400 ) );
		}
		$result = Settings::save( get_object_vars( $input ) );
		return is_wp_error( $result ) ? $result : $this->settings();
	}
}
