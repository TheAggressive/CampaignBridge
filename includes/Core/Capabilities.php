<?php
/**
 * CampaignBridge capability definitions.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single source of truth for CampaignBridge capability names and role mapping.
 *
 * Every enforcement site — REST permission callbacks, admin menu visibility,
 * and provider authorization — must reference these constants rather than
 * hard-coding capability strings.
 */
final class Capabilities {
	/** Base capability: manage the CampaignBridge plugin. */
	public const MANAGE = 'campaignbridge_manage';

	/** Manage provider connections and credentials. */
	public const MANAGE_CONNECTIONS = 'campaignbridge_manage_connections';

	/** Create, edit, and delete email templates. */
	public const EDIT_TEMPLATES = 'campaignbridge_edit_templates';

	/** Create and edit campaigns. */
	public const CREATE_CAMPAIGNS = 'campaignbridge_create_campaigns';

	/** Approve, schedule, send, and cancel campaigns. */
	public const SEND_CAMPAIGNS = 'campaignbridge_send_campaigns';

	/** Send tests of a provider draft to named addresses; never to the audience. */
	public const TEST_CAMPAIGNS = 'campaignbridge_test_campaigns';

	/** View delivery reports and audit logs. */
	public const VIEW_REPORTS = 'campaignbridge_view_reports';

	/**
	 * All CampaignBridge capabilities in registration order.
	 *
	 * @var array<int, string>
	 */
	public const ALL = array(
		self::MANAGE,
		self::MANAGE_CONNECTIONS,
		self::EDIT_TEMPLATES,
		self::CREATE_CAMPAIGNS,
		self::SEND_CAMPAIGNS,
		self::VIEW_REPORTS,
		self::TEST_CAMPAIGNS,
	);

	/**
	 * Current capability schema version.
	 *
	 * Increment this constant when the set of capabilities changes so that
	 * existing installations are repaired on the next admin request.
	 */
	public const SCHEMA_VERSION = 2;

	/**
	 * Option name that stores the last-applied capability schema version.
	 */
	private const SCHEMA_OPTION = 'campaignbridge_capability_schema';

	/**
	 * Grant every CampaignBridge capability to the administrator role.
	 *
	 * Idempotent: safe to call on every activation.
	 *
	 * @return void
	 */
	public static function register(): void {
		$role = \get_role( 'administrator' );
		if ( null === $role ) {
			return;
		}

		foreach ( self::ALL as $cap ) {
			if ( ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
			}
		}
	}

	/**
	 * Ensure capabilities are registered, repairing existing installations
	 * when the schema version has changed.
	 *
	 * Performs a single cached option read and only modifies roles when the
	 * stored version does not match the current schema version. Safe to call
	 * on every admin request.
	 *
	 * @return void
	 */
	public static function ensure_registered(): void {
		$stored_version = (int) \get_option( self::SCHEMA_OPTION, 0 );

		if ( self::SCHEMA_VERSION === $stored_version ) {
			return;
		}

		if ( ! \current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( null === \get_role( 'administrator' ) ) {
			return;
		}

		self::register();
		// Server-side schema repair on admin_init; authorized by manage_options above.
		\update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
	}

	/**
	 * Trusted activation: grant capabilities and stamp the schema version.
	 *
	 * Called exclusively from the plugin activation hook (register_activation_hook).
	 * Does not require a current user because the activation context is trusted
	 * by WordPress core (admin panel or WP-CLI).
	 *
	 * Idempotent: safe to call multiple times.
	 *
	 * @return void
	 */
	public static function activate(): void {
		self::register();
		// Trusted activation context; no user authentication required.
		\update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
	}

	/** Remove plugin capabilities from roles and individual users on uninstall. */
	public static function unregister(): void {
		foreach ( array_keys( wp_roles()->roles ) as $role_name ) {
			$role = \get_role( $role_name );
			if ( null === $role ) {
				continue;
			}
			foreach ( self::ALL as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}

		$offset = 0;
		do {
			$users = get_users(
				array(
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);
			foreach ( $users as $user ) {
				foreach ( self::ALL as $cap ) {
					if ( array_key_exists( $cap, $user->caps ) ) {
						$user->remove_cap( $cap );
					}
				}
			}
			$count   = count( $users );
			$offset += $count;
		} while ( 100 === $count );
	}
}
