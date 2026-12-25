<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Runtime\DueChangeJob;
use YayMatik\Workflow\Core\Runtime\DueChanges;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStore;

/** `yaymatik_due_changed`: reports gather without a query, then become jobs only for items a live run follows. */
final class DueChangesTest extends TestCase {

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeDueItems */
    private $plugin;

    /** @var string[]|null */
    private $active = [ FakeDueItems::TRIGGER ];

    /** @var string[] Step ids looked up. */
    private $looked = [];

    /** @var array[] [ at, hook, args ] per job queued. */
    private $jobs = [];

    /** @var DueChanges */
    private $changes;

    /** @var string */
    private $log;

    /** @var string|false */
    private $old_log;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '21' ];
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->log                        = (string) tempnam( sys_get_temp_dir(), 'yaymatik-log' );
        $this->old_log                    = ini_set( 'error_log', $this->log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Logger writes to the PHP error log without WooCommerce.
        $this->runs                       = new FakeRunRepository();
        $this->plugin                     = new FakeDueItems();
        $steps                            = [
            FakeDueItems::TRIGGER => $this->plugin->trigger(),
            'act'                 => new FakeStep( 'act' ),
        ];
        $this->changes                    = new DueChanges(
            $this->runs,
            new FakeClock(),
            fn() => $this->active,
            function ( string $id ) use ( $steps ) {
                $this->looked[] = $id;
                return $steps[ $id ] ?? null;
            },
            function ( int $at, string $hook, array $args ) {
                $this->jobs[] = [ $at, $hook, $args ];
            }
        );
    }

    protected function tearDown(): void {
        ini_set( 'error_log', (string) $this->old_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
        unlink( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        unset( $GLOBALS['yaymatik_test_options'], $GLOBALS['yaymatik_test_did_action'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    /**
     * A waiting run of workflow 9 linked to each item.
     *
     * @param string[] $ids
     */
    private function followed( array $ids ): void {
        foreach ( $ids as $i => $id ) {
            $this->runs->runs[ $i + 1 ]  = [
                'id'     => $i + 1,
                'status' => RunStore::STATUS_WAITING,
            ];
            $this->runs->links[ $i + 1 ] = [ 9, DueRunStore::hash( FakeDueItems::TRIGGER, $id ), '2027-03-10' ];
        }
    }

    /** @return string[][] The ids of each job queued. */
    private function job_ids(): array {
        return array_map( fn( array $job ) => $job[2][1], $this->jobs );
    }

    public function test_a_bad_id_or_a_trigger_no_active_workflow_uses_is_dropped_without_a_query(): void {
        $this->changes->report( FakeDueItems::TRIGGER, 'jane@example.com' );
        $this->changes->report( FakeDueItems::TRIGGER, str_repeat( 'a', 65 ) );
        $this->changes->report( 'other_trigger', '1' );
        $this->changes->report( FakeDueItems::TRIGGER, 7 );
        $this->changes->shutdown();

        $this->assertSame( 0, $this->runs->live_lookups );
        $this->assertSame( [], $this->looked );
        $this->assertSame( [], $GLOBALS['wpdb']->calls );
    }

    public function test_active_ids_that_cant_be_read_count_as_active(): void {
        $this->active = null;
        $this->followed( [ '1' ] );
        $this->changes->report( FakeDueItems::TRIGGER, '1' );
        $this->changes->shutdown();

        $this->assertSame( [ [ '1' ] ], $this->job_ids() );
    }

    public function test_reports_before_init_touch_no_registry_and_stay_until_init(): void {
        $GLOBALS['yaymatik_test_did_action'] = [ 'init' => 0 ];
        $ids                                 = array_map( fn( int $i ) => (string) $i, range( 1, 600 ) );
        $this->followed( $ids );
        foreach ( $ids as $id ) {
            $this->changes->report( FakeDueItems::TRIGGER, $id );
        }
        $this->assertSame( [], $this->looked, 'no step registry before init' );
        $this->assertSame( [], $this->jobs );

        $GLOBALS['yaymatik_test_did_action'] = [ 'init' => 1 ];
        $this->changes->report( FakeDueItems::TRIGGER, '601' );
        $this->assertCount( 12, $this->jobs, '600 items followed, in jobs of 50' );
    }

    public function test_after_init_500_reports_flush_early(): void {
        $ids = array_map( fn( int $i ) => (string) $i, range( 1, 500 ) );
        $this->followed( $ids );
        foreach ( $ids as $id ) {
            $this->changes->report( FakeDueItems::TRIGGER, $id );
        }

        $this->assertCount( 10, $this->jobs );
        $this->assertSame( 3, $this->runs->live_lookups, '200 hashes per lookup' );
        $this->changes->shutdown();
        $this->assertCount( 10, $this->jobs, 'nothing left for shutdown' );
    }

    public function test_a_trigger_that_isnt_a_due_trigger_is_dropped_at_the_flush(): void {
        $this->active = [ 'act' ];
        $this->changes->report( 'act', '1' );
        $this->changes->shutdown();

        $this->assertSame( [ 'act' ], $this->looked );
        $this->assertSame( 0, $this->runs->live_lookups );
    }

    public function test_duplicates_merge_and_items_with_no_live_run_get_no_job(): void {
        $this->followed( [ '1' ] );
        $this->runs->runs[2]  = [
            'id'     => 2,
            'status' => RunStore::STATUS_COMPLETED,
        ];
        $this->runs->links[2] = [ 9, DueRunStore::hash( FakeDueItems::TRIGGER, '2' ), '2027-03-10' ];
        foreach ( [ '1', '1', '2', '3', '1' ] as $id ) {
            $this->changes->report( FakeDueItems::TRIGGER, $id );
        }
        $this->changes->shutdown();

        $this->assertSame(
            [
                [
                    0 => FakeDueItems::TRIGGER,
                    1 => [ '1' ],
                    2 => 0,
                    3 => 0,
                ],
            ],
            array_column( $this->jobs, 2 )
        );
        $this->assertSame( DueChangeJob::HOOK, $this->jobs[0][1] );
        $this->assertSame( [], $this->plugin->finds );
    }

    public function test_120_items_make_3_jobs_and_50_long_ids_fit_action_schedulers_args(): void {
        $ids = array_map( fn( int $i ) => str_pad( (string) $i, 64, 'x' ), range( 1, 120 ) );
        $this->followed( $ids );
        foreach ( $ids as $id ) {
            $this->changes->report( FakeDueItems::TRIGGER, $id );
        }
        $this->changes->shutdown();

        $this->assertSame( [ 50, 50, 20 ], array_map( 'count', $this->job_ids() ) );
        $this->assertLessThan( 8000, strlen( (string) wp_json_encode( $this->jobs[0][2] ) ) );
    }

    public function test_an_unread_lookup_still_queues_every_item(): void {
        $this->runs->live_fails = true;
        $this->changes->report( FakeDueItems::TRIGGER, '1' );
        $this->changes->shutdown();

        $this->assertSame( [ [ '1' ] ], $this->job_ids() );
    }

    public function test_a_throw_at_shutdown_is_logged_not_thrown(): void {
        $changes = new DueChanges(
            $this->runs,
            new FakeClock(),
            fn() => $this->active,
            function () {
                throw new \RuntimeException( 'registry broke' );
            },
            function () {}
        );
        $changes->report( FakeDueItems::TRIGGER, '1' );
        $changes->shutdown();

        $this->assertStringContainsString( 'Could not queue due-date changes: registry broke', (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    }

    public function test_a_report_without_an_item_or_a_throw_in_an_early_flush_never_reaches_the_plugin(): void {
        do_action( DueChanges::HOOK, FakeDueItems::TRIGGER );
        $this->changes->report( FakeDueItems::TRIGGER );

        $changes = new DueChanges(
            $this->runs,
            new FakeClock(),
            fn() => $this->active,
            function () {
                throw new \RuntimeException( 'registry broke' );
            },
            function () {}
        );
        foreach ( range( 1, 500 ) as $i ) {
            $changes->report( FakeDueItems::TRIGGER, (string) $i );
        }
        $this->assertStringContainsString( 'Could not queue due-date changes: registry broke', (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    }

    public function test_before_db_21_nothing_is_looked_up(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '20' ];
        $this->followed( [ '1' ] );
        $this->changes->report( FakeDueItems::TRIGGER, '1' );
        $this->changes->shutdown();

        $this->assertSame( 0, $this->runs->live_lookups );
        $this->assertSame( [], $this->jobs );
    }
}
