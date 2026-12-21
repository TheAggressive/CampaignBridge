<?php
/**
 * Campaign custom-table migration tests.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Tests\Integration;

use CampaignBridge\Core\Storage;
use CampaignBridge\Repository\Campaign_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\Tests\Helpers\Test_Case;

/** Proves schema upgrades are restartable and forward-safe. */
final class Campaign_Schema_Migration_Test extends Test_Case {
	/** Start each test with the pre-custom-table schema state. */
	public function set_up(): void {
		parent::set_up();
		$this->drop_tables();
		Storage::delete_option( Schema_Manager::OPTION );
	}

	/** Restore the installed plugin schema for tests that follow. */
	public function tear_down(): void {
		$this->drop_tables();
		Storage::delete_option( Schema_Manager::OPTION );
		Schema_Manager::migrate();
		parent::tear_down();
	}

	/** Fresh installs create every site-local table and stamp the version. */
	public function test_fresh_install_creates_expected_schema(): void {
		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );

		foreach ( Schema_Manager::table_names() as $table ) {
			self::assertTrue( $this->table_exists( $table ), $table );
		}
	}

	/** Version zero is the previous state and upgrades without data loss. */
	public function test_upgrade_from_previous_schema_state(): void {
		Storage::update_option( Schema_Manager::OPTION, 0 );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );
	}

	/** Version 1 gains the snapshot envelope column without losing snapshot rows. */
	public function test_upgrade_from_version_one_adds_the_envelope_column(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$table = Schema_Manager::table( 'campaign_snapshots' );
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN envelope" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the version-1 shape.
		$wpdb->insert(
			$table,
			array(
				'id'                   => 'legacy-snapshot',
				'data_version'         => 1,
				'campaign_id'          => 'legacy-campaign',
				'revision'             => 1,
				'review_input'         => '{}',
				'artifact_html'        => '<p>Legacy</p>',
				'artifact_text'        => 'Legacy',
				'assets_json'          => '[]',
				'artifact_fingerprint' => 'sha256:' . str_repeat( 'a', 64 ),
				'compiler_version'     => '1',
				'profile_version'      => 'universal@1',
				'created_at'           => '2026-01-01 00:00:00',
			)
		);
		Storage::update_option( Schema_Manager::OPTION, 1 );
		self::assertFalse( Schema_Manager::is_current() );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );
		self::assertContains( 'envelope', $wpdb->get_col( "DESCRIBE {$table}", 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		self::assertSame( 'legacy-snapshot', $wpdb->get_var( "SELECT id FROM {$table} WHERE envelope IS NULL" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
	}

	/** Version 2 gains the campaign delivery-time column; existing campaigns stay readable. */
	public function test_upgrade_from_version_two_adds_the_scheduled_for_column(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$table = Schema_Manager::table( 'campaigns' );
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN scheduled_for" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the version-2 shape.
		$wpdb->insert(
			$table,
			array(
				'id'            => 'legacy-campaign',
				'data_version'  => 1,
				'state'         => 'provider_draft',
				'version'       => 5,
				'owner_user_id' => 7,
				'template_id'   => 42,
				'created_at'    => '2026-01-01 00:00:00',
				'updated_at'    => '2026-01-02 00:00:00',
			)
		);
		Storage::update_option( Schema_Manager::OPTION, 2 );
		self::assertFalse( Schema_Manager::is_current() );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );
		self::assertContains( 'scheduled_for', $wpdb->get_col( "DESCRIBE {$table}", 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		$campaign = ( new Campaign_Repository() )->get( 'legacy-campaign' );
		self::assertSame( array( 'provider_draft', 5, null ), array( $campaign?->state(), $campaign?->version(), $campaign?->scheduled_for() ) );
	}

	/** Version 3 gains the campaign approver column; existing approvals stay readable without one. */
	public function test_upgrade_from_version_three_adds_the_approver_column(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$table = Schema_Manager::table( 'campaigns' );
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN approved_by_user_id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the version-3 shape.
		$wpdb->insert(
			$table,
			array(
				'id'            => 'legacy-approved',
				'data_version'  => 1,
				'state'         => 'approved',
				'version'       => 4,
				'owner_user_id' => 7,
				'template_id'   => 42,
				'created_at'    => '2026-01-01 00:00:00',
				'updated_at'    => '2026-01-02 00:00:00',
			)
		);
		Storage::update_option( Schema_Manager::OPTION, 3 );
		self::assertFalse( Schema_Manager::is_current() );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertContains( 'approved_by_user_id', $wpdb->get_col( "DESCRIBE {$table}", 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		$campaign = ( new Campaign_Repository() )->get( 'legacy-approved' );
		self::assertSame( array( 'approved', null ), array( $campaign?->state(), $campaign?->approved_by_user_id() ) );
	}

	/** Version 5 audit events gain a unique insertion sequence; re-running changes nothing. */
	public function test_upgrade_from_version_five_numbers_existing_audit_events(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$table = Schema_Manager::table( 'audit_events' );
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX audit_created, DROP INDEX sequence_number, DROP COLUMN sequence_number" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the version-5 shape.
		self::assertNotContains( 'sequence_number', $wpdb->get_col( "DESCRIBE {$table}", 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		foreach ( array( 'legacy-c', 'legacy-a', 'legacy-b' ) as $id ) {
			$wpdb->insert(
				$table,
				array(
					'id'           => $id,
					'data_version' => 1,
					'action'       => 'campaign_create',
					'target_type'  => 'campaign',
					'target_id'    => 'legacy-campaign',
					'result'       => 'success',
					'context_json' => '{}',
					'created_at'   => '2026-01-01 00:00:00',
				)
			);
		}
		Storage::update_option( Schema_Manager::OPTION, 5 );
		self::assertFalse( Schema_Manager::is_current() );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );
		$numbers = $wpdb->get_col( "SELECT sequence_number FROM {$table} ORDER BY id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		self::assertCount( 3, $numbers );
		self::assertCount( 3, array_unique( $numbers ), 'Every existing event gets its own number.' );
		self::assertNotContains( '0', $numbers );

		self::assertTrue( Schema_Manager::migrate(), 'A repeated run is a no-op.' );
		self::assertSame( $numbers, $wpdb->get_col( "SELECT sequence_number FROM {$table} ORDER BY id" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.

		// Interrupted after the column was added but before the version was stamped.
		Storage::update_option( Schema_Manager::OPTION, 5 );
		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( $numbers, $wpdb->get_col( "SELECT sequence_number FROM {$table} ORDER BY id" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.

		$wpdb->insert(
			$table,
			array(
				'id'           => 'after-upgrade',
				'data_version' => 1,
				'action'       => 'campaign_snapshot',
				'target_type'  => 'campaign',
				'target_id'    => 'legacy-campaign',
				'result'       => 'success',
				'context_json' => '{}',
				'created_at'   => '2026-01-01 00:00:00',
			)
		);
		self::assertGreaterThan( max( array_map( 'intval', $numbers ) ), (int) $wpdb->get_var( "SELECT sequence_number FROM {$table} WHERE id = 'after-upgrade'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table and literal fixture.
	}

	/** Version 6 gains the jobs table without touching existing campaign data. */
	public function test_upgrade_from_version_six_adds_the_jobs_table(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$jobs      = Schema_Manager::table( 'jobs' );
		$campaigns = Schema_Manager::table( 'campaigns' );
		$wpdb->query( "DROP TABLE {$jobs}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the version-6 shape.
		$wpdb->insert(
			$campaigns,
			array(
				'id'            => 'legacy-scheduled',
				'data_version'  => 1,
				'state'         => 'scheduled',
				'version'       => 6,
				'owner_user_id' => 7,
				'template_id'   => 42,
				'created_at'    => '2026-01-01 00:00:00',
				'updated_at'    => '2026-01-02 00:00:00',
				'scheduled_for' => '2026-02-01 00:00:00',
			)
		);
		Storage::update_option( Schema_Manager::OPTION, 6 );
		self::assertFalse( Schema_Manager::is_current() );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );
		self::assertTrue( $this->table_exists( $jobs ) );
		self::assertSame( 'scheduled', ( new Campaign_Repository() )->get( 'legacy-scheduled' )?->state() );

		self::assertTrue( Schema_Manager::migrate(), 'A repeated run is a no-op.' );
		self::assertSame( '0', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$jobs}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
	}

	/** Version 7 gains the locks table; jobs already queued are kept. */
	public function test_upgrade_from_version_seven_adds_the_locks_table(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$locks = Schema_Manager::table( 'locks' );
		$jobs  = Schema_Manager::table( 'jobs' );
		$wpdb->query( "DROP TABLE {$locks}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the version-7 shape.
		$wpdb->insert(
			$jobs,
			array(
				'id'           => 'job-legacy',
				'data_version' => 1,
				'job_type'     => 'reconcile_campaign',
				'target_type'  => 'campaign',
				'target_id'    => 'campaign-one',
				'payload_json' => '{}',
				'state'        => 'queued',
				'attempts'     => 0,
				'max_attempts' => 5,
				'run_after'    => '2026-01-01 00:00:00',
				'created_at'   => '2026-01-01 00:00:00',
				'updated_at'   => '2026-01-01 00:00:00',
			)
		);
		Storage::update_option( Schema_Manager::OPTION, 7 );
		self::assertFalse( Schema_Manager::is_current() );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertTrue( Schema_Manager::migrate(), 'A repeated run is a no-op.' );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );
		self::assertTrue( $this->table_exists( $locks ) );
		self::assertSame( 'queued', ( new \CampaignBridge\Repository\Job_Repository() )->get( 'job-legacy' )?->state() );
	}

	/** Version 8 gains the campaign state index; existing campaigns are untouched. */
	public function test_upgrade_from_version_eight_adds_the_campaign_state_index(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$campaigns = Schema_Manager::table( 'campaigns' );
		$wpdb->query( "ALTER TABLE {$campaigns} DROP INDEX state_updated" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates the version-8 shape.
		$wpdb->insert(
			$campaigns,
			array(
				'id'            => 'legacy-sending',
				'data_version'  => 1,
				'state'         => 'sending',
				'version'       => 6,
				'owner_user_id' => 7,
				'template_id'   => 42,
				'created_at'    => '2026-01-01 00:00:00',
				'updated_at'    => '2026-01-02 00:00:00',
			)
		);
		Storage::update_option( Schema_Manager::OPTION, 8 );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertTrue( Schema_Manager::migrate(), 'A repeated run is a no-op.' );
		self::assertContains( 'state_updated', $wpdb->get_col( "SHOW INDEX FROM {$campaigns}", 2 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		self::assertSame( array( 'legacy-sending' ), array_map( static fn ( $campaign ): string => $campaign->id(), ( new Campaign_Repository() )->watched( array( 'sending' ), 10 ) ) );
	}

	/** Version 10 gains retention indexes without running cleanup. */
	public function test_upgrade_from_version_ten_preserves_old_history(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$audits = new \CampaignBridge\Repository\Audit_Event_Repository();
		$jobs   = new \CampaignBridge\Repository\Job_Repository();
		$old    = '2024-01-01T00:00:00Z';
		$event  = \CampaignBridge\Domain\Campaign\Audit_Event::from_array( array(
			'schema_version' => 1,
			'id'             => 'legacy-audit',
			'actor_user_id'  => 7,
			'action'         => 'campaign_create',
			'target_type'    => 'campaign',
			'target_id'      => 'legacy-campaign',
			'result'         => 'success',
			'context'        => array( 'version' => 1 ),
			'created_at'     => $old,
		) );
		$job = \CampaignBridge\Domain\Job\Job::create( 'legacy-job', 'fixture', 'site', 'campaigns', array(), 5, $old, $old )->to_array();
		$job['state'] = 'succeeded';
		self::assertTrue( $audits->add( $event ) );
		self::assertTrue( $jobs->add( \CampaignBridge\Domain\Job\Job::from_array( $job ) ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX audit_created', Schema_Manager::table( 'audit_events' ) ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX state_updated', Schema_Manager::table( 'jobs' ) ) );
		Storage::update_option( Schema_Manager::OPTION, 10 );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( Schema_Manager::SCHEMA_VERSION, Storage::get_option( Schema_Manager::OPTION ) );
		self::assertSame( $event->to_array(), $audits->get( 'legacy-audit' )?->to_array() );
		self::assertSame( $job, $jobs->get( 'legacy-job' )?->to_array() );
	}

	/** Product read paths and identity rules have their documented indexes. */
	public function test_expected_query_indexes_exist(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$expected = array(
			'campaigns'          => array( 'PRIMARY', 'owner_updated', 'state_updated' ),
			'campaign_snapshots' => array( 'PRIMARY', 'campaign_revision', 'expired_created' ),
			'remote_campaigns'   => array( 'PRIMARY', 'provider_remote' ),
			'delivery_attempts'  => array( 'PRIMARY', 'campaign_idempotency', 'campaign_created' ),
			'audit_events'       => array( 'PRIMARY', 'target_created', 'sequence_number', 'audit_created' ),
			'jobs'               => array( 'PRIMARY', 'dedupe_key', 'state_run', 'state_lease', 'target', 'state_updated' ),
			'locks'              => array( 'PRIMARY', 'expires_at' ),
			'webhook_receipts'   => array( 'PRIMARY', 'expires_at' ),
		);

		foreach ( $expected as $suffix => $indexes ) {
			$table = Schema_Manager::table( $suffix );
			$names = $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
			foreach ( $indexes as $index ) {
				self::assertContains( $index, $names, $table . ':' . $index );
			}
		}
	}

	/** Running the current migration repeatedly preserves existing rows. */
	public function test_repeated_migration_is_idempotent(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$table = Schema_Manager::table( 'campaigns' );
		$wpdb->insert(
			$table,
			array(
				'id'                 => 'migration-fixture',
				'data_version'       => 1,
				'state'              => 'draft',
				'version'            => 1,
				'owner_user_id'      => 1,
				'template_id'        => 1,
				'provider'           => null,
				'audience_reference' => null,
				'active_snapshot_id' => null,
				'created_at'         => '2026-01-01 00:00:00',
				'updated_at'         => '2026-01-01 00:00:00',
			)
		);

		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( 'migration-fixture', $wpdb->get_var( "SELECT id FROM {$table} WHERE id = 'migration-fixture'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table and literal fixture.
	}

	/** A current version with one missing table is treated as interrupted work. */
	public function test_partial_migration_recreates_missing_table(): void {
		global $wpdb;
		self::assertTrue( Schema_Manager::migrate() );
		$missing = Schema_Manager::table( 'campaign_snapshots' );
		$wpdb->query( "DROP TABLE {$missing}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		self::assertFalse( $this->table_exists( $missing ) );

		self::assertTrue( Schema_Manager::migrate() );
		self::assertTrue( $this->table_exists( $missing ) );
	}

	/** Newer schemas are not downgraded or destructively rewritten. */
	public function test_unknown_newer_schema_is_preserved(): void {
		Storage::update_option( Schema_Manager::OPTION, 99 );

		self::assertFalse( Schema_Manager::migrate() );
		self::assertSame( 99, Storage::get_option( Schema_Manager::OPTION ) );
		foreach ( Schema_Manager::table_names() as $table ) {
			self::assertFalse( $this->table_exists( $table ) );
		}
	}

	/** Malformed versions fail closed and remain available for operator repair. */
	public function test_malformed_schema_version_is_preserved(): void {
		Storage::update_option( Schema_Manager::OPTION, 'not-a-version' );

		self::assertFalse( Schema_Manager::migrate() );
		self::assertSame( 'not-a-version', Storage::get_option( Schema_Manager::OPTION ) );
	}

	/** Drop only the five allowlisted test tables. */
	private function drop_tables(): void {
		global $wpdb;
		foreach ( array_reverse( Schema_Manager::table_names() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test tables.
		}
	}

	/** Check the WordPress catalog for one exact table name. */
	private function table_exists( string $table ): bool {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors();
		$columns    = $wpdb->get_results( "DESCRIBE {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted test table.
		$wpdb->suppress_errors( $suppressed );
		return is_array( $columns ) && array() !== $columns;
	}
}
