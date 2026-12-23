<?php
/**
 * Error Handler for CampaignBridge.
 *
 * Provides comprehensive error handling, logging, and graceful failure management
 * following WordPress best practices and modern PHP patterns.
 *
 * @package CampaignBridge\Core
 * @since 0.1.0
 */

declare(strict_types=1);

namespace CampaignBridge\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Comprehensive error handling and logging
 */
class Error_Handler {
	/**
	 * Log levels
	 */
	private const LOG_LEVEL_DEBUG   = 0;
	private const LOG_LEVEL_INFO    = 1;
	private const LOG_LEVEL_WARNING = 2;
	private const LOG_LEVEL_ERROR   = 3;

	/**
	 * Current log level
	 *
	 * @var int
	 */
	private int $log_level;

	/** Fixed diagnostic events; arbitrary exception and provider text must never be logged. */
	private const EVENTS = array(
		'CampaignBridge API key decryption failed',
		'CampaignBridge master encryption key rotated',
		'Batch meta update completed',
		'Outbound HTTP request refused: untrusted origin',
		'HTTP request failed after retries',
		'HTTP request retry',
		'Invalid nonce in decrypt request',
		'Provider credential revealed',
		'Failed to decrypt field value via REST API',
		'Invalid nonce in encrypt request',
		'Failed to encrypt field value via REST API',
		'Conditional evaluation exceeded maximum depth (circular dependency?)',
		'Circular dependency detected in conditional logic',
		'Provider connection removed',
		'Conditional evaluation error',
		'Failed to encrypt form field',
		'Potential form manipulation detected in conditional fields',
		'Form registry registration failed',
		'Form registry invalid configuration',
		'Provider webhooks changed',
		'Unknown provider schema field type',
		'Exception occurred',
	);

	/**
	 * Debug log for this installation.
	 *
	 * @var string
	 */
	private string $log_file;

	/** Maximum debug log size before a new log is started. */
	private const MAX_LOG_BYTES = 1024 * 1024;

	/**
	 * Singleton instance
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Constructor
	 *
	 * Initializes the error handler with the configured log level.
	 */
	public function __construct() {
		$this->log_level = $this->get_log_level();
		$this->log_file  = self::debug_log_path();
	}

	/** Resolve the installation-specific debug file used for diagnostics and uninstall. */
	public static function debug_log_path(): string {
		return get_temp_dir() . 'campaignbridge-' . hash( 'sha256', ABSPATH . '|' . get_current_blog_id() ) . '.log';
	}

	/**
	 * Get singleton instance
	 */
	private static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Handle exceptions gracefully
	 *
	 * @param \Throwable $exception The exception to handle.
	 * @param string     $context  Additional context information.
	 * @return void
	 */
	public function handle_exception( \Throwable $exception, string $context = '' ): void {
		$this->error(
			'Exception occurred',
			array( 'line' => $exception->getLine() )
		);

		// In production, show user-friendly error.
		if ( ! WP_DEBUG ) {
			wp_die(
				esc_html__( 'An error occurred. Please try again or contact support.', 'campaignbridge' ),
				esc_html__( 'Error', 'campaignbridge' ),
				array( 'response' => 500 )
			);
		}
	}

	/**
	 * Safe operation wrapper
	 *
	 * @param callable $operation Function to execute.
	 * @param string   $context   Operation context for logging.
	 * @return mixed
	 */
	public function safe_operation( callable $operation, string $context = '' ) {
		try {
			return $operation();
		} catch ( \Throwable $e ) {
			$this->handle_exception( $e, $context );
			return null;
		}
	}

	/**
	 * Debug level logging
	 *
	 * @param string               $message Log message.
	 * @param array<string, mixed> $context Additional context.
	 * @return void
	 */
	public static function debug( string $message, array $context = array() ): void {
		self::get_instance()->log( self::LOG_LEVEL_DEBUG, $message, $context );
	}

	/**
	 * Info level logging
	 *
	 * @param string               $message Log message.
	 * @param array<string, mixed> $context Additional context.
	 * @return void
	 */
	public static function info( string $message, array $context = array() ): void {
		self::get_instance()->log( self::LOG_LEVEL_INFO, $message, $context );
	}

	/**
	 * Warning level logging
	 *
	 * @param string               $message Log message.
	 * @param array<string, mixed> $context Additional context.
	 * @return void
	 */
	public static function warning( string $message, array $context = array() ): void {
		self::get_instance()->log( self::LOG_LEVEL_WARNING, $message, $context );
	}

	/**
	 * Error level logging
	 *
	 * @param string               $message Log message.
	 * @param array<string, mixed> $context Additional context.
	 * @return void
	 */
	public static function error( string $message, array $context = array() ): void {
		self::get_instance()->log( self::LOG_LEVEL_ERROR, $message, $context );
	}

