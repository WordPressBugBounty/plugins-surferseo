<?php
/**
 *  Object that manage all classes related to Surfer.
 *
 * @package SurferSEO
 * @link https://surferseo.com
 */

namespace SurferSEO\Surfer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SurferSEO\Surferseo;
use SurferSEO\Surfer\Integrations\Integrations;
use SurferSEO\Surfer\Surfer_GSC;
use WP_REST_Response;

/**
 * Object responsible for handling all Surfer features.
 */
class Surfer {

	/**
	 * Path to the Surfer WordPress API, relative to the Surfer URL.
	 */
	private const API_PATH = '/api/v1/wordpress';

	/**
	 * Path to the writing guidelines script, relative to the Surfer URL.
	 *
	 * Floating alias that Surfer keeps on the latest 1.x release, so script fixes ship without a plugin release.
	 */
	private const GUIDELINES_SCRIPT_PATH = '/static/surfer_guidelines_1_x_x.js';

	/**
	 * Default URL to Surfer, used when no trusted URL is configured.
	 */
	private const DEFAULT_SURFER_URL = 'https://app.surferseo.com';

	/**
	 * URL to Surfer.
	 *
	 * @var string
	 */
	protected $surfer_url = '';

	/**
	 * URL to Surfer API, derived from the Surfer URL.
	 *
	 * @var string
	 */
	protected $surfer_api_url = '';

	/**
	 * URL to Surfer Privacy Policy
	 *
	 * @var string
	 */
	protected $surfer_privacy_policy = 'https://surferseo.com/privacy-policy/';

	/**
	 * Class that handle importing content from Surfer/GoogleDocs into WordPress.
	 *
	 * @var Content_Importer
	 */
	protected $content_importer = null;

	/**
	 * Class that handle exporting content from WordPress to Surfer.
	 *
	 * @var Content_Exporter
	 */
	protected $content_exporter = null;

	/**
	 * Class that handle writing guidelines sidebar.
	 *
	 * @var Surfer_Sidebar
	 */
	protected $writing_guidelines_sidebar = null;

	/**
	 * Class that handle keyword surfer tool.
	 *
	 * @var Keyword_Surfer
	 */
	protected $keyword_surfer = null;

	/**
	 * Class that handle GSC tool.
	 *
	 * @var Surfer_GSC
	 */
	protected $gsc = null;

	/**
	 * Class that handle integrations with other WP Plugins.
	 *
	 * @var Integrations
	 */
	protected $integrations = null;

	/**
	 * Class that handle ajax endpoints for React, that reach general Surfer API.
	 *
	 * @var Integrations
	 */
	protected $general_endpoints = null;


	/**
	 * JSON Schema class.
	 *
	 * @var Json_Schema
	 */
	protected $json_schema = null;

	/**
	 * Object construct.
	 */
	public function __construct() {
		$this->import_features();

		add_action( 'init', array( $this, 'resolve_api_url' ), 5 );
		add_action( 'rest_api_init', array( $this, 'register_connection_api_endpoints' ) );

		add_action( 'wp_ajax_generate_connection_url', array( $this, 'get_ajax_surfer_connect_url' ) );
		add_action( 'wp_ajax_disconnect_surfer', array( $this, 'disconnect_surfer_from_wp' ) );

		add_action( 'wp_ajax_check_connection_status', array( $this, 'check_connection_status' ) );

		add_action( 'wp_ajax_surfer_guidelines_script', array( $this, 'redirect_to_guidelines_script' ) );

		add_filter( 'user_has_cap', 'surfer_grant_content_sync_capability', 10, 2 );

		add_action( 'surfer_gather_available_locations', array( $this, 'surfer_gather_available_locations' ) );

		$this->run_cron_tasks();
	}

	/**
	 * Gets Surfer URL from config or uses the default one, and derives API URL from it.
	 *
	 * The Surfer URL from settings is used only when it passes `surfer_is_trusted_surfer_url()`
	 * (`https` and a host from the `surfer_trusted_hosts` filter or its subdomain). This URL
	 * receives the API key and the connection token and serves the writing guidelines script,
	 * so any other value falls back to the default URL.
	 *
	 * @return void
	 */
	public function resolve_api_url() {
		$surfer_url = Surferseo::get_instance()->get_surfer_settings()->get_option( 'content-importer', 'surfer_url', self::DEFAULT_SURFER_URL );
		$surfer_url = is_string( $surfer_url ) ? rtrim( $surfer_url, '/' ) : '';

		if ( ! surfer_is_trusted_surfer_url( $surfer_url ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logged only in debug mode.
				error_log( sprintf( 'Surfer: Surfer URL "%s" is not a trusted Surfer URL, using %s instead.', $surfer_url, self::DEFAULT_SURFER_URL ) );
			}

			$surfer_url = self::DEFAULT_SURFER_URL;
		}

		$this->surfer_url = $surfer_url;

		/**
		 * Filters URL of the Surfer WordPress API.
		 *
		 * The API always lives under the same host as Surfer itself, so it is derived
		 * from the Surfer URL instead of being configured separately.
		 *
		 * Unlike the Surfer URL from settings, the returned value is not checked against
		 * trusted hosts: this filter is a code-level override, trusted like any other code.
		 *
		 * @param string $api_url - URL of the Surfer WordPress API.
		 * @param string $surfer_url - URL of Surfer (already checked against trusted hosts).
		 */
		$this->surfer_api_url = apply_filters(
			'surfer_api_url',
			$this->surfer_url . self::API_PATH,
			$this->surfer_url
		);
	}

	/**
	 * Returns URL to Surfer API.
	 *
	 * @return string
	 */
	public function get_api_url() {
		return $this->surfer_api_url;
	}

	/**
	 * Returns URL to Surfer.
	 *
	 * @return string
	 */
	public function get_surfer_url() {
		return $this->surfer_url;
	}

