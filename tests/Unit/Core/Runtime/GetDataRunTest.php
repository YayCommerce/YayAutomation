<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Actions\ForEachItem;
use YayMatik\Workflow\Actions\GetOrders;
use YayMatik\Workflow\Actions\SetVariable;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\Triggers\Interval;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/order-util-stub.php';

/** Get orders → For each: the list is a stored query read a page at a time, and a Wait inside resumes in the same item. */
final class GetDataRunTest extends TestCase {

    use LoopRuns;

    /** @var int[] Ids of the orders the fake store holds, newest first. */
    private $ids = [];

    protected function setUp(): void {
        $this->set_up_runs();
        $this->ids = [ 30, 20, 10 ];
        $store     = $this;
        $db        = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb']             = new class( $db, $store ) {
            /** @var string */
            public $prefix = 'wp_';
            /** @var string */
            public $posts = 'wp_posts';
            /** @var string */
            public $postmeta = 'wp_postmeta';
            /** @var string */
            public $last_error = '';
            /** @var FakeWpdb */
            private $db;
            /** @var GetDataRunTest */
            private $store;

            public function __construct( FakeWpdb $db, GetDataRunTest $store ) {
                $this->db    = $db;
                $this->store = $store;
            }

            public function prepare( $sql, ...$args ) {
                return $this->db->prepare( $sql, ...$args );
            }

            public function get_var( $sql ) {
                $ids = $this->store->visible( $sql );
                return false !== strpos( $sql, 'MAX(' ) ? ( $ids ? max( $ids ) : null ) : count( $ids );
            }

            public function get_col( $sql ) {
                $ids = $this->store->visible( $sql );
                rsort( $ids );
                if ( preg_match( '/AND b\.id < (\d+)/', $sql, $m ) ) {
                    $ids = array_values( array_filter( $ids, fn( $id ) => $id < (int) $m[1] ) );
                }
                preg_match( '/LIMIT (\d+)$/', $sql, $limit );
                return array_map( 'strval', array_slice( $ids, 0, (int) $limit[1] ) );
            }
        };
        $this->steps['get_orders']   = new GetOrders();
        $this->steps['set_variable'] = new SetVariable();
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        unset( $GLOBALS['yaymatik_test_options'] );
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }

    /**
     * The ids a query reads: the store's, up to the frozen `max_id`.
     *
     * @param string $sql
     * @return int[]
     */
    public function visible( string $sql ): array {
        return preg_match( '/b\.id <= (\d+)/', $sql, $m ) ? array_values( array_filter( $this->ids, fn( $id ) => $id <= (int) $m[1] ) ) : $this->ids;
    }

    /** Get orders → For each; body: read, then a wait in item 2 only, then Set variable of the list tag. */
    private function get_loop(): void {
        $this->steps['wait'] = new FakeStep( 'wait', fn( Scope $scope ) => 2 === $scope->get( 'loop.index' ) ? StepResult::wait( $this->clock->now + 3600 ) : StepResult::ok() );
        $this->graph(
            [
                'get'  => [
                    'get_orders',
                    [
                        'match' => 'all',
                        'rules' => [],
                        'sort'  => 'desc',
                    ],
                ],
                'loop' => [ 'for_each', [ 'source' => 'steps.get.orders' ] ],
                'read' => [ 'read', [], 'loop' ],
                'wait' => [ 'wait', [], 'loop' ],
                'set'  => [
                    'set_variable',
                    [
                        'name'  => 'x',
                        'type'  => 'text',
                        'value' => '[{{ steps.get.orders }}]',
                    ],
                    'loop',
                ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'get' ], [ 'get', 'loop' ], [ 'loop', 'read', 'body' ], [ 'read', 'wait' ], [ 'wait', 'set' ], [ 'loop', 'done', 'done' ] ]
        );
    }

    public function test_the_loop_goes_through_the_list_and_a_wait_in_one_item_resumes_in_that_item(): void {
        $this->get_loop();
        $id = $this->new_run();

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( [ 1, 2 ], array_column( $this->seen, 0 ) );
        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 1, 2, 3 ], array_column( $this->seen, 0 ) );
        $this->assertSame( 3, $this->row( $id, 'get' )['output']['count'] );
        $this->assertSame( [ 'count' => 3 ], $this->row( $id, 'loop' )['output'] );
    }

    public function test_a_test_run_reads_the_store_and_goes_through_the_list_in_one_slice(): void {
        $this->get_loop();
        $this->steps['read']->effects    = false;
        $this->steps['wait']->effects    = false;
        $id                              = $this->new_run();
        $this->runs->runs[ $id ]['mode'] = RunStore::MODE_TEST;

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 1, 2, 3 ], array_column( $this->seen, 0 ) );
        $this->assertSame( 3, $this->row( $id, 'get' )['output']['count'] );
        $this->assertArrayNotHasKey( RunStepStore::TEST_MARK, $this->row( $id, 'get' )['output'] );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_the_list_is_stored_as_a_query_with_a_frozen_bound_and_never_as_rows(): void {
        $this->get_loop();
        $id = $this->new_run();
        $this->slice( $id );
        $query = $this->runs->find_run( $id )['scope']['steps']['get']['orders'];

        $this->assertSame( 30, $query['max_id'] );
        $this->assertSame( 'desc', $query['sort'] );
        $this->assertArrayNotHasKey( 'items', $query );
        $this->assertLessThan( 400, strlen( (string) wp_json_encode( $query ) ) );
    }

    public function test_get_orders_gives_its_total_beside_the_count(): void {
        $this->get_loop();
        $id = $this->new_run();
        $this->slice( $id );
        $out = $this->row( $id, 'get' )['output'];

        $this->assertSame( 3, $out['count'] );
        $this->assertArrayHasKey( 'total', $out );
    }

    public function test_the_list_tag_renders_empty_in_a_text(): void {
        $this->get_loop();
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );
        $this->slice( $id );

        $this->assertSame( '[]', $this->row( $id, 'set' )['output']['value'] );
    }

    public function test_orders_added_after_the_step_are_not_in_the_list_and_removed_ones_drop_out_of_the_next_page(): void {
        $this->ids = range( 520, 10, -10 );
        $this->get_loop();
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );
        // Past the bound a new order isn't read; a deleted one is gone from the page not read yet: the loop's count differs from `count`.
        $this->ids = array_merge( [ 530 ], array_diff( range( 520, 10, -10 ), [ 10 ] ) );
        $this->wake( $id );
        $slices = 0;
        while ( $slices++ < 5 && 'completed' !== $this->slice( $id ) ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile -- runs slices until the run ends.
        }
        $this->assertSame( 'completed', $this->runs->find_run( $id )['status'] );
        $this->assertSame( ForEachItem::PAGE_SIZE + 2, $this->row( $id, 'get' )['output']['count'] );
        $this->assertSame( [ 'count' => ForEachItem::PAGE_SIZE + 1 ], $this->row( $id, 'loop' )['output'] );
    }

    public function test_a_scheduled_trigger_sets_the_time_the_windows_count_back_from(): void {
        $step   = new GetOrders();
        $config = $step->sanitize( [] );
        $tick   = 1791795600;

        $scope = new Scope( [ 'trigger' => [ 'tick' => $tick ] ] );
        $scope->set_trigger( new Interval() );
        $this->assertSame( $tick, $step->run( $scope, $config )->outputs()['orders']['as_of'] );

        $other = new Scope();
        $this->assertGreaterThanOrEqual( time(), $step->run( $other, $config )->outputs()['orders']['as_of'] + 1 );
    }
}
