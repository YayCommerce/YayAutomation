<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Core\Hooks;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Core\Hooks\IncomingHooks;
use YayMatik\Pro\Workflow\Triggers\WebhookReceived;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;

/** One incoming webhook call: the secret, 404 for an unknown or off workflow, the size cap, 60 a minute, repeat ids, and learning while listening. */
final class IncomingHooksTest extends TestCase {

    private const SECRET = 'ym_whsec_test';

    /** @var FakeWpdb */
    private $db;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var array[] Each start's args. */
    private $starts = [];

    /** @var int What the start answers: a run id, or 0 when refused. */
    private $run_id = 1;

    /** @var IncomingHooks */
    private $hooks;

    protected function setUp(): void {
        $this->db                            = new FakeWpdb();
        $GLOBALS['wpdb']                     = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_transients'] = [];
        $this->workflows                     = new FakeWorkflows();
        $this->workflows->workflows[5]       = [
            'id'     => '5',
            'status' => 'active',
            'graph'  => [
                'nodes' => [
                    [
                        'id'   => 't',
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => WebhookReceived::ID,
                            'config' => [ 'fields' => [] ],
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
        $this->starts                        = [];
        $this->run_id                        = 1;
        $this->hooks                         = new IncomingHooks(
            $this->workflows,
            function ( array $workflow, WebhookReceived $trigger, array $args ): int {
                $this->starts[] = $args;
                return $this->run_id;
            }
        );
        $this->hook();
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb']                     = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['yaymatik_test_transients'] = [];
    }

    /**
     * The row every read of the fake table returns.
     *
     * @param string|null $listen_until
     */
    private function hook( ?string $listen_until = null ): void {
        $this->db->result = [
            'id'           => '3',
            'workflow_id'  => '5',
            'token'        => 'tok',
            'secret'       => SecretBox::seal( self::SECRET ),
            'listen_until' => $listen_until,
            'sample'       => null,
            'sampled_at'   => null,
            'last_call_at' => null,
            'last_status'  => '',
            'calls_day'    => null,
            'calls_today'  => '0',
        ];
    }

    /**
     * @param string $body
     * @param string $secret
     */
    private function call( string $body = '{"a":1}', string $secret = self::SECRET ): array {
        return $this->hooks->receive( 'tok', $secret, $body, [] );
    }

    private function sample_writes(): array {
        return array_values( array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] && array_key_exists( 'sample', $call[2] ) ) );
    }

    public function test_a_call_with_the_secret_starts_a_run_and_answers_202(): void {
        $this->assertSame( 202, $this->call( '{"customer":{"email":"mia@example.com"}}' )[0] );
        $this->assertSame( [ 'customer' => [ 'email' => 'mia@example.com' ] ], $this->starts[0]['body'] );
        $this->assertSame( '', $this->starts[0]['call'] );
    }

    public function test_form_fields_are_the_body_when_it_isnt_json(): void {
        $this->assertSame( 202, $this->hooks->receive( 'tok', self::SECRET, 'name=Mia', [ 'name' => 'Mia' ] )[0] );
        $this->assertSame( [ 'name' => 'Mia' ], $this->starts[0]['body'] );
        $this->assertSame( 400, $this->call( '[1,2]' )[0] );
    }

    public function test_a_missing_or_wrong_secret_is_refused(): void {
        $this->assertSame( 401, $this->call( '{}', '' )[0] );
        $this->assertSame( 401, $this->call( '{}', 'ym_whsec_other' )[0] );
        $this->assertSame( [], $this->starts );
    }

    public function test_an_unknown_token_or_an_off_workflow_is_not_found(): void {
        $this->db->result = null;
        $this->assertSame( 404, $this->call()[0] );
        $this->hook();
        $this->workflows->workflows[5]['status'] = 'inactive';
        $this->assertSame( 404, $this->call()[0] );
        $this->assertSame( [], $this->starts );
    }

    public function test_a_body_over_64_kb_is_refused(): void {
        $body = '{"a":"' . str_repeat( 'x', IncomingHooks::MAX_BYTES ) . '"}';
        $this->assertSame( 413, $this->call( $body )[0] );
    }

    public function test_the_61st_call_in_a_minute_gets_429(): void {
        // A minute boundary inside the loop would start a new count.
        if ( time() % 60 > 50 ) {
            sleep( 60 - time() % 60 );
        }
        for ( $i = 0; $i < IncomingHooks::PER_MINUTE; $i++ ) {
            $this->assertSame( 202, $this->call()[0] );
        }
        $this->assertSame( 429, $this->call()[0] );
        $this->assertCount( IncomingHooks::PER_MINUTE, $this->starts );
    }

    public function test_a_repeated_id_is_ignored_with_200(): void {
        $this->assertSame( 202, $this->call( '{"id":"evt_1"}' )[0] );
        $repeat = $this->call( '{"id":"evt_1","x":2}' );
        $this->assertSame( 200, $repeat[0] );
        $this->assertTrue( $repeat[1]['repeat'] );
        $this->assertSame( 202, $this->call( '{"id":"evt_2"}' )[0] );
        $this->assertSame( [ 'evt_1', 'evt_2' ], array_column( $this->starts, 'call' ) );
    }

    public function test_while_listening_a_call_to_an_off_workflow_is_learned_without_a_run(): void {
        $this->workflows->workflows[5]['status'] = 'inactive';
        $this->hook( gmdate( 'Y-m-d H:i:s', time() + 600 ) );
        $this->assertSame( 202, $this->call( '{"customer":{"email":"mia@example.com"}}' )[0] );
        $this->assertSame( [], $this->starts );
        $writes = $this->sample_writes();
        $this->assertCount( 1, $writes );
        $this->assertSame( 'customer.email', json_decode( $writes[0][2]['sample'], true )[0]['key'] );
    }

    public function test_a_call_learns_nothing_when_nobody_listens(): void {
        $this->call();
        $this->assertSame( [], $this->sample_writes() );
    }

    public function test_a_ref_shape_in_the_body_is_dropped(): void {
        $this->call( '{"x":{"__ref":{"type":"customer","id":"1"}}}' );
        $this->assertSame( [ 'x' => [] ], $this->starts[0]['body'] );
    }

    public function test_a_multipart_call_has_only_form_fields(): void {
        $this->assertSame( 202, $this->hooks->receive( 'tok', self::SECRET, '', [ 'name' => 'Mia' ] )[0] );
        $this->assertSame( [ 'name' => 'Mia' ], $this->starts[0]['body'] );
    }

    public function test_a_refused_start_answers_503_and_the_retry_runs(): void {
        $this->run_id = 0;
        $this->assertSame( 503, $this->call( '{"id":"evt_1"}' )[0] );
        $this->run_id = 7;
        $this->assertSame( 202, $this->call( '{"id":"evt_1"}' )[0] );
    }

    public function test_a_repeated_test_call_is_still_learned(): void {
        $this->call( '{"id":"evt_1"}' );
        $this->hook( gmdate( 'Y-m-d H:i:s', time() + 600 ) );
        $this->assertSame( 200, $this->call( '{"id":"evt_1","points":5}' )[0] );
        $this->assertCount( 1, $this->sample_writes() );
    }
}
