<?php
/**
 * Email Template Custom Post Type Manager for CampaignBridge.
 *
 * Manages the email template CPT with meta boxes, custom columns,
 * and template organization for email campaign creation.
 *
 * @package CampaignBridge
 * @since 0.1.0
 */

declare(strict_types=1);

namespace CampaignBridge\Post_Types;

use CampaignBridge\Core\Capabilities;
use CampaignBridge\Core\Storage;
use CampaignBridge\Domain\Email\Design_Font_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email Template Custom Post Type Manager
 *
 * Handles registration, capabilities, and management of the email template CPT.
 */
class Post_Type_Email_Template {
	/**
	 * Post type name.
	 *
	 * @var string
	 */
	public const POST_TYPE = 'cb_templates';

	/**
	 * Maximum templates loaded by each database query.
	 */
	private const TEMPLATE_QUERY_BATCH_SIZE = 100;

	/**
	 * Meta field keys are defined in META_FIELD_CONFIG for consistency.
	 * All field definitions, validation rules, and categories are centralized here.
	 * Use self::get_meta_field_keys() to get all available field keys,
	 * or self::get_meta_field_key($name) to get a specific field key by name.
	 * Use self::get_meta_field_config() to get field configuration details.
	 */

	/**
	 * Meta field configuration for registration.
	 * Defines all meta fields with their types, sanitization, and validation.
	 *
	 * Every field declares `revisions` explicitly so no field becomes part of
	 * WordPress revision history by default:
	 *
	 * - `true`: WordPress copies the field onto each revision and restores it
	 *   with the revision's content. This includes historical metadata to
	 *   preserve existing revisions.
	 * - `false`: the field organizes or targets the template rather than
	 *   defining the email. Restoring older content must not silently move a
	 *   template between library categories or change its audience targeting.
	 *
	 * Every field also declares `duplicate` explicitly, independently of
	 * `revisions`. Duplicating a template copies only fields marked `true`: the
	 * reusable email definition. A field without an explicit `true` is never
	 * copied, so new metadata stays out of duplicates until it is classified.
	 *
	 * - `true`: the field is part of the reusable email definition (subject,
	 *   sender, compliance content, link decoration, footer).
	 * - `false`: the field targets or files one template. A copy starts with no
	 *   audience targeting and in the default library category, so duplicating a
	 *   template never duplicates a campaign or silently files the copy.
	 */
	private const META_FIELD_CONFIG = array(
		// String fields.
		'campaignbridge_subject'             => array(
			'type'      => 'string',
			'sanitize'  => 'sanitize_text_field',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_preheader'           => array(
			'type'      => 'string',
			'sanitize'  => 'sanitize_text_field',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_sender_name'         => array(
			'type'      => 'string',
			'sanitize'  => 'sanitize_text_field',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_sender_email'        => array(
			'type'      => 'string',
			'sanitize'  => 'sanitize_email',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_view_online_url'     => array(
			'legacy'    => true,
			'type'      => 'string',
			'sanitize'  => 'esc_url_raw',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_unsubscribe_url'     => array(
			'type'      => 'string',
			'sanitize'  => 'esc_url_raw',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_utm_template'        => array(
			'legacy'    => true,
			'type'      => 'string',
			'sanitize'  => 'sanitize_text_field',
			'revisions' => true,
			'duplicate' => true,
		),
		// Audience targeting belongs to campaigns and providers, not the email.
		'campaignbridge_audience_tags'       => array(
			'legacy'    => true,
			'type'      => 'string',
			'sanitize'  => 'sanitize_text_field',
			'revisions' => false,
			'duplicate' => false,
		),
		'campaignbridge_footer_pattern'      => array(
			'legacy'    => true,
			'type'      => 'string',
			'sanitize'  => 'sanitize_text_field',
			'revisions' => true,
			'duplicate' => true,
		),
		Design_Font_Registry::META_KEY       => array(
			'type'      => 'string',
			'sanitize'  => array( Design_Font_Registry::class, 'sanitize_json' ),
			'revisions' => true,
			'duplicate' => true,
		),

		// Boolean fields.
		'campaignbridge_view_online_enabled' => array(
			'legacy'    => true,
			'type'      => 'boolean',
			'sanitize'  => 'wp_validate_boolean',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_utm_enabled'         => array(
			'legacy'    => true,
			'type'      => 'boolean',
			'sanitize'  => 'wp_validate_boolean',
			'revisions' => true,
			'duplicate' => true,
		),
		'campaignbridge_footer_enabled'      => array(
			'legacy'    => true,
			'type'      => 'boolean',
			'sanitize'  => 'wp_validate_boolean',
			'revisions' => true,
			'duplicate' => true,
		),

		// HTML field.
		'campaignbridge_address_html'        => array(
			'legacy'    => true,
			'type'      => 'string',
			'sanitize'  => 'wp_kses_post',
			'revisions' => true,
			'duplicate' => true,
		),

		// Category field with enum validation. Library organization, like a
		// taxonomy, is neither revisioned nor duplicated.
		'campaignbridge_template_category'   => array(
			'type'         => 'string',
			'sanitize'     => array( __CLASS__, 'sanitize_category_field' ),
			'valid_values' => array( 'general', 'newsletter', 'promotional', 'welcome', 'custom' ),
			'revisions'    => false,
			'duplicate'    => false,
		),
	);

