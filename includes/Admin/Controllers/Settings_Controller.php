<?php // phpcs:ignore WordPress.Files.FileName
/**
 * Settings Controller
 *
 * Auto-discovered and attached to settings/ screen by naming convention:
 * - settings/ folder → Settings_Controller class
 * - email_templates/ folder → Email_Templates_Controller class
 * - dashboard.php file → Dashboard_Controller class
 *
 * @package CampaignBridge\Admin\Controllers
 */

namespace CampaignBridge\Admin\Controllers;

use CampaignBridge\Domain\Campaign\Connection_Result;

use CampaignBridge\Domain\Email\Brand_Kit;
use CampaignBridge\Domain\Email\Theme_Brand_Mapper;
use CampaignBridge\Core\Capabilities;
use CampaignBridge\Core\Encryption;
use CampaignBridge\Core\Storage;
use CampaignBridge\Providers\Mailchimp_Provider;
use CampaignBridge\Repository\Brand_Kit_Repository;
use CampaignBridge\Repository\Theme_Brand_Asset_Reader;
use CampaignBridge\Repository\Theme_Style_Reader;
use CampaignBridge\Domain\Campaign\Provider_Error_Category;
use CampaignBridge\Domain\Provider\Discovered_Audience;
use CampaignBridge\Domain\Provider\Discovery_Kind;
use CampaignBridge\Services\Provider\Provider_Discovery_Factory;

/**
 * Settings Controller class.
 *
 * Auto-discovered and attached to settings/ screen by naming convention.
 *
 * @package CampaignBridge\Admin\Controllers
 */
class Settings_Controller {

	/**
	 * Controller data array.
	 *
	 * @var array<string, mixed>
	 */
	private array $data = array();

	/**
	 * Constructor - Initialize controller data.
	 */
	public function __construct() {
		// Initialize - load data needed by all tabs.
		$this->load_settings_data();
		$this->load_integration_status();
	}

	/**
	 * Get data for views (available in all tabs via $screen->get())
	 *
	 * @return array<string, mixed>
	 */
	public function get_data(): array {
		return $this->data;
	}

