<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Runtime\RunPresenter;
use YayMatik\Workflow\Core\Storage\RunStepStore;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The REST shape of runs and run stats: camelCase, ISO dates in UTC, no scope or cursor. */
final class RunPresenterTest extends TestCase {

    private static function run_row(): array {
        return [
            'id'            => 19,
            'workflow_id'   => 1695,
            'version_id'    => 126,
            'trigger_id'    => 'order_created',
            'subject'       => 'order:1693',
            'status'        => 'waiting',
            'position'      => [ 'queue' => [ 'w' ] ],
            'scope'         => [ 'trigger' => [ 'order' => [ '__ref' => [] ] ] ],
            'wait_until'    => '2026-10-13 08:00:00',
            'error'         => null,
            'parent_run_id' => 0,
            'root_run_id'   => 19,
            'depth'         => 0,
            'started_at'    => '2026-10-12 08:03:04',
            'finished_at'   => null,
        ];
    }

    private static function step_row(): array {
        return [
            'id'          => 3,
            'run_id'      => 19,
            'step_id'     => 'email',
            'iteration'   => 0,
            'status'      => 'failed',
            'input'       => [ 'subject' => 'Order {{ order.number }}' ],
            'output'      => [],
            'error'       => 'Mail server down.',
            'attempt'     => 1,
            'started_at'  => '2026-10-12 08:03:04',
            'finished_at' => '2026-10-12 08:03:05',
        ];
    }

    /** A page loader for runs without loops. */
    private static function no_items(): callable {
        return fn() => [
            'total' => 0,
            'paths' => [],
            'rows'  => [],
        ];
    }