	/**
	 * Initialize the Email Template custom post type.
	 *
	 * Registers the CPT and WordPress hooks.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function init(): void {
		self::register_post_type();
		self::register_meta_fields();

		\add_action( 'add_meta_boxes', array( __CLASS__, 'add_custom_fields_meta_box' ) );
		\add_filter( 'post_updated_messages', array( __CLASS__, 'custom_post_messages' ) );
		\add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'restrict_rest_access' ), 10, 3 );
		\add_filter( 'posts_results', array( __CLASS__, 'exclude_public_templates' ), 10, 2 );
		\add_action( 'wp_after_insert_post', array( __CLASS__, 'seed_sender_defaults' ), 10, 3 );
	}

	/**
	 * Keep templates out of public main queries, including direct post IDs.
	 *
	 * @param array<int, \WP_Post> $posts Matched posts.
	 * @param \WP_Query            $query WordPress query.
	 * @return array<int, \WP_Post>
	 */
	public static function exclude_public_templates( array $posts, \WP_Query $query ): array {
		if ( is_admin() || ! $query->is_main_query() ) {
			return $posts;
		}
		return array_values( array_filter( $posts, static fn( \WP_Post $post ): bool => self::POST_TYPE !== $post->post_type ) );
	}

	/**
	 * Copy sender defaults into new templates once, including native auto-drafts.
	 *
	 * @param int      $post_id New post ID.
	 * @param \WP_Post $post    Inserted post.
	 * @param bool     $update  Whether the post already existed.
	 */
	public static function seed_sender_defaults( int $post_id, \WP_Post $post, bool $update ): void {
		if ( $update || self::POST_TYPE !== $post->post_type ) {
			return;
		}
		Storage::add_post_meta( $post_id, 'campaignbridge_sender_name', (string) Storage::get_option( 'campaignbridge_from_name', '' ), true );
		Storage::add_post_meta( $post_id, 'campaignbridge_sender_email', (string) Storage::get_option( 'campaignbridge_from_email', '' ), true );
	}

	/**
	 * Keep native editor routes private while allowing campaign title lookups.
	 *
	 * @param mixed                $response Previous filter result.
	 * @param array<string, mixed> $handler  Matched REST handler.
	 * @param \WP_REST_Request     $request  Current request.
	 * @return mixed
	 */
	public static function restrict_rest_access( mixed $response, array $handler, \WP_REST_Request $request ): mixed {
		$route = strtolower( $request->get_route() );
		$base  = '/wp/v2/' . self::POST_TYPE;
		if ( ( $base !== $route && ! str_starts_with( $route, $base . '/' ) ) || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) || \current_user_can( Capabilities::EDIT_TEMPLATES ) ) {
			return $response;
		}