	/**
	 * Handle requests (called before any tab renders)
	 * Perfect place for form processing that affects multiple tabs
	 *
	 * @return void
	 */
	public function handle_request(): void {
		// Global settings actions can be handled here.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification handled in individual handler methods
		$reset_settings = isset( $_POST['reset_sender_defaults'] ) ? sanitize_text_field( wp_unslash( $_POST['reset_sender_defaults'] ) ) : '';
		if ( ! empty( $reset_settings ) ) {
			$this->handle_reset_sender_defaults();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification handled in individual handler methods
		$disconnect = isset( $_POST['disconnect_provider'] ) ? sanitize_key( wp_unslash( $_POST['disconnect_provider'] ) ) : '';
		if ( '' !== $disconnect ) {
			$this->handle_disconnect_provider( $disconnect );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification handled in the handler method
		$webhooks = isset( $_POST['provider_webhooks'] ) ? sanitize_key( wp_unslash( $_POST['provider_webhooks'] ) ) : '';
		if ( '' !== $webhooks ) {
			$this->handle_provider_webhooks( 'mailchimp', $webhooks );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification handled in individual handler methods
		$import_brand = isset( $_POST['import_brand_kit'] ) ? sanitize_text_field( wp_unslash( $_POST['import_brand_kit'] ) ) : '';
		if ( ! empty( $import_brand ) ) {
			$this->handle_import_brand_kit();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verification handled in individual handler methods
		$restore_brand = isset( $_POST['restore_brand_kit'] ) ? sanitize_text_field( wp_unslash( $_POST['restore_brand_kit'] ) ) : '';
		if ( ! empty( $restore_brand ) ) {
			$this->handle_restore_brand_kit();
		}
	}

	/**
	 * Load settings data.
	 *
	 * @return void
	 */
	private function load_settings_data(): void {
		$this->data = array(
			// General settings data.
			'from_name'                => \CampaignBridge\Core\Storage::get_option( 'campaignbridge_from_name', '' ),
			'from_email'               => Storage::get_option( 'campaignbridge_from_email', '' ),

			// Mailchimp integration data.
			'mailchimp_api_key'        => '',
			'mailchimp_audience'       => '',
			'mailchimp_connected'      => false,
			'mailchimp_status'         => __( 'Not configured', 'campaignbridge' ),
			'mailchimp_last_test'      => null,
			'mailchimp_audiences'      => array(),
			'mailchimp_audience_error' => '',

			// Advanced settings data.
			'debug_mode'               => \CampaignBridge\Core\Storage::get_option( 'campaignbridge_debug_mode', false ),
			'log_level'                => \CampaignBridge\Core\Storage::get_option( 'campaignbridge_log_level', 'info' ),
			'cache_duration'           => \CampaignBridge\Core\Storage::get_option( 'campaignbridge_cache_duration', 3600 ),
			'rate_limit'               => \CampaignBridge\Core\Storage::get_option( 'campaignbridge_rate_limit', 100 ),

			// System info.
			'plugin_version'           => defined( 'CAMPAIGNBRIDGE_VERSION' ) ? \CampaignBridge_Plugin::VERSION : '1.0.0',
			'wordpress_version'        => get_bloginfo( 'version' ),
			'php_version'              => PHP_VERSION,

		);

		if ( ! current_user_can( Capabilities::MANAGE_CONNECTIONS ) ) {
			return;
		}

		$mailchimp_connection = $this->get_mailchimp_connection();
		$mailchimp_audiences  = $this->get_mailchimp_audiences( $mailchimp_connection['connected'] );
		$cb_conn              = ( new \CampaignBridge\Repository\Provider_Connection_Repository() )->get( 'mailchimp' );

		$this->data['mailchimp_api_key']        = $cb_conn ? $cb_conn->api_key() : '';
		$this->data['mailchimp_audience']       = $cb_conn ? $cb_conn->audience_id() : '';
		$this->data['mailchimp_connected']      = $mailchimp_connection['connected'];
		$this->data['mailchimp_status']         = $mailchimp_connection['status'];
		$this->data['mailchimp_last_test']      = $mailchimp_connection['checked_at'];
		$this->data['mailchimp_audiences']      = $mailchimp_audiences['options'];
		$this->data['mailchimp_audience_error'] = $mailchimp_audiences['error'];
	}

	/**
	 * Get normalized Mailchimp audience choices through the discovery service.
	 *
	 * Uses the cached list when present. Only when nothing is cached does
	 * viewing connection settings explicitly refresh once from Mailchimp, so
	 * this screen never creates a second cache or audience request path.
	 *
	 * @param bool $connected Whether the stored credential was verified.
	 * @return array{options: array<string, string>, error: string}
	 */
	private function get_mailchimp_audiences( bool $connected ): array {
		$service = Provider_Discovery_Factory::service( 'mailchimp' );
		if ( ! $connected || null === $service ) {
			return array(
				'options' => array(),
				'error'   => '',
			);
		}

		$settings = Provider_Discovery_Factory::settings( 'mailchimp' );
		$lookup   = $service->cached( Discovery_Kind::AUDIENCES, $settings );
		if ( null === $lookup->result() && null === $lookup->error() ) {
			$lookup = $service->refresh( Discovery_Kind::AUDIENCES, $settings );
		}
		unset( $settings );

		$options = array();
		foreach ( $lookup->result()?->items() ?? array() as $audience ) {
			if ( $audience instanceof Discovered_Audience ) {
				$options[ $audience->id() ] = $audience->name();
			}
		}
		$error = $lookup->error();

		return array(
			'options' => $options,
			'error'   => null === $error
				? ''
				: ( Provider_Error_Category::VALIDATION === $error->category() ? __( 'Reconnect Mailchimp to load audiences.', 'campaignbridge' ) : $error->message() ),
		);
	}

	/**
	 * Load integration status for all providers
	 *
	 * @return void
	 */
	private function load_integration_status(): void {
		$connection                 = array(
			'connected'  => (bool) ( $this->data['mailchimp_connected'] ?? false ),
			'status'     => (string) ( $this->data['mailchimp_status'] ?? __( 'Not configured', 'campaignbridge' ) ),
			'checked_at' => $this->data['mailchimp_last_test'] ?? null,
		);
		$this->data['integrations'] = array(
			'mailchimp' => $connection,
		);
	}

	/**
	 * Get a credential-specific, verified Mailchimp connection result.
	 *
	 * @return array{connected: bool, status: string, checked_at: string|null}
	 */
	private function get_mailchimp_connection(): array {
		$connection = ( new \CampaignBridge\Repository\Provider_Connection_Repository() )->get( 'mailchimp' );
		$stored_key = $connection ? $connection->api_key() : '';
		if ( '' === $stored_key ) {
			return array(
				'connected'  => false,
				'status'     => __( 'Not configured', 'campaignbridge' ),
				'checked_at' => null,
			);
		}

		try {
			$api_key = Encryption::decrypt( $stored_key );
		} catch ( \Throwable $error ) {
			return array(
				'connected'  => false,
				'status'     => __( 'Stored credentials could not be read', 'campaignbridge' ),
				'checked_at' => null,
			);
		}

		$provider = new Mailchimp_Provider();
		if ( ! $provider->is_configured( array( 'api_key' => $api_key ) ) ) {
			return array(
				'connected'  => false,
				'status'     => __( 'Invalid API key format', 'campaignbridge' ),
				'checked_at' => null,
			);
		}

		$cache_key = 'mailchimp_connection_' . hash( 'sha256', $api_key );
		$cached    = Storage::get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['connected'], $cached['status'], $cached['checked_at'] ) ) {
			return $cached;
		}

		$checked_at = current_time( 'mysql' );
		$result     = $provider->verify_connection( array( 'api_key' => $api_key ) );
		$connection = ! $result->is_success()
			? array(
				'connected'  => false,
				'status'     => $result->error() ? $result->error()->message() : '',
				'checked_at' => $checked_at,
			)
			: array(
				'connected'  => true,
				'status'     => __( 'Connected', 'campaignbridge' ),
				'checked_at' => $checked_at,
			);

		self::record_verification( $stored_key, $result );
		Storage::set_transient( $cache_key, $connection, 5 * MINUTE_IN_SECONDS );
		return $connection;
	}

	/**
	 * Store what Mailchimp's answer proved about the stored credential.
	 *
	 * Only a definite answer is recorded: success, or Mailchimp refusing the
	 * credential. A timeout or network failure proves nothing, so the previous
	 * verification state stands. The record is written only while the same
	 * credential is still stored, so a concurrent key change is never marked
	 * verified.
	 *
	 * @param string            $checked_key Encrypted credential that was checked.
	 * @param Connection_Result $result      Verification outcome.
	 * @return void
	 */
	private static function record_verification( string $checked_key, Connection_Result $result ): void {
		$category = $result->error()?->category();
		if ( ! $result->is_success() && ! in_array( $category, array( Provider_Error_Category::AUTHENTICATION, Provider_Error_Category::AUTHORIZATION ), true ) ) {
			return;
		}

		$repository = new \CampaignBridge\Repository\Provider_Connection_Repository();
		$current    = $repository->get( 'mailchimp' );
		if ( null === $current || $current->api_key() !== $checked_key ) {
			return;
		}

		$repository->save( $current->with_verification( $result->is_success(), gmdate( 'Y-m-d\TH:i:s\Z' ), $current->account_details() ) );
	}

	/**
	 * Handle reset of the sender defaults
	 *
	 * @return void
	 */
	private function handle_reset_sender_defaults(): void {
		// Double security: sanitize input before nonce verification.
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! current_user_can( \CampaignBridge\Core\Capabilities::MANAGE ) || empty( $nonce ) || ! wp_verify_nonce( $nonce, 'campaignbridge_reset_sender_defaults' ) ) {
			wp_die( esc_html__( 'Security check failed', 'campaignbridge' ) );
		}

		// Rate limiting for destructive actions.
		$rate_limit_key = 'reset_settings_' . get_current_user_id();
		$last_reset     = \CampaignBridge\Core\Storage::get_transient( $rate_limit_key );

		if ( $last_reset && ( time() - $last_reset ) < 300 ) { // 5 minutes
			wp_die( 'Please wait 5 minutes before resetting settings again.' );
		}

		if ( ! self::reset_sender_defaults() ) {
			wp_die( esc_html__( 'Could not reset sender defaults. Please try again.', 'campaignbridge' ) );
		}

		// Set rate limiting transient.
		\CampaignBridge\Core\Storage::set_transient( $rate_limit_key, time(), 300 ); // 5 minutes

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => 'campaignbridge-settings',
					'reset' => 'success',
				),
				\admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** Clear the two sender defaults using the same operation as the General screen. */
	public static function reset_sender_defaults(): bool {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return false;
		}
		foreach ( array( 'campaignbridge_from_name', 'campaignbridge_from_email' ) as $option ) {
			if ( null !== Storage::get_option( $option, null ) && ! Storage::delete_option( $option ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Remove a stored provider connection, then return to the providers tab.
	 *
	 * @param string $provider Provider slug from the request.
	 * @return void
	 */
	private function handle_disconnect_provider( string $provider ): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'campaignbridge_disconnect_' . $provider ) ) {
			wp_die( esc_html__( 'Security check failed', 'campaignbridge' ), '', array( 'response' => 403 ) );
		}
		if ( ! Provider_Disconnect_Handler::handle( $provider ) ) {
			wp_die( esc_html__( 'The provider connection could not be removed.', 'campaignbridge' ), '', array( 'response' => 403 ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'campaignbridge-settings',
					'tab'          => 'providers',
					'disconnected' => $provider,
				),
				\admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Enable, rotate, or disable provider webhooks, then return to the providers tab.
	 *
	 * @param string $provider Provider slug.
	 * @param string $action   Requested action.
	 * @return void
	 */
	private function handle_provider_webhooks( string $provider, string $action ): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'campaignbridge_webhooks_' . $provider ) ) {
			wp_die( esc_html__( 'Security check failed', 'campaignbridge' ), '', array( 'response' => 403 ) );
		}
		$result = Provider_Webhook_Handler::handle( $provider, $action );
		if ( null === $result ) {
			wp_die( esc_html__( 'You are not allowed to change provider webhooks.', 'campaignbridge' ), '', array( 'response' => 403 ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => 'campaignbridge-settings',
					'tab'           => 'providers',
					'webhooks'      => $action . ':' . $result['outcome'],
					'webhook_error' => $result['error'],
				),
				\admin_url( 'admin.php' )
			) . '#campaignbridge-webhooks-title'
		);
		exit;
	}

	/**
	 * Copy portable theme colours and Site Logo into the stored brand kit.
	 *
	 * @return void
	 */
	private function handle_import_brand_kit(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'campaignbridge_import_brand' ) ) {
			wp_die( esc_html__( 'Security check failed', 'campaignbridge' ) );
		}

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to update the brand kit.', 'campaignbridge' ) );
		}

		$repository = new Brand_Kit_Repository();
		$current    = $repository->get();
		$imported   = Theme_Brand_Mapper::from_theme( ( new Theme_Style_Reader() )->extract() );
		$logo       = ( new Theme_Brand_Asset_Reader() )->logo() ?? $current->logo();
		$kit        = Brand_Kit::from_colors(
			$imported->to_array()['colors'],
			Brand_Kit::SOURCE_THEME,
			$imported->theme_fingerprint(),
			$current->fonts(),
			$current->custom_fonts(),
			$logo
		);
		$saved      = $repository->save( $kit );
		$result     = $saved ? array( 'imported' => 'theme' ) : array( 'brand_error' => 'import' );

		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'page' => 'campaignbridge-settings',
						'tab'  => 'brand',
					),
					$result
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Remove the stored kit so CampaignBridge defaults return.
	 *
	 * @return void
	 */
	private function handle_restore_brand_kit(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'campaignbridge_restore_brand' ) ) {
			wp_die( esc_html__( 'Security check failed', 'campaignbridge' ) );
		}

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to update the brand kit.', 'campaignbridge' ) );
		}

		$cleared = ( new Brand_Kit_Repository() )->clear();
		$result  = $cleared ? array( 'restored' => '1' ) : array( 'brand_error' => 'restore' );

		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'page' => 'campaignbridge-settings',
						'tab'  => 'brand',
					),
					$result
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
