<?php
/**
 * General REST API Routes for CampaignBridge Admin Operations.
 *
 * Provides REST API endpoints for posts and post types management
 * with rate limiting and security features.
 *
 * @package CampaignBridge
 * @since 0.1.0
 */

declare(strict_types=1);

namespace CampaignBridge\REST;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use CampaignBridge\REST\Helpers\Response_Formatter;
use CampaignBridge\REST\Helpers\Input_Validator;
use CampaignBridge\Admin\REST\Form_Rest_Controller;
use CampaignBridge\Repository\Provider_Connection_Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

// phpcs:disable WordPress.Files.FileName, WordPress.Classes.ClassFileName
/**
 * REST API routes for CampaignBridge admin operations.
 */
class Routes extends Abstract_Rest_Controller {
	/**
	 * Endpoint paths
	 */
	private const ENDPOINT_POSTS         = '/posts';
	private const ENDPOINT_POST_TYPES    = '/post-types';
	private const ENDPOINT_DECRYPT_FIELD = '/decrypt-field';
	private const ENDPOINT_ENCRYPT_FIELD = '/encrypt-field';

	/**
	 * Per-user requests per window for credential reveal and encryption.
	 */
	private const DECRYPT_LIMIT = 10;
	private const ENCRYPT_LIMIT = 20;

	/**
	 * Server-owned encrypted credential fields that may be edited/revealed.
	 *
	 * The browser supplies only the field identifier. Reveal resolves the stored
	 * ciphertext from the provider repository so caller-supplied ciphertext can
	 * never cross credential/context boundaries.
	 *
	 * @var array<string, array{provider: string, context: string}>
	 */
	private const ENCRYPTED_FIELD_CONTRACTS = array(
		'mailchimp_api_key' => array(
			'provider' => 'mailchimp',
			'context'  => 'api_key',
		),
	);

	/**
	 * Form REST controller instance.
	 *
	 * @var Form_Rest_Controller
	 */
	private static Form_Rest_Controller $form_controller;

	/**
	 * Compiled preview routes instance.
	 *
	 * @var Preview_Routes
	 */
	private static Preview_Routes $preview_routes;

	/**
	 * Canonical campaign lifecycle routes instance.
	 *
	 * @var Campaign_Routes
	 */
	private static Campaign_Routes $campaign_routes;

	/**
	 * Provider capability and discovery routes instance.
	 *
	 * @var Provider_Discovery_Routes
	 */
	private static Provider_Discovery_Routes $provider_discovery_routes;

