<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeLock;
use YayMatik\Workflow\Core\Runtime\RefusedStarts;

/** The refused-starts counter: adds up under a lock, restarts with a new activation, is read for the overview and forgotten. */
final class RefusedStartsTest extends TestCase {

    private const SINCE = 1790841600;

    /** @var FakeLock */
    private $lock;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [];
        $this->lock                       = new FakeLock();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'], $GLOBALS['yaymatik_test_db'] );
    }

    private function workflow( ?string $activated_at = '2026-10-01T08:00:00Z' ): array {
        return [
            'id'          => '4',
            'activatedAt' => $activated_at,
            'settings'    => [
                'runLimit' => [
                    'perHour' => 1,
                    'perDay'  => null,
                ],
            ],
        ];
    }

    public function test_two_writes_add_up_and_the_last_time_is_the_latest(): void {
        RefusedStarts::add( $this->lock, 4, self::SINCE, 3, 100 );
        RefusedStarts::add( $this->lock, 4, self::SINCE, 2, 200 );

        $this->assertSame(
            [
                'count' => 5,
                'last'  => 200,
            ],
            RefusedStarts::of( $this->workflow() )
        );
        $this->assertSame( [ 'yaymatik_run_limit_4', 'yaymatik_run_limit_4' ], $this->lock->taken );
        $this->assertSame( [], $this->lock->held, 'released' );
    }

    public function test_a_write_by_another_process_since_this_ones_last_is_not_lost(): void {
        // The options table, and this process's cached copy of it.
        $GLOBALS['yaymatik_test_db'] = [];
        RefusedStarts::add( $this->lock, 4, self::SINCE, 1, 100 );
        // Another request adds 50 without this process hearing of it.
        $GLOBALS['yaymatik_test_db']['yaymatik_run_limit_refused_4'] = [
            'since' => self::SINCE,
            'count' => 51,
            'last'  => 150,
        ];
        RefusedStarts::add( $this->lock, 4, self::SINCE, 1, 200 );

        $this->assertSame( 52, $GLOBALS['yaymatik_test_db']['yaymatik_run_limit_refused_4']['count'] );
        $this->assertSame( 52, RefusedStarts::of( $this->workflow() )['count'] );
        unset( $GLOBALS['yaymatik_test_db'] );
    }

    public function test_a_new_activation_starts_the_count_again(): void {
        RefusedStarts::add( $this->lock, 4, self::SINCE, 3, 100 );
        RefusedStarts::add( $this->lock, 4, self::SINCE + 86400, 1, 300 );

        $this->assertNull( RefusedStarts::of( $this->workflow() ), 'the old count is not shown for the new activation' );
        $this->assertSame( 1, RefusedStarts::of( $this->workflow( '2026-10-02T08:00:00Z' ) )['count'] );
    }

    public function test_a_workflow_that_is_off_keeps_its_count(): void {
        RefusedStarts::add( $this->lock, 4, self::SINCE, 3, 100 );

        $this->assertSame( 3, RefusedStarts::of( $this->workflow( null ) )['count'] );
    }

    public function test_a_workflow_without_a_limit_shows_no_count(): void {
        RefusedStarts::add( $this->lock, 4, self::SINCE, 3, 100 );
        $workflow                                    = $this->workflow();
        $workflow['settings']['runLimit']['perHour'] = null;

        $this->assertNull( RefusedStarts::of( $workflow ) );
    }

    public function test_nothing_counted_reads_as_null(): void {
        $this->assertNull( RefusedStarts::of( $this->workflow() ) );
    }

    public function test_forget_deletes_the_counter(): void {
        RefusedStarts::add( $this->lock, 4, self::SINCE, 3, 100 );
        RefusedStarts::forget( 4 );

        $this->assertNull( RefusedStarts::of( $this->workflow() ) );
    }
}
