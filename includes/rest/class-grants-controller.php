<?php
/**
 * REST endpoints used by the admin screen.
 *
 * Login links are only returned by the create, regenerate and link endpoints
 * (with Cache-Control: no-store); every other response is token-free.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin\Rest;

use TempoGrant\TemporaryLogin\Grant;
use TempoGrant\TemporaryLogin\Grant_Repository;
use TempoGrant\TemporaryLogin\Grant_Service;
use TempoGrant\TemporaryLogin\Util;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Grants controller.
 */
final class Grants_Controller {

	const NAMESPACE_V1 = 'tempogrant/v1';

	/**
	 * Input keys accepted for create / update.
	 */
	const INPUT_KEYS = array( 'label', 'contact_email', 'notes', 'role', 'access_mode', 'network', 'expiry_type', 'expiry_preset', 'expiry_amount', 'expiry_unit', 'expiry_date', 'expiry_start', 'starts_at', 'max_uses', 'allowed_ips', 'redirect_type', 'redirect_page', 'redirect_url', 'locale', 'require_confirm', 'send_email' );

	/**
	 * Repository.
	 *
	 * @var Grant_Repository
	 */
	private $repo;

	/**
	 * Service.
	 *
	 * @var Grant_Service
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param Grant_Repository $repo    Repository.
	 * @param Grant_Service    $service Service.
	 */
	public function __construct( Grant_Repository $repo, Grant_Service $service ) {
		$this->repo    = $repo;
		$this->service = $service;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public function routes() {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/grants',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/grants/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'read' ),
					'permission_callback' => array( $this, 'can_access_grant' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_access_grant' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_access_grant' ),
					'args'                => $id_arg + array(
						'reassign' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/grants/(?P<id>\d+)/(?P<action>extend|revoke|reactivate|regenerate|link|email)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'action' ),
				'permission_callback' => array( $this, 'can_access_grant' ),
				'args'                => $id_arg,
			)
		);
	}

	/**
	 * Permission: may manage temporary access on this site.
	 *
	 * @return bool|WP_Error
	 */
	public function can_manage() {
		if ( $this->service->can_manage( get_current_user_id() ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'tempogrant-temporary-login' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Permission: may access this particular grant (404 when out of scope).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_access_grant( WP_REST_Request $request ) {
		$allowed = $this->can_manage();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$grant = $this->repo->get( (int) $request['id'], true );
		if ( ! $grant || ! $this->service->can_access( get_current_user_id(), $grant ) ) {
			return new WP_Error( 'rest_not_found', __( 'Temporary access not found.', 'tempogrant-temporary-login' ), array( 'status' => 404 ) );
		}
		return true;
	}

	/**
	 * GET /grants/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function read( WP_REST_Request $request ) {
		return rest_ensure_response( array( 'grant' => $this->service->describe( $this->grant( $request ) ) ) );
	}

	/**
	 * POST /grants.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		$result = $this->service->create( $this->input( $request ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->secret_response(
			array(
				'grant'     => $this->service->describe( $result['grant'] ),
				'login_url' => $result['login_url'],
				'emailed'   => $result['emailed'],
				'message'   => __( 'Temporary access created.', 'tempogrant-temporary-login' ),
			),
			201
		);
	}

	/**
	 * POST|PUT /grants/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ) {
		$result = $this->service->update( $this->grant( $request ), $this->input( $request ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response(
			array(
				'grant'   => $this->service->describe( $result ),
				'message' => __( 'Changes saved.', 'tempogrant-temporary-login' ),
			)
		);
	}

	/**
	 * DELETE /grants/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete( WP_REST_Request $request ) {
		$result = $this->service->delete( $this->grant( $request ), get_current_user_id(), (int) $request['reassign'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response(
			array(
				'deleted' => true,
				'message' => __( 'Temporary user deleted.', 'tempogrant-temporary-login' ),
			)
		);
	}

	/**
	 * POST /grants/{id}/{action}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action( WP_REST_Request $request ) {
		$grant = $this->grant( $request );
		$actor = get_current_user_id();

		switch ( $request['action'] ) {
			case 'extend':
				$ext = $this->extension_args( $request );
				return $this->grant_response( is_wp_error( $ext ) ? $ext : $this->service->extend( $grant, $ext, $actor ), __( 'Access extended.', 'tempogrant-temporary-login' ) );

			case 'revoke':
				return $this->grant_response( $this->service->revoke( $grant, $actor ), __( 'Access revoked. All sessions have been signed out.', 'tempogrant-temporary-login' ) );

			case 'reactivate':
				$ext = $this->has_extension( $request ) ? $this->extension_args( $request ) : array();
				return $this->grant_response( is_wp_error( $ext ) ? $ext : $this->service->reactivate( $grant, $ext, $actor ), __( 'Access reactivated.', 'tempogrant-temporary-login' ) );

			case 'regenerate':
				$result = $this->service->regenerate( $grant, $actor );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return $this->secret_response(
					array(
						'grant'     => $this->service->describe( $result['grant'] ),
						'login_url' => $result['login_url'],
						'message'   => __( 'New link generated. The previous link no longer works.', 'tempogrant-temporary-login' ),
					)
				);

			case 'link':
				$url = $this->service->reveal_link( $grant, $actor );
				return is_wp_error( $url ) ? $url : $this->secret_response( array( 'login_url' => $url ) );

			case 'email':
				$token  = (string) $request->get_param( 'token' );
				$result = $this->service->email_link( $grant, $token, $actor );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return rest_ensure_response(
					array(
						/* translators: %s: e-mail address. */
						'message' => sprintf( __( 'Link sent to %s.', 'tempogrant-temporary-login' ), $grant->contact_email ),
					)
				);
		}
		return new WP_Error( 'rest_invalid_action', __( 'Unknown action.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
	}

	/**
	 * Allow-listed input.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private function input( WP_REST_Request $request ) {
		$input = array();
		foreach ( self::INPUT_KEYS as $key ) {
			if ( $request->has_param( $key ) ) {
				$value         = $request->get_param( $key );
				$input[ $key ] = is_scalar( $value ) || null === $value ? $value : '';
			}
		}
		foreach ( array( 'network', 'send_email', 'require_confirm' ) as $bool ) {
			if ( isset( $input[ $bool ] ) ) {
				$input[ $bool ] = rest_sanitize_boolean( $input[ $bool ] );
			}
		}
		return $input;
	}

	/**
	 * Was an extension supplied?
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private function has_extension( WP_REST_Request $request ) {
		return $request->has_param( 'by' ) || $request->has_param( 'amount' ) || $request->has_param( 'until' ) || $request->has_param( 'never' );
	}

	/**
	 * Extension arguments: by (seconds) | amount + unit | until (local datetime) | never.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	private function extension_args( WP_REST_Request $request ) {
		if ( rest_sanitize_boolean( $request->get_param( 'never' ) ) ) {
			return array( 'never' => true );
		}
		if ( $request->get_param( 'until' ) ) {
			$ts = Util::parse_local_datetime( (string) $request->get_param( 'until' ) );
			return $ts ? array( 'until' => $ts ) : new WP_Error( 'tempogrant_invalid_date', __( 'Choose a valid date and time.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
		}
		if ( $request->has_param( 'amount' ) ) {
			$units = Util::duration_units();
			$unit  = (string) $request->get_param( 'unit' );
			$by    = isset( $units[ $unit ] ) ? Util::multiply_seconds( (int) $request->get_param( 'amount' ), $units[ $unit ] ) : 0;
			return $by ? array( 'by' => $by ) : new WP_Error( 'tempogrant_invalid_duration', __( 'Enter a whole number greater than zero.', 'tempogrant-temporary-login' ), array( 'status' => 400 ) );
		}
		return array( 'by' => (int) $request->get_param( 'by' ) );
	}

	/**
	 * Standard grant response.
	 *
	 * @param Grant|WP_Error $result  Result.
	 * @param string         $message Message.
	 * @return WP_REST_Response|WP_Error
	 */
	private function grant_response( $result, $message ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response(
			array(
				'grant'   => $this->service->describe( $result ),
				'message' => $message,
			)
		);
	}

	/**
	 * Response that contains a login link: never cached.
	 *
	 * @param array $data   Data.
	 * @param int   $status Status.
	 * @return WP_REST_Response
	 */
	private function secret_response( array $data, $status = 200 ) {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * The grant in the URL (permission callback already verified access).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Grant
	 */
	private function grant( WP_REST_Request $request ) {
		return $this->repo->get( (int) $request['id'], true );
	}
}