	/**
	 * Returns URL that should be used to load the writing guidelines script.
	 *
	 * Since WordPress 7.1 the block editor runs inside an output buffer that adds
	 * `crossorigin="anonymous"` to every asset served from another host, see
	 * `wp_add_crossorigin_attributes()` hooked through `wp_set_up_cross_origin_isolation()`.
	 * That turns the request into a CORS request, which Surfer's static host does not answer,
	 * so the script fails to load in Gutenberg (the Classic Editor is not affected, because the
	 * buffer only starts on block editor screens). The attribute is added in an output buffer,
	 * after `script_loader_tag`, so it cannot be filtered out.
	 *
	 * WordPress leaves same-origin URLs alone, so we point the script at an endpoint of our own
	 * that redirects to Surfer. A script tag without `crossorigin` follows the cross-origin
	 * redirect as a regular, non-CORS request.
	 *
	 * Browsers cache the redirect (see `redirect_to_guidelines_script()`), so the endpoint URL
	 * carries a hash of the script host: after the Surfer URL (or the filtered host) changes,
	 * the editor requests a new URL instead of following a cached redirect to the previous host.
	 *
	 * Can be dropped once https://core.trac.wordpress.org/ticket/65930 ships.
	 *
	 * @return string
	 */
	public function get_guidelines_script_url() {

		$script_host_url = $this->get_guidelines_script_host_url();

		if ( ! function_exists( 'wp_add_crossorigin_attributes' ) ) {
			return $script_host_url . self::GUIDELINES_SCRIPT_PATH;
		}

		return add_query_arg(
			array(
				'action' => 'surfer_guidelines_script',
				'surfer' => substr( md5( $script_host_url ), 0, 8 ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Returns URL of the host that serves the writing guidelines script, without the script path.
	 *
	 * Used by the script tag and by the redirect endpoint alike, so the filter works on every
	 * WordPress version.
	 *
	 * @return string
	 */
	private function get_guidelines_script_host_url() {

		/**
		 * Filters URL of the host that serves the writing guidelines script, e.g. to load it
		 * from a local build while testing.
		 *
		 * Like `surfer_api_url`, the returned value is not checked against trusted hosts:
		 * this filter is a code-level override, trusted like any other code.
		 *
		 * @param string $surfer_url - URL of Surfer (already checked against trusted hosts), without the script path.
		 */
		return (string) apply_filters( 'surfer_guidelines_script_url', $this->get_surfer_url() );
	}

	/**
	 * Redirects to the writing guidelines script hosted by Surfer.
	 *
	 * @return void
	 */
	public function redirect_to_guidelines_script() {

		if ( ! $this->should_load_guidelines_script() ) {
			wp_die( '', '', array( 'response' => 404 ) );
		}

		// admin-ajax.php sends no-cache headers, but this redirect is safe to cache: the target
		// is a fixed alias whose content Surfer updates within 1.x, and when the host changes,
		// the endpoint URL changes with it (see `get_guidelines_script_url()`).
		header_remove( 'Expires' );
		header( 'Cache-Control: public, max-age=' . DAY_IN_SECONDS );

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Redirect to Surfer's static host is the whole point of this endpoint.
		wp_redirect( $this->get_guidelines_script_host_url() . self::GUIDELINES_SCRIPT_PATH, 302 );
		exit;
	}

	/**
	 * Returns URL to Surfer Privacy Policy.
	 *
	 * @return string
	 */
	public function get_privacy_policy_url() {
		return $this->surfer_privacy_policy;
	}

	/**
	 * Returns GSC object.
	 *
	 * @return Surfer_GSC
	 */
	public function get_gsc() {
		return $this->gsc;
	}

	/**
	 * Register endpoints in API to make connection with surfer.
	 *
	 * @return void
	 */
	public function register_connection_api_endpoints() {
		register_rest_route(
			'surferseo/v1',
			'/connect/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'surfer_connect_verify' ),
				'permission_callback' => function ( $request ) {
					return true;
				},
				'args'                => array(),
			)
		);

		register_rest_route(
			'surferseo/v1',
			'/disconnect/',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'disconnect_surfer' ),
				'permission_callback' => function ( $request ) {
					return $this->verify_request_permission( $request );
				},
				'args'                => array(),
			)
		);

		register_rest_route(
			'surferseo/v1',
			'/import_post/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'surfer_import_post' ),
				'permission_callback' => function ( $request ) {
					return $this->verify_request_permission( $request );
				},
			)
		);

		register_rest_route(
			'surferseo/v1',
			'/get_posts/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'surfer_return_posts_list' ),
				'permission_callback' => function ( $request ) {
					return $this->verify_request_permission( $request );
				},
				'args'                => array(),
			)
		);

