<?php
namespace YayMatik\Tests\Unit\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Triggers\RunFailed;

/** Workflow run failed: one event per failure, never for an alert's own run, and no address in what it says. */
final class RunFailedTest extends TestCase {

    protected function setUp(): void {
        global $wpdb;
        $wpdb = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
    }

    protected function tearDown(): void {
        global $wpdb;
        $wpdb = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_filters']['yaymatik_run_failed'] );
    }

    /**
     * @param string $trigger_id
     * @param string $error
     */
    private static function failed_run( string $trigger_id, string $error = 'Could not send.' ): array {
        return [
            'id'            => '19',
            'workflow_id'   => '7',
            'version_id'    => '3',
            'trigger_id'    => $trigger_id,
            'subject'       => 'order:5',
            'status'        => 'failed',
            'position'      => null,
            'scope'         => null,
            'error'         => $error,
            'parent_run_id' => '0',
            'root_run_id'   => '19',
            'depth'         => '0',
        ];
    }

    private static function workflow(): array {
        return [
            'id'               => '7',
            'name'             => 'Order follow-up',
            'status'           => 'active',
            'live_graph'       => '{"nodes":[],"edges":[]}',
            'live_layout'      => null,
            'draft_graph'      => null,
            'draft_layout'     => null,
            'draft_updated_at' => null,
            'last_version_at'  => '2026-10-12 08:00:00',
            'updated_at'       => '2026-10-12 08:00:00',
            'activated_at'     => null,
        ];
    }

    public function test_each_failure_is_an_event_with_its_count(): void {
        $emitted = [];
        ( new RunFailed() )->listen(
            function ( array $args ) use ( &$emitted ) {
                $emitted[] = $args;
            }
        );

        do_action( 'yaymatik_run_failed', 19, 1 );
        do_action( 'yaymatik_run_failed', 19, 2 );

        $this->assertSame(
            [
                [
                    'run_id' => 19,
                    'count'  => 1,
                ],
                [
                    'run_id' => 19,
                    'count'  => 2,
                ],
            ],
            $emitted
        );
    }

    public function test_a_failed_run_starts_the_alert_with_its_id(): void {
        global $wpdb;
        $wpdb->results = [ self::failed_run( 'order_paid' ) ];

        $this->assertSame( [ 'run_id' => 19 ], ( new RunFailed() )->context( [ 'run_id' => 19 ] ) );
    }

    public function test_the_run_of_any_alert_workflow_starts_nothing(): void {
        global $wpdb;
        $wpdb->results = [ self::failed_run( 'run_failed' ) ];

        $this->assertNull( ( new RunFailed() )->context( [ 'run_id' => 19 ] ) );
    }

    public function test_a_failed_test_run_starts_no_alert(): void {
        global $wpdb;
        $wpdb->results = [ [ 'mode' => 'test' ] + self::failed_run( 'order_paid' ) ];

        $this->assertNull( ( new RunFailed() )->context( [ 'run_id' => 19 ] ) );
    }

    public function test_a_run_that_is_gone_starts_nothing(): void {
        $this->assertNull( ( new RunFailed() )->context( [ 'run_id' => 19 ] ) );
    }

    public function test_the_facts_name_the_workflow_and_link_the_run_and_hide_every_address(): void {
        global $wpdb;
        $wpdb->results = [ self::failed_run( 'order_paid', 'Could not send to jane@example.com and "bo@x.co".' ), [ self::workflow() ] ];

        $facts = ( new RunFailed() )->refs( [ 'run_id' => 19 ] );

        $this->assertSame( 'Order follow-up', $facts['workflow_name'] );
        $this->assertSame( 'Could not send to [email] and "[email]".', $facts['error'] );
        $this->assertSame( '', $facts['step'], 'no failed row, no step name' );
        $this->assertStringEndsWith( 'admin.php?page=yaymatik#/workflows/7?run=19', $facts['run_url'] );
    }

    public function test_the_failed_step_is_the_row_with_the_runs_error_not_a_later_continued_one(): void {
        global $wpdb;
        $graph         = [
            'nodes' => [
                [
                    'id'   => 'loop',
                    'kind' => 'action',
                    'data' => [
                        'block'  => 'for_each',
                        'config' => [],
                    ],
                ],
                [
                    'id'   => 'body',
                    'kind' => 'action',
                    'data' => [
                        'block'  => 'send_email',
                        'config' => [],
                    ],
                ],
            ],
        ];
        $failed_row    = [
            'id'        => '4',
            'run_id'    => '19',
            'step_id'   => 'loop',
            'iteration' => '0',
            'attempt'   => '1',
            'status'    => 'failed',
            'error'     => 'Could not send.',
        ];
        $version       = [
            'id'          => '3',
            'workflow_id' => '7',
            'action'      => 'activated',
            'graph'       => wp_json_encode( $graph ),
            'layout'      => null,
            'user_id'     => '1',
            'created_at'  => '2026-10-12 08:00:00',
            'updated_at'  => '2026-10-12 08:00:00',
        ];
        $wpdb->results = [ self::failed_run( 'order_paid' ), [ self::workflow() ], $failed_row, $version ];

        $facts = ( new RunFailed() )->refs( [ 'run_id' => 19 ] );

        $this->assertSame( 'For each', $facts['step'], 'the body step that went on is not the one the run failed at' );
        $sql = $wpdb->calls[2][1];
        $this->assertStringContainsString( "status = 'failed' AND error = 'Could not send.' ORDER BY id DESC LIMIT 1", $sql );
        $this->assertStringNotContainsString( 'input', $sql );
        $this->assertStringNotContainsString( 'output', $sql );
    }

    public function test_the_subject_is_the_failed_run(): void {
        $this->assertSame( 'run:19', ( new RunFailed() )->subject( [ 'run_id' => 19 ] ) );
    }
}
