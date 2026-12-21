<?php
/**
 * WordPress personal data tools.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Admin;

use CampaignBridge\Repository\Privacy_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Integrates CampaignBridge with WordPress's authorized privacy requests. */
final class Privacy_Tools {
	/** WordPress verifies the privacy request and its administrator's authority. */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'admin_init', array( self::class, 'policy_content' ) );
	}

	/**
	 * Register the local data exporter.
	 *
	 * @param array<string, mixed> $exporters WordPress exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['campaignbridge'] = array(
			'exporter_friendly_name' => __( 'CampaignBridge', 'campaignbridge' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the local data eraser.
	 *
	 * @param array<string, mixed> $erasers WordPress erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['campaignbridge'] = array(
			'eraser_friendly_name' => __( 'CampaignBridge', 'campaignbridge' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export a page of personal-data projections for the confirmed email.
	 *
	 * @param string $email_address WordPress privacy request email.
	 * @param int    $page          One-based page index.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}|WP_Error
	 */
	public static function export( string $email_address, int $page = 1 ): array|WP_Error {
		$request = self::request( $email_address, $page );
		if ( $request instanceof WP_Error ) {
			return $request;
		}
		list( $email, $user_id, $offset ) = $request;
		$repo                             = new Privacy_Repository();
		try {
			$records = $repo->records( $user_id, $email, $offset );
		} catch ( \RuntimeException ) {
			return self::unavailable();
		}

		$data = self::operational_items( $records );
		if ( 1 === $page ) {
			$onboarding = $repo->onboarding( $user_id );
			if ( null !== $onboarding ) {
				$data[] = self::item(
					'campaignbridge-private',
					__( 'CampaignBridge preferences', 'campaignbridge' ),
					'onboarding',
					array(
						__( 'Onboarding checklist dismissed', 'campaignbridge' ) => $onboarding ? __( 'Yes', 'campaignbridge' ) : __( 'No', 'campaignbridge' ),
					)
				);
			}
			$defaults = $repo->sender_defaults( $email );
			if ( array() !== $defaults ) {
				$data[] = self::item( 'campaignbridge-sender', __( 'CampaignBridge sender contacts', 'campaignbridge' ), 'sender-defaults', self::sender_fields( $defaults ) );
			}
		}

		$notices = $repo->notices( $user_id, $offset );
		foreach ( $notices['notices'] as $index => $notice ) {
			$fields = array( __( 'Notice', 'campaignbridge' ) => wp_strip_all_tags( (string) $notice['message'] ) );
			if ( is_string( $notice['type'] ?? null ) ) {
				$fields[ __( 'Type', 'campaignbridge' ) ] = $notice['type'];
			}
			if ( is_int( $notice['expires'] ?? null ) && 0 < $notice['expires'] ) {
				$fields[ __( 'Expires (UTC)', 'campaignbridge' ) ] = gmdate( 'Y-m-d H:i:s', $notice['expires'] );
			}
			$data[] = self::item( 'campaignbridge-private', __( 'CampaignBridge preferences', 'campaignbridge' ), 'notice-' . ( $offset + $index ), $fields );
		}

		return array(
			'data' => $data,
			'done' => $records['done'] && $notices['done'],
		);
	}

	/**
	 * Remove private preferences and report matching operational records retained.
	 *
	 * @param string $email_address WordPress privacy request email.
	 * @param int    $page          One-based page index.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}|WP_Error
	 */
	public static function erase( string $email_address, int $page = 1 ): array|WP_Error {
		$request = self::request( $email_address, $page );
		if ( $request instanceof WP_Error ) {
			return $request;
		}
		list( $email, $user_id, $offset ) = $request;
		$repo                             = new Privacy_Repository();
		try {
			$records = $repo->records( $user_id, $email, $offset );
		} catch ( \RuntimeException ) {
			return self::unavailable();
		}

		$retained = array() !== $records['campaigns'] || array() !== $records['audits'] || array() !== $records['templates'] || array() !== $records['snapshots'] || array() !== $repo->sender_defaults( $email );
		$messages = array();
		$private  = array(
			'removed'  => false,
			'retained' => false,
		);
		if ( 1 === $page ) {
			$private = $repo->erase_preferences( $user_id );
		}
		if ( $retained ) {
			$messages[] = __( 'CampaignBridge retained matching campaign ownership, approval, audit activity, template or sender records for operational integrity. Review shared sender settings and authored content manually. Reviewed snapshots and delivery history require their normal lifecycle handling.', 'campaignbridge' );
		}
		if ( $private['retained'] ) {
			$messages[] = __( 'Some private CampaignBridge preferences could not be removed. Retry the erasure request.', 'campaignbridge' );
		}

		// Once matching operational data is found, its retention reason applies to the remaining pages too.
		return array(
			'items_removed'  => $private['removed'],
			'items_retained' => $retained || $private['retained'],
			'messages'       => $messages,
			'done'           => $retained || $records['done'],
		);
	}

	/**
	 * Identify the subject independently of the logged-in administrator.
	 *
	 * @param string $email_address WordPress privacy request email.
	 * @param int    $page          One-based page index.
	 * @return array{string, int, int}|WP_Error
	 */
	private static function request( string $email_address, int $page ): array|WP_Error {
		$email = strtolower( trim( $email_address ) );
		if ( ! is_email( $email ) || 1 > $page || intdiv( PHP_INT_MAX, Privacy_Repository::PAGE_SIZE ) < $page ) {
			return new WP_Error( 'campaignbridge_privacy_request', __( 'CampaignBridge received an invalid privacy request.', 'campaignbridge' ) );
		}
		$user    = get_user_by( 'email', $email );
		$user_id = $user instanceof \WP_User && strtolower( $user->user_email ) === $email ? $user->ID : 0;
		return array( $email, $user_id, ( $page - 1 ) * Privacy_Repository::PAGE_SIZE );
	}

	/**
	 * Convert local projections to personal-data items without exposing another user's fields.
	 *
	 * @param array{campaigns: array<int, array<string, mixed>>, audits: array<int, array<string, mixed>>, templates: array<int, array<string, mixed>>, snapshots: array<int, array<string, mixed>>, done: bool} $records Page of local records.
	 * @return array<int, array<string, mixed>>
	 */
	private static function operational_items( array $records ): array {
		$data = array();
		foreach ( $records['campaigns'] as $campaign ) {
			$roles = array();
			if ( 1 === (int) $campaign['is_owner'] ) {
				$roles[] = __( 'Owner', 'campaignbridge' );
			}
			if ( 1 === (int) $campaign['is_approver'] ) {
				$roles[] = __( 'Approver', 'campaignbridge' );
			}
			$data[] = self::item(
				'campaignbridge-campaigns',
				__( 'CampaignBridge campaign roles', 'campaignbridge' ),
				'campaign-' . (string) $campaign['id'],
				array(
					__( 'Campaign ID', 'campaignbridge' ) => (string) $campaign['id'],
					__( 'Your role', 'campaignbridge' )   => implode( ', ', $roles ),
					__( 'State', 'campaignbridge' )       => (string) $campaign['state'],
					__( 'Created (UTC)', 'campaignbridge' ) => (string) $campaign['created_at'],
					__( 'Updated (UTC)', 'campaignbridge' ) => (string) $campaign['updated_at'],
				)
			);
		}
		foreach ( $records['audits'] as $audit ) {
			$data[] = self::item(
				'campaignbridge-audit',
				__( 'CampaignBridge operator activity', 'campaignbridge' ),
				'audit-' . (string) $audit['id'],
				array(
					__( 'Action', 'campaignbridge' )      => (string) $audit['action'],
					__( 'Record type', 'campaignbridge' ) => (string) $audit['target_type'],
					__( 'Result', 'campaignbridge' )      => (string) $audit['result'],
					__( 'Recorded (UTC)', 'campaignbridge' ) => (string) $audit['created_at'],
				)
			);
		}
		foreach ( $records['templates'] as $template ) {
			$fields = array(
				__( 'Template or revision ID', 'campaignbridge' ) => (string) $template['ID'],
				__( 'Created (UTC)', 'campaignbridge' ) => (string) $template['post_date_gmt'],
			);
			if ( 'revision' === $template['post_type'] ) {
				$fields[ __( 'Parent template ID', 'campaignbridge' ) ] = (string) $template['post_parent'];
			}
			if ( 1 === (int) $template['is_author'] ) {
				$fields[ __( 'Your role', 'campaignbridge' ) ] = __( 'Author', 'campaignbridge' );
			}
			if ( isset( $template['sender_email'] ) ) {
				$fields += self::sender_fields(
					array(
						'from_email' => $template['sender_email'],
						'from_name'  => $template['sender_name'],
					)
				);
			}
			$data[] = self::item( 'campaignbridge-templates', __( 'CampaignBridge template roles and contacts', 'campaignbridge' ), 'template-' . (string) $template['ID'], $fields );
		}
		foreach ( $records['snapshots'] as $snapshot ) {
			$data[] = self::item(
				'campaignbridge-sender',
				__( 'CampaignBridge sender contacts', 'campaignbridge' ),
				'snapshot-' . (string) $snapshot['id'],
				array(
					__( 'Snapshot ID', 'campaignbridge' ) => (string) $snapshot['id'],
					__( 'Created (UTC)', 'campaignbridge' ) => (string) $snapshot['created_at'],
				) + self::sender_fields(
					array(
						'from_email' => $snapshot['sender_email'],
						'from_name'  => $snapshot['sender_name'],
					)
				)
			);
		}
		return $data;
	}

	/**
	 * Format only explicit matching contact fields.
	 *
	 * @param array<string, mixed> $sender Matching fields.
	 * @return array<string, string>
	 */
	private static function sender_fields( array $sender ): array {
		$fields = array();
		foreach ( array(
			'from_email' => __( 'Sender email', 'campaignbridge' ),
			'from_name'  => __( 'Sender name', 'campaignbridge' ),
			'reply_to'   => __( 'Reply-to email', 'campaignbridge' ),
		) as $key => $label ) {
			if ( is_string( $sender[ $key ] ?? null ) && '' !== $sender[ $key ] ) {
				$fields[ $label ] = $sender[ $key ];
			}
		}
		return $fields;
	}

	/**
	 * Create an export item with plain-text values.
	 *
	 * @param string                $group  Stable WordPress export group.
	 * @param string                $label  Group label.
	 * @param string                $id     Stable item identifier.
	 * @param array<string, string> $fields Translated labels and subject values.
	 * @return array<string, mixed>
	 */
	private static function item( string $group, string $label, string $id, array $fields ): array {
		$data = array();
		foreach ( $fields as $name => $value ) {
			$data[] = array(
				'name'  => $name,
				'value' => esc_html( $value ),
			);
		}
		return array(
			'group_id'    => $group,
			'group_label' => $label,
			'item_id'     => $id,
			'data'        => $data,
		);
	}

	/** An unavailable store must stop the WordPress request visibly. */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'campaignbridge_privacy_unavailable', __( 'CampaignBridge personal data could not be read. Check the site database and retry the privacy request.', 'campaignbridge' ) );
	}

	/** Supply suggested policy content to the WordPress Privacy Policy Guide. */
	public static function policy_content(): void {
		if ( ! is_admin() ) {
			return;
		}
		wp_add_privacy_policy_content(
			'CampaignBridge',
			'<p>' . esc_html__( 'CampaignBridge stores email templates and revisions, sender settings, campaign ownership and approval information, reviewed email snapshots, delivery attempts and operator audit history in WordPress. Private onboarding preferences and saved admin notices are associated with WordPress user accounts.', 'campaignbridge' ) . '</p>' .
			'<p>' . esc_html__( 'Connected email providers manage audiences, subscriber information, permission, unsubscribe requests and delivery. CampaignBridge sends reviewed content and delivery settings to the configured provider. Named test recipients are used for the test request; local delivery records store counts instead of recipient addresses. Provider credentials are encrypted locally and provider reference caches expire.', 'campaignbridge' ) . '</p>' .
			'<p>' . esc_html__( 'WordPress personal data tools export matched account activity and explicit sender contacts and remove private CampaignBridge preferences and notices. Shared templates, reviewed artifacts and operational history may require retention or manual review to preserve delivery integrity. Site administrators should review authored content, backups and provider caches separately, set suitable retention windows and handle provider-held personal data with the provider.', 'campaignbridge' ) . '</p>'
		);
	}
}