    public function test_the_list_a_get_data_step_hands_on_is_not_shown_in_its_output(): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 'get',
                    'data' => [
                        'block'  => 'get_orders',
                        'config' => [],
                    ],
                ],
            ],
        ];
        $row   = [
            'step_id' => 'get',
            'output'  => [
                'count'  => 3,
                'orders' => [
                    'match'  => 'all',
                    'rules'  => [],
                    'max_id' => 30,
                ],
            ],
        ] + self::step_row();

        $this->assertSame( [ 'count' => 3 ], (array) RunPresenter::detail( self::run_row(), [ $row ], $graph, self::no_items() )['steps'][0]['output'] );
    }

    public function test_item_has_camel_case_keys_subject_and_steps_run_and_no_scope_or_position(): void {
        $item = RunPresenter::item( self::run_row(), 3 );

        $this->assertSame(
            [ 'id', 'workflowId', 'versionId', 'triggerId', 'subject', 'status', 'error', 'waitUntil', 'parentRunId', 'rootRunId', 'depth', 'mode', 'startedAt', 'finishedAt', 'subjectLabel', 'subjectUrl', 'stepsRun' ],
            array_keys( $item )
        );
        $this->assertSame( '1695', $item['workflowId'] );
        $this->assertNull( $item['parentRunId'] );
        $this->assertSame( '19', $item['rootRunId'] );
        $this->assertSame( 'Order #1693', $item['subjectLabel'], 'an order the store no longer has' );
        $this->assertNull( $item['subjectUrl'] );
        $this->assertSame( 3, $item['stepsRun'] );
    }

    public function test_a_gone_account_is_named_by_id_with_no_link(): void {
        $item = RunPresenter::item( [ 'subject' => 'user:7' ] + self::run_row(), 0 );

        $this->assertSame( 'Customer #7', $item['subjectLabel'] );
        $this->assertNull( $item['subjectUrl'] );
    }

    public function test_a_scheduled_run_is_named_by_its_tick_with_no_link(): void {
        $item = RunPresenter::item( [ 'subject' => 'interval:1700000000' ] + self::run_row(), 0 );

        $this->assertSame( 'Scheduled Nov 14, 10:13 PM', $item['subjectLabel'] );
        $this->assertNull( $item['subjectUrl'] );
        $this->assertSame( 'interval:0', RunPresenter::item( [ 'subject' => 'interval:0' ] + self::run_row(), 0 )['subjectLabel'] );
    }

    public function test_an_alert_run_is_labelled_by_the_failed_run_and_its_workflow(): void {
        global $wpdb;
        $wpdb          = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
        $failed        = [
            'position' => null,
            'scope'    => null,
        ] + self::run_row();
        $workflow      = [
            'id'               => 1695,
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
        $wpdb->results = [ $failed, [ $workflow ] ];

        $item = RunPresenter::item( [ 'subject' => 'run:19' ] + self::run_row(), 0 );

        $this->assertSame( 'Run #19 of “Order follow-up”', $item['subjectLabel'] );
        $this->assertStringEndsWith( 'admin.php?page=yaymatik#/workflows/1695?run=19', (string) $item['subjectUrl'] );
    }

    /** A parent run and its workflow, as the next two reads return them. */
    private static function parent_reads(): array {
        return [
            [
                'position' => null,
                'scope'    => null,
            ] + self::run_row(),
            [
                [
                    'id'               => 1695,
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
                ],
            ],
        ];
    }

    public function test_a_called_run_names_the_run_that_called_it_and_links_it(): void {
        global $wpdb;
        $wpdb          = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
        $wpdb->results = self::parent_reads();

        $item = RunPresenter::item(
            [
                'subject'       => 'call:3.1797561621',
                'parent_run_id' => 19,
            ] + self::run_row(),
            0
        );

        $this->assertSame( 'Called by Run #19 of “Order follow-up”', $item['subjectLabel'] );
        $this->assertStringEndsWith( 'admin.php?page=yaymatik#/workflows/1695?run=19', (string) $item['subjectUrl'] );
    }

    public function test_twenty_called_runs_of_one_caller_read_it_once(): void {
        global $wpdb;
        $wpdb          = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
        $wpdb->results = self::parent_reads();
        $reads         = [];
        for ( $i = 0; $i < 20; $i++ ) {
            RunPresenter::item(
                [
                    'subject'       => "call:3.{$i}",
                    'parent_run_id' => 93,
                ] + self::run_row(),
                0
            );
            $reads[] = count( $wpdb->calls );
        }

        $this->assertSame( 2, $reads[0], 'the run, then its workflow' );
        $this->assertSame( 2, $reads[19], 'nothing more for the other 19' );
    }

    public function test_a_called_run_whose_caller_was_pruned_has_no_link(): void {
        global $wpdb;
        $wpdb          = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
        $wpdb->results = [ [] ];

        $item = RunPresenter::item(
            [
                'subject'       => 'call:3.1797561621',
                'parent_run_id' => 92,
            ] + self::run_row(),
            0
        );

        $this->assertSame( 'Called by Run #92 (deleted)', $item['subjectLabel'] );
        $this->assertNull( $item['subjectUrl'] );
    }

    public function test_a_call_row_names_the_run_it_started_and_other_rows_have_no_such_key(): void {
        global $wpdb;
        $wpdb          = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
        $wpdb->results = self::parent_reads();
        $graph         = [
            'nodes' => [
                [
                    'id'   => 'call',
                    'data' => [ 'block' => 'call_workflow' ],
                ],
                [
                    'id'   => 'email',
                    'data' => [ 'block' => 'send_email' ],
                ],
            ],
        ];
        $call          = [
            'step_id' => 'call',
            'output'  => [ 'run_id' => 19 ],
        ] + self::step_row();

        $detail = RunPresenter::detail( self::run_row(), [ $call, self::step_row() ], $graph, self::no_items() );

        $this->assertSame(
            [
                'id'         => '19',
                'workflowId' => '1695',
                'label'      => 'Run #19 of “Order follow-up”',
                'url'        => admin_url( 'admin.php?page=yaymatik#/workflows/1695?run=19' ),
            ],
            $detail['steps'][0]['calledRun']
        );
        $this->assertArrayNotHasKey( 'calledRun', $detail['steps'][1] );
    }

    public function test_a_call_row_without_a_started_run_has_no_called_run(): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 'call',
                    'data' => [ 'block' => 'call_workflow' ],
                ],
            ],
        ];
        $skip  = [
            'step_id' => 'call',
            'status'  => 'skipped',
            'output'  => [],
        ] + self::step_row();

        $detail = RunPresenter::detail( self::run_row(), [ $skip ], $graph, self::no_items() );

        $this->assertNull( $detail['steps'][0]['calledRun'] );
    }

    public function test_an_alert_run_of_a_deleted_workflow_has_no_link(): void {
        global $wpdb;
        $wpdb          = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
        $wpdb->results = [
            [
                'position' => null,
                'scope'    => null,
            ] + self::run_row(),
            [],
        ];

        $item = RunPresenter::item( [ 'subject' => 'run:91' ] + self::run_row(), 0 );

        $this->assertSame( 'Run #91 (deleted)', $item['subjectLabel'] );
        $this->assertNull( $item['subjectUrl'] );
    }

    public function test_a_review_run_links_the_review_until_it_is_gone(): void {
        $GLOBALS['yaymatik_test_comment_rows'][8] = new \WP_Comment( [ 'comment_ID' => '8' ] );
        $found                                    = RunPresenter::item( [ 'subject' => 'review:8' ] + self::run_row(), 0 );
        unset( $GLOBALS['yaymatik_test_comment_rows'] );
        $gone = RunPresenter::item( [ 'subject' => 'review:8' ] + self::run_row(), 0 );

        $this->assertSame( 'Review #8', $found['subjectLabel'] );
        $this->assertStringEndsWith( 'comment.php?action=editcomment&c=8', (string) $found['subjectUrl'] );
        $this->assertSame( 'Review #8', $gone['subjectLabel'] );
        $this->assertNull( $gone['subjectUrl'] );
    }

    public function test_a_stock_run_names_the_product_and_links_its_edit_screen(): void {
        $GLOBALS['yaymatik_test_products'] = [
            5 => new \WC_Product(
                [
                    'id'        => 5,
                    'parent_id' => 0,
                    'name'      => 'Blue mug',
                ]
            ),
            9 => new \WC_Product(
                [
                    'id'        => 9,
                    'parent_id' => 4,
                    'type'      => 'variation',
                    'name'      => 'Shirt - Large',
                ]
            ),
        ];
        $product                           = RunPresenter::item( [ 'subject' => 'product:5' ] + self::run_row(), 0 );
        $variation                         = RunPresenter::item( [ 'subject' => 'product:9' ] + self::run_row(), 0 );
        unset( $GLOBALS['yaymatik_test_products'] );
        $gone = RunPresenter::item( [ 'subject' => 'product:5' ] + self::run_row(), 0 );

        $this->assertSame( [ 'Blue mug', 'https://shop.test/wp-admin/post.php?post=5&action=edit' ], [ $product['subjectLabel'], $product['subjectUrl'] ] );
        $this->assertSame( [ 'Shirt - Large', 'https://shop.test/wp-admin/post.php?post=4&action=edit' ], [ $variation['subjectLabel'], $variation['subjectUrl'] ], 'its parent’s edit screen' );
        $this->assertSame( [ 'Product #5', null ], [ $gone['subjectLabel'], $gone['subjectUrl'] ] );
    }

    public function test_a_guest_run_by_email_is_labelled_by_the_email_in_its_scope(): void {
        $subject = 'email:' . hash( 'sha256', 'guest@x.test' );
        $scope   = fn( string $id ) => [ 'trigger' => [ 'customer' => ( new Ref( 'customer', $id ) )->to_json() ] ];
        $guest   = [
            'subject' => $subject,
            'scope'   => $scope( 'guest@x.test' ),
        ] + self::run_row();

        foreach ( [ RunPresenter::item( $guest, 0 ), RunPresenter::detail( $guest, [], null, self::no_items() ) ] as $shown ) {
            $this->assertSame( [ 'guest@x.test', null ], [ $shown['subjectLabel'], $shown['subjectUrl'] ] );
        }
        $erased = [ 'scope' => $scope( '[deleted]' ) ] + $guest;
        $no_ref = [ 'scope' => [] ] + $guest;
        $this->assertSame( 'Guest customer', RunPresenter::item( $erased, 0 )['subjectLabel'] );
        $this->assertSame( 'Guest customer', RunPresenter::item( $no_ref, 0 )['subjectLabel'] );
    }

    public function test_dates_are_iso_utc_and_missing_dates_null(): void {
        $run = RunPresenter::detail( self::run_row(), [], null, self::no_items() );

        $this->assertSame( '2026-10-12T08:03:04+00:00', $run['startedAt'] );
        $this->assertSame( '2026-10-13T08:00:00+00:00', $run['waitUntil'] );
        $this->assertNull( $run['finishedAt'] );
        $this->assertNull( RunPresenter::iso( '' ) );
        $this->assertNull( RunPresenter::iso( '0000-00-00 00:00:00' ) );
    }

    public function test_item_reads_the_real_order_number_and_null_url_once_the_order_is_gone(): void {
        $order                  = new FakeOrder(
            [
                'id'           => 1693,
                'order_number' => 'WC-77',
            ]
        );
        FakeOrder::$found[1693] = $order;
        $found                  = RunPresenter::item( self::run_row(), 0 );
        unset( FakeOrder::$found[1693] );
        $this->assertSame( 'Order #WC-77', $found['subjectLabel'] );
        $this->assertSame( $order->get_edit_order_url(), $found['subjectUrl'] );

        $gone = RunPresenter::item( self::run_row(), 0 );
        $this->assertSame( 'Order #1693', $gone['subjectLabel'] );
        $this->assertNull( $gone['subjectUrl'] );

        $other = RunPresenter::item( [ 'subject' => 'thing:5' ] + self::run_row(), 0 );
        $this->assertSame( 'thing:5', $other['subjectLabel'] );
        $this->assertNull( $other['subjectUrl'] );
    }

    /**
     * Runs with this cart row in the carts table.
     *
     * @param array|null $cart
     */
    private function with_cart( ?array $cart ): void {
        global $wpdb;
        $wpdb         = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test double.
        $wpdb->result = $cart;
    }

    protected function tearDown(): void {
        global $wpdb;
        $wpdb             = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        FakeOrder::$found = [];
    }

    public function test_a_cart_run_is_labelled_by_the_shoppers_email_or_the_cart_id_once_gone(): void {
        $this->with_cart( [ 'email' => 'ann@x.com' ] );
        $cart = RunPresenter::item( [ 'subject' => 'cart:5' ] + self::run_row(), 0 );
        $this->assertSame( 'ann@x.com', $cart['subjectLabel'] );
        $this->assertNull( $cart['subjectUrl'] );

        $this->with_cart( null );
        $this->assertSame( 'Cart #5', RunPresenter::item( [ 'subject' => 'cart:5' ] + self::run_row(), 0 )['subjectLabel'] );
    }

    public function test_only_a_cancelled_cart_run_of_an_ordered_cart_links_its_order(): void {
        $order                = new FakeOrder(
            [
                'id'           => 40,
                'date_created' => new \WC_DateTime( '2026-10-12 09:00:00', new \DateTimeZone( 'UTC' ) ),
            ]
        );
        FakeOrder::$found[40] = $order;
        $cancelled            = [
            'subject'     => 'cart:5',
            'status'      => 'cancelled',
            'finished_at' => '2026-10-12 09:00:05',
        ] + self::run_row();
        $ordered              = [
            'email'    => 'ann@x.com',
            'status'   => 'ordered',
            'order_id' => 40,
        ];
        $url                  = fn( array $run ) => RunPresenter::detail( $run, [], null, self::no_items() )['stoppedByOrderUrl'];

        $this->with_cart( $ordered );
        $this->assertSame( $order->get_edit_order_url(), $url( $cancelled ) );
        $this->assertNull( $url( [ 'status' => 'completed' ] + $cancelled ), 'not cancelled' );
        $this->assertNull( $url( [ 'subject' => 'order:40' ] + $cancelled ), 'not a cart run' );
        $this->assertNull( $url( [ 'finished_at' => '2026-10-12 08:59:00' ] + $cancelled ), 'stopped for another reason, ordered later' );

        $this->with_cart( [ 'status' => 'active' ] + $ordered );
        $this->assertNull( $url( $cancelled ), 'the cart was not ordered: an unpaid order, or stopped for another reason' );

        $this->with_cart( null );
        $this->assertNull( $url( $cancelled ), 'the cart is gone' );

        unset( FakeOrder::$found[40] );
        $this->with_cart( $ordered );
        $this->assertNull( $url( $cancelled ), 'the order is gone' );
    }

    public function test_a_step_shows_its_retries_and_the_next_try_only_while_the_run_waits_for_it(): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 'email',
                    'data' => [
                        'block'   => 'send_email',
                        'retries' => 3,
                    ],
                ],
            ],
        ];
        $row   = self::run_row();
        $step  = [ 'status' => 'waiting' ] + self::step_row();

        $none = RunPresenter::detail( $row, [ $step ], $graph, self::no_items() )['steps'][0];
        $this->assertSame( [ 3, null ], [ $none['retries'], $none['nextTryAt'] ], 'no marker: not waiting for a try' );

        $row['position']['retry'] = [ 'row' => 3 ];
        $waits                    = RunPresenter::detail( $row, [ $step ], $graph, self::no_items() )['steps'][0];
        $this->assertSame( [ 3, '2026-10-13T08:00:00+00:00' ], [ $waits['retries'], $waits['nextTryAt'] ] );

        $other = RunPresenter::detail( $row, [ [ 'id' => 4 ] + $step ], $graph, self::no_items() )['steps'][0];
        $this->assertNull( $other['nextTryAt'], 'the marker names another row' );

        $row['status'] = 'failed';
        $this->assertNull( RunPresenter::detail( $row, [ $step ], $graph, self::no_items() )['steps'][0]['nextTryAt'], 'a stale marker on a finished run' );
    }

    public function test_a_held_row_says_until_when_and_its_new_date_and_never_a_next_try(): void {
        $graph                    = [
            'nodes' => [
                [
                    'id'   => 'email',
                    'data' => [
                        'block'   => 'send_email',
                        'retries' => 3,
                    ],
                ],
            ],
        ];
        $row                      = self::run_row();
        $row['trigger_id']        = 'gone_plugin_reward_expires';
        $row['scope']['trigger']  = [ 'due_date' => '2027-03-30' ];
        $row['position']['retry'] = [
            'row'  => 3,
            'hold' => true,
        ];
        $step                     = [ 'status' => 'waiting' ] + self::step_row();

        $held = RunPresenter::detail( $row, [ $step ], $graph, self::no_items() )['steps'][0];

        $this->assertNull( $held['nextTryAt'] );
        $this->assertSame(
            [
                'until' => '2026-10-13T08:00:00+00:00',
                'label' => 'The due date',
                'date'  => '2027-03-30',
            ],
            $held['held'],
            'a trigger whose plugin is off and has no index entry'
        );

        $row['status'] = 'cancelled';
        $this->assertNull( RunPresenter::detail( $row, [ $step ], $graph, self::no_items() )['steps'][0]['held'] );
    }

    public function test_detail_adds_the_subject_and_steps_in_the_rest_shape_with_their_step_type(): void {
        $row                  = self::run_row();
        $row['parent_run_id'] = 7;
        $gone                 = [ 'step_id' => 'removed' ] + self::step_row();
        $unset                = [ 'step_id' => 'blank' ] + self::step_row();
        $graph                = [
            'nodes' => [
                [
                    'id'   => 'email',
                    'data' => [ 'block' => 'send_email' ],
                ],
                [
                    'id'   => 'blank',
                    'data' => [ 'block' => null ],
                ],
            ],
        ];
        $detail               = RunPresenter::detail( $row, [ self::step_row(), $gone, $unset ], $graph, self::no_items() );

        $this->assertSame( '7', $detail['parentRunId'] );
        $this->assertSame( 'Order #1693', $detail['subjectLabel'] );
        $this->assertNull( $detail['subjectUrl'] );
        $this->assertArrayNotHasKey( 'position', $detail );
        $this->assertArrayNotHasKey( 'scope', $detail );
        $step = $detail['steps'][0];
        $this->assertSame(
            [ 'id', 'runId', 'stepId', 'iteration', 'status', 'input', 'output', 'error', 'handle', 'attempt', 'startedAt', 'finishedAt', 'stepType', 'handleLabel', 'retries', 'nextTryAt', 'held' ],
            array_keys( $step )
        );
        $this->assertSame( '19', $step['runId'] );
        $this->assertSame( 'email', $step['stepId'] );
        $this->assertSame( 'send_email', $step['stepType'] );
        $this->assertNull( $detail['steps'][1]['stepType'] );
        $this->assertNull( $detail['steps'][2]['stepType'] );
        $this->assertNull( RunPresenter::detail( $row, [ self::step_row() ], null, self::no_items() )['steps'][0]['stepType'] );
        $this->assertSame( '2026-10-12T08:03:05+00:00', $step['finishedAt'] );
        // Objects, so an empty output is `{}` in JSON, not `[]`.
        $this->assertSame( '{}', wp_json_encode( $step['output'] ) );
        $this->assertSame( '{"subject":"Order {{ order.number }}"}', wp_json_encode( $step['input'] ) );
    }

    public function test_a_step_row_names_the_path_it_took_from_the_pinned_settings(): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 'sw',
                    'data' => [
                        'block'  => 'switch',
                        'config' => [
                            'cases' => [
                                [
                                    'id'    => 'case-vip',
                                    'label' => 'VIP',
                                    'rules' => [],
                                ],
                                [
                                    'id'    => 'case-2',
                                    'label' => '',
                                    'rules' => [],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $taken = fn( ?string $handle ) => RunPresenter::detail(
            self::run_row(),
            [
                [
                    'step_id' => 'sw',
                    'handle'  => $handle,
                ] + self::step_row(),
            ],
            $graph,
            self::no_items()
        )['steps'][0];

        $this->assertSame( [ 'case-vip', 'VIP' ], [ $taken( 'case-vip' )['handle'], $taken( 'case-vip' )['handleLabel'] ] );
        $this->assertSame( 'Case 2', $taken( 'case-2' )['handleLabel'] );
        $this->assertSame( 'Otherwise', $taken( 'default' )['handleLabel'] );
        $this->assertSame( [ null, null ], [ $taken( null )['handle'], $taken( null )['handleLabel'] ] );
        $this->assertNull( $taken( 'gone' )['handleLabel'] );
    }

    public function test_stats_are_zero_for_a_workflow_that_never_ran(): void {
        $this->assertSame(
            [
                'runs30d'       => 0,
                'lastRunAt'     => null,
                'lastRunStatus' => null,
                'lastRunId'     => null,
                'waitingRuns'   => 0,
                'skippedTicks'  => 0,
                'lastSkippedAt' => null,
                'refusedRuns'   => 0,
                'lastRefusedAt' => null,
            ],
            RunPresenter::stats( null, null, null )
        );
    }

    public function test_stats_name_the_newest_run_and_how_it_ended(): void {
        $this->assertSame(
            [
                'runs30d'       => 4,
                'lastRunAt'     => '2026-10-12T08:03:04+00:00',
                'lastRunStatus' => 'failed',
                'lastRunId'     => '31',
                'waitingRuns'   => 1,
                'skippedTicks'  => 3,
                'lastSkippedAt' => '2026-10-12T09:00:00+00:00',
                'refusedRuns'   => 5,
                'lastRefusedAt' => '2026-10-12T10:00:00+00:00',
            ],
            RunPresenter::stats(
                [
                    'recent'      => 4,
                    'waiting'     => 1,
                    'last_id'     => 31,
                    'last_run'    => '2026-10-12 08:03:04',
                    'last_status' => 'failed',
                ],
                [
                    'count' => 3,
                    'last'  => 1791795600,
                ],
                [
                    'count' => 5,
                    'last'  => 1791799200,
                ]
            )
        );
    }

    public function test_detail_shows_the_trigger_facts_with_their_labels(): void {
        $trigger = \YayMatik\Workflow\Extension\Register\Extensions::collect(
            [],
            fn( $registrar ) => $registrar->module(
                [
                    'id'    => 'acme',
                    'label' => 'Acme',
                ]
            )->trigger(
                'acme_points',
                [
                    'label'       => 'Points earned',
                    'description' => 'When points are earned.',
                    'provides'    => [ 'customer' ],
                    'facts'       => [
                        'points' => [
                            'label' => 'Points earned',
                            'type'  => 'number',
                        ],
                        'tier'   => [
                            'label'   => 'Tier',
                            'type'    => 'enum',
                            'options' => [ 'gold' => 'Gold' ],
                        ],
                        'at'     => [
                            'label' => 'Earned at',
                            'type'  => 'date',
                        ],
                    ],
                ]
            )
        )[0]->triggers()[0];
        $steps   = new \ReflectionProperty( \YayMatik\Workflow\Core\Steps\StepRegistry::class, 'steps' );
        $steps->setAccessible( true );
        $before = \YayMatik\Workflow\Core\Steps\StepRegistry::all();
        $steps->setValue( null, $before + [ 'acme_points' => $trigger ] );
        $row = [
            'trigger_id' => 'acme_points',
            'scope'      => [
                'trigger' => [
                    'points' => 42,
                    'tier'   => 'gold',
                    'at'     => gmmktime( 10, 0, 0, 10, 12, 2026 ),
                ],
            ],
        ] + self::run_row();
        try {
            $facts = RunPresenter::detail( $row, [], null, self::no_items() )['facts'];
        } finally {
            $steps->setValue( null, $before );
        }

        $this->assertSame(
            [
                [
                    'label' => 'Points earned',
                    'value' => '42',
                ],
                [
                    'label' => 'Tier',
                    'value' => 'Gold',
                ],
                [
                    'label' => 'Earned at',
                    'value' => '2026-10-12',
                ],
            ],
            $facts
        );
        $this->assertSame( [], RunPresenter::detail( self::run_row(), [], null, self::no_items() )['facts'] );
    }

    /**
     * The items of a loop row over orders, as `items()` lists them: one row per item, each written with the item's ref.
     *
     * @param string[] $keys Item ref key per item, from 1.
     */
    private static function loop_items( array $keys ): array {
        $graph = [
            'nodes' => [
                [
                    'id'   => 'loop',
                    'data' => [
                        'block'  => 'for_each',
                        'config' => [ 'source' => 'steps.get.orders' ],
                    ],
                ],
            ],
        ];
        $rows  = [];
        $paths = [];
        foreach ( array_values( $keys ) as $i => $key ) {
            $paths[] = (string) ( $i + 1 );
            $rows[]  = [
                'step_id' => 'note',
                'path'    => (string) ( $i + 1 ),
                'input'   => [
                    'note'                 => 'Hi',
                    RunStepStore::ITEM_KEY => $key,
                ],
            ] + self::step_row();
        }
        $page = fn() => [
            'total' => count( $keys ),
            'paths' => $paths,
            'rows'  => $rows,
        ];
        return RunPresenter::items( self::run_row(), [ 'step_id' => 'loop' ] + self::step_row() + [ 'path' => '' ], $graph, $page, 1 )['list'];
    }

    public function test_a_loop_item_is_named_by_its_order_with_a_link_and_a_gone_one_is_marked(): void {
        FakeOrder::$found = [
            12 => new FakeOrder(
                [
                    'id'             => 12,
                    'order_number'   => '1012',
                    'edit_order_url' => 'https://example.test/wp-admin/post.php?post=12&action=edit',
                ]
            ),
        ];
        $list             = self::loop_items( [ 'order:12', 'order:13' ] );
        FakeOrder::$found = [];

        $this->assertSame(
            [
                'label'   => 'Order #1012',
                'url'     => 'https://example.test/wp-admin/post.php?post=12&action=edit',
                'deleted' => false,
            ],
            $list[0]['item']
        );
        $this->assertSame(
            [
                'label'   => 'Order #13 (deleted)',
                'url'     => null,
                'deleted' => true,
            ],
            $list[1]['item']
        );
    }

    public function test_a_loop_customer_is_named_by_name_or_email_and_an_item_without_a_label_has_none(): void {
        FakeOrder::$found = [
            12 => new FakeOrder(
                [
                    'id'                 => 12,
                    'billing_first_name' => 'Ann',
                    'billing_last_name'  => 'Lee',
                ]
            ),
            14 => new FakeOrder(
                [
                    'id'            => 14,
                    'billing_email' => 'guest@example.test',
                ]
            ),
        ];
        $list             = self::loop_items( [ 'customer:order:12', 'customer:order:14', 'cart_item:abc' ] );
        FakeOrder::$found = [];

        $this->assertSame( 'Ann Lee', $list[0]['item']['label'] );
        $this->assertNull( $list[0]['item']['url'], 'a guest has no account to link' );
        $this->assertSame( 'guest@example.test', $list[1]['item']['label'] );
        $this->assertNull( $list[2]['item'] );
    }

    public function test_the_item_ref_is_not_part_of_a_rows_input(): void {
        $row = [ 'input' => [ RunStepStore::ITEM_KEY => 'order:12' ] ] + self::step_row();

        $this->assertSame( '{}', wp_json_encode( RunPresenter::detail( self::run_row(), [ $row ], null, self::no_items() )['steps'][0]['input'] ) );
    }
}