		// The campaign UI only needs published template IDs and titles.
		$campaign_caps = array( Capabilities::MANAGE, Capabilities::CREATE_CAMPAIGNS, Capabilities::SEND_CAMPAIGNS, Capabilities::TEST_CAMPAIGNS, Capabilities::VIEW_REPORTS );
		if ( $base === $route && array_filter( $campaign_caps, 'current_user_can' ) ) {
			$request->set_param( 'context', 'view' );
			$request->set_param( 'status', array( 'publish' ) );
			$request->set_param( '_fields', 'id,title' );
			$request->set_param( 'search_columns', array( 'post_title' ) );
			return $response;
		}

		return new \WP_Error( 'campaignbridge_template_access_denied', __( 'You do not have permission to access email templates.', 'campaignbridge' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Get post type labels.
	 *
	 * @return array<string, string> Post type labels array.
	 */
	private static function get_post_type_labels(): array {
		return array(
			'name'                  => _x( 'Email Templates', 'Post type general name', 'campaignbridge' ),
			'singular_name'         => _x( 'Email Template', 'Post type singular name', 'campaignbridge' ),
			'menu_name'             => _x( 'Email Templates', 'Admin Menu text', 'campaignbridge' ),
			'name_admin_bar'        => _x( 'Email Template', 'Add New on Toolbar', 'campaignbridge' ),
			'add_new'               => __( 'Add New', 'campaignbridge' ),
			'add_new_item'          => __( 'Add New Email Template', 'campaignbridge' ),
			'new_item'              => __( 'New Email Template', 'campaignbridge' ),
			'edit_item'             => __( 'Edit Email Template', 'campaignbridge' ),
			'view_item'             => __( 'View Email Template', 'campaignbridge' ),
			'all_items'             => __( 'All Email Templates', 'campaignbridge' ),
			'search_items'          => __( 'Search Email Templates', 'campaignbridge' ),
			'parent_item_colon'     => __( 'Parent Email Templates:', 'campaignbridge' ),
			'not_found'             => __( 'No email templates found.', 'campaignbridge' ),
			'not_found_in_trash'    => __( 'No email templates found in Trash.', 'campaignbridge' ),
			'featured_image'        => _x( 'Template Cover Image', 'Overrides the "Featured Image" phrase for this post type.', 'campaignbridge' ),
			'set_featured_image'    => _x( 'Set template cover image', 'Overrides the "Set featured image" phrase for this post type.', 'campaignbridge' ),
			'remove_featured_image' => _x( 'Remove template cover image', 'Overrides the "Remove featured image" phrase for this post type.', 'campaignbridge' ),
			'use_featured_image'    => _x( 'Use as template cover image', 'Overrides the "Use as featured image" phrase for this post type.', 'campaignbridge' ),
			'archives'              => _x( 'Email template archives', 'The post type archive label used in nav menus.', 'campaignbridge' ),
			'insert_into_item'      => _x( 'Insert into email template', 'Overrides the "Insert into post" phrase (used when inserting media into a post).', 'campaignbridge' ),
			'uploaded_to_this_item' => _x( 'Uploaded to this email template', 'Overrides the "Uploaded to this post" phrase (used when viewing media attached to a post).', 'campaignbridge' ),
			'filter_items_list'     => _x( 'Filter email templates list', 'Screen reader text for the filter links.', 'campaignbridge' ),
			'items_list_navigation' => _x( 'Email templates list navigation', 'Screen reader text for the pagination.', 'campaignbridge' ),
			'items_list'            => _x( 'Email templates list', 'Screen reader text for the items list.', 'campaignbridge' ),
		);
	}

	/**
	 * Register the custom post type.
	 *
	 * @return void
	 */
	public static function register_post_type(): void {
		$labels = self::get_post_type_labels();
		$args   = self::get_post_type_args( $labels );

		\register_post_type( self::POST_TYPE, $args );
	}

	/**
	 * Add custom fields meta box to the post editor.
	 *
	 * @return void
	 */
	public static function add_custom_fields_meta_box(): void {
		// Enable the built-in custom fields meta box.
		\add_post_type_support( self::POST_TYPE, 'custom-fields' );

		// Force show custom fields meta box in block editor.
		\add_filter(
			'get_user_option_meta-box-hidden_' . self::POST_TYPE,
			function ( $hidden ) {
				if ( ! is_array( $hidden ) ) {
					$hidden = array();
				}
				// Remove 'postcustom' from hidden meta boxes to ensure it shows.
				return array_filter(
					$hidden,
					function ( $box ) {
						return 'postcustom' !== $box;
					}
				);
			},
			999
		);

		// Ensure custom fields appear in the meta box order.
		\add_filter(
			'get_user_option_meta-box-order_' . self::POST_TYPE,
			function ( $order ) {
				if ( ! $order ) {
					$order = array(
						'normal'   => 'postcustom,slugdiv,postimagediv',
						'side'     => 'submitdiv,formatdiv,categorydiv,tagsdiv-campaignbridge_category',
						'advanced' => 'postexcerpt,trackbacksdiv,commentstatusdiv,commentsdiv,authordiv,revisionsdiv',
					);
				}
				return $order;
			}
		);
	}

	/**
	 * Register meta fields for the email template post type.
	 *
	 * @return void
	 */
	public static function register_meta_fields(): void {
		foreach ( self::META_FIELD_CONFIG as $field_key => $config ) {
			$sanitize_callback = $config['sanitize'];

			register_post_meta(
				self::POST_TYPE,
				$field_key,
				array(
					'show_in_rest'      => true,
					'description'       => ! empty( $config['legacy'] ) ? __( 'Historical template metadata retained for compatibility. This field does not affect compiled emails or delivery.', 'campaignbridge' ) : '',
					'single'            => true,
					'type'              => $config['type'],
					'sanitize_callback' => $sanitize_callback,
					'auth_callback'     => function () {
						return \current_user_can( Capabilities::EDIT_TEMPLATES );
					},
					'revisions_enabled' => $config['revisions'],
				)
			);
		}
	}

	/**
	 * Sanitize category field value.
	 *
	 * Used as sanitize callback for 'campaignbridge_template_category' meta field.
	 * It must stay public: register_meta() only attaches callbacks WordPress can
	 * call, and silently skips a private method.
	 *
	 * @param mixed $value The field value to sanitize.
	 * @return string The sanitized value.
	 */
	public static function sanitize_category_field( mixed $value ): string {
		$category_config = self::get_meta_field_config( 'campaignbridge_template_category' );
		$valid_values    = $category_config['valid_values'] ?? array();
		return in_array( $value, $valid_values, true ) ? $value : 'general';
	}

	/**
	 * Get post type arguments.
	 *
	 * @param array<string, string> $labels Post type labels.
	 * @return array<string, mixed> Post type arguments array.
	 */
	private static function get_post_type_args( array $labels ): array {
		return array(
			'labels'              => $labels,
			'public'              => false,
			'publicly_queryable'  => false,
			'show_ui'             => true,
			'show_in_menu'        => 'campaignbridge',
			'show_in_admin_bar'   => false,
			'show_in_nav_menus'   => false,
			'show_in_rest'        => true,
			'can_export'          => true,
			'has_archive'         => false,
			'exclude_from_search' => true,
			'capability_type'     => 'post',
			'map_meta_cap'        => true,
			'capabilities'        => array(
				'edit_posts'             => Capabilities::EDIT_TEMPLATES,
				'edit_others_posts'      => Capabilities::EDIT_TEMPLATES,
				'publish_posts'          => Capabilities::EDIT_TEMPLATES,
				'edit_published_posts'   => Capabilities::EDIT_TEMPLATES,
				'edit_private_posts'     => Capabilities::EDIT_TEMPLATES,
				'delete_posts'           => Capabilities::EDIT_TEMPLATES,
				'delete_others_posts'    => Capabilities::EDIT_TEMPLATES,
				'delete_published_posts' => Capabilities::EDIT_TEMPLATES,
				'delete_private_posts'   => Capabilities::EDIT_TEMPLATES,
				'create_posts'           => Capabilities::EDIT_TEMPLATES,
				'read_private_posts'     => Capabilities::EDIT_TEMPLATES,
			),
			'hierarchical'        => false,
			'menu_position'       => 30,
			'menu_icon'           => 'dashicons-email-alt',
			'supports'            => array(
				'title',
				'editor',
				'thumbnail',
				'excerpt',
				'custom-fields',
				'revisions',
			),
			'template'            => array(
				array(
					'campaignbridge/container',
					array(
						'lock' => array(
							'move'   => false,
							'remove' => true,
						),
					),
				),
			),
			'rewrite'             => false,
			'query_var'           => false,
		);
	}

		/**
		 * Customize post update messages.
		 *
		 * @param array<string, mixed> $messages The existing messages.
		 * @return array<string, mixed> The updated messages array.
		 */
	public static function custom_post_messages( array $messages ): array {
		$post      = get_post();
		$post_type = get_post_type( $post );

		if ( ! $post || self::POST_TYPE !== $post_type ) {
			return $messages;
		}

		// Sanitize revision parameter for safe use in messages.
		$revision_id = isset( $_GET['revision'] ) ? absint( wp_unslash( $_GET['revision'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$messages[ self::POST_TYPE ] = array(
			0  => '', // Unused. Messages start at index 1.
			1  => __( 'Email template updated.', 'campaignbridge' ),
			2  => __( 'Email template updated.', 'campaignbridge' ),
			3  => __( 'Email template deleted.', 'campaignbridge' ),
			4  => __( 'Email template updated.', 'campaignbridge' ),
			5  => $revision_id ? sprintf(
				// translators: %s is the revision date.
				__( 'Email template restored to revision from %s', 'campaignbridge' ),
				wp_post_revision_title( $revision_id, false )
			) : false,
			6  => __( 'Email template published.', 'campaignbridge' ),
			7  => __( 'Email template saved.', 'campaignbridge' ),
			8  => __( 'Email template submitted.', 'campaignbridge' ),
			9  => sprintf(
				// translators: %1$s is the scheduled date and time.
				__( 'Email template scheduled for: <strong>%1$s</strong>.', 'campaignbridge' ),
				date_i18n(
					// translators: Date format for scheduled post (e.g., "Jan 15, 2024 @ 14:30").
					__( 'M j, Y @ G:i', 'campaignbridge' ),
					strtotime( $post->post_date )
				)
			),
			10 => __( 'Email template draft updated.', 'campaignbridge' ),
		);

		return $messages;
	}

		/**
		 * Get all email templates.
		 *
		 * @return array<int, \WP_Post> Array of template posts.
		 */
	public static function get_templates(): array {
		return self::query_templates();
	}

		/**
		 * Get templates by category.
		 *
		 * @param string $category The template category.
		 * @return array<int, \WP_Post> Array of template posts.
		 */
	public static function get_templates_by_category( string $category ): array {
		return self::query_templates(
			array(
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Category is stored as registered post meta until a dedicated taxonomy migration is introduced.
					array(
						'key'   => 'campaignbridge_template_category',
						'value' => $category,
					),
				),
			)
		);
	}

	/**
	 * Load all matching templates through bounded database queries.
	 *
	 * The public template methods retain their existing return contract while
	 * avoiding the unbounded query prohibited by WordPress VIP.
	 *
	 * @param array<string, mixed> $query_args Additional query arguments.
	 * @return array<int, \WP_Post> Matching templates.
	 */
	private static function query_templates( array $query_args = array() ): array {
		$templates = array();
		$page      = 1;

		do {
			$batch = get_posts(
				wp_parse_args(
					$query_args,
					array(
						'post_type'              => self::POST_TYPE,
						'post_status'            => 'publish',
						'posts_per_page'         => self::TEMPLATE_QUERY_BATCH_SIZE,
						'paged'                  => $page,
						'orderby'                => 'title',
						'order'                  => 'ASC',
						'no_found_rows'          => true,
						'ignore_sticky_posts'    => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
					)
				)
			);

			$batch_size = count( $batch );
			foreach ( $batch as $template ) {
				if ( $template instanceof \WP_Post ) {
					$templates[] = $template;
				}
			}
			++$page;
		} while ( self::TEMPLATE_QUERY_BATCH_SIZE === $batch_size );

		return $templates;
	}

		/**
		 * Get template categories.
		 *
		 * @return array<string, string> Array of category labels keyed by category slug.
		 */
	public static function get_template_categories(): array {
		$category_config = self::get_meta_field_config( 'campaignbridge_template_category' );
		$valid_values    = $category_config['valid_values'] ?? array();

		$categories = array();
		foreach ( $valid_values as $value ) {
			$categories[ $value ] = ucfirst( str_replace( '_', ' ', $value ) );
		}

		return $categories;
	}


	/**
	 * Get meta value with default fallback.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $meta_key The meta key.
	 * @param mixed  $fallback The default value.
	 * @return mixed The meta value or fallback.
	 */
	public static function get_meta( int $post_id, string $meta_key, $fallback = '' ) {
		$value = Storage::get_post_meta( $post_id, $meta_key, true );
		return ! empty( $value ) ? $value : $fallback;
	}

	/**
	 * Get all available meta field keys for block binding.
	 *
	 * @return array<int, string> Array of meta field keys.
	 */
	public static function get_meta_field_keys(): array {
		return array_keys( self::META_FIELD_CONFIG );
	}

	/**
	 * Get the meta keys a template duplicate copies.
	 *
	 * Fails closed: only fields that explicitly declare `duplicate => true`
	 * are returned.
	 *
	 * @return array<int, string> Duplicable meta field keys.
	 */
	public static function get_duplicable_meta_keys(): array {
		return array_keys(
			array_filter(
				self::get_meta_field_config(),
				static fn ( mixed $config ): bool => is_array( $config ) && true === ( $config['duplicate'] ?? false )
			)
		);
	}

	/**
	 * Get the meta keys WordPress includes in revision history.
	 *
	 * @return array<int, string> Revisioned meta field keys.
	 */
	public static function get_revisioned_meta_keys(): array {
		return array_keys(
			array_filter(
				self::get_meta_field_config(),
				static fn ( mixed $config ): bool => is_array( $config ) && true === ( $config['revisions'] ?? false )
			)
		);
	}

	/**
	 * Get meta field configuration.
	 *
	 * @param string|null $field_key Optional field key to get specific config.
	 * @return array<string, mixed> Configuration for specific field or all fields.
	 */
	public static function get_meta_field_config( ?string $field_key = null ): array {
		if ( null === $field_key ) {
			return self::META_FIELD_CONFIG;
		}

		return self::META_FIELD_CONFIG[ $field_key ] ?? array();
	}

	/**
	 * Get a specific meta field key by name.
	 * Provides a stable API for accessing field keys without exposing the config array.
	 *
	 * @param string $field_name The field name (e.g., 'subject', 'preheader').
	 * @return string|null The field key or null if not found.
	 */
	public static function get_meta_field_key( string $field_name ): ?string {
		// Create a reverse lookup from config.
		static $reverse_map = null;

		if ( null === $reverse_map ) {
			$reverse_map = array();
			foreach ( array_keys( self::META_FIELD_CONFIG ) as $field_key ) {
				// Extract the base name from the field key (remove 'campaignbridge_' prefix).
				$base_name                 = str_replace( 'campaignbridge_', '', $field_key );
				$reverse_map[ $base_name ] = $field_key;
			}
		}

		return isset( $reverse_map[ $field_name ] ) ? $reverse_map[ $field_name ] : null;
	}
}
