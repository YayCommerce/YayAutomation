<?php
namespace YayMatik\Tests\Unit\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Actions\StopWaitingRuns;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** Stop waiting runs: which runs it finds for the run's customer, the one conditional UPDATE, and a test run that ends none. */
final class StopWaitingRunsTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db                           = new FakeWpdb();
        $GLOBALS['wpdb']                    = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the stores read the global.
        $GLOBALS['yaymatik_test_order_ids'] = [ 31 ];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_order_ids'], $GLOBALS['yaymatik_test_order_queries'], $GLOBALS['yaymatik_test_comment_queries'] );
    }

    /**
     * The scope of run 9, whose customer is this order's.
     *
     * @param string $email
     * @param int    $user_id
     */
    private static function scope( string $email, int $user_id = 0 ): Scope {
        $customer = new \WC_Order(
            [
                'billing_email' => $email,
                'customer_id'   => $user_id,
            ]
        );
        $scope    = new Scope( [ 'trigger' => [ 'customer' => new Ref( 'customer', 'order:31' ) ] ], new RefResolver( [ 'customer' => fn() => $customer ] ) );
        $scope->set_current_step( 9, 'stop', 'stop', '' );
        return $scope;
    }

    /** The SQL of every call. */
    private function sql(): array {
        return array_values( array_filter( array_column( $this->db->calls, 1 ), 'is_string' ) );
    }

    /**
     * The one query that finds the waiting runs.
     *
     * @param array $sql
     */
    private static function select( array $sql ): string {
        return array_values( preg_grep( '/^SELECT id FROM `wp_yaymatik_runs` WHERE status/', $sql ) )[0] ?? '';
    }

    public function test_it_keeps_positive_workflow_ids_once_and_needs_one(): void {
        $step = new StopWaitingRuns();

        $this->assertSame( [ 'workflows' => [ 3, 4 ] ], $step->sanitize( [ 'workflows' => [ '3', 3, 0, -2, 'x', 4.0, 4 ] ] ) );
        $this->assertSame( [ 'workflows' => [] ], $step->sanitize( [ 'workflows' => 'all' ] ) );
        $this->assertCount( 50, $step->sanitize( [ 'workflows' => range( 1, 60 ) ] )['workflows'] );
        $this->assertSame( 'Stop waiting runs needs at least one workflow.', $step->validate( $step->sanitize( [] ) )->get_error_message() );
        $this->assertTrue( $step->validate( [ 'workflows' => [ 3 ] ] ) );
        $this->assertSame( [], $step->fields()[0]->to_array()['options'] ?? [], 'no workflow names in the catalog' );
        $this->assertTrue( $step->has_effects() );
        $this->assertSame( [ 'customer' ], $step->requires() );
    }

    public function test_it_ends_the_persons_waiting_runs_in_the_chosen_workflows_but_its_own(): void {
        // Carts by email (none), the waiting runs, the workflow's name, the UPDATE, the step rows, unstarted due claims.
        $this->db->results = [ [], [ '41', '42' ], 'Win-back', 2, 1, [] ];

        $result = ( new StopWaitingRuns() )->run( self::scope( 'Ann@X.test', 5 ), [ 'workflows' => [ 3, 4 ] ] );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame( [ 'count' => 2 ], $result->outputs() );
        $sql    = $this->sql();
        $select = self::select( $sql );
        $this->assertStringStartsWith( "SELECT id FROM `wp_yaymatik_runs` WHERE status = 'waiting' AND subject IN ('order:31','user:5','" . TriggerClaimStore::email_key( 'ann@x.test' ) . "')", $select );
        $this->assertStringEndsWith( 'AND workflow_id IN (3,4) AND id <> 9 ORDER BY id LIMIT 500', $select );
        $updates = array_values( preg_grep( '/^UPDATE `wp_yaymatik_runs`/', $sql ) );
        $this->assertCount( 1, $updates );
        $this->assertMatchesRegularExpression( "/SET status = 'cancelled', error = 'Stopped by “Win-back” \\(run #9\\)\\.'.* WHERE id IN \\(41,42\\) AND status = 'waiting'$/", $updates[0] );
    }

    public function test_an_account_with_no_email_is_found_by_its_account_only(): void {
        $this->db->results = [ [ '41' ], 'Win-back', 1, 1, [] ];

        $result = ( new StopWaitingRuns() )->run( self::scope( '', 5 ), [ 'workflows' => [ 3 ] ] );

        $this->assertSame( [ 'count' => 1 ], $result->outputs() );
        $this->assertSame( 5, $GLOBALS['yaymatik_test_order_queries'][0]['customer'], 'its orders by the account alone' );
        $this->assertSame( [ [ 5 ] ], array_map( fn( array $query ) => [ $query['user_id'] ?? null ], $GLOBALS['yaymatik_test_comment_queries'] ), 'reviews by the account only' );
        $this->assertStringContainsString( "subject IN ('order:31','user:5')", self::select( $this->sql() ) );
        $this->assertEmpty( preg_grep( '/yaymatik_carts/', $this->sql() ), 'no carts by an empty email' );
    }

    public function test_a_guest_is_found_by_email(): void {
        $this->db->results = [ [ [ 'id' => '6' ] ], [] ];

        $result = ( new StopWaitingRuns() )->run( self::scope( 'ann@x.test' ), [ 'workflows' => [ 3 ] ] );

        $this->assertSame( [ 'count' => 0 ], $result->outputs() );
        $this->assertSame( 'ann@x.test', $GLOBALS['yaymatik_test_order_queries'][0]['customer'] );
        $this->assertStringContainsString( "subject IN ('order:31','cart:6','" . TriggerClaimStore::email_key( 'ann@x.test' ) . "')", self::select( $this->sql() ) );
        $this->assertEmpty( preg_grep( '/^UPDATE|w\\.name/', $this->sql() ), 'nothing found: no name read, no UPDATE' );
    }

    public function test_no_email_and_no_account_is_skipped_unread(): void {
        $result = ( new StopWaitingRuns() )->run( self::scope( 'not an email' ), [ 'workflows' => [ 3 ] ] );

        $this->assertTrue( $result->is_skipped() );
        $this->assertSame( 'The customer has no email address or account.', $result->message() );
        $this->assertSame( [], $this->sql() );
        $this->assertArrayNotHasKey( 'yaymatik_test_order_queries', $GLOBALS );
    }

    public function test_a_test_run_counts_the_runs_and_ends_none(): void {
        $this->db->results = [ [], [ '41', '42' ] ];

        $result = ( new StopWaitingRuns() )->test( self::scope( 'ann@x.test', 5 ), [ 'workflows' => [ 3 ] ] );

        $this->assertSame( [ 'count' => 2 ], $result->outputs() );
        $this->assertEmpty( preg_grep( '/^UPDATE/', $this->sql() ) );
        $this->assertTrue( ( new StopWaitingRuns() )->test( self::scope( '' ), [ 'workflows' => [ 3 ] ] )->is_skipped() );
    }
}