	/**
	 * Initialize shared state.
	 *
	 * @return void
	 */
	public static function init(): void {
		self::$preview_routes  = new Preview_Routes();
		self::$form_controller = new Form_Rest_Controller();
		self::$campaign_routes = new Campaign_Routes();

		self::$provider_discovery_routes = new Provider_Discovery_Routes();

		// Register AJAX handlers.
		\add_action( 'wp_ajax_campaignbridge_evaluate_conditions', array( self::$form_controller, 'handle_ajax_evaluate_conditions' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public static function register() {
		// Idempotent per server instance, not per process: a replacement server
		// (tests, long-running workers) must receive the routes again. The weak
		// reference neither keeps a discarded server alive nor matches a new
		// server that reuses its object ID.
		static $registered_on = null;

		$server = \rest_get_server();
		if ( $registered_on instanceof \WeakReference && $registered_on->get() === $server ) {
			return;
		}
		$registered_on = \WeakReference::create( $server );

		self::register_posts_route();
		self::register_post_types_route();

		// Register encrypted field routes.
		self::register_encrypted_field_routes();

		( new Brand_Kit_Routes() )->register();

		// Register compiled preview routes.
		self::$preview_routes->register();

		self::$campaign_routes->register();
		( new Campaign_History_Routes() )->register();
		( new Campaign_Report_Routes() )->register();
		( new Campaign_Snapshot_Routes() )->register();
		( new Onboarding_Routes() )->register();
		( new Support_Bundle_Routes() )->register();

		self::$provider_discovery_routes->register();
		( new Provider_Webhook_Routes() )->register();
	}

	/**
	 * Register the posts endpoint.
	 *
	 * @return void
	 */
	private static function register_posts_route(): void {
		\register_rest_route(
			Rest_Constants::API_NAMESPACE,
			self::ENDPOINT_POSTS,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'r_posts' ),
				'permission_callback' => array( __CLASS__, 'can_select_content' ),
				'args'                => array(
					'post_type'   => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => array( __CLASS__, 'sanitize_post_type' ),
						'validate_callback' => array( __CLASS__, 'validate_post_type' ),
					),
					'maxWords'    => array(
						'type'              => 'integer',
						'required'          => false,
						'default'           => Rest_Constants::DEFAULT_EXCERPT_MAX_WORDS,
						'sanitize_callback' => array( __CLASS__, 'sanitize_max_words' ),
						'validate_callback' => array( __CLASS__, 'validate_max_words' ),
					),
					'page'        => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => 1000000,
					),
					'search'      => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 200,
					),
					'selected_id' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
				),
			)
		);
	}

	/**
	 * Register the post types endpoint.
	 *
	 * @return void
	 */
	private static function register_post_types_route(): void {
		\register_rest_route(
			Rest_Constants::API_NAMESPACE,
			self::ENDPOINT_POST_TYPES,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'r_post_types' ),
				'permission_callback' => array( __CLASS__, 'can_select_content' ),
			)
		);
	}

	/** Allow template authors and plugin managers to list public email sources. */
	public static function can_select_content(): bool {
		return self::can_edit_templates() || self::can_manage();
	}

	/**
	 * Register the encrypted field endpoints.
	 *
	 * @return void
	 */
	private static function register_encrypted_field_routes(): void {
		// Decrypt field endpoint.
		\register_rest_route(
			Rest_Constants::API_NAMESPACE,
			self::ENDPOINT_DECRYPT_FIELD,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'r_decrypt_field' ),
				'permission_callback' => array( __CLASS__, 'can_manage_connections' ),
				'args'                => array(
					'field_id' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( __CLASS__, 'validate_encrypted_field_id' ),
					),
				),
			)
		);

		// Encrypt field endpoint.
		\register_rest_route(
			Rest_Constants::API_NAMESPACE,
			self::ENDPOINT_ENCRYPT_FIELD,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'r_encrypt_field' ),
				'permission_callback' => array( __CLASS__, 'can_manage_connections' ),
				'args'                => array(
					'field_id'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( __CLASS__, 'validate_encrypted_field_id' ),
					),
					'new_value' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( __CLASS__, 'validate_field_value' ),
					),
				),
			)
		);
	}

	/**
	 * GET /posts endpoint.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $req Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function r_posts(
		WP_REST_Request $req
	): \WP_REST_Response|\WP_Error {
		// Rate limiting check.
		$rate_limit = Rate_Limiter::check_rate_limit( 'posts' );
		if ( is_wp_error( $rate_limit ) ) {
			return $rate_limit;
		}

		// Validate and get post type.
		$raw_post_type = $req->get_param( 'post_type' );
		$post_type     = $raw_post_type ? $raw_post_type : Rest_Constants::DEFAULT_POST_TYPE;

		$validated_post_type = Input_Validator::validate_post_type_secure( $post_type );
		if ( is_wp_error( $validated_post_type ) ) {
			return $validated_post_type;
		}
		$post_type = $validated_post_type;

		// Check if post type is allowed.
		$allowed_check = Input_Validator::validate_post_type_allowed( $post_type );
		if ( is_wp_error( $allowed_check ) ) {
			return $allowed_check;
		}

		// maxWords is sanitized and validated by the REST schema (see register_posts_route).
		$max_words = (int) $req->get_param( 'maxWords' );

		// Get and format posts.
		$page     = (int) $req->get_param( 'page' );
		$search   = (string) $req->get_param( 'search' );
		$post_ids = get_posts( self::get_posts_query_args( $post_type, $page, $search ) );
		// Since we use 'fields' => 'ids' in query args, all values should be integers.

		/**
		 * Post IDs from the query.
		 *
		 * @var array<int> $post_ids
		 */
		$has_more     = count( $post_ids ) > Rest_Constants::POSTS_PER_PAGE;
		$int_post_ids = array_map( 'intval', array_slice( $post_ids, 0, Rest_Constants::POSTS_PER_PAGE ) );
		$selected_id  = (int) $req->get_param( 'selected_id' );
		if ( 0 < $selected_id && ! in_array( $selected_id, $int_post_ids, true ) && get_post_type( $selected_id ) === $post_type ) {
			// The formatter applies the same public-content policy to the current selection.
			array_unshift( $int_post_ids, $selected_id );
		}
		$items = Response_Formatter::format_posts_response( $int_post_ids, $max_words );

		return self::ensure_response(
			array(
				'items'    => $items,
				'has_more' => $has_more,
			)
		);
	}

	/**
	 * Get query arguments for posts endpoint.
	 *
	 * @param string $post_type Post type to query.
	 * @param int    $page      One-based page number.
	 * @param string $search    Optional search terms.
	 * @return array<string, mixed> Query arguments array.
	 */
	private static function get_posts_query_args( string $post_type, int $page, string $search ): array {
		return array(
			'post_type'              => $post_type,
			'posts_per_page'         => Rest_Constants::POSTS_PER_PAGE + 1,
			'offset'                 => ( $page - 1 ) * Rest_Constants::POSTS_PER_PAGE,
			's'                      => $search,
			'post_status'            => 'publish',
			'has_password'           => false,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'ignore_sticky_posts'    => true,
		);
	}

	/**
	 * GET /post-types endpoint: allowed public post types, excluding attachments.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function r_post_types() {
		// Rate limiting check.
		$rate_limit = Rate_Limiter::check_rate_limit( 'post_types' );
		if ( is_wp_error( $rate_limit ) ) {
			return $rate_limit;
		}

		$objs = array_intersect_key(
			\CampaignBridge\Core\Post_Source_Policy::available_types(),
			array_flip( \CampaignBridge\Core\Post_Source_Policy::allowed_types() )
		);

		// Format response.
		$items = array();
		foreach ( $objs as $obj ) {
			$archive_url = get_post_type_archive_link( $obj->name );
			$items[]     = array(
				'id'          => (string) $obj->name,
				'label'       => esc_html( (string) $obj->labels->singular_name ),
				'archive_url' => is_string( $archive_url ) ? esc_url_raw( $archive_url ) : null,
			);
		}

		usort( $items, fn( $a, $b ) => strcasecmp( (string) $a['label'], (string) $b['label'] ) );

		return self::ensure_response( array( 'items' => $items ) );
	}

	/**
	 * POST /decrypt-field endpoint.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The REST request.
	 * @return \WP_REST_Response|\WP_Error Response or error.
	 */
	public static function r_decrypt_field( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// Verify nonce for CSRF protection.
		$nonce = $request->get_param( '_wpnonce' );
		if ( ! \wp_verify_nonce( $nonce, 'campaignbridge_encrypted_fields' ) ) {
			\CampaignBridge\Core\Error_Handler::error( 'Invalid nonce in decrypt request' );
			return new WP_Error( 'invalid_nonce', 'Security validation failed', array( 'status' => 403 ) );
		}

		// Credential reveal is bounded per user (10 per minute) and the claim is atomic.
		$limited = Rate_Limiter::check_rate_limit_authenticated( 'decrypt_field', Rest_Constants::CACHE_KEY_PREFIX_GENERAL, self::DECRYPT_LIMIT, Rest_Constants::RATE_LIMIT_WINDOW );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$field_id = (string) $request->get_param( 'field_id' );
		if ( ! self::validate_encrypted_field_id( $field_id ) ) {
			return new WP_Error( 'invalid_encrypted_field', 'Encrypted field is not available.', array( 'status' => 400 ) );
		}

		$encrypted_value = self::resolve_encrypted_field_value( $field_id );
		if ( is_wp_error( $encrypted_value ) ) {
			return $encrypted_value;
		}

		try {
			$context   = self::ENCRYPTED_FIELD_CONTRACTS[ $field_id ]['context'];
			$decrypted = \CampaignBridge\Core\Encryption::decrypt_for_context( $encrypted_value, $context );
			\CampaignBridge\Core\Error_Handler::info(
				'Provider credential revealed',
				array(
					'field'   => $field_id,
					'user_id' => get_current_user_id(),
				)
			);

			return self::ensure_response(
				array(
					'success' => true,
					'data'    => array( 'decrypted' => self::sanitize_decrypted_value( $decrypted ) ),
				)
			);
		} catch ( \RuntimeException $e ) {
			\CampaignBridge\Core\Error_Handler::error(
				'Failed to decrypt field value via REST API',
				array( 'error' => $e->getMessage() )
			);
			// Sanitize error message for production - don't expose internal details.
			$error_message = WP_DEBUG ? $e->getMessage() : 'Unable to process the encrypted data';
			return new WP_Error( 'decryption_failed', $error_message, array( 'status' => 400 ) );
		}
	}

	/**
	 * Resolve the stored ciphertext for a server-owned encrypted field.
	 *
	 * @param string $field_id Registered encrypted field identifier.
	 * @return string|WP_Error Stored ciphertext or an error when unavailable.
	 */
	private static function resolve_encrypted_field_value( string $field_id ): string|WP_Error {
		$contract = self::ENCRYPTED_FIELD_CONTRACTS[ $field_id ] ?? null;
		if ( ! is_array( $contract ) ) {
			return new WP_Error( 'invalid_encrypted_field', 'Encrypted field is not available.', array( 'status' => 400 ) );
		}

		$connection = ( new Provider_Connection_Repository() )->get( $contract['provider'] );
		if ( null === $connection ) {
			return new WP_Error( 'encrypted_field_unavailable', 'Encrypted field is not configured.', array( 'status' => 404 ) );
		}

		$encrypted_value = $connection->api_key();
		if ( ! \CampaignBridge\Core\Encryption::is_encrypted_value( $encrypted_value ) ) {
			return new WP_Error( 'encrypted_field_unavailable', 'Stored encrypted field is unavailable.', array( 'status' => 409 ) );
		}

		return $encrypted_value;
	}

	/**
	 * Sanitize decrypted value for safe JSON transmission.
	 *
	 * @param string $value The decrypted value.
	 * @return string The sanitized value.
	 */
	private static function sanitize_decrypted_value( string $value ): string {
		// Remove null bytes and other control characters that can break JSON.
		$value = str_replace( "\x00", '', $value );

		// Ensure the value is valid UTF-8.
		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			$value = mb_convert_encoding( $value, 'UTF-8', 'UTF-8' );
		}

		// Additional safety: limit length and remove potentially problematic characters.
		$value = substr( $value, 0, 10000 ); // Reasonable limit for field values.

		return $value;
	}

	/**
	 * POST /encrypt-field endpoint.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The REST request.
	 * @return \WP_REST_Response|\WP_Error Response or error.
	 */
	public static function r_encrypt_field( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// Verify nonce for CSRF protection.
		$nonce = $request->get_param( '_wpnonce' );
		if ( ! \wp_verify_nonce( $nonce, 'campaignbridge_encrypted_fields' ) ) {
			\CampaignBridge\Core\Error_Handler::error( 'Invalid nonce in encrypt request' );
			return new WP_Error( 'invalid_nonce', 'Security validation failed', array( 'status' => 403 ) );
		}

		// Bounded per user (20 per minute); the claim is atomic.
		$limited = Rate_Limiter::check_rate_limit_authenticated( 'encrypt_field', Rest_Constants::CACHE_KEY_PREFIX_GENERAL, self::ENCRYPT_LIMIT, Rest_Constants::RATE_LIMIT_WINDOW );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$field_id = (string) $request->get_param( 'field_id' );
		if ( ! self::validate_encrypted_field_id( $field_id ) ) {
			return new WP_Error( 'invalid_encrypted_field', 'Encrypted field is not available.', array( 'status' => 400 ) );
		}

		// Already sanitized by the route schema.
		$new_value = (string) $request->get_param( 'new_value' );
		if ( '' === $new_value ) {
			return new WP_Error( 'invalid_encrypted_value', 'A value is required.', array( 'status' => 400 ) );
		}

		try {
			return self::ensure_response(
				array(
					'success' => true,
					'data'    => array(
						'encrypted' => \CampaignBridge\Core\Encryption::encrypt( $new_value ),
						'masked'    => self::mask_value( $new_value ),
					),
				)
			);
		} catch ( \RuntimeException $e ) {
			\CampaignBridge\Core\Error_Handler::error(
				'Failed to encrypt field value via REST API',
				array( 'error' => $e->getMessage() )
			);
			// Sanitize error message for production - don't expose internal details.
			$error_message = WP_DEBUG ? $e->getMessage() : 'Unable to process the data for encryption';
			return new WP_Error( 'encryption_failed', $error_message, array( 'status' => 400 ) );
		}
	}

	/**
	 * Sanitize the maxWords parameter.
	 *
	 * Clamps the value to [1, EXCERPT_PREVIEW_MAX_WORDS] so the preview is
	 * always bounded. The REST framework guarantees an integer here because
	 * the schema declares 'type' => 'integer'.
	 *
	 * @param int $value Raw integer value from the request.
	 * @return int Clamped word cap.
	 */
	public static function sanitize_max_words( int $value ): int {
		return min( max( 1, $value ), Rest_Constants::EXCERPT_PREVIEW_MAX_WORDS );
	}

	/**
	 * Validate the maxWords parameter.
	 *
	 * Accepts any positive integer; the upper bound is enforced by the
	 * sanitize callback. This exists so the schema can reject non-integer
	 * values with a clear 400 response.
	 *
	 * @param int $value Raw integer value from the request.
	 * @return bool True if the value is a positive integer.
	 */
	public static function validate_max_words( int $value ): bool {
		return 1 <= $value;
	}

	/**
	 * Validate a browser-supplied encrypted field identifier.
	 *
	 * Only fields with a server-owned storage/context contract may use the
	 * encrypted-field REST endpoints.
	 *
	 * @param string $field_id Field identifier.
	 * @return bool True when the field is explicitly registered.
	 */
	public static function validate_encrypted_field_id( string $field_id ): bool {
		return isset( self::ENCRYPTED_FIELD_CONTRACTS[ $field_id ] );
	}

	/**
	 * Bound a credential value before it is encrypted.
	 *
	 * The value is only ever encrypted and validated against the provider's
	 * key format before storage; it is never rendered as HTML.
	 *
	 * @param string $value The value to validate.
	 * @return bool True if valid.
	 */
	public static function validate_field_value( string $value ): bool {
		return strlen( $value ) <= 1000;
	}

	/**
	 * Mask a value for display (show last 4 characters).
	 *
	 * @param string $value The value to mask.
	 * @return string The masked value.
	 */
	private static function mask_value( string $value ): string {
		if ( empty( $value ) ) {
			return '';
		}

		$length = strlen( $value );

		if ( $length <= 4 ) {
			return str_repeat( '•', $length );
		}

		// For very long values (like encrypted data), limit the mask length to 20 chars + last 4.
		$max_mask_length = 20;
		$visible         = substr( $value, -4 );

		if ( $length > $max_mask_length + 4 ) {
			$masked = str_repeat( '•', $max_mask_length );
		} else {
			$masked = str_repeat( '•', $length - 4 );
		}

		return $masked . $visible;
	}
}