	/**
	 * Core logging method
	 *
	 * @param int                  $level   Log level.
	 * @param string               $message Log message.
	 * @param array<string, mixed> $context Additional context.
	 * @return void
	 */
	private function log( int $level, string $message, array $context = array() ): void {
		if ( ! $this->should_log( $level ) ) {
			return;
		}

		// Rate limit high-frequency log writes to prevent log flooding.
		if ( $this->should_rate_limit_log( $level, $message ) ) {
			return;
		}

		// Sanitize context data to prevent log injection and reduce memory usage.
		$sanitized_context = $this->sanitize_log_context( $context );

		$log_entry = array(
			'timestamp' => current_time( 'mysql' ),
			'level'     => $this->get_level_name( $level ),
			'message'   => in_array( $message, self::EVENTS, true ) ? $message : 'Diagnostic event',
			'context'   => $sanitized_context,
			'user_id'   => get_current_user_id(),
		);

		$log_line = wp_json_encode( $log_entry ) . PHP_EOL;

		if ( WP_DEBUG ) {
			clearstatcache( true, $this->log_file );
			$append = ! is_file( $this->log_file ) || filesize( $this->log_file ) < self::MAX_LOG_BYTES;
			file_put_contents( $this->log_file, $log_line, LOCK_EX | ( $append ? FILE_APPEND : 0 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents,CampaignBridge.Standard.Sniffs.Logging.DirectLogging.DirectLoggingFunction -- Bounded installation-specific debug diagnostics.
		} else {
			error_log( $log_line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log,CampaignBridge.Standard.Sniffs.Logging.DirectLogging.DirectLoggingFunction -- Central structured diagnostic logging.
		}
	}

	/**
	 * Rate limit log writes to prevent log flooding
	 *
	 * @param int    $level   Log level.
	 * @param string $message Log message.
	 * @return bool True if log should be rate limited.
	 */
	private function should_rate_limit_log( int $level, string $message ): bool {
		// Only rate limit debug and info messages in production.
		if ( ! WP_DEBUG && $level <= self::LOG_LEVEL_INFO ) {
			static $last_log_time = 0;
			$current_time         = time();

			// Allow only one log entry per second for low-level messages.
			if ( $current_time - $last_log_time < 1 ) {
				return true;
			}

			$last_log_time = $current_time;
		}

		return false;
	}

	/**
	 * Sanitize log context data
	 *
	 * @param array<string, mixed> $context Raw context data.
	 * @return array<string, mixed> Sanitized context data.
	 */
	private function sanitize_log_context( array $context ): array {
		$sanitized = array();
		foreach ( array( 'version', 'processed', 'batches', 'execution_time', 'errors', 'attempts', 'attempt', 'user_id', 'line', 'field_count', 'issue_count', 'changed', 'failed' ) as $key ) {
			$value = $context[ $key ] ?? null;
			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
				$sanitized[ $key ] = $value;
			}
		}
		foreach ( array(
			'provider' => array( 'mailchimp', 'html' ),
			'method'   => array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD' ),
			'action'   => array( 'enable', 'disable', 'rotate' ),
		) as $key => $allowed ) {
			if ( in_array( $context[ $key ] ?? null, $allowed, true ) ) {
				$sanitized[ $key ] = $context[ $key ];
			}
		}
		return $sanitized;
	}

	/**
	 * Check if message should be logged based on level
	 *
	 * @param int $level Log level to check.
	 * @return bool
	 */
	private function should_log( int $level ): bool {
		return $level >= $this->log_level;
	}

	/**
	 * Get log level name
	 *
	 * @param int $level Log level.
	 * @return string
	 */
	private function get_level_name( int $level ): string {
		return match ( $level ) {
			self::LOG_LEVEL_DEBUG   => 'DEBUG',
			self::LOG_LEVEL_INFO    => 'INFO',
			self::LOG_LEVEL_WARNING => 'WARNING',
			self::LOG_LEVEL_ERROR   => 'ERROR',
			default                 => 'UNKNOWN',
		};
	}

	/**
	 * Get current log level from settings
	 *
	 * @return int
	 */
	private function get_log_level(): int {
		// During early WordPress loading, be permissive to prevent initialization errors.
		$has_user_context = function_exists( 'wp_get_current_user' ) && function_exists( 'current_user_can' );

		if ( $has_user_context ) {
			$current_user = \wp_get_current_user();
			$user_loaded  = $current_user->exists();

			if ( $user_loaded ) {
				// Security: Only allow admin users to access log level settings.
				if ( ! \current_user_can( 'campaignbridge_manage' ) ) {
					return self::LOG_LEVEL_ERROR; // Default to most restrictive level for non-admins.
				}
			} else {
				// User not loaded yet - use restrictive logging during initialization.
				return self::LOG_LEVEL_ERROR;
			}
		} else {
			// WordPress functions not available - use restrictive logging.
			return self::LOG_LEVEL_ERROR;
		}

		$level = \CampaignBridge\Core\Storage::get_option( 'campaignbridge_log_level', 'INFO' );

		return match ( strtoupper( $level ) ) {
			'DEBUG'   => self::LOG_LEVEL_DEBUG,
			'INFO'    => self::LOG_LEVEL_INFO,
			'WARNING' => self::LOG_LEVEL_WARNING,
			'ERROR'   => self::LOG_LEVEL_ERROR,
			default   => self::LOG_LEVEL_INFO,
		};
	}
}
