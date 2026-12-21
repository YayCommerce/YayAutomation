<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Workflow\Core\Runtime\StaleTest;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;

/** A test run whose request died ends Failed where it is read; a fresh test and a live run are left alone. */
final class StaleTestTest extends TestCase {

    /** @var FakeRunRepository */
    private $runs;

    /** @var int "Now": ten minutes after 10:00:00 GMT, when the runs started. */
    private $now;

    protected function setUp(): void {
        $this->runs = new FakeRunRepository();
        $this->now  = strtotime( '2026-10-12 10:10:00 UTC' );
        $GLOBALS['yaymatik_test_filters']['yaymatik_run_failed'] = [
            function (): void {
                $this->fail( 'A stale test run must not start Workflow run failed.' );
            },
        ];
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_filters']['yaymatik_run_failed'] );
    }

    /**
     * A run of `$mode` in `$status` that started at `$started` GMT, with one step still running.
     *
     * @param string $mode
     * @param string $status
     * @param string $started
     */
    private function started( string $mode, string $status, string $started = '2026-10-12 10:00:00' ): int {
        $id                                    = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 3,
                'mode'        => $mode,
            ]
        );
        $this->runs->runs[ $id ]['status']     = $status;
        $this->runs->runs[ $id ]['started_at'] = $started;
        $this->runs->start_step( $id, 'act', 0, [] );
        return $id;
    }

    private function closed( int $id ): array {
        return StaleTest::close( $this->runs, $this->runs->find_run( $id ), $this->now );
    }

    public function test_a_stale_test_run_reads_failed_with_its_open_steps_closed(): void {
        foreach ( [ RunStore::STATUS_QUEUED, RunStore::STATUS_RUNNING ] as $status ) {
            $id  = $this->started( RunStore::MODE_TEST, $status );
            $run = $this->closed( $id );

            $this->assertSame( [ RunStore::STATUS_FAILED, 'The test run stopped before it finished.' ], [ $run['status'], $run['error'] ], $status );
            $step = $this->runs->steps( $id )[0];
            $this->assertSame( [ RunStepStore::STATUS_FAILED, 'The test run stopped before it finished.' ], [ $step['status'], $step['error'] ], $status );
        }
    }

    public function test_a_fresh_test_run_is_left_alone(): void {
        $id = $this->started( RunStore::MODE_TEST, RunStore::STATUS_RUNNING, '2026-10-12 10:06:00' );

        $this->assertSame( RunStore::STATUS_RUNNING, $this->closed( $id )['status'] );
        $this->assertSame( RunStepStore::STATUS_RUNNING, $this->runs->steps( $id )[0]['status'] );
    }

    public function test_a_live_run_is_left_alone_however_old(): void {
        $id = $this->started( RunStore::MODE_LIVE, RunStore::STATUS_RUNNING );

        $this->assertSame( RunStore::STATUS_RUNNING, $this->closed( $id )['status'] );
        $this->assertSame( RunStepStore::STATUS_RUNNING, $this->runs->steps( $id )[0]['status'] );
    }

    public function test_a_finished_test_run_is_left_alone(): void {
        $id = $this->started( RunStore::MODE_TEST, RunStore::STATUS_COMPLETED );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->closed( $id )['status'] );
    }
}
