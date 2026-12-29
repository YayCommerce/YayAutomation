<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeMailer;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Actions\SendEmail;
use YayMatik\Workflow\Conditions\Criteria;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Runtime\Replay;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Triggers\CartAbandoned;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/fake-wc.php';

/** A consent read that fails never sends: the step tries again at 2, 5 and 15 minutes, whatever its Retries, then fails. */
final class ConsentRetryTest extends TestCase {

    use LoopRuns;

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->set_up_runs();
        $this->db                             = new FakeWpdb();
        $GLOBALS['wpdb']                      = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        FakeMailer::$current                  = new FakeMailer();
        $this->orders[5]                      = new FakeOrder(
            [
                'id'            => 5,
                'total'         => 20.0,
                'billing_email' => 'ann@x.com',
            ]
        );
        $this->steps['mail']                  = new SendEmail( new UnsubscribeLink( 'secret' ) );
        $this->steps['check']                 = new Criteria();
        $this->steps['flaky_mail']            = new FakeStep(
            'flaky_mail',
            function () {
                // Reads consent as Send email does, then the send itself fails.
                ConsentStore::status( 'ann@x.com' );
                return StepResult::failed( 'Couldn’t send the email.', true );
            }
        );
        $this->steps['flaky_mail']->retryable = true;
        $this->install( false );
    }

    protected function tearDown(): void {
        FakeMailer::$current = null;
        $GLOBALS['wpdb']     = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    /**
     * Another load installing DB 14 (consent not ready), or done.
     *
     * @param bool $done
     */
    private function install( bool $done ): void {
        $GLOBALS['yaymatik_test_options'] = [
            UnsubscribeLink::SECRET_OPTION => 'secret',
            'yaymatik_db_version'          => $done ? '19' : '18',
        ];
    }

    private function mail_config(): array {
        return [
            'to'      => '{{ customer.email }}',
            'subject' => 'Thanks',
            'message' => 'Hello',
        ];
    }

    /**
     * Trigger → `step` (with `$retries`) → `after`.
     *
     * @param string $block
     * @param int    $retries
     */
    private function chain( string $block, int $retries ): void {
        $this->graph(
            [
                'step'  => [ $block, $this->mail_config() ],
                'after' => [ 'act', [] ],
            ],
            [ [ 't', 'step' ], [ 'step', 'after' ] ]
        );
        $this->graphs->graphs[3]['nodes'][1]['data']['retries'] = $retries;
    }

    private function condition(): void {
        $this->graph(
            [
                'step'  => [
                    'check',
                    [
                        'rules' => [
                            [
                                'field'     => 'customer.unsubscribed',
                                'operator'  => 'is_false',
                                'value'     => '',
                                'valueType' => 'value',
                            ],
                        ],
                    ],
                ],
                'after' => [ 'act', [] ],
            ],
            [ [ 't', 'step' ], [ 'step', 'after', 'then' ] ]
        );
    }

    /**
     * A run on order 5, its customer the order's.
     *
     * @param string $mode
     * @param array  $run  More run fields: `trigger_id`, `parent_run_id`.
     */
    private function customer_run( string $mode = RunStore::MODE_LIVE, array $run = [] ): int {
        $id = $this->runs->create_run(
            $run + [
                'workflow_id' => 9,
                'version_id'  => 3,
                'mode'        => $mode,
                'scope'       => [
                    'trigger' => [
                        'order'    => ( new Ref( 'order', 5 ) )->to_json(),
                        'customer' => ( new Ref( 'customer', 'order:5' ) )->to_json(),
                    ],
                ],
            ]
        );
        $this->runs->claim_run( $id, [ 'queued' ] );
        return $id;
    }

    /**
     * Whether the step has a row in the run.
     *
     * @param int    $id
     * @param string $step_id
     */
    private function ran( int $id, string $step_id ): bool {
        return (bool) array_filter( $this->runs->steps( $id ), fn( array $row ) => $row['step_id'] === $step_id );
    }

    /**
     * Seconds from now to the run's wake-up.
     *
     * @param int $id
     */
    private function delay( int $id ): int {
        return (int) strtotime( $this->runs->find_run( $id )['wait_until'] . ' UTC' ) - $this->clock->now;
    }

    /**
     * @dataProvider retries
     * @param int   $retries The node's Retries.
     * @param int[] $delays  Each wait: 2, 5, 15 minutes whatever the Retries, then the step backoff for what Retries has left.
     */
    public function test_send_email_retries_at_2_5_15_minutes_whatever_its_retries_then_fails_replayable( int $retries, array $delays ): void {
        $this->chain( 'mail', $retries );
        $id   = $this->customer_run();
        $seen = [];
        foreach ( $delays as $i => $unused ) {
            $this->assertSame( 'waiting', $this->slice( $id ), "try {$i}" );
            $seen[] = $this->delay( $id );
            $this->wake( $id );
        }
        $this->assertSame( $delays, $seen );
        $this->assertSame( 'failed', $this->slice( $id ), 'the last try' );
        $row = $this->row( $id, 'step' );
        $this->assertSame( [ 'failed', count( $delays ) + 1, 'Couldn’t check the customer’s email consent.' ], [ $row['status'], $row['attempt'], $row['error'] ] );
        $this->assertSame( [], FakeMailer::$current->sent, 'never sent' );
        $this->assertFalse( $this->ran( $id, 'after' ) );

        $this->install( true );
        $this->assertNull( ( new Replay( $this->runs, $this->graphs, $this->queue, $this->workflows ) )->run( $this->runs->find_run( $id ) ), 'replayable' );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertCount( 1, FakeMailer::$current->sent );
    }

    public function retries(): array {
        return [
            'Retries 0' => [ 0, [ 120, 300, 900 ] ],
            'Retries 5' => [ 5, [ 120, 300, 900, 3600, 10800 ] ],
        ];
    }

    public function test_a_waiting_run_follows_transactional_turned_on_when_it_resumes_and_reads_no_consent(): void {
        $this->chain( 'mail', 0 );
        $id = $this->customer_run();
        $this->assertSame( 'waiting', $this->slice( $id ), 'consent unreadable while it is marketing' );

        $this->workflows->workflows[9]['settings'] = [ 'transactional' => true ];
        $this->wake( $id );

        $this->assertSame( 'completed', $this->slice( $id ), 'consent still unreadable: not read at all' );
        $this->assertCount( 1, FakeMailer::$current->sent );
        $this->assertStringNotContainsString( 'Unsubscribe', FakeMailer::$current->sent[0][2] );
        $this->assertStringNotContainsString( 'List-Unsubscribe', FakeMailer::$current->headers[0] );
    }

    /**
     * @dataProvider marketing_chains
     * @param array $run    The run's own fields.
     * @param array $caller The run that called it: its workflow's switch and trigger; empty = none.
     */
    public function test_a_cart_run_or_a_run_a_cart_or_marketing_run_called_reads_consent_whatever_its_switch( array $run, array $caller ): void {
        $this->install( true );
        $this->db->results = [ [ [ 'status' => 'unsubscribed' ] ] ];
        // A cart trigger that reads no cart: only what it is matters here.
        $this->steps['cart_abandoned']             = new class() extends CartAbandoned {
            public function stop_reason( string $subject, array $config, bool $woke ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the parent's signature.
                return null;
            }
        };
        $this->workflows->workflows[9]['settings'] = [ 'transactional' => true ];
        if ( $caller ) {
            $this->workflows->workflows[8] = [
                'id'       => '8',
                'status'   => 'active',
                'graph'    => [],
                'settings' => [ 'transactional' => $caller['transactional'] ],
            ];
            $run['parent_run_id']          = $this->runs->create_run(
                [
                    'workflow_id' => 8,
                    'version_id'  => 2,
                    'trigger_id'  => $caller['trigger'],
                ]
            );
        }
        $this->chain( 'mail', 0 );
        $id = $this->customer_run( RunStore::MODE_LIVE, $run );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'skipped', 'The customer unsubscribed from these emails.' ], [ $this->row( $id, 'step' )['status'], $this->row( $id, 'step' )['error'] ] );
        $this->assertSame( [], FakeMailer::$current->sent );
    }

    public function marketing_chains(): array {
        return [
            'pinned to a cart version'                    => [ [ 'trigger_id' => 'cart_abandoned' ], [] ],
            'called by a cart run'                        => [
                [ 'trigger_id' => 'called_by' ],
                [
                    'transactional' => true,
                    'trigger'       => 'cart_abandoned',
                ],
            ],
            'called by a marketing run'                   => [
                [ 'trigger_id' => 'called_by' ],
                [
                    'transactional' => false,
                    'trigger'       => 'order_created',
                ],
            ],
            'its caller gone: strict, as a marketing one' => [ [ 'parent_run_id' => 99 ], [] ],
        ];
    }

    public function test_a_run_a_transactional_run_called_is_transactional(): void {
        $this->workflows->workflows[9]['settings'] = [ 'transactional' => true ];
        $this->workflows->workflows[8]             = [
            'id'       => '8',
            'status'   => 'active',
            'graph'    => [],
            'settings' => [ 'transactional' => true ],
        ];
        $parent                                    = $this->runs->create_run(
            [
                'workflow_id' => 8,
                'version_id'  => 2,
                'trigger_id'  => 'order_created',
            ]
        );
        $this->chain( 'mail', 0 );
        $id = $this->customer_run( RunStore::MODE_LIVE, [ 'parent_run_id' => $parent ] );

        $this->assertSame( 'completed', $this->slice( $id ), 'consent unreadable: not read' );
        $this->assertCount( 1, FakeMailer::$current->sent );
    }

    public function test_a_transactional_test_run_sends_nothing(): void {
        $this->workflows->workflows[9]['settings'] = [ 'transactional' => true ];
        $this->chain( 'mail', 0 );
        $id = $this->customer_run( RunStore::MODE_TEST );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [], FakeMailer::$current->sent );
    }

    public function test_a_failed_consent_query_never_sends(): void {
        $this->install( true );
        $this->db->results = [ false ];
        $this->chain( 'mail', 0 );
        $id = $this->customer_run();

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( 'Couldn’t check the customer’s email consent.', $this->row( $id, 'step' )['error'] );
        $this->assertSame( [], FakeMailer::$current->sent );

        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertCount( 1, FakeMailer::$current->sent );
    }

    public function test_a_consent_failure_past_its_own_tries_uses_what_is_left_of_the_steps_retries(): void {
        $this->install( true );
        $tries                                = 0;
        $this->steps['flaky_mail']            = new FakeStep(
            'flaky_mail',
            function () use ( &$tries ) {
                // Three send failures, then consent can't be read, then the mail goes.
                ++$tries;
                if ( $tries <= 3 ) {
                    return StepResult::failed( 'Couldn’t send the email.', true );
                }
                if ( 4 === $tries ) {
                    throw new \YayMatik\Workflow\Core\Consent\ConsentUnavailable( 'blip' );
                }
                return StepResult::ok( [ 'to' => 'ann@x.com' ] );
            }
        );
        $this->steps['flaky_mail']->retryable = true;
        $this->chain( 'flaky_mail', 5 );
        $id     = $this->customer_run();
        $delays = [];
        for ( $i = 0; $i < 4; $i++ ) {
            $this->assertSame( 'waiting', $this->slice( $id ), "try {$i}" );
            $delays[] = $this->delay( $id );
            $this->wake( $id );
        }
        $this->assertSame( [ 60, 300, 900, 3600 ], $delays, 'attempt 4 is a consent failure: Retries 5 still allows it, on the step backoff' );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 5, $this->row( $id, 'step' )['attempt'] );
    }

    public function test_consent_back_mid_way_sends_once(): void {
        $this->chain( 'mail', 0 );
        $id = $this->customer_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->wake( $id );
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->install( true );
        $this->wake( $id );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertCount( 1, FakeMailer::$current->sent );
        $this->assertSame( [ 'completed', 3 ], [ $this->row( $id, 'step' )['status'], $this->row( $id, 'step' )['attempt'] ] );
        $this->assertSame( 'completed', $this->row( $id, 'after' )['status'] );
    }

    public function test_a_send_failure_after_consent_retries_still_follows_the_nodes_retries(): void {
        $this->chain( 'flaky_mail', 3 );
        $id = $this->customer_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( 120, $this->delay( $id ), 'consent: 2 minutes' );
        $this->install( true );
        $this->wake( $id );

        // Attempt 2 reads consent, then the send fails: Retries 3 allows it, on the send backoff for try 2.
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( 300, $this->delay( $id ), 'the send backoff of try 2' );
        $this->wake( $id );
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( 900, $this->delay( $id ), 'the send backoff of try 3' );
        $this->wake( $id );
        $this->assertSame( 'failed', $this->slice( $id ), 'attempt 4 is past Retries 3' );
        $this->assertSame( 4, $this->row( $id, 'step' )['attempt'] );
    }

    public function test_a_condition_on_customer_unsubscribed_retries_and_never_reads_as_false(): void {
        $this->condition();
        $id = $this->customer_run();
        $this->assertSame( 'waiting', $this->slice( $id ), (string) ( $this->row( $id, 'step' )['error'] ?? '' ) );
        $this->assertSame( 120, $this->delay( $id ) );
        $this->assertSame( [ 'waiting', 'Couldn’t check the customer’s email consent.' ], [ $this->row( $id, 'step' )['status'], $this->row( $id, 'step' )['error'] ] );
        $this->assertFalse( $this->ran( $id, 'after' ), 'no path taken' );

        $this->install( true );
        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'completed', $this->row( $id, 'after' )['status'], 'not unsubscribed: the then path' );

        $this->install( false );
        $id = $this->customer_run();
        for ( $i = 0; $i < 3; $i++ ) {
            $this->slice( $id );
            $this->wake( $id );
        }
        $this->assertSame( 'failed', $this->slice( $id ) );
    }

    public function test_a_test_run_fails_at_once(): void {
        $this->chain( 'mail', 5 );
        $id = $this->customer_run( RunStore::MODE_TEST );

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( [ 'failed', 1 ], [ $this->row( $id, 'step' )['status'], $this->row( $id, 'step' )['attempt'] ] );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_with_no_queue_it_fails_at_once(): void {
        $this->queue->available = false;
        $this->chain( 'mail', 5 );

        $this->assertSame( 'failed', $this->slice( $this->customer_run() ) );
        $this->assertSame( [], FakeMailer::$current->sent );
    }
}
