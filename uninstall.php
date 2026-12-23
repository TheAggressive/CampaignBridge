<?php // phpcs:ignoreFile WordPress.Files.FileName
/**
 * Comprehensive Uninstall Script for CampaignBridge.
 *
 * This script performs complete cleanup when the plugin is uninstalled,
 * including custom post types, meta data, options, transients, and cache.
 *
 * @package CampaignBridge
 * @since 0.2.0
 */

// Prevent direct access.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Prevent access if plugin is not actually being uninstalled.
if ( ! defined( 'ABSPATH' ) || ! function_exists( 'get_option' ) ) {
	exit;
}

require_once __DIR__ . '/includes/Autoloader.php';
CampaignBridge_Autoloader::register();

/**
 * CampaignBridge Uninstall Class
 *
 * Handles comprehensive cleanup of all plugin data during uninstallation.
 */
class CampaignBridge_Uninstaller {

	/**
	 * Plugin constants.
	 */
	private const CPT_SLUG    = 'cb_templates';

	/**
	 * Initialize the uninstaller.
	 */
	public static function init() {
		// Verify this is a legitimate uninstall request.
		if ( ! self::verify_uninstall_request() ) {
			return;
		}

		// Perform comprehensive cleanup.
		self::cleanup_database();
		\CampaignBridge\Core\Capabilities::unregister();
		$log_file = \CampaignBridge\Core\Error_Handler::debug_log_path();
		if ( is_file( $log_file ) && ! wp_delete_file( $log_file ) ) {
			throw new RuntimeException( 'CampaignBridge could not remove its diagnostic log.' );
		}
		self::log_uninstall_complete();
	}

	/**
	 * Verify this is a legitimate uninstall request.
	 *
	 * @return bool True if uninstall is legitimate.
	 */
	private static function verify_uninstall_request(): bool {
		// Check if this is called during plugin uninstall.
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			return false;
		}

		// Verify we have necessary WordPress functions.
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'delete_option' ) ) {
			return false;
		}

		// Verify plugin file exists.
		if ( ! file_exists( __DIR__ . '/campaignbridge.php' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Perform comprehensive database cleanup.
	 */
	private static function cleanup_database() {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
			throw new RuntimeException( 'CampaignBridge uninstall requires a database connection.' );
		}

		self::cleanup_custom_tables();
		self::cleanup_options();
		self::cleanup_custom_post_type();
		self::cleanup_transients();
		self::cleanup_user_meta();
		self::cleanup_cache();
	}

	/**
	 * Remove the allowlisted site-local campaign tables.
	 *
	 * @return int Number of tables removed.
	 */
	private static function cleanup_custom_tables(): int {
		global $wpdb;
		$deleted = 0;

		foreach ( array_reverse( \CampaignBridge\Repository\Schema_Manager::table_names() ) as $table ) {
			$existed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( false === $wpdb->query( "DROP TABLE IF EXISTS {$table}" ) ) {
				throw new RuntimeException( 'CampaignBridge could not remove its database tables.' );
			}
			if ( $table === $existed ) {
				++$deleted;
			}
		}

		self::log( "Deleted {$deleted} CampaignBridge custom tables." );
		return $deleted;
	}

	/**
	 * Clean up plugin options.
	 *
	 * @return int Number of options deleted.
	 */
	private static function cleanup_options(): int {
		global $wpdb;
		// All plugin-owned options use this reserved namespace, including legacy keys.
		$options_to_delete = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit uninstall inventory.
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( \CampaignBridge\Core\Storage_Prefixes::PLUGIN_PREFIX ) . '%' )
		);

		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'CampaignBridge could not read its stored options.' );
		}

		$deleted = 0;
		foreach ( $options_to_delete as $option_name ) {
			if ( delete_option( $option_name ) ) {
				++$deleted;
				self::log( "Deleted option: {$option_name}" );
			} elseif ( null !== get_option( $option_name, null ) ) {
				throw new RuntimeException( 'CampaignBridge could not remove a stored option.' );
			}
		}

		return $deleted;
	}

	/**
	 * Clean up custom post type data.
	 *
	 * @return int Number of posts deleted.
	 */
	private static function cleanup_custom_post_type(): int {
		global $wpdb;
		$deleted = 0;
		do {
			// Include every status, even types of status no longer registered.
			$posts = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit uninstall inventory.
				$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID LIMIT 100", self::CPT_SLUG )
			);
			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'CampaignBridge could not read its email templates.' );
			}
			foreach ( $posts as $post_id ) {
				if ( ! wp_delete_post( (int) $post_id, true ) && get_post( (int) $post_id ) ) {
					throw new RuntimeException( 'CampaignBridge could not remove an email template.' );
				}
				++$deleted;
			}
		} while ( ! empty( $posts ) );
		return $deleted;
	}


	/**
	 * Clean up transients and cache data.
	 *
	 * @return int Number of transients deleted.
	 */
	private static function cleanup_transients(): int {
		global $wpdb;
		$deleted = 0;
		foreach ( array( '_transient_', '_transient_timeout_' ) as $prefix ) {
			$count = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit uninstall cleanup.
				$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix . \CampaignBridge\Core\Storage_Prefixes::PLUGIN_PREFIX ) . '%' )
			);
			if ( false === $count ) {
				throw new RuntimeException( 'CampaignBridge could not remove its transients.' );
			}
			$deleted += $count;
		}
		return $deleted;
	}

	/**
	 * Clean up user meta data.
	 *
	 * @return int Number of user meta entries deleted.
	 */
	private static function cleanup_user_meta(): int {
		$deleted = 0;
		$offset  = 0;
		do {
			$users = get_users( array( 'fields' => 'ID', 'number' => 100, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC' ) );
			foreach ( $users as $user_id ) {
				foreach ( array_keys( get_user_meta( $user_id ) ) as $meta_key ) {
					if ( str_starts_with( $meta_key, \CampaignBridge\Core\Storage_Prefixes::PLUGIN_PREFIX ) ) {
						if ( ! delete_user_meta( $user_id, $meta_key ) && metadata_exists( 'user', $user_id, $meta_key ) ) {
							throw new RuntimeException( 'CampaignBridge could not remove user metadata.' );
						}
						++$deleted;
					}
				}
			}
			$count = count( $users );
			$offset += $count;
		} while ( 100 === $count );
		return $deleted;
	}

	/**
	 * Clean up cache data.
	 *
	 * @return int Number of cache groups cleaned.
	 */
	private static function cleanup_cache(): int {
		if ( ! wp_cache_supports( 'flush_group' ) ) {
			return 0;
		}
		$cleaned = 0;
		foreach ( array( 'campaignbridge', 'campaignbridge_forms', 'campaignbridge_queries', 'options', 'post_meta', 'user_meta', 'general', 'users', 'posts' ) as $group ) {
			if ( \CampaignBridge\Core\Storage::wp_cache_flush_group( $group ) ) {
				++$cleaned;
			}
		}
		return $cleaned;
	}

	/**
	 * Log uninstall activities for debugging.
	 *
	 * @param string $message Log message.
	 */
	private static function log( string $message ) {
		// Only log if WP_DEBUG is enabled.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[CampaignBridge Uninstall] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Security event logging.
		}
	}

	/**
	 * Log completion of uninstall process.
	 */
	private static function log_uninstall_complete() {
		self::log( 'CampaignBridge uninstall completed successfully.' );
	}
}

// Initialize the uninstaller.
CampaignBridge_Uninstaller::init();