		register_rest_route(
			'surferseo/v1',
			'/list_post_details_options/',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_post_details_options' ),
				'permission_callback' => function ( $request ) {
					return $this->verify_request_permission( $request );
				},
				'args'                => array(),
			)
		);

		register_rest_route(
			'surferseo/v1',
			'/disconnect_draft/',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'disconnect_post_from_draft' ),
				'permission_callback' => function ( $request ) {
					return $this->verify_request_permission( $request );
				},
				'args'                => array(),
			)
		);
	}

	/**
	 * Execute cron tasks.
	 */
	private function run_cron_tasks() {
		if ( ! wp_next_scheduled( 'surfer_gather_available_locations' ) ) {
			wp_schedule_event( time(), 'monthly', 'surfer_gather_available_locations' );
		}
	}

	/**
	 * Get header Authorization
	 *
	 * @return string
	 */
	private function get_authorization_header() {
		$headers = null;

		if ( isset( $_SERVER['Authorization'] ) ) {
			$headers = sanitize_text_field( wp_unslash( $_SERVER['Authorization'] ) );
		} elseif ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			// Nginx or fast CGI.
			$headers = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		} elseif ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$headers = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		} elseif ( function_exists( 'apache_request_headers' ) ) {
			$request_headers = apache_request_headers();
			// Server-side fix for bug in old Android versions (a nice side-effect of this fix means we don't care about capitalization for Authorization).
			$request_headers = array_combine( array_map( 'ucwords', array_keys( $request_headers ) ), array_values( $request_headers ) );
			if ( isset( $request_headers['Authorization'] ) ) {
				$headers = sanitize_text_field( wp_unslash( $request_headers['Authorization'] ) );
			}
		}

		return $headers;
	}

	/**
	 * Get access token from header
	 *
	 * @return null | string
	 */
	private function get_bearer_token() {
		$headers = $this->get_authorization_header();

		// HEADER: Get the access token from the header.
		if ( ! empty( $headers ) ) {
			if ( preg_match( '/Bearer\s(\S+)/', $headers, $matches ) ) {
				return $matches[1];
			}
		}

		return null;
	}

	/**
	 * Import all classes that handle different features.
	 *
	 * @return void
	 */
	private function import_features() {
		$this->content_importer  = new Content_Importer();
		$this->content_exporter  = new Content_Exporter();
		$this->keyword_surfer    = new Keyword_Surfer();
		$this->gsc               = new Surfer_GSC();
		$this->integrations      = new Integrations();
		$this->general_endpoints = new Surfer_General_Endpoints();
		// $this->json_schema       = new Json_Schema();
	}

	/**
	 * Checks permission of user that is trying to use API.
	 *
	 * @param \WP_REST_Request $request - Request object.
	 * @return bool
	 */
	public function verify_request_permission( $request ) {
		$received_token = $this->get_bearer_token();
		$saved_token    = get_option( 'wpsurfer_api_access_key', false );

		return $this->tokens_match( $saved_token, $received_token );
	}

	/**
	 * Compares saved token with received one in constant time.
	 *
	 * @param mixed $saved_token - token stored in WordPress.
	 * @param mixed $received_token - token received in the request.
	 * @return bool - true only when both tokens are non-empty strings and are equal.
	 */
	private function tokens_match( $saved_token, $received_token ) {
		if ( ! is_string( $saved_token ) || '' === $saved_token ) {
			return false;
		}

		if ( ! is_string( $received_token ) || '' === $received_token ) {
			return false;
		}

		return hash_equals( $saved_token, $received_token );
	}

	/**
	 * Returns initial connection URL for AJAX request.
	 *
	 * @return void
	 */
	public function get_ajax_surfer_connect_url() {

		if ( ! surfer_validate_ajax_request() || ! check_ajax_referer( 'surfer-ajax-nonce', '_surfer_nonce', false ) ) {
			echo wp_json_encode( array( 'message' => 'Security check failed.' ) );
			wp_die();
		}

		$response = array(
			'url' => $this->get_surfer_connect_url(),
		);

		echo wp_json_encode( $response );
		wp_die();
	}

	/**
	 * Function returns initial connect URL.
	 *
	 * @return string
	 */
	public function get_surfer_connect_url() {
		$url   = apply_filters( 'surfer_api_base_url', get_site_url() );
		$token = $this->generate_connection_token();

		return $this->surfer_url . '/wordpress/connect?token=' . $token . '&url=' . $url;
	}

	/**
	 * Creates token to make connection with Surfer.
	 *
	 * @return string
	 */
	private function generate_connection_token() {
		$token = wp_generate_uuid4();

		update_option( 'surfer_connection_token', $token, false );

		return $token;
	}

	/**
	 * Function to verify response from Surfer.
	 *
	 * @param \WP_REST_Request $request - Request object.
	 * @return string
	 */
	public function surfer_connect_verify( $request ) {
		$token = false;
		if ( isset( $request['token'] ) ) {
			$token = sanitize_text_field( wp_unslash( $request['token'] ) );
		}

		if ( false !== $token && $this->verify_connection_token( $token ) ) {
			$api_key     = sanitize_text_field( wp_unslash( $request['api_key'] ) );
			$token_saved = update_option( 'wpsurfer_api_access_key', $api_key, false );
			delete_option( 'surfer_connection_token' );

			// Both values are shown in wp-admin, so only plain text may be stored.
			$connection_details = array(
				'organization_name' => isset( $request['organization_name'] ) ? sanitize_text_field( wp_unslash( $request['organization_name'] ) ) : '',
				'via_email'         => isset( $request['via_email'] ) ? sanitize_email( wp_unslash( $request['via_email'] ) ) : '',
			);

			update_option( 'surfer_connection_details', $connection_details, false );

			$response_data = array( 'token_saved' => $token_saved );
			$json_data     = wp_json_encode( $response_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			$json_data = preg_replace( '/^\xEF\xBB\xBF/', '', $json_data );
			$json_data = trim( $json_data, "\xEF\xBB\xBF" );

			$response = new WP_REST_Response();
			$response->set_data( json_decode( $json_data ) );
			$response->header( 'Content-Type', 'application/json; charset=utf-8' );
		} else {
			$response = new WP_REST_Response( array( 'error' => __( 'Token verification failed', 'surferseo' ) ), 403 );
		}

		return $response;
	}

	/**
	 * Verify if provided token is the same generated token.
	 *
	 * @param string $token - Token.
	 * @return bool
	 */
	private function verify_connection_token( $token ) {
		$wp_token = get_option( 'surfer_connection_token' );

		return $this->tokens_match( $wp_token, $token );
	}

	/**
	 * Disconnects Surfer from WPSurfer on Surfer request.
	 *
	 * @return WP_REST_Response
	 */
	public function disconnect_surfer() {
		$this->make_disconnection_cleanup();
		$response = new WP_REST_Response();

		return $response;
	}

	/**
	 * Allows to check if connection to Surfer exists.
	 *
	 * @return void
	 */
	public function check_connection_status() {

		if ( ! surfer_validate_ajax_request() || ! check_ajax_referer( 'surfer-ajax-nonce', '_surfer_nonce', false ) ) {
			echo wp_json_encode( array( 'message' => 'Security check failed.' ) );
			wp_die();
		}

		$response = array(
			'connection' => false,
		);

		$connection_details = get_option( 'surfer_connection_details', false );

		if ( false !== $connection_details ) {
			$response['connection'] = true;
			$response['details']    = $connection_details;
		}

		echo wp_json_encode( $response );
		wp_die();
	}

	/**
	 * Function to disconnect Surfer and inform Surfer about that.
	 *
	 * @return void
	 */
	public function disconnect_surfer_from_wp() {

		if ( ! surfer_validate_ajax_request() || ! check_ajax_referer( 'surfer-ajax-nonce', '_surfer_nonce', false ) ) {
			echo wp_json_encode( array( 'message' => 'Security check failed.' ) );
			wp_die();
		}

		list(
			'code'     => $code,
			'response' => $response,
		) = Surfer()->get_surfer()->make_surfer_request( '/disconnect', array() );

		$this->make_disconnection_cleanup();

		echo esc_html( $response );
		wp_die();
	}

	/**
	 * Function that clears all options during disconnection.
	 *
	 * @return void
	 */
	private function make_disconnection_cleanup() {
		delete_option( 'wpsurfer_api_access_key' );
		delete_option( 'surfer_connection_details' );
	}

	/**
	 * Creates parsed post based on content from Surfer.
	 *
	 * @param \WP_REST_Request $request - request object.
	 * @return WP_REST_Response
	 */
	public function surfer_import_post( $request ) {
		$args    = array();
		$content = $request->get_param( 'content' );

		if ( empty( $content ) || '' === $content || strlen( $content ) < 1 ) {
			return new WP_REST_Response(
				array(
					'error' => __( 'Cannot add post with empty content.', 'surferseo' ),
				),
				422
			);
		}

		// Checked before the import raises memory and time limits for itself.
		$content_limit = surfer_get_import_limits()['content_bytes'];

		if ( is_string( $content ) && strlen( $content ) > $content_limit ) {
			return new WP_REST_Response(
				array(
					'error'       => __( 'Content is too large to import.', 'surferseo' ),
					'limit_bytes' => $content_limit,
				),
				413
			);
		}

		$metadata = $request->get_param( 'metadata' );

		// Optional params.
		$args['post_id']          = $request->get_param( 'post_id' );
		$args['post_title']       = $metadata['postTitle'] ?? '';
		$args['post_author']      = $metadata['postAuthor']['value'] ?? '';
		$args['post_date']        = $metadata['publicationDate'] ?? '';
		$args['post_category']    = $metadata['postCategory'] ?? array();
		$args['post_tags']        = $metadata['postTags'] ?? array();
		$args['tags_input']       = $request->get_param( 'tags_input' );
		$args['post_status']      = $metadata['postStatus']['value'] ?? '';
		$args['post_type']        = $metadata['postType']['value'] ?? '';
		$args['post_name']        = $request->get_param( 'url' );
		$args['meta_title']       = $metadata['postMetaTitle'] ?? '';
		$args['meta_description'] = $metadata['postMetaDescription'] ?? '';
		$args['draft_id']         = $request->get_param( 'draft_id' );
		$args['permalink_hash']   = $request->get_param( 'permalink_hash' );
		$args['keywords']         = $request->get_param( 'keywords' );
		$args['location']         = $request->get_param( 'location' );

		$custom_fields_payload = $request->get_param( 'custom_fields' );
		if ( empty( $custom_fields_payload ) && isset( $metadata['customFields'] ) ) {
			$custom_fields_payload = $metadata['customFields'];
		}
		$args['custom_fields'] = $this->normalize_custom_fields_for_import( $custom_fields_payload );

		$modification_date = gmdate( 'Y-m-d' );
		if ( isset( $args['post_id'] ) ) {
			$modification_date = get_the_modified_time( 'Y-m-d', $args['post_id'] );
		}

		$post_id = $this->content_importer->save_data_into_database( $content, $args );

		if ( ! is_wp_error( $post_id ) ) {
			return new WP_REST_Response(
				array(
					'post_id'       => $post_id,
					'edit_post_url' => $this->get_edit_post_link( $post_id, 'notdisplay' ),
					'post_url'      => get_permalink( $post_id ),
					'post_status'   => get_post_status( $post_id ),
					'modified_at'   => $modification_date,
					'url'           => apply_filters( 'surfer_api_base_url', get_site_url() ),
				)
			);
		} else {
			return new WP_REST_Response(
				array(
					'error'            => __( 'There was an error on post adding', 'surferseo' ),
					'wp_error_message' => $post_id->get_error_message(),
				),
				$post_id->get_error_code()
			);
		}
	}

	/**
	 * Returns post edit link in wp-admin, without checking permission.
	 *
	 * @param int    $post_id - ID of the post.
	 * @param string $context - how to display ampersand char.
	 * @return string
	 */
	private function get_edit_post_link( $post_id, $context = 'display' ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		if ( 'revision' === $post->post_type ) {
			$action = '';
		} elseif ( 'display' === $context ) {
			$action = '&amp;action=edit';
		} else {
			$action = '&action=edit';
		}

		$post_type_object = get_post_type_object( $post->post_type );
		if ( ! $post_type_object ) {
			return;
		}

		if ( $post_type_object->_edit_link ) {
			$link = admin_url( sprintf( $post_type_object->_edit_link . $action, $post->ID ) );
		} else {
			$link = '';
		}

		return $link;
	}

	/**
	 * Returns list of all posts. Version for WPSurfer >=1.2.0
	 *
	 * @param \WP_REST_Request $request - request object.
	 * @return array
	 */
	public function surfer_return_posts_list( $request ) {
		$posts_page    = $request->get_param( 'postsPage' );
		$posts_status  = $request->get_param( 'postsStatus' );
		$posts_keyword = $request->get_param( 'postsKeyword' );

		if ( 'all' === $posts_status || ! isset( $posts_status ) ) {
			$posts_status = array( 'publish', 'pending', 'draft', 'future', 'private' );
		} else {
			$posts_status = array( $posts_status );
		}

		$posts      = array();
		$post_types = apply_filters( 'surfer_allowed_post_types', surfer_return_supported_post_types() );

		$query_args = array(
			'post_status' => $posts_status,
			'page'        => 5,
			'paged'       => max( $posts_page, 1 ),
			'post_type'   => $post_types,
		);

		if ( $posts_keyword ) {
			$query_args['search_title'] = $posts_keyword;
		}

		add_filter( 'posts_where', array( $this, 'search_by_post_title' ), 10, 2 );
		$query = new \WP_Query( $query_args );
		remove_filter( 'posts_where', array( $this, 'search_by_post_title' ), 10 );

		if ( $query->have_posts() ) {
			while ( $query->have_posts() ) {
				$query->the_post();
				$post = get_post();
				$user = get_user_by( 'ID', $post->post_author );

				$author = array(
					'id'           => 0,
					'user_login'   => __( 'Anonymous', 'surferseo' ),
					'display_name' => __( 'Anonymous', 'surferseo' ),
				);

				if ( $user ) {
					$author = array(
						'id'           => $user->ID,
						'user_login'   => $user->user_login,
						'display_name' => $user->display_name,
					);
				}

				$posts[] = array(
					'id'               => $post->ID,
					'title'            => $post->post_title,
					'status'           => $post->post_status,
					'created_at'       => $post->post_date,
					'modified_at'      => $post->post_modified,
					'post_type'        => $post->post_type,
					'url'              => get_permalink( $post ),
					'edit_url'         => $this->get_edit_post_link( $post->ID, 'notdisplay' ),
					'author'           => $author,
					'categories'       => $this->convert_categories_to_surfer_select( $post->ID ),
					'tags'             => $this->convert_tags_to_surfer_select( $post->ID ),
					'meta_title'       => $this->get_post_meta_title( $post->ID ),
					'meta_description' => $this->get_post_meta_description( $post->ID ),
					'custom_fields'    => $this->get_post_custom_fields_for_export( $post->ID, $post->post_type ),
				);
			}
		}

		$count_posts          = new \stdClass();
		$count_posts->publish = $this->count_posts_for_query( $query_args, 'publish' );
		$count_posts->pending = $this->count_posts_for_query( $query_args, 'pending' );
		$count_posts->draft   = $this->count_posts_for_query( $query_args, 'draft' );
		$count_posts->future  = $this->count_posts_for_query( $query_args, 'future' );
		$count_posts->all     = $count_posts->publish + $count_posts->pending + $count_posts->draft + $count_posts->future;

		$result = array(
			'posts'  => $posts,
			'counts' => $count_posts,
		);

		return $result;
	}

	/**
	 * Search by post title.
	 * This function is used in WP_Query.
	 *
	 * @param string $where - where clause.
	 * @param object $wp_query - WP_Query object.
	 * @return string
	 */
	public function search_by_post_title( $where, $wp_query ) {
		global $wpdb;

		$search_term = $wp_query->get( 'search_title' );
		if ( $search_term ) {
			$where .= ' AND ' . $wpdb->posts . '.post_title LIKE \'%' . esc_sql( $wpdb->esc_like( $search_term ) ) . '%\'';
		}
		return $where;
	}

	/**
	 * Get categories from post, and transfer them into values for select in Surfer.
	 *
	 * @param int $post_id - ID of the post.
	 * @return array
	 */
	private function convert_categories_to_surfer_select( $post_id ) {

		$post_categories = wp_get_post_categories( $post_id );
		$cats            = array();

		foreach ( $post_categories as $c ) {
			$cat    = get_category( $c );
			$cats[] = array(
				'value' => $cat->term_id,
				'label' => $cat->name,
			);
		}

		return $cats;
	}

	/**
	 * Get tags from post, and transfer them into values for select in Surfer.
	 *
	 * @param int $post_id - ID of the post.
	 * @return array
	 */
	private function convert_tags_to_surfer_select( $post_id ) {

		$post_tags = wp_get_post_tags( $post_id );
		$tags      = array();

		foreach ( $post_tags as $t ) {
			$tag    = get_tag( $t );
			$tags[] = array(
				'value' => $tag->term_id,
				'label' => $tag->name,
			);
		}

		return $tags;
	}

	/**
	 * Return ACF custom fields for post export in format name => value.
	 *
	 * @param int    $post_id - post ID.
	 * @param string $post_type - post type.
	 * @return array
	 */
	private function get_post_custom_fields_for_export( $post_id, $post_type = '' ) {
		$fields = $this->surfer_return_acf_fields( $post_type );
		if ( empty( $fields ) ) {
			return array();
		}

		$custom_fields = array();
		foreach ( $fields as $field ) {
			if ( empty( $field['name'] ) || empty( $field['key'] ) ) {
				continue;
			}

			$value = null;
			if ( function_exists( 'get_field' ) ) {
				$value = get_field( $field['key'], $post_id, false );
			}

			if ( null === $value ) {
				$value = get_post_meta( $post_id, $field['name'], true );
			}

			$custom_fields[ $field['name'] ] = $value;
		}

		return $custom_fields;
	}

	/**
	 * Get post meta title.
	 *
	 * @param int $post_id - ID of the post.
	 * @return string
	 */
	public function get_post_meta_title( $post_id ) {

		$chosen_seo_plugin = Surfer()->get_surfer_settings()->get_option( 'content-importer', 'default_seo_plugin', '' );

		if ( '' !== $chosen_seo_plugin ) {
			switch ( $chosen_seo_plugin ) {
				case 'yoast':
					return get_post_meta( $post_id, '_yoast_wpseo_title', true );
				case 'rank_math':
					return get_post_meta( $post_id, 'rank_math_title', true );
				case 'aioseo':
					return get_post_meta( $post_id, '_aioseo_title', true );
				case 'surfer':
					return get_post_meta( $post_id, '_surferseo_title', true );
			}
		}

		// No SEO plugin active: the importer keeps meta in Surfer's own keys.
		if ( 'surfer' === surfer_detect_active_seo_plugin() ) {
			return get_post_meta( $post_id, '_surferseo_title', true );
		}

		if ( surfer_check_if_plugins_is_active( 'wordpress-seo/wp-seo.php' ) ) {
			$title = get_post_meta( $post_id, '_yoast_wpseo_title', true );
			if ( ! empty( $title ) ) {
				return $title;
			}
		}

		if ( surfer_check_if_plugins_is_active( 'seo-by-rank-math/rank-math.php' ) ) {
			$title = get_post_meta( $post_id, 'rank_math_title', true );
			if ( ! empty( $title ) ) {
				return $title;
			}
		}

		if ( surfer_check_if_plugins_is_active( 'all-in-one-seo-pack/all_in_one_seo_pack.php' ) ) {
			$title = get_post_meta( $post_id, '_aioseo_title', true );
			if ( ! empty( $title ) ) {
				return $title;
			}
		}

		return '';
	}

	/**
	 * Get post meta description.
	 *
	 * @param int $post_id - ID of the post.
	 * @return string
	 */
	public function get_post_meta_description( $post_id ) {

		$chosen_seo_plugin = Surfer()->get_surfer_settings()->get_option( 'content-importer', 'default_seo_plugin', '' );

		if ( ! empty( $chosen_seo_plugin ) ) {
			switch ( $chosen_seo_plugin ) {
				case 'yoast':
					return get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
				case 'rank_math':
					return get_post_meta( $post_id, 'rank_math_description', true );
				case 'aioseo':
					return get_post_meta( $post_id, '_aioseo_description', true );
				case 'surfer':
					return get_post_meta( $post_id, '_surferseo_description', true );
			}
		}

		// No SEO plugin active: the importer keeps meta in Surfer's own keys.
		if ( 'surfer' === surfer_detect_active_seo_plugin() ) {
			return get_post_meta( $post_id, '_surferseo_description', true );
		}

		if ( surfer_check_if_plugins_is_active( 'wordpress-seo/wp-seo.php' ) ) {
			$description = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
			if ( ! empty( $description ) ) {
				return $description;
			}
		}

		if ( surfer_check_if_plugins_is_active( 'seo-by-rank-math/rank-math.php' ) ) {
			$description = get_post_meta( $post_id, 'rank_math_description', true );
			if ( ! empty( $description ) ) {
				return $description;
			}
		}

		if ( surfer_check_if_plugins_is_active( 'all-in-one-seo-pack/all_in_one_seo_pack.php' ) ) {
			$description = get_post_meta( $post_id, '_aioseo_description', true );
			if ( ! empty( $description ) ) {
				return $description;
			}
		}

		return '';
	}

	/**
	 * Count posts for query in post lis.
	 *
	 * @param array  $params - query params.
	 * @param string $post_status - post status.
	 */
	private function count_posts_for_query( $params, $post_status ) {
		$args = array(
			'posts_per_page' => 1,
			'post_type'      => $params['post_type'],
			'post_status'    => $post_status,
			'fields'         => 'ids',
		);

		if ( isset( $params['s'] ) ) {
			$args['s'] = $params['s'];
		}

		$query = new \WP_Query( $args );
		$count = $query->found_posts;

		return $count;
	}

	/**
	 * Returns list of post details options.
	 *
	 * @param \WP_REST_Request $request - request object.
	 * @return array
	 */
	public function list_post_details_options( $request ) {
		$post_type = $request->get_param( 'post_type' );
		if ( empty( $post_type ) ) {
			$post_type = $request->get_param( 'postType' );
		}

		$post_id = (int) $request->get_param( 'post_id' );
		if ( $post_id <= 0 ) {
			$post_id = (int) $request->get_param( 'postId' );
		}

		return array(
			'post_types'      => surfer_return_supported_post_types( true ),
			'post_categories' => $this->surfer_return_categories(),
			'post_tags'       => $this->surfer_return_tags(),
			'post_authors'    => $this->surfer_return_users_list(),
			'custom_fields'   => $this->surfer_return_acf_field_groups_schema( $post_type, $post_id ),
		);
	}

	/**
	 * Returns ACF field groups schema matching the API response expected by Surfer.
	 *
	 * @param string $post_type - post type slug.
	 * @param int    $post_id - post ID.
	 * @return array
	 */
	private function surfer_return_acf_field_groups_schema( $post_type = '', $post_id = 0 ) {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}

		$args = array();
		if ( $post_id > 0 ) {
			$args['post_id'] = $post_id;
		}

		if ( ! empty( $post_type ) ) {
			$args['post_type'] = $post_type;
		}

		$field_groups = ! empty( $args ) ? acf_get_field_groups( $args ) : acf_get_field_groups();
		$schema       = array();

		if ( empty( $field_groups ) ) {
			return $schema;
		}

		foreach ( $field_groups as $group ) {
			if ( empty( $group['key'] ) ) {
				continue;
			}

			$group_key            = $group['key'];
			$schema[ $group_key ] = array(
				'label'  => isset( $group['title'] ) ? $group['title'] : null,
				'name'   => isset( $group['name'] ) ? $group['name'] : null,
				'fields' => array(),
			);

			$fields = acf_get_fields( $group_key );
			if ( ! is_array( $fields ) ) {
				continue;
			}

			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				$field_name                                    = isset( $field['name'] ) ? $field['name'] : '';
				$schema[ $group_key ]['fields'][ $field_name ] = $field;
			}
		}

		return $schema;
	}

	/**
	 * Returns list of ACF fields for selected post type.
	 *
	 * @param string $post_type - post type slug.
	 * @return array
	 */
	private function surfer_return_acf_fields( $post_type = '' ) {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}

		$field_groups = array();
		if ( ! empty( $post_type ) ) {
			$field_groups = acf_get_field_groups( array( 'post_type' => $post_type ) );
		}

		if ( empty( $field_groups ) ) {
			$field_groups = acf_get_field_groups();
		}

		$fields = array();

		foreach ( $field_groups as $group ) {
			if ( ! isset( $group['key'] ) ) {
				continue;
			}

			$group_fields = acf_get_fields( $group['key'] );
			if ( ! is_array( $group_fields ) ) {
				continue;
			}

			$this->flatten_acf_fields( $group_fields, $fields );
		}

		$formatted_fields = array();
		foreach ( $fields as $field ) {
			$formatted_fields[] = $this->format_acf_field_for_api( $field );
		}

		return $formatted_fields;
	}

	/**
	 * Flatten nested ACF field structures (e.g. repeater/group).
	 *
	 * @param array $fields - source fields.
	 * @param array $result - accumulated flat fields.
	 * @return void
	 */
	private function flatten_acf_fields( $fields, &$result ) {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) || empty( $field['key'] ) ) {
				continue;
			}

			$result[ $field['key'] ] = $field;

			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$this->flatten_acf_fields( $field['sub_fields'], $result );
			}
		}
	}

	/**
	 * Prepare ACF field data for API response.
	 *
	 * @param array $field - ACF field.
	 * @return array
	 */
	private function format_acf_field_for_api( $field ) {
		$default_value = '';
		if ( isset( $field['default_value'] ) ) {
			$default_value = $field['default_value'];
		}

		return array(
			'key'           => $field['key'],
			'label'         => isset( $field['label'] ) ? $field['label'] : '',
			'name'          => $field['name'],
			'type'          => isset( $field['type'] ) ? $field['type'] : '',
			'required'      => ! empty( $field['required'] ),
			'instructions'  => isset( $field['instructions'] ) ? $field['instructions'] : '',
			'default_value' => $default_value,
			'options'       => $this->extract_acf_field_options( $field ),
		);
	}

	/**
	 * Return field options needed to build custom field form in Surfer.
	 *
	 * @param array $field - ACF field config.
	 * @return array
	 */
	private function extract_acf_field_options( $field ) {
		$option_keys = array(
			'choices',
			'allow_null',
			'multiple',
			'ui',
			'ajax',
			'placeholder',
			'return_format',
			'min',
			'max',
			'step',
			'prepend',
			'append',
			'taxonomy',
			'field_type',
			'post_type',
			'layout',
			'button_label',
			'min_length',
			'max_length',
			'rows',
			'new_lines',
			'maxlength',
		);

		$options = array();
		foreach ( $option_keys as $option_key ) {
			if ( isset( $field[ $option_key ] ) ) {
				$options[ $option_key ] = $field[ $option_key ];
			}
		}

		return $options;
	}

	/**
	 * Normalize custom fields payload from request.
	 * Custom field payloads are keyed by ACF field keys.
	 *
	 * @param mixed $fields - custom fields payload.
	 * @return array
	 */
	private function normalize_custom_fields_for_import( $fields ) {
		if ( is_object( $fields ) ) {
			$fields = get_object_vars( $fields );
		}

		if ( ! is_array( $fields ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $fields as $key => $value ) {
			if ( is_array( $value ) && array_key_exists( 'value', $value ) && isset( $value['key'] ) ) {
				if ( is_string( $value['key'] ) && '' !== $value['key'] ) {
					$normalized[ $value['key'] ] = $this->normalize_custom_field_value( $value['value'] );
				}
				continue;
			}

			if ( is_object( $value ) ) {
				$value_as_array = get_object_vars( $value );
				if ( array_key_exists( 'value', $value_as_array ) && isset( $value_as_array['key'] ) ) {
					if ( is_string( $value_as_array['key'] ) && '' !== $value_as_array['key'] ) {
						$normalized[ $value_as_array['key'] ] = $this->normalize_custom_field_value( $value_as_array['value'] );
					}
					continue;
				}
			}

			if ( is_string( $key ) ) {
				$normalized[ $key ] = $this->normalize_custom_field_value( $value );
			}
		}

		return $normalized;
	}

	/**
	 * Normalize custom field value recursively.
	 *
	 * @param mixed $value - custom field value.
	 * @return mixed
	 */
	private function normalize_custom_field_value( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $index => $nested_value ) {
				$value[ $index ] = $this->normalize_custom_field_value( $nested_value );
			}
		}

		return $value;
	}

	/**
	 * Returns list of all users
	 *
	 * @return array
	 */
	public function surfer_return_users_list() {
		$users = array();

		$all_users = get_users(
			array(
				'number'   => 50,
				'role__in' => array( 'administrator', 'editor', 'author' ),
			)
		);

		if ( $all_users ) {
			foreach ( $all_users as $user ) {
				$users[] = array(
					'value' => $user->ID,
					'label' => $user->display_name,
				);
			}
		}

		return $users;
	}

	/**
	 * Returns list of all categories
	 *
	 * @return array
	 */
	public function surfer_return_categories() {
		$args = array(
			'hide_empty' => false,
			'orderby'    => 'count',
			'order'      => 'DESC',
			'number'     => 50,
		);

		$categories = get_categories( $args );

		$categories = array_map(
			function ( $category ) {
				return array(
					'value' => $category->term_id,
					'label' => $category->name,
				);
			},
			$categories
		);

		return $categories;
	}

	/**
	 * Returns list of all tags
	 *
	 * @return array
	 */
	public function surfer_return_tags() {
		$args = array(
			'taxonomy'   => 'post_tag',
			'hide_empty' => false,
			'orderby'    => 'count',
			'order'      => 'DESC',
			'number'     => 50,
		);

		$tags = get_tags( $args );

		$tags = array_map(
			function ( $tag ) {
				return array(
					'value' => $tag->term_id,
					'label' => $tag->name,
				);
			},
			$tags
		);

		return $tags;
	}

	/**
	 * Returns list of supported post types.
	 *
	 * @param \WP_REST_Request $request - request object.
	 * @return array
	 */
	public function surfer_return_post_types( $request ) {
		$post_types = surfer_return_supported_post_types();

		$response = new WP_REST_Response( array( 'post_types' => $post_types ) );
		$response->set_status( 200 );

		return $response;
	}

	/**
	 * Returns details of the connection, or false if connection is not made.
	 *
	 * @return array|false
	 */
	public function wp_connection_details() {
		return get_option( 'surfer_connection_details', false );
	}

	/**
	 * Checks if page is meeting requirements to connect with Surfer.
	 *
	 * @return bool
	 */
	public function wp_ready_to_connect() {
		$wp_version = get_bloginfo( 'version' );

		if ( version_compare( $wp_version, '5.7', '<' ) ) {
			return false;
		}

		if ( ! is_ssl() ) {
			return false;
		}

		if ( '' === get_option( 'permalink_structure' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Return requirements array
	 *
	 * @return array
	 */
	public function wp_ready_to_connect_errors() {
		$wp_version = get_bloginfo( 'version' );

		$permalinks = true;
		if ( '' === get_option( 'permalink_structure' ) ) {
			$permalinks = false;
		}

		return array(
			'version'    => array(
				/* translators: %s - version of the WordPress */
				'msg'   => sprintf( __( 'WordPress version 5.7 or newer. Your version: %s', 'surferseo' ), $wp_version ),
				'valid' => version_compare( $wp_version, '5.7', '>=' ),
			),
			'ssl'        => array(
				'msg'   => __( 'SSL should be enabled.', 'surferseo' ),
				'valid' => is_ssl(),
			),
			'permalinks' => array(
				'msg'   => __( 'Permalinks should be active', 'surferseo' ),
				'valid' => $permalinks,
			),
		);
	}

	/**
	 * Gets current locations from Surfer API.
	 */
	public function surfer_gather_available_locations() {
		$response  = wp_remote_get( 'https://app.surferseo.com/api/v1/locations' );
		$locations = wp_remote_retrieve_body( $response );
		if ( '' !== $locations ) { // wp_remote_retrieve_body returns empty string if response is not valid json.
			update_option( 'surfer_available_locations', $locations );
		}
	}


	/**
	 * Returns available locations based on Surfer API.
	 *
	 * @return array
	 */
	public function surfer_locations() {
		$locations = get_option( 'surfer_available_locations', array() );

		if ( ! is_array( $locations ) || empty( $locations ) ) {
			$this->surfer_gather_available_locations();
			$locations = get_option( 'surfer_available_locations', array() );
		}

		return $locations;
	}

	/**
	 * Returns hardcoded available locations.
	 *
	 * API returns over 1500 records, and most of them are not used in Surfer.
	 *
	 * @return string
	 */
	public function surfer_hardcoded_location() {
		return 'Argentina;Australia;Adelaide;Brisbane;Canberra;Melbourne;Perth;Sydney;Austria;Graz;Vienna;Azerbaijan;Barbados;Belarus;Belgium;Belgium - NL;Brazil;Brasilia;São Bernardo do Campo;Bulgaria;Canada - EN;Calgary - EN;Halifax - EN;Montreal - EN;Ottawa - EN;Red Deer - EN;Toronto - EN;Victoria - EN;Canada - FR;Calgary - FR;Halifax - FR;Montreal - FR;Ottawa - FR;Red Deer - FR;Toronto - FR;Victoria - FR;Chile;China;Colombia;Croatia;Cyprus - GR;Cyprus - TR;Czech Republic;Denmark;Dominican Republic;Ecuador;Egypt;Estonia;Finland;France;Abondance;Annecy;Biot;Cluses;Douvaine;Evian-les-Bains;Morzine;Paris;Taninges;Thonon-les-Bains;Germany;Aachen;Augsburg;Berlin;Bielefeld;Bochum;Bonn;Braunschweig;Bremen;Dortmund;Dresden;Duisburg;Düsseldorf;Essen;Frankfurt am Main;Gelsenkirchen;Hamburg;Hannover;Karlsruhe;Kiel;Köln;Leipzig;Mannheim;München;Münster;Nürnberg;Stuttgart;Wiesbaden;Wuppertal;Greece;Guatemala;Honduras;Hong Kong;Hungary;India;Delhi;Mumbai;India - EN;Delhi - EN;Mumbai - EN;Indonesia;Ireland;Israel;Italy;Bolzano - DE;Rome;Japan;Kazakhstan;Kenya;Latvia;Lithuania;Malaysia;Malaysia - EN;Mexico;Morocco;Netherlands;New Zealand;Auckland;Christchurch;Wellington;Nigeria;Norway;Pakistan;Pakistan - EN;Peru;Philippines;Philippines - EN;Poland;Białystok;Bielsko-Biała;Bieruń;Bydgoszcz;Częstochowa;Gdańsk;Gorlice;Gorzów Wielkopolski;Jasło;Katowice;Kielce;Kraków;Lublin;Nowy Sącz;Poznań;Płock;Rzeszów;Szczecin;Warszawa;Wrocław;Łódź;Portugal;Lisbon;Porto;Puerto Rico;Qatar;Romania;Russia;Chelyabinsk;Jekaterynburg;Kazan;Krasnoyarsk;Moscow;Nizhny Novgorod;Novosibirsk;Omsk;Perm;Rostov-on-Don;Saint Petersburg;Samara;Ufa;Volgograd;Voronezh;Saudi Arabia;Serbia;Singapore;Slovakia;Slovenia;South Africa;Johannesburg;Polokwane;Pretoria;South Africa - EN;Johannesburg - EN;Polokwane - EN;Pretoria - EN;South Korea;Spain;Sudan;Sweden;Switzerland - DE;Bern - DE;Geneva - DE;Zurich - DE;Switzerland - FR;Bern - FR;Geneva - FR;Zurich - FR;Taiwan;Thailand;Thailand - EN;Turkey;Ukraine;United Arab Emirates;Abu Dhabi;Dubai;United Kingdom;Aberdeen;Belfast;Birmingham;Bolton;Bournemouth;Bradford;Brighton;Bristol;Cardiff;Corby;Coventry;Derby;Edinburgh;Exeter;Glasgow;Ipswich;Kingston Upon Hull;Leeds;Leicester;Liverpool;London;Luton;Manchester;Milton Keynes;Newcastle Upon Tyne;Northampton;Nottingham;Plymouth;Portsmouth;Reading;Sheffield;Southampton;Stoke-on-Trent;Stratford-upon-Avon;Wimbledon;Wolverhampton;United States;Abilene, TX;Aiken, SC;Almaden, CA;Aptos, CA;Arlington Heights, IL;Arlington, TX;Atlanta;Auburn, WA;Augusta, GA;Austin, TX;Baltimore;Baton Rouge, LA;Beaumont, TX;Beaverton, ORE;Bellevue, WA;Belmar, NJ;Ben Lomond, CA;Bergen County, NJ;Bonita Springs, FL;Bonny Doon, CA;Boston;Boulder Creek, CA;Burlingame, CA;Byron Center, MI;Camas, WA;Canton, MA;Capitola, CA;Cedar Springs, MI;Charlotte, NC;Chattanooga, TN;Chicago;Cincinnati;Clermont, FL;Cleveland;College Station, TX;Colorado Springs;Columbus, MS;Corpus Christi, TX;Corvallis, ORE;Croydon, PA;Dallas;Danbury, CT;Davenport, CA;Davenport, FL;Del Monte Forest, CA;Denver, CO;Des Moines, IA;Detroit;East Brunswick, NJ;Elmhurst, IL;Eugene, ORE;Everett, WA;Fairfield, CT;Farmington Hills, MI;Felton, CA;Fenton, MI;Flint, MI;Flowery Branch, GA;Fort Mill, SC;Fort Myers, FL;Fort Worth;Freedom, CA;Fresno, CA;Gilmer, TX;Grand Rapids, MI;Greenville, SC;Greenwich, CT;Gresham, ORE;Half Moon Bay, CA;Hartford, CT;Hawaii;Hinsdale, IL;Hollister, CA;Houston, TX;Huntsville, AL;Indianapolis;Jacksonville, FL;Jersey City, NJ;Jupiter, FL;Kansas City;Keego Harbor, MI;Kent, WA;Kirkland, WA;La Selva Beach, CA;Lake Elsinore, CA;Las Vegas, NV;Leawood, KS;Leesburg, FL;Live Oak, CA;Livingston, TX;Long Island;Longview, TX;Longview, WA;Los Angeles;Los Gatos, CA;Louisville, KY;Lubbock, TX;Manassas, VA;Mansfield, NJ;McKinney, TX;Medford, ORE;Melbourne, FL;Memphis;Menifee, CA;Miami;Michigan City;Milwaukee;Minneapolis;Modesto, CA;Monterey, CA;Moss Landing, CA;Mt Hermon, CA;Murrieta, CA;Naples, FL;Nashville, TN;New Canaan, CT;New Jersey;New York;Newark, NJ;Oklahoma City;Olympia, WA;Orlando, FL;Overland Park, KS;Palm Beach Gardens, FL;Paramus, NJ;Philadelphia;Phoenix;Pittsburgh;Ponte Vedra Beach, FL;Portland, ORE;Prescott, AZ;Renton, WA;Rio Del Mar, CA;Roanoke, VA;Roseville, CA;Royal Oak, MI;Sacramento;Salem, ORE;Salinas, CA;Salt Lake City;San Antonio, TX;San Diego;San Francisco;Santa Barbara;Santa Clara, CA;Santa Cruz, CA;Saratoga, CA;Scotts Valley, CA;Seattle, WA;Shreveport;Soquel, CA;Spartanburg, SC;Spring Hill, FL;St. Johns County, FL;St. Louis, MO;St. Petersburg, FL;Stamford, CT;Tacoma, WA;Tampa, FL;Temecula, CA;Topeka, KS;Trenton, NJ;Vacaville, CA;Vancouver, WA;Wall Township, NJ;Washington;Watsonville, CA;Wayne, PA;Westport, CT;Windermere, FL;Winter Garden, FL;Vietnam;Vietnam - EN';
	}

	/**
	 * Returns array with a response from Surfer API.
	 *
	 * @param string $endpoint - endpoint to Surfer API.
	 * @param array  $params - params to send.
	 * @param string $method - method to send. (Optional, default: POST).
	 */
	public function make_surfer_request( $endpoint, $params, $method = 'POST' ) {
		$token   = get_option( 'wpsurfer_api_access_key', false );
		$api_url = Surfer()->get_surfer()->get_api_url() . $endpoint;

		if ( false === $token ) {
			return array( 'message' => __( 'You need to connect your page to Surfer first.', 'surferseo' ) );
		}

		$workspace_id = isset( $params['workspace_id'] ) ? $params['workspace_id'] : null;

		$args = array(
			'method'  => $method,
			'headers' => $this->get_surfer_api_headers( $workspace_id ),
			'body'    => wp_json_encode( $params ),
		);

		if ( 'GET' === $method ) {
			unset( $args['body'] );
		}

		$result = wp_remote_request( $api_url, $args );
		$code   = wp_remote_retrieve_response_code( $result );

		if ( 200 !== $code && 201 !== $code ) {
			$response = $this->handle_surfer_errors( $code, $result );

			// With a few workspaces, no playground and none selected, Surfer API answers 422.
			if ( 422 === $code && SURFER_NO_WORKSPACE_ID === $args['headers']['workspace-id'] ) {
				$response['workspace_required'] = true;
				$response['message']            = __( 'Select a workspace in Surfer to continue.', 'surferseo' );
			}
		} else {
			$response = json_decode( wp_remote_retrieve_body( $result ), true );
		}

		return array(
			'code'     => $code,
			'response' => $response,
		);
	}

	/**
	 * Returns headers for requests to Surfer API.
	 *
	 * `workspace-id` is always sent. cURL drops headers with an empty value,
	 * so a missing workspace is sent as `SURFER_NO_WORKSPACE_ID`.
	 *
	 * @param mixed $workspace_id - workspace ID, empty when there is none.
	 * @return array
	 */
	public function get_surfer_api_headers( $workspace_id = null ) {
		$workspace_id = is_scalar( $workspace_id ) ? sanitize_text_field( (string) $workspace_id ) : '';

		return array(
			'Content-Type' => 'application/json',
			'api-key'      => get_option( 'wpsurfer_api_access_key', false ),
			'workspace-id' => '' !== $workspace_id ? $workspace_id : SURFER_NO_WORKSPACE_ID,
		);
	}

	/**
	 * Handle Surfer API errors.
	 *
	 * @param int   $code - error code.
	 * @param array $result - result from Surfer API.
	 * @return array
	 */
	private function handle_surfer_errors( $code, $result ) {
		$error_message = wp_remote_retrieve_body( $result );
		$response      = $code;

		if ( 401 === $code ) {
			$response = array( 'message' => __( '401: Authorization process failed.', 'surferseo' ) );
		}

		if ( 404 === $code ) {
			$response = array( 'message' => __( '404: Endpoint do not exists. Please reach our support.', 'surferseo' ) );
		}

		if ( 422 === $code ) {
			/* translators: %s - error message */
			$response = array( 'message' => sprintf( __( '422: Request failed with message: %s', 'surferseo' ), $error_message ) );
		}

		if ( 500 === $code ) {
			$response = array( 'message' => __( '500: Unknown error. Please reach our support', 'surferseo' ) );
		}

		return $response;
	}

	/**
	 * Checks if Surfer is connected to WordPress site.
	 *
	 * @return bool
	 */
	public function is_surfer_connected() {
		$connected          = false;
		$connection_details = Surferseo::get_instance()->get_surfer()->wp_connection_details();
		if ( is_array( $connection_details ) && false !== $connection_details ) {
			$connected = true;
		}

		return $connected;
	}

	/**
	 * Checks if the writing guidelines script from Surfer should be loaded in post editors.
	 *
	 * The script is served by Surfer, not shipped with the plugin, and runs with the privileges
	 * of the logged in user. So it is loaded only when the site is connected with Surfer, and
	 * can be turned off in settings (`disable_writing_guidelines`) or with a filter.
	 *
	 * @return bool
	 */
	public function should_load_guidelines_script() {

		$disabled = '1' === (string) Surfer()->get_surfer_settings()->get_option( 'content-importer', 'disable_writing_guidelines', false );

		/**
		 * Filters if the writing guidelines script from Surfer is loaded in post editors.
		 *
		 * Without the script Writing Guidelines are not shown - a connected post links to Surfer instead.
		 *
		 * @param bool $load - true when the site is connected and the script is not disabled in settings.
		 */
		return (bool) apply_filters( 'surfer_load_guidelines_script', $this->is_surfer_connected() && ! $disabled );
	}

	/**
	 * Enqueue sidebar script.
	 *
	 * Post editors get the writing guidelines script and a nonce that opens editor actions only.
	 * Other pages (Performance Report) get no script from Surfer and the administrator nonce.
	 *
	 * @param bool $in_post_editor - true when the app is loaded in a post editor.
	 */
	public function enqueue_surfer_react_apps( $in_post_editor = true ) {

		$base_url   = Surfer()->get_baseurl();
		$surfer_url = Surfer()->get_surfer()->get_surfer_url();

		$react_deps = array(
			'wp-plugins',
			'wp-edit-post',
			'wp-element',
			'wp-components',
			'wp-data',
			'wp-dom-ready',
			'wp-tinymce',
		);

		if ( $in_post_editor && $this->should_load_guidelines_script() ) {
			wp_register_script( 'surfer-guidelines-debug', $base_url . '/assets/js/surfer-guidelines-debug.js', array(), SURFER_VERSION, false );
			wp_register_script( 'surfer-guidelines', $this->get_guidelines_script_url(), array( 'surfer-guidelines-debug' ), SURFER_VERSION, false );

			wp_localize_script(
				'surfer-guidelines-debug',
				'wpsurfer_guidelines_debug',
				array(
					'surfer_url' => $surfer_url,
				)
			);

			$react_deps[] = 'surfer-guidelines';
		}

		// Ensure the JSX runtime is present when the bundle uses the automatic JSX transform.
		// These handles exist in newer WordPress versions; add them only if registered.
		if ( wp_script_is( 'react-jsx-runtime', 'registered' ) ) {
			$react_deps[] = 'react-jsx-runtime';
		}
		if ( wp_script_is( 'react-jsx-dev-runtime', 'registered' ) ) {
			$react_deps[] = 'react-jsx-dev-runtime';
		}

		wp_enqueue_script(
			'surfer-general',
			$base_url . '/assets/js/surfer-general.js',
			$react_deps,
			SURFER_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		$connection_details = get_option( 'surfer_connection_details', false );

		wp_localize_script(
			'surfer-general',
			'wpsurfer',
			array(
				// General usage.
				'ajaxurl'                => admin_url( 'admin-ajax.php' ),
				'wp_admin_url'           => admin_url( 'index.php' ),
				'baseurl'                => Surfer()->get_baseurl(),
				// Surfer general usage.
				'wp_language'            => strtolower( $this->get_language_code() ),
				'learnmore_url'          => 'https://docs.surferseo.com/en/collections/3548643-wpsurfer',
				'surferurl'              => $surfer_url,
				'organization_name'      => ( isset( $connection_details ) && isset( $connection_details['organization_name'] ) ) ? $connection_details['organization_name'] : '',
				// Notifications.
				'emails_enabled'         => Surfer()->get_surfer()->get_gsc()->performance_report_email_notification_enabled(),
				'enable_emails_url'      => Surfer()->get_surfer()->get_gsc()->get_enable_email_performance_report_url(),
				// Surfer post details.
				'default_draft_id'       => get_post_meta( get_the_ID(), 'surfer_draft_id', true ),
				'default_permalink_hash' => get_post_meta( get_the_ID(), 'surfer_permalink_hash', true ),
				'post_is_scraped'        => get_post_meta( get_the_ID(), 'surfer_scrape_ready', true ),
				'default_post_keywords'  => get_post_meta( get_the_ID(), 'surfer_keywords', true ),
				'default_post_location'  => get_post_meta( get_the_ID(), 'surfer_location', true ),
				// Security.
				'surfer_ajax_nonce'      => wp_create_nonce( $in_post_editor ? SURFER_EDITOR_NONCE_ACTION : 'surfer-ajax-nonce' ),
				'can_use_content_sync'   => surfer_current_user_can_use_content_sync(),
				// Integrations.
				'disable_elementor'      => Surfer()->get_surfer_settings()->get_option( 'content-importer', 'disable_elementor', false ),
			)
		);
	}

	/**
	 * Returns language code for current WordPress
	 *
	 * @return string
	 */
	private function get_language_code() {
		$locale = explode( '_', get_locale() );
		if ( isset( $locale[1] ) ) {
			return strtoupper( $locale[1] );
		}

		return 'EN';
	}

	/**
	 * Disconnects post from Surfer draft
	 *
	 * @param \WP_REST_Request $request - request object.
	 * @return WP_REST_Response
	 */
	public function disconnect_post_from_draft( $request ) {

		$post_id = $request->get_param( 'wp_post_id' );

		if ( ! $post_id || null === get_post( $post_id ) ) {
			return new WP_REST_Response(
				array(
					'error' => __( 'Cannot add post with empty content.', 'surferseo' ),
				),
				422
			);
		}

		$this->disconnect_post_and_draft( $post_id );

		return new WP_REST_Response(
			array(
				'post_id' => $post_id,
			)
		);
	}

	/**
	 * Removes all meta data related to Surfer from post.
	 *
	 * @param int $post_id - ID of the post.
	 */
	private function disconnect_post_and_draft( $post_id ) {

		delete_post_meta( $post_id, 'surfer_draft_id' );
		delete_post_meta( $post_id, 'surfer_scrape_ready' );
		delete_post_meta( $post_id, 'surfer_permalink_hash' );
		delete_post_meta( $post_id, 'surfer_last_post_update' );
		delete_post_meta( $post_id, 'surfer_last_post_update_direction' );
		delete_post_meta( $post_id, 'surfer_keywords' );
		delete_post_meta( $post_id, 'surfer_location' );
	}
}
