<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Actions\ForEachItem;
use YayMatik\Workflow\Actions\SetVariable;
use YayMatik\Workflow\Actions\Stop;
use YayMatik\Workflow\Conditions\Criteria;
use YayMatik\Workflow\Conditions\SwitchCases;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\Settings;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** For each over an order's items: one pass per item, `loop.*`, outputs per pass, pages, the limit, waits and slices. */
final class ForEachRunTest extends TestCase {

    use LoopRuns;

    protected function setUp(): void {
        $this->set_up_runs();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }

    /** Trigger → loop over the order's items; body: read; after it: done. */
    private function loop_with_read(): void {
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'read' => [ 'read', [], 'loop' ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'read', 'body' ], [ 'loop', 'done', 'done' ] ]
        );
    }

    public function test_the_body_runs_once_per_item_in_order_with_its_item_index_and_path(): void {
        $this->order_items( [ 'Hat', 'Scarf', 'Gloves' ] );
        $this->loop_with_read();
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                [ 1, 'Hat', '1' ],
                [ 2, 'Scarf', '2' ],
                [ 3, 'Gloves', '3' ],
            ],
            $this->seen
        );
        $this->assertSame(
            [
                'loop@0' => 'completed',
                'read@1' => 'completed',
                'read@2' => 'completed',
                'read@3' => 'completed',
                'done@0' => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( [ null, '1', '2', '3', null ], array_column( $this->runs->steps( $id ), 'path' ), 'rows keep their item path; top level none' );
        $this->assertSame( [ 'count' => 3 ], $this->row( $id, 'loop' )['output'] );
        $this->assertSame( 3, $this->runs->find_run( $id )['scope']['steps']['loop']['count'] );
        $this->assertArrayNotHasKey( Scope::LOOP, $this->runs->find_run( $id )['scope'], 'loop.* is never stored' );
    }

    public function test_a_one_item_list_runs_the_body_once(): void {
        $this->order_items( [ 'Hat' ] );
        $this->loop_with_read();
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ [ 1, 'Hat', '1' ] ], $this->seen );
        $this->assertSame( [ 'count' => 1 ], $this->row( $id, 'loop' )['output'] );
    }

    public function test_an_empty_list_goes_straight_to_done_with_count_0(): void {
        $this->loop_with_read();
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [], $this->seen );
        $this->assertSame(
            [
                'loop@0' => 'completed',
                'done@0' => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( [ 'count' => 0 ], $this->row( $id, 'loop' )['output'] );
        $this->assertSame( 'done', $this->row( $id, 'loop' )['handle'] );
    }

    public function test_a_step_skipped_in_one_item_doesnt_show_the_last_items_value(): void {
        $this->order_items( [ 'Hat', 'Scarf' ] );
        $read                 = [];
        $this->steps['maybe'] = new FakeStep(
            'maybe',
            fn( Scope $scope ) => 1 === $scope->get( 'loop.index' ) ? StepResult::ok( [ 'to' => 'first' ] ) : StepResult::skipped( 'Not this one.' ),
            FakeStep::ON_ERROR_CONTINUE
        );
        $this->steps['after'] = new FakeStep(
            'after',
            function ( Scope $scope ) use ( &$read ) {
                $read[] = $scope->get( 'steps.maybe.to' );
                return StepResult::ok();
            }
        );
        $this->graph(
            [
                'loop'  => [ 'for_each', [ 'source' => 'order.items' ] ],
                'maybe' => [ 'maybe', [], 'loop' ],
                'after' => [ 'after', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'maybe', 'body' ], [ 'maybe', 'after' ] ]
        );

        $this->assertSame( 'completed', $this->slice( $this->new_run() ) );
        $this->assertSame( [ 'first', null ], $read );
    }

    public function test_a_step_set_to_go_on_fails_its_item_and_the_loop_goes_on(): void {
        $this->order_items( [ 'Hat', 'Scarf' ] );
        $this->steps['send'] = new FakeStep( 'send', fn( Scope $scope ) => 1 === $scope->get( 'loop.index' ) ? StepResult::failed( 'Refused.' ) : StepResult::ok() );
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'send' => [ 'send', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'send', 'body' ] ]
        );
        $this->graphs->graphs[3]['nodes'][2]['data']['onError'] = 'continue';

        $this->assertSame( 'completed', $this->slice( $this->new_run() ) );
    }

    public function test_without_it_the_same_failure_ends_the_run(): void {
        $this->order_items( [ 'Hat', 'Scarf' ] );
        $this->steps['send'] = new FakeStep( 'send', fn( Scope $scope ) => 1 === $scope->get( 'loop.index' ) ? StepResult::failed( 'Refused.' ) : StepResult::ok() );
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'send' => [ 'send', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'send', 'body' ] ]
        );

        $this->assertSame( 'failed', $this->slice( $this->new_run() ) );
    }

    public function test_after_the_loop_set_variable_holds_the_last_items_value(): void {
        $this->order_items( [ 'Hat', 'Scarf', 'Gloves' ] );
        $this->steps['set_variable'] = new SetVariable();
        $after                       = null;
        $this->steps['after']        = new FakeStep(
            'after',
            function ( Scope $scope ) use ( &$after ) {
                $after = [ $scope->get( 'steps.set.value' ), $scope->get( 'steps.loop.count' ), $scope->get( 'loop.index' ) ];
                return StepResult::ok();
            }
        );
        $config                      = ( new SetVariable() )->sanitize(
            [
                'name'  => 'Item',
                'value' => '{{ loop.index }}: {{ loop.item.name }}',
            ]
        );
        $this->graph(
            [
                'loop'  => [ 'for_each', [ 'source' => 'order.items' ] ],
                'set'   => [ 'set_variable', $config, 'loop' ],
                'after' => [ 'after', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'set', 'body' ], [ 'loop', 'after', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ '3: Gloves', 3, null ], $after, 'the last pass; no loop.* outside the loop' );
        $this->assertSame( [ '1: Hat', '2: Scarf', '3: Gloves' ], array_column( array_column( array_filter( $this->runs->steps( $id ), fn( $row ) => 'set' === $row['step_id'] ), 'output' ), 'value' ) );
    }

    public function test_stop_in_item_2_ends_the_whole_run_and_completes_the_loop_row(): void {
        $this->order_items( [ 'Hat', 'Scarf', 'Gloves' ] );
        // A Stop that lets item 1 through.
        $this->steps['stop'] = new class() extends Stop {
            public function run( Scope $scope, array $config ): StepResult {
                return 2 === $scope->get( 'loop.index' ) ? StepResult::ok() : StepResult::skipped( 'Not yet.' );
            }
        };
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'read' => [ 'read', [], 'loop' ],
                'stop' => [ 'stop', [ 'reason' => 'Enough' ], 'loop' ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'read', 'body' ], [ 'read', 'stop' ], [ 'loop', 'done', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'Enough', $this->runs->find_run( $id )['error'] );
        $this->assertCount( 2, $this->seen, 'item 3 never runs' );
        $this->assertSame( [ 'completed', [ 'count' => 2 ] ], [ $this->row( $id, 'loop' )['status'], $this->row( $id, 'loop' )['output'] ] );
        $this->assertArrayNotHasKey( 'done@0', $this->rows( $id ), 'nothing after the loop runs' );
        $position = $this->runs->find_run( $id )['position'];
        $this->assertSame( [ [], [] ], [ $position['queue'], $position['frames'] ] );
    }

    public function test_switch_in_the_body_chooses_a_path_for_each_item(): void {
        $this->order_items( [ 'Hat', 'Scarf' ] );
        $this->steps['switch'] = new SwitchCases();
        $config                = ( new SwitchCases() )->sanitize(
            [
                'cases' => [
                    [
                        'id'    => 'any',
                        'label' => 'Any order',
                        'match' => 'all',
                        'rules' => [
                            [
                                'field'    => 'order.total',
                                'operator' => 'greater_than',
                                'value'    => '5',
                            ],
                        ],
                    ],
                ],
            ]
        );
        $this->graph(
            [
                'loop'   => [ 'for_each', [ 'source' => 'order.items' ] ],
                'switch' => [ 'switch', $config, 'loop' ],
                'read'   => [ 'read', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'switch', 'body' ], [ 'switch', 'read', 'any' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'any', 'any' ], array_column( array_filter( $this->runs->steps( $id ), fn( $row ) => 'switch' === $row['step_id'] ), 'handle' ) );
        $this->assertSame( [ [ 1, 'Hat', '1' ], [ 2, 'Scarf', '2' ] ], $this->seen );
    }

    /**
     * Body: set variable `sv` (the item's quantity) → condition (one rule) → read on its Yes path.
     *
     * @param array $rule
     */
    private function loop_with_a_rule( array $rule ): void {
        $this->steps['set_variable'] = new SetVariable();
        $this->steps['condition']    = new Criteria();
        $config                      = ( new Criteria() )->sanitize(
            [
                'match' => 'all',
                'rules' => [ $rule ],
            ]
        );
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'sv'   => [
                    'set_variable',
                    ( new SetVariable() )->sanitize(
                        [
                            'name'  => 'Qty',
                            'type'  => 'number',
                            'value' => '{{ loop.item.quantity }}',
                        ]
                    ),
                    'loop',
                ],
                'c'    => [ 'condition', $config, 'loop' ],
                'read' => [ 'read', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'sv', 'body' ], [ 'sv', 'c' ], [ 'c', 'read', 'then' ] ]
        );
    }

    /**
     * Items with these quantities, named A, B, C….
     *
     * @param int[] $quantities
     */
    private function items_with_quantities( array $quantities ): void {
        $this->order_items( array_slice( [ 'A', 'B', 'C', 'D' ], 0, count( $quantities ) ) );
        foreach ( array_values( $quantities ) as $i => $quantity ) {
            $this->items[ 101 + $i ]->data['quantity'] = $quantity;
        }
    }

    /**
     * @return array[] Rule => the items whose pass takes the Yes path.
     */
    public function loop_rules(): array {
        return [
            'the item’s quantity'           => [ 'loop.item.quantity', 'greater_than', '1', [ 'A', 'C' ] ],
            'the item’s number'             => [ 'loop.index', 'equal', '2', [ 'B' ] ],
            'the item’s name'               => [ 'loop.item.name', 'equal', 'C', [ 'C' ] ],
            'a body step’s value this pass' => [ 'steps.sv.value', 'less_than', '3', [ 'A', 'B' ] ],
        ];
    }

    /**
     * @dataProvider loop_rules
     * @param string   $field
     * @param string   $operator
     * @param string   $value
     * @param string[] $yes
     */
    public function test_a_rule_in_the_body_reads_the_current_item( string $field, string $operator, string $value, array $yes ): void {
        $this->items_with_quantities( [ 2, 1, 3 ] );
        $this->loop_with_a_rule(
            [
                'field'    => $field,
                'operator' => $operator,
                'value'    => $value,
            ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( $yes, array_column( $this->seen, 1 ) );
    }

    /** Body: read → wait (1 hour) → read2, all reading the item. */
    private function loop_with_a_wait(): void {
        $this->steps['wait']  = new FakeStep( 'wait', fn() => StepResult::wait( $this->clock->now + 3600 ) );
        $this->steps['read2'] = new FakeStep( 'read2', fn( Scope $scope ) => StepResult::ok( [ 'to' => (string) $scope->get( 'loop.item.name' ) ] ) );
        $this->graph(
            [
                'loop'  => [ 'for_each', [ 'source' => 'order.items' ] ],
                'read'  => [ 'read', [], 'loop' ],
                'wait'  => [ 'wait', [], 'loop' ],
                'read2' => [ 'read2', [], 'loop' ],
                'done'  => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'read', 'body' ], [ 'read', 'wait' ], [ 'wait', 'read2' ], [ 'loop', 'done', 'done' ] ]
        );
    }

    public function test_a_wait_in_the_body_resumes_in_the_same_item(): void {
        $this->order_items( [ 'Hat', 'Scarf' ] );
        $this->loop_with_a_wait();
        $id = $this->new_run();

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->wake( $id );
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( 'Hat', $this->runs->steps( $id )[3]['output']['to'], 'read2 of item 1 reads item 1 after the wait' );
        $this->assertSame( 2, $this->runs->find_run( $id )['position']['frames'][0]['index'] );
        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'Scarf', $this->row( $id, 'read2' )['output']['to'] );
        $this->assertSame( [ 'count' => 2 ], $this->row( $id, 'loop' )['output'] );
    }

    public function test_an_item_deleted_during_a_wait_skips_its_remaining_steps_and_the_loop_goes_on(): void {
        $this->order_items( [ 'Hat', 'Scarf', 'Gloves' ] );
        $this->loop_with_a_wait();
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->wake( $id );
        $this->assertSame( 'waiting', $this->slice( $id ), 'item 2 waits' );

        unset( $this->items[102] );
        $this->wake( $id );
        $this->assertSame( 'waiting', $this->slice( $id ), 'item 3 waits' );
        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );

        $read2 = array_values( array_filter( $this->runs->steps( $id ), fn( $row ) => 'read2' === $row['step_id'] ) );
        $this->assertSame( [ 'completed', 'skipped' ], array_column( array_slice( $read2, 0, 2 ), 'status' ) );
        $this->assertSame( 'Order item no longer exists.', $read2[1]['error'] );
        $this->assertSame( [ 'completed', 'Gloves' ], [ $read2[2]['status'], $read2[2]['output']['to'] ], 'the loop goes on with item 3' );
        $this->assertSame( [ 'count' => 3 ], $this->row( $id, 'loop' )['output'] );
    }

    public function test_a_body_that_spans_a_slice_resumes_in_the_right_item(): void {
        $this->order_items( [ 'Hat', 'Scarf', 'Gloves' ] );
        $this->steps['read2'] = new FakeStep(
            'read2',
            function ( Scope $scope ) {
                if ( 2 === $scope->get( 'loop.index' ) ) {
                    $this->clock->elapsed = Executor::SLICE_SECONDS;
                }
                return StepResult::ok( [ 'to' => (string) $scope->get( 'loop.item.name' ) ] );
            }
        );
        $this->steps['read3'] = new FakeStep( 'read3', fn( Scope $scope ) => StepResult::ok( [ 'to' => (string) $scope->get( 'loop.item.name' ) ] ) );
        $this->graph(
            [
                'loop'  => [ 'for_each', [ 'source' => 'order.items' ] ],
                'read2' => [ 'read2', [], 'loop' ],
                'read3' => [ 'read3', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'read2', 'body' ], [ 'read2', 'read3' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'queued', $this->slice( $id ) );
        $this->assertSame( [ 'read3' ], $this->runs->find_run( $id )['position']['queue'] );
        $this->clock->elapsed = 0;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [ 'Hat', 'Hat', 'Scarf', 'Scarf', 'Gloves', 'Gloves' ],
            array_values( array_map( fn( $row ) => $row['output']['to'], array_filter( $this->runs->steps( $id ), fn( $row ) => 'loop' !== $row['step_id'] ) ) )
        );
    }

    public function test_more_items_than_a_page_read_the_next_page_by_cursor_and_end_the_slice_there(): void {
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, ForEachItem::PAGE_SIZE + 2 ) ) );
        $this->loop_with_read();
        $id = $this->new_run();

        $this->assertSame( 'queued', $this->slice( $id ), 'the slice ends at the page boundary' );
        $frame = $this->runs->find_run( $id )['position']['frames'][0];
        $this->assertSame( ForEachItem::PAGE_SIZE + 1, $frame['index'] );
        $this->assertCount( 2, $frame['state']['items'], 'the frame holds the second page only' );
        $this->assertNull( $frame['state']['cursor'] );
        $this->assertCount( ForEachItem::PAGE_SIZE, $this->seen );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ ForEachItem::PAGE_SIZE + 1, 'Item 51', '51' ], $this->seen[ ForEachItem::PAGE_SIZE ] );
        $this->assertSame( [ 'count' => ForEachItem::PAGE_SIZE + 2 ], $this->row( $id, 'loop' )['output'] );
    }

    /**
     * 52 items, a wait in item 10; `$change` edits the order's items during the wait. Returns the names read, in order.
     *
     * @param callable $change
     * @return string[]
     */
    private function names_read_with_a_change_during_a_wait( callable $change ): array {
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, ForEachItem::PAGE_SIZE + 2 ) ) );
        $this->steps['wait'] = new FakeStep( 'wait', fn( Scope $scope ) => 10 === $scope->get( 'loop.index' ) ? StepResult::wait( $this->clock->now + 3600 ) : StepResult::ok() );
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'wait' => [ 'wait', [], 'loop' ],
                'read' => [ 'read', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'wait', 'body' ], [ 'wait', 'read' ] ]
        );
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $change();
        $this->wake( $id );
        $slices = 0;
        while ( $slices++ < 5 && 'completed' !== $this->slice( $id ) ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile -- runs slices until the run ends.
        }
        $this->assertSame( 'completed', $this->runs->find_run( $id )['status'] );
        return array_values( array_filter( array_column( $this->seen, 1 ) ) );
    }

    /**
     * The items with one inserted at a place.
     *
     * @param int    $at
     * @param string $name
     */
    private function insert_item( int $at, string $name ): void {
        $this->items = array_slice( $this->items, 0, $at, true ) + [
            300 => new \WC_Order_Item_Product(
                [
                    'id'   => 300,
                    'name' => $name,
                ]
            ),
        ] + array_slice( $this->items, $at, null, true );
    }

    public function test_an_item_removed_from_page_1_during_a_wait_skips_none_on_page_2(): void {
        $names = $this->names_read_with_a_change_during_a_wait(
            function () {
                $this->items = array_diff_key( $this->items, [ 103 => true ] );
            }
        );

        $this->assertSame( array_map( fn( int $n ) => "Item {$n}", range( 1, ForEachItem::PAGE_SIZE + 2 ) ), $names );
    }

    public function test_an_item_added_to_page_1_during_a_wait_runs_no_item_twice(): void {
        $names = $this->names_read_with_a_change_during_a_wait( fn() => $this->insert_item( 4, 'Added' ) );

        $this->assertSame( array_map( fn( int $n ) => "Item {$n}", range( 1, ForEachItem::PAGE_SIZE + 2 ) ), $names );
    }

    public function test_the_last_item_of_page_1_removed_during_a_wait_reads_page_2_from_its_position(): void {
        $names = $this->names_read_with_a_change_during_a_wait(
            function () {
                $this->items = array_diff_key( $this->items, [ 100 + ForEachItem::PAGE_SIZE => true ] );
            }
        );

        // Item 50 is still in the saved page, so its pass runs and finds it gone; page 2 starts at item 51.
        $this->assertSame( array_values( array_map( fn( int $n ) => "Item {$n}", array_diff( range( 1, ForEachItem::PAGE_SIZE + 2 ), [ ForEachItem::PAGE_SIZE ] ) ) ), $names );
    }

    public function test_the_item_limit_ends_the_loop_with_a_note_and_the_run_goes_on(): void {
        Settings::update( [ 'loop_item_limit' => 10 ] );
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, 12 ) ) );
        $this->loop_with_read();
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertCount( 10, $this->seen );
        $loop = $this->row( $id, 'loop' );
        $this->assertSame( [ 'completed', [ 'count' => 10 ], 'Stopped at 10 items, the limit per run (Settings).', 'done' ], [ $loop['status'], $loop['output'], $loop['error'], $loop['handle'] ] );
        $this->assertSame( 'completed', $this->row( $id, 'done' )['status'] );
    }

    public function test_a_loop_set_to_take_all_items_goes_past_the_limit(): void {
        Settings::update( [ 'loop_item_limit' => 10 ] );
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, 12 ) ) );
        $this->loop_with_read();
        $this->graphs->graphs[3]['nodes'][1]['data']['allItems'] = true;
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertCount( 12, $this->seen );
        $this->assertNull( $this->row( $id, 'loop' )['error'] );
    }

    public function test_a_list_that_ends_exactly_at_the_limit_has_no_note(): void {
        Settings::update( [ 'loop_item_limit' => 10 ] );
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, 10 ) ) );
        $this->loop_with_read();
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $loop = $this->row( $id, 'loop' );
        $this->assertSame( [ [ 'count' => 10 ], null, 'done' ], [ $loop['output'], $loop['error'], $loop['handle'] ] );
    }

    public function test_the_item_limit_counts_nested_loops_and_ends_a_loop_at_entry(): void {
        Settings::update( [ 'loop_item_limit' => 10 ] );
        $this->order_items( [ 'A', 'B', 'C', 'D' ] );
        $this->graph(
            [
                'outer' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'inner' => [ 'for_each', [ 'source' => 'order.items' ], 'outer' ],
                'read'  => [ 'read', [], 'inner' ],
                'again' => [ 'for_each', [ 'source' => 'order.items' ] ],
            ],
            [ [ 't', 'outer' ], [ 'outer', 'inner', 'body' ], [ 'inner', 'read', 'body' ], [ 'outer', 'again', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        // Outer 1 (1) + inner 4 (2–5), outer 2 (6) + inner 4 (7–10): the limit is reached.
        $this->assertCount( 8, $this->seen );
        $this->assertSame( [ '1.1', '1.4', '2.1', '2.4' ], [ $this->seen[0][2], $this->seen[3][2], $this->seen[4][2], $this->seen[7][2] ] );
        $outer = $this->row( $id, 'outer' );
        $this->assertSame( [ [ 'count' => 2 ], 'Stopped at 10 items, the limit per run (Settings).' ], [ $outer['output'], $outer['error'] ] );
        $inner = array_values( array_filter( $this->runs->steps( $id ), fn( $row ) => 'inner' === $row['step_id'] ) );
        $this->assertSame( [ [ 'count' => 4 ], [ 'count' => 4 ] ], array_column( $inner, 'output' ) );
        $again = $this->row( $id, 'again' );
        $this->assertSame( [ 'completed', [ 'count' => 0 ], 'done' ], [ $again['status'], $again['output'], $again['handle'] ], 'a later loop ends at entry' );
        $this->assertSame( 'Stopped at 10 items, the limit per run (Settings).', $again['error'] );
    }
}
