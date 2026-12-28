<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Data\EmailCustomer;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;

/** The privacy index: what each write adds to `run_emails`, matching what the old scan found. */
final class RunEmailsTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var string */
    private $log;

    /** @var string|false */
    private $old_log;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = $this->db;
        $this->log       = (string) tempnam( sys_get_temp_dir(), 'yaymatik-log' );
        $this->old_log   = ini_set( 'error_log', $this->log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Logger writes to the PHP error log without WooCommerce.
    }

    protected function tearDown(): void {
        ini_set( 'error_log', (string) $this->old_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
        unlink( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = new FakeWpdb();
    }

    /**
     * Index values one write adds, read back from its INSERT.
     *
     * @param string[] $json
     * @param string[] $text
     * @return string[]
     */
    private function indexed( array $json, array $text = [] ): array {
        $this->db->calls = [];
        RunStore::index_emails( RunStore::emails_in( $json, $text ), [ 1 ] );
        $sql = $this->index_sql();
        if ( '' === $sql ) {
            return [];
        }
        preg_match_all( "/SELECT '((?:[^'\\\\]|\\\\.)*)' AS email/", $sql, $found );
        $emails = array_map( 'stripslashes', $found[1] );
        sort( $emails );
        return $emails;
    }

    private function index_sql(): string {
        foreach ( $this->db->calls as $call ) {
            if ( 'query' === $call[0] && 0 === strpos( $call[1], 'INSERT IGNORE INTO `wp_yaymatik_run_emails`' ) ) {
                return $call[1];
            }
        }
        return '';
    }

    public function test_json_counts_only_a_whole_string_that_is_an_email_or_a_claim_key(): void {
        $key = 'email:' . hash( 'sha256', 'bob@x.test' );

        $this->assertSame( [ 'bob@x.test' ], $this->indexed( [ '{"to":"Bob@X.test"}' ] ) );
        $this->assertSame( [ 'bob@x.test' ], $this->indexed( [ '{"bob@x.test":1}' ] ) );
        $this->assertSame( [ 'a@x.test', 'b@x.test' ], $this->indexed( [ '{"to":["a@x.test",{"cc":"b@x.test"}]}', '{"n":3}' ] ) );
        $this->assertSame( [ $key ], $this->indexed( [ wp_json_encode( [ 'claim_key' => $key ] ) ] ) );
        $this->assertSame( [], $this->indexed( [ '{"to":" bob@x.test"}', '{"note":"Hi bob@x.test"}', '{"k":"email:abc"}', 'not json' ] ) );
    }

    public function test_a_steps_run_detail_is_read_and_scrubbed_as_text(): void {
        $output = (string) wp_json_encode(
            [
                'status'     => 200,
                'run-detail' => [
                    'line'    => 'POST x → 200',
                    'request' => "POST https://x.test\n\n{\"email\":\"Bob@x.test\",\"other\":\"bobby@x.test\"}",
                ],
            ]
        );
        $this->assertSame( [ 'bob@x.test', 'bobby@x.test' ], $this->indexed( [ $output ] ) );

        $replace = new \ReflectionMethod( RunStore::class, 'replace_json' );
        $replace->setAccessible( true );
        $scrubbed = json_decode( $replace->invoke( null, $output, 'bob@x.test' ), true );
        $this->assertSame( "POST https://x.test\n\n{\"email\":\"[deleted]\",\"other\":\"bobby@x.test\"}", $scrubbed['run-detail']['request'] );
        $this->assertSame( 200, $scrubbed['status'] );
    }

    public function test_text_finds_what_the_old_regexp_found(): void {
        $this->assertSame( [ 'bob@x.test' ], $this->indexed( [], [ 'Sent to bob@x.test.' ] ) );
        $this->assertSame( [ 'bob@x.test' ], $this->indexed( [], [ 'Sent to <BOB@X.TEST>, twice: bob@x.test..' ] ) );
        $this->assertSame( [ 'bob@x.test.au' ], $this->indexed( [], [ 'bob@x.test.au' ] ) );
        $this->assertSame( [ 'bob@x.test-x' ], $this->indexed( [], [ 'bob@x.test-x' ] ) );
        $this->assertSame( [ 'xbob@x.test' ], $this->indexed( [], [ 'xbob@x.test' ] ) );
        // The old REGEXP for `neil@x.test` matched here too: an apostrophe isn't in its look-behind class.
        $this->assertSame( [ 'neil@x.test', "o'neil@x.test" ], $this->indexed( [], [ "Mail for o'neil@x.test failed." ] ) );
        $this->assertSame( [ 'a@x.test', 'b@y.test' ], $this->indexed( [], [ 'a@x.test, b@y.test' ] ) );
        $this->assertSame( [], $this->indexed( [], [ 'No address @ here', '' ] ) );
    }

    public function test_values_are_cut_to_190_characters(): void {
        $long = str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 60 ) . '.' . str_repeat( 'c', 60 ) . '.' . str_repeat( 'd', 30 ) . '.test';
        $this->assertSame( [ substr( $long, 0, 190 ) ], $this->indexed( [ wp_json_encode( [ 'to' => $long ] ) ] ) );
    }

    public function test_every_write_indexes_its_run_only_when_it_holds_an_email(): void {
        $writes = [
            'create'         => [
                fn() => RunStore::create(
                    [
                        'workflow_id' => 1,
                        'version_id'  => 2,
                        'scope'       => [ 'to' => 'a@x.test' ],
                    ]
                ),
                '1',
            ],
            'save'           => [ fn() => RunStore::save( 5, [ 'error' => 'Bounced: a@x.test' ] ), '5' ],
            'fail'           => [ fn() => RunStore::fail( 5, [ 'error' => 'Bounced: a@x.test' ] ), '5' ],
            'cancel_waiting' => [ fn() => RunStore::cancel_waiting( [ 4, 5 ], 'Erased a@x.test' ), '4,5', "SELECT id FROM `wp_yaymatik_runs` WHERE id IN (4,5) AND status = 'cancelled' AND error = 'Erased a@x.test'" ],
            'start'          => [ fn() => RunStepStore::start( 7, 'n1', 0, [ 'to' => 'a@x.test' ] ), '7' ],
            'finish'         => [ fn() => RunStepStore::finish( 3, RunStepStore::STATUS_FAILED, [], 'Bounced: a@x.test' ), '7', 'SELECT run_id FROM `wp_yaymatik_run_steps` WHERE id = 3' ],
            'close_open'     => [ fn() => RunStepStore::close_open( 7, RunStepStore::STATUS_CANCELLED, 'Erased a@x.test' ), '7' ],
            'steps cancel'   => [ fn() => RunStepStore::cancel_waiting( [ 4 ], 'Erased a@x.test' ), '4', "SELECT DISTINCT run_id FROM `wp_yaymatik_run_steps` WHERE run_id IN (4) AND status = 'cancelled' AND error = 'Erased a@x.test'" ],
        ];
        foreach ( $writes as $name => $case ) {
            list( $write, $run_ids ) = $case;
            $this->db                = new FakeWpdb();
            $this->db->result        = 1;
            // The run lookups answer with the ids the index then names.
            $this->db->results = isset( $case[2] ) ? [ 1, array_map( 'intval', explode( ',', $run_ids ) ) ] : [];
            if ( 'finish' === $name ) {
                $this->db->results = [ '7' ];
            }
            $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
            $write();
            $this->assertSame( "INSERT IGNORE INTO `wp_yaymatik_run_emails` (run_id, email) SELECT r.id, e.email FROM `wp_yaymatik_runs` r CROSS JOIN (SELECT 'a@x.test' AS email) e WHERE r.id IN ({$run_ids})", $this->index_sql(), $name );
            if ( isset( $case[2] ) ) {
                $this->assertContains( $case[2], array_column( $this->db->calls, 1 ), $name );
            }
        }

        $this->db->calls = [];
        RunStore::create(
            [
                'workflow_id' => 1,
                'version_id'  => 2,
                'scope'       => [ 'trigger' => [ 'order' => 'order:12' ] ],
            ]
        );
        RunStore::save( 5, [ 'status' => RunStore::STATUS_COMPLETED ] );
        RunStepStore::start( 7, 'n1', 0, [ 'note' => 'Hi' ] );
        RunStepStore::finish( 3, RunStepStore::STATUS_COMPLETED );
        RunStepStore::close_open( 7, RunStepStore::STATUS_CANCELLED, 'Off.' );
        $this->assertSame( '', $this->index_sql() );
    }

    public function test_cancel_writes_index_nothing_when_no_row_changed(): void {
        $this->db->result = 0;
        RunStore::cancel_waiting( [ 4 ], 'Erased a@x.test' );
        RunStepStore::close_open( 7, RunStepStore::STATUS_CANCELLED, 'Erased a@x.test' );
        RunStepStore::cancel_waiting( [ 4 ], 'Erased a@x.test' );
        $this->assertSame( '', $this->index_sql() );
    }

    public function test_an_index_failure_is_logged_and_the_write_stands(): void {
        $this->db->results = [ '7' ];
        $this->db->result  = false;
        $this->assertTrue( RunStepStore::finish( 3, RunStepStore::STATUS_COMPLETED, [ 'to' => 'a@x.test' ] ) );
        $this->assertStringContainsString( "Could not index a run's emails", (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = new class() {
            /** @var string */
            public $prefix = 'wp_';

            /** @var string */
            public $last_error = '';

            /** @var int */
            public $insert_id = 0;

            public function prepare( $query ) {
                return $query;
            }

            public function insert() {
                $this->insert_id = 9;
                return 1;
            }

            public function update() {
                return 1;
            }

            public function query() {
                throw new \RuntimeException( 'Gone away' );
            }
        };
        $this->assertSame( 9, RunStepStore::start( 7, 'n1', 0, [ 'to' => 'a@x.test' ] ) );
        $this->assertStringContainsString( "Could not index a run's emails: Gone away", (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
    }

    public function test_lookups_collect_run_ids_from_the_index_and_the_subjects(): void {
        $key   = 'email:' . hash( 'sha256', 'bob@x.test' );
        $index = "SELECT run_id FROM `wp_yaymatik_run_emails` WHERE email IN ('bob@x.test','{$key}','cart:4','order:9')";

        $this->db->results = [ [ '5', '3' ], [ '3', '8' ] ];
        $this->db->result  = [];
        RunStore::for_export( 'bob@x.test', [ 'cart:4', 'order:9', 'acme:3' ], 20, 40 );
        $this->assertSame(
            [
                $index,
                "SELECT id FROM `wp_yaymatik_runs` WHERE subject IN ('cart:4','order:9','acme:3')",
                'SELECT r.id, r.status, r.started_at, w.name AS workflow_name FROM `wp_yaymatik_runs` r LEFT JOIN `wp_yaymatik_workflows` w ON w.id = r.workflow_id WHERE r.id IN (3,5,8) ORDER BY r.id LIMIT 20 OFFSET 40',
            ],
            array_column( $this->db->calls, 1 ),
            'a module subject is matched by subject only'
        );

        $this->db->calls   = [];
        $this->db->results = [ [ '5' ], [] ];
        RunStore::ids_mentioning( 'bob@x.test', [ 'cart:4', 'order:9' ], [ 'cart:4', 'order:9', 'user:6' ], 20 );
        $this->assertSame(
            [
                $index,
                "SELECT id FROM `wp_yaymatik_runs` WHERE subject IN ('cart:4','order:9','user:6') AND status = 'waiting'",
                "SELECT id, status FROM `wp_yaymatik_runs` WHERE id IN (5) AND status NOT IN ('queued','running') ORDER BY id LIMIT 20",
            ],
            array_column( $this->db->calls, 1 ),
            'runs by the strict ref keys; waiting ones by the wider subjects too'
        );

        $this->db->calls   = [];
        $this->db->results = [ [ '6' ] ];
        $this->db->result  = null;
        $this->assertFalse( RunStore::in_progress_mentioning( 'bob@x.test', [] ) );
        $this->assertSame( [ "SELECT run_id FROM `wp_yaymatik_run_emails` WHERE email IN ('bob@x.test','{$key}')", "SELECT id FROM `wp_yaymatik_runs` WHERE id IN (6) AND status IN ('queued','running') LIMIT 1" ], array_column( $this->db->calls, 1 ) );

        $this->db->calls   = [];
        $this->db->results = [ [] ];
        $this->assertSame( [], RunStore::ids_mentioning( 'nobody@x.test', [], [], 20 ) );
        $this->assertCount( 1, $this->db->calls );
    }

    public function test_erase_removes_the_persons_index_rows_except_where_it_failed(): void {
        $key               = 'email:' . hash( 'sha256', 'bob@x.test' );
        $this->db->results = [
            [ '4', '5' ],
            [],
            [
                [
                    'id'    => '4',
                    'scope' => '{"to":"bob@x.test"}',
                    'error' => null,
                ],
            ],
            1,
            [ '5' ],
        ];
        // Run 4 scrubbed, run 5's link left by an overwritten value removed: both count.
        $this->assertSame( 2, RunStore::anonymize( [ 4, 5, 6 ], 'bob@x.test', [] ) );
        $this->assertSame( "DELETE FROM `wp_yaymatik_run_emails` WHERE run_id IN (4,5) AND email IN ('bob@x.test','{$key}')", $this->db->last_sql() );

        // The scrub of run 4 fails: its rows stay for the next erase.
        $db = new class() {
            /** @var string */
            public $prefix = 'wp_';

            /** @var string */
            public $last_error = '';

            /** @var string[] */
            public $sql = [];

            /** @var array */
            public $results = [];

            public function prepare( $query, ...$args ) {
                return ( new FakeWpdb() )->prepare( $query, ...$args );
            }

            public function get_col( $sql ) {
                return false !== strpos( $sql, 'run_emails' ) ? [] : [ '4', '5' ];
            }

            public function get_results( $sql ) {
                return false !== strpos( $sql, 'wp_yaymatik_runs' ) ? [
                    [
                        'id'    => '4',
                        'scope' => '{"to":"bob@x.test"}',
                        'error' => null,
                    ],
                ] : [];
            }

            public function update() {
                return false;
            }

            public function query( $sql ) {
                $this->sql[] = $sql;
                return 1;
            }
        };
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = $db;
        RunStore::anonymize( [ 4, 5 ], 'bob@x.test', [] );
        $this->assertSame(
            [
                "UPDATE `wp_yaymatik_runs` SET subject = 'email:[deleted]' WHERE id IN (5) AND subject = '{$key}'",
                "DELETE FROM `wp_yaymatik_run_emails` WHERE run_id IN (5) AND email IN ('bob@x.test','{$key}')",
            ],
            $db->sql
        );

        // A read that fails leaves every link.
        $db->sql        = [];
        $db->last_error = 'Lock wait timeout';
        RunStore::anonymize( [ 4, 5 ], 'bob@x.test', [] );
        $this->assertSame( [], $db->sql );
    }

    public function test_refs_about_a_person_are_indexed_by_key_and_others_are_not(): void {
        $ref   = fn( string $type, string $id ) => ( new Ref( $type, $id ) )->to_json();
        $scope = wp_json_encode(
            [
                'trigger' => [
                    'order'    => $ref( 'order', '12' ),
                    'customer' => $ref( 'customer', 'order:12' ),
                    'cart'     => $ref( 'cart', '4' ),
                    'review'   => $ref( 'review', '9' ),
                    'product'  => $ref( 'product', '7' ),
                    'coupon'   => $ref( 'coupon', '3' ),
                ],
            ]
        );
        $this->assertSame( [ 'cart:4', 'order:12', 'review:9' ], $this->indexed( [ $scope ] ), 'a customer by order is its order; no product or coupon' );
        $this->assertSame( [ 'user:5' ], $this->indexed( [ wp_json_encode( [ 'customer' => $ref( 'customer', 'user:5' ) ] ) ] ) );
        $this->assertSame( [ 'order:31' ], $this->indexed( [ '{"subject":"Hi","__item":"order:31"}' ] ), 'a loop row’s item' );
        $this->assertSame( [ 'user:8' ], $this->indexed( [ '{"__item":"customer:user:8"}' ] ) );
        $this->assertSame( [], $this->indexed( [ '{"__item":"product:7"}', '{"note":"order:12"}', '{"__ref":{"type":"order","id":"x"}}' ] ), 'a product item, plain text, a malformed id' );
    }

    public function test_erase_deletes_only_the_persons_ref_rows(): void {
        $key               = 'email:' . hash( 'sha256', 'bob@x.test' );
        $this->db->results = [ [ '4' ], [], [], 1, [ '4' ] ];
        $this->assertSame( 1, RunStore::anonymize( [ 4 ], 'bob@x.test', [ 'order:12', 'user:5', 'acme:3' ] ), 'a run found by its ref key counts as handled' );
        $this->assertSame( "DELETE FROM `wp_yaymatik_run_emails` WHERE run_id IN (4) AND email IN ('bob@x.test','{$key}','order:12','user:5')", $this->db->last_sql(), 'another person’s order:13 in the same run keeps its row' );
    }

    public function test_erase_blanks_set_variable_text_and_rule_values_of_a_run_about_two_people(): void {
        // Ann's order run: a Set variable holds her name, a Get data filter names Bea.
        $filters  = [
            'match' => 'all',
            'rules' => [
                [
                    'field'    => 'customer.email',
                    'operator' => 'is',
                    'value'    => 'bea@y.test',
                ],
            ],
        ];
        $variable = [
            'name'  => 'Contact',
            'type'  => 'text',
            'value' => 'Contact {{ customer.full_name }}',
        ];
        $scope    = [
            'trigger' => [ 'order' => ( new Ref( 'order', '12' ) )->to_json() ],
            'steps'   => [
                'v1' => [ 'value' => 'Contact Ann Lee' ],
                'g1' => [
                    'count'  => 1,
                    'orders' => $filters,
                ],
            ],
        ];
        $this->assertSame( [ 'bea@y.test', 'order:12' ], $this->indexed( [ wp_json_encode( $scope ), wp_json_encode( $filters ) ] ), 'Bea finds the run by her address, Ann by her order' );

        foreach ( [ [ 'ann@x.test', [ 'order:12' ] ], [ 'bea@y.test', [] ] ] as list( $email, $strict ) ) {
            $this->db->calls   = [];
            $this->db->results = [
                [ '4' ],
                [
                    [
                        'id'      => '7',
                        'run_id'  => '4',
                        'input'   => wp_json_encode( $variable ),
                        'output'  => '{"value":"Contact Ann Lee"}',
                        'error'   => null,
                        'step_id' => 'v1',
                        'path'    => '',
                    ],
                    [
                        'id'      => '8',
                        'run_id'  => '4',
                        'input'   => wp_json_encode( $filters + [ 'list' => 'orders' ] ),
                        'output'  => wp_json_encode( [ 'orders' => $filters ] ),
                        'error'   => null,
                        'step_id' => 'g1',
                        'path'    => '',
                    ],
                ],
                [
                    [
                        'id'    => '4',
                        'scope' => wp_json_encode( $scope ),
                        'error' => null,
                    ],
                ],
            ];
            $this->assertSame( 1, RunStore::anonymize( [ 4 ], $email, $strict ), $email );
            $updates = array_column( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ), 2 );
            $this->assertSame( '{"value":"[deleted]"}', $updates[0]['output'], "{$email}: the variable's row" );
            $this->assertArrayNotHasKey( 'input', $updates[0], "{$email}: its settings stay" );
            $this->assertSame( '[deleted]', json_decode( $updates[1]['input'], true )['rules'][0]['value'], "{$email}: the filter in the step's input" );
            $this->assertSame( '[deleted]', json_decode( $updates[1]['output'], true )['orders']['rules'][0]['value'], "{$email}: and output" );
            $after = json_decode( $updates[2]['scope'], true );
            $this->assertSame( [ '[deleted]', '[deleted]', 1 ], [ $after['steps']['v1']['value'], $after['steps']['g1']['orders']['rules'][0]['value'], $after['steps']['g1']['count'] ], "{$email}: the scope; the count stays" );
        }
    }

    /**
     * A For each over Ann's order 12 and Bea's order 13 with a text Set variable, as anonymize reads it.
     *
     * @param bool   $ann_last Ann's row is the step's last.
     * @param string $status
     * @param string $type     The loop's item type: `order`, or `customer` (`customer:order:12`).
     */
    private function loop_run( bool $ann_last, string $status = 'completed', string $type = 'order' ): array {
        $variable = [
            'name'  => 'Contact',
            'type'  => 'text',
            'value' => 'Contact {{ customer.full_name }}',
        ];
        $row      = fn( int $id, string $item, string $name ) => [
            'id'      => (string) $id,
            'run_id'  => '4',
            'path'    => (string) ( $id - 6 ),
            'input'   => wp_json_encode( $variable + [ RunStepStore::ITEM_KEY => 'order' === $type ? $item : "customer:{$item}" ] ),
            'output'  => wp_json_encode( [ 'value' => "Contact {$name}" ] ),
            'error'   => null,
            'step_id' => 'v1',
        ];
        $rows     = $ann_last ? [ $row( 7, 'order:13', 'Bea Hill' ), $row( 8, 'order:12', 'Ann Lee' ) ] : [ $row( 7, 'order:12', 'Ann Lee' ), $row( 8, 'order:13', 'Bea Hill' ) ];
        $scope    = [
            'steps' => [
                'v1' => [ 'value' => $ann_last ? 'Contact Ann Lee' : 'Contact Bea Hill' ],
                'g1' => [
                    'orders' => [
                        'rules' => [
                            [
                                'field' => 'order.customer_note',
                                'value' => 'gift',
                            ],
                        ],
                    ],
                ],
            ],
        ];
        return [
            [ '4' ],
            $rows,
            [
                [
                    'id'     => '4',
                    'scope'  => wp_json_encode( $scope ),
                    'error'  => null,
                    'status' => $status,
                ],
            ],
        ];
    }

    /** Each row and scope update anonymize sent, by row id; the run's under 'scope'. */
    private function updates(): array {
        $out = [];
        foreach ( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ) as $call ) {
            $out[ isset( $call[2]['scope'] ) ? 'scope' : $call[3]['id'] ] = $call[2];
        }
        return $out;
    }

    public function test_a_loop_about_several_people_loses_only_the_persons_rows(): void {
        $this->db->results = $this->loop_run( false );
        RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ], [ 4 ] );
        $updates = $this->updates();
        $this->assertSame( '{"value":"[deleted]"}', $updates[7]['output'], 'Ann’s row' );
        $this->assertArrayNotHasKey( 8, $updates, 'Bea’s row untouched' );
        $this->assertArrayNotHasKey( 'scope', $updates, 'the scope holds Bea’s value (her row is last), and the filters before the loop stay' );

        $this->db->calls   = [];
        $this->db->results = $this->loop_run( true );
        RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ], [ 4 ] );
        $updates = $this->updates();
        $this->assertSame( [ 8 ], array_keys( array_diff_key( $updates, [ 'scope' => true ] ) ), 'only Ann’s row' );
        $scope = json_decode( $updates['scope']['scope'], true )['steps'];
        $this->assertSame( [ '[deleted]', 'gift' ], [ $scope['v1']['value'], $scope['g1']['orders']['rules'][0]['value'] ], 'her row is last: the step’s scope value too; the filters stay' );
    }

    public function test_a_loop_over_customers_matches_the_person_by_the_items_ref_key(): void {
        $this->db->results = $this->loop_run( true, 'completed', 'customer' );
        RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ], [ 4 ] );
        $updates = $this->updates();
        $this->assertSame( [ 8, 'scope' ], array_keys( $updates ), '`customer:order:12` is Ann’s' );
    }

    public function test_an_inner_loops_rows_follow_the_outer_item(): void {
        $variable          = [
            'name'  => 'Line',
            'type'  => 'text',
            'value' => '{{ customer.full_name }} bought {{ product.name }}',
        ];
        $row               = fn( int $id, string $step, string $path, string $item, array $output ) => [
            'id'      => (string) $id,
            'run_id'  => '4',
            'path'    => $path,
            'input'   => wp_json_encode( ( 'inner' === $step ? [ 'source' => 'order.items' ] : $variable ) + [ RunStepStore::ITEM_KEY => $item ] ),
            'output'  => wp_json_encode( $output ),
            'error'   => null,
            'step_id' => $step,
        ];
        $this->db->results = [
            [ '4' ],
            [
                $row( 7, 'inner', '1', 'customer:order:12', [ 'count' => 1 ] ),
                $row( 8, 'line', '1.1', 'product:5', [ 'value' => 'Ann Lee bought Mug' ] ),
                $row( 9, 'inner', '2', 'customer:order:13', [ 'count' => 1 ] ),
                $row( 10, 'line', '2.1', 'product:5', [ 'value' => 'Bea Hill bought Mug' ] ),
            ],
            [
                [
                    'id'     => '4',
                    'scope'  => '{"steps":{"line":{"value":"Bea Hill bought Mug"}}}',
                    'error'  => null,
                    'status' => 'completed',
                ],
            ],
        ];
        RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ], [ 4 ] );
        $updates = $this->updates();
        $this->assertSame( [ 8 ], array_keys( $updates ), 'her inner row only; Bea’s is last, so the scope stays' );
        $this->assertSame( '{"value":"[deleted]"}', $updates[8]['output'] );
    }

    public function test_a_waiting_loop_keeps_what_it_reads_and_stays_findable(): void {
        $this->db->results = $this->loop_run( true, 'waiting' );
        RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ], [ 4 ] );
        $updates = $this->updates();
        $this->assertSame( '{"value":"[deleted]"}', $updates[8]['output'], 'her row' );
        $this->assertSame( '[deleted]', json_decode( $updates['scope']['scope'], true )['steps']['v1']['value'], 'her text in the scope' );
        $this->assertSame( [], array_filter( array_column( $this->db->calls, 1 ), fn( $sql ) => is_string( $sql ) && 0 === strpos( $sql, 'DELETE FROM `wp_yaymatik_run_emails`' ) ), 'her index rows stay, so erasing again after it ends finds it' );
    }

    public function test_the_persons_own_run_is_blanked_whole_other_loop_rows_included(): void {
        $this->db->results = $this->loop_run( false );
        RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ] );
        $updates = $this->updates();
        $this->assertSame( [ '{"value":"[deleted]"}', '{"value":"[deleted]"}' ], [ $updates[7]['output'], $updates[8]['output'] ], 'over-erase: Bea’s loop row too' );
        $scope = json_decode( $updates['scope']['scope'], true )['steps'];
        $this->assertSame( [ '[deleted]', '[deleted]' ], [ $scope['v1']['value'], $scope['g1']['orders']['rules'][0]['value'] ] );
    }

    public function test_runs_covering_others_have_loop_rows_and_a_subject_not_the_persons(): void {
        $key               = 'email:' . hash( 'sha256', 'ann@x.test' );
        $this->db->results = [ [ '4', '6' ] ];
        $this->assertSame( [ 4, 6 ], RunStore::covering_others( [ 4, 5, 6 ], 'ann@x.test', [ 'order:12', 'acme:3' ] ) );
        $this->assertSame( "SELECT DISTINCT r.id FROM `wp_yaymatik_runs` r INNER JOIN `wp_yaymatik_run_steps` s ON s.run_id = r.id WHERE r.id IN (4,5,6) AND r.subject NOT IN ('order:12','acme:3','{$key}') AND (s.input LIKE '%\\\"\\\\_\\\\_item\\\":\\\"order:%' OR s.input LIKE '%\\\"\\\\_\\\\_item\\\":\\\"customer:%' OR s.input LIKE '%\\\"\\\\_\\\\_item\\\":\\\"cart:%' OR s.input LIKE '%\\\"\\\\_\\\\_item\\\":\\\"review:%') ORDER BY r.id", $this->db->last_sql() );

        $this->db->results    = [ [] ];
        $this->db->last_error = 'gone away';
        $this->assertSame( [], RunStore::covering_others( [ 4 ], 'ann@x.test', [] ), 'a failed read: each run erased whole' );
        $this->db->last_error = '';
        $this->assertSame( [], RunStore::covering_others( [], 'ann@x.test', [] ) );
    }

    public function test_a_failed_run_erase_changed_is_marked_and_one_it_left_alone_is_not(): void {
        $variable = [
            'name'  => 'Contact',
            'type'  => 'text',
            'value' => 'Contact {{ customer.full_name }}',
        ];
        foreach ( [
            'failed'    => true,
            'completed' => false,
        ] as $status => $marked ) {
            $this->db->calls   = [];
            $this->db->results = [
                [ '4' ],
                [
                    [
                        'id'      => '7',
                        'run_id'  => '4',
                        'input'   => wp_json_encode( $variable ),
                        'output'  => '{"value":"Contact Ann Lee"}',
                        'error'   => null,
                        'step_id' => 'v1',
                        'path'    => '',
                    ],
                ],
                [
                    [
                        'id'     => '4',
                        'scope'  => '{"steps":{"v2":{"count":1}}}',
                        'error'  => null,
                        'status' => $status,
                    ],
                ],
            ];
            RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ] );
            $scopes = array_column( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] && isset( $call[2]['scope'] ) ), 2 );
            $this->assertSame( $marked ? [ [ 'scope' => '{"steps":{"v2":{"count":1}},"erased":true}' ] ] : [], $scopes, "{$status}: only a step row changed" );
        }

        $this->db->calls   = [];
        $this->db->results = [
            [ '4' ],
            [],
            [
                [
                    'id'     => '4',
                    'scope'  => '{"to":"bob@x.test"}',
                    'error'  => null,
                    'status' => 'failed',
                ],
            ],
            [],
        ];
        RunStore::anonymize( [ 4 ], 'cy@x.test', [] );
        $this->assertSame( [], array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ), 'a failed run with nothing of the person is left alone' );
    }

    public function test_a_called_run_is_indexed_with_who_it_is_for_as_it_is_created(): void {
        $this->db->result = 1;
        RunStore::create(
            [
                'workflow_id' => 2,
                'version_id'  => 22,
                'about'       => [ 'order:12', 'bob@x.test', 'product:5', 'not an email' ],
            ]
        );
        $this->assertContains( "INSERT IGNORE INTO `wp_yaymatik_run_emails` (run_id, email) SELECT r.id, e.email FROM `wp_yaymatik_runs` r CROSS JOIN (SELECT 'order:12' AS email UNION ALL SELECT 'bob@x.test' AS email) e WHERE r.id IN (1)", array_column( $this->db->calls, 1 ), 'person keys and addresses only' );

        $this->db->result = [ 'bob@x.test', 'order:12', 'user:7' ];
        $this->assertSame( [ 'order:12', 'user:7' ], RunStore::person_keys( 4 ), 'a run’s person keys, never the addresses it mentions' );
    }

    public function test_erase_leaves_the_inputs_of_a_called_run_about_several_people(): void {
        $this->db->results = [
            [ '4' ],
            [],
            [
                [
                    'id'         => '4',
                    'scope'      => '{"trigger":{"note":"For Bob Ray"}}',
                    'error'      => null,
                    'status'     => 'waiting',
                    'trigger_id' => 'called_by',
                ],
            ],
            1,
            [ '4' ],
        ];
        RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ], [ 4 ] );
        $this->assertSame( [], array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ), 'Bob’s note stays' );
    }

    public function test_erase_blanks_a_called_runs_text_inputs_only(): void {
        foreach ( [
            'called_by'  => '[deleted]',
            'order_paid' => 'Gift for Ann Lee',
        ] as $trigger => $note ) {
            $this->db->calls   = [];
            $this->db->results = [
                [ '4' ],
                [],
                [
                    [
                        'id'         => '4',
                        'scope'      => '{"trigger":{"note":"Gift for Ann Lee","total":12}}',
                        'error'      => null,
                        'status'     => 'completed',
                        'trigger_id' => $trigger,
                    ],
                ],
                1,
                [ '4' ],
            ];
            $this->assertSame( 1, RunStore::anonymize( [ 4 ], 'ann@x.test', [ 'order:12' ] ), $trigger );
            $scopes = array_column( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ), 2 );
            $this->assertSame( $note, json_decode( $scopes[0]['scope'] ?? '{"trigger":{"note":"Gift for Ann Lee"}}', true )['trigger']['note'], $trigger );
        }
    }

    public function test_a_guest_customer_ref_by_email_is_indexed_and_erased(): void {
        $scope = wp_json_encode( [ 'trigger' => [ 'customer' => ( new Ref( 'customer', 'bob@x.test' ) )->to_json() ] ] );
        $this->assertSame( [ 'bob@x.test' ], $this->indexed( [ $scope ] ) );

        $this->db->calls   = [];
        $this->db->results = [
            [ '4' ],
            [],
            [
                [
                    'id'    => '4',
                    'scope' => $scope,
                    'error' => null,
                ],
            ],
            [],
        ];
        $this->assertSame( 1, RunStore::anonymize( [ 4 ], 'bob@x.test', [] ) );
        $update = array_values( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ) )[0];
        $ref    = Ref::from_json( json_decode( $update[2]['scope'], true )['trigger']['customer'] );
        $this->assertSame( '[deleted]', $ref->id() );
        $key = 'email:' . hash( 'sha256', 'bob@x.test' );
        $this->assertContains( "UPDATE `wp_yaymatik_runs` SET subject = 'email:[deleted]' WHERE id IN (4) AND subject = '{$key}'", array_column( $this->db->calls, 1 ), 'the subject is the hash the email recomputes' );
        $this->assertNull( ( RefResolver::default_loaders()['customer'] )( $ref->id() ), 'an erased guest is gone' );
        $this->assertInstanceOf( EmailCustomer::class, ( RefResolver::default_loaders()['customer'] )( 'bob@x.test' ) );
    }

    public function test_deleting_runs_removes_their_index_rows_last(): void {
        $this->db->result = 1;
        $this->assertTrue( RunStore::delete_with_steps( [ 4, 5 ] ) );
        $this->assertSame(
            [
                'DELETE FROM `wp_yaymatik_run_steps` WHERE run_id IN (4,5)',
                'DELETE FROM `wp_yaymatik_runs` WHERE id IN (4,5)',
                'DELETE FROM `wp_yaymatik_run_emails` WHERE run_id IN (4,5)',
            ],
            array_column( $this->db->calls, 1 )
        );
    }

    public function test_erase_keeps_the_link_of_an_address_cut_to_190(): void {
        $long              = str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 140 ) . '.test';
        $key               = 'email:' . hash( 'sha256', $long );
        $this->db->results = [ [ '4' ], [], [], [] ];
        RunStore::anonymize( [ 4 ], $long, [] );
        $this->assertSame( "DELETE FROM `wp_yaymatik_run_emails` WHERE run_id IN (4) AND email IN ('{$key}')", $this->db->last_sql() );
    }

    public function test_a_new_run_first_drops_index_rows_left_for_its_id(): void {
        RunStore::create(
            [
                'workflow_id' => 1,
                'version_id'  => 2,
                'scope'       => [ 'to' => 'a@x.test' ],
            ]
        );
        $queries = array_column( array_filter( $this->db->calls, fn( array $call ) => 'query' === $call[0] ), 1 );
        $this->assertSame( 'DELETE FROM `wp_yaymatik_run_emails` WHERE run_id = 1', $queries[0] );
        $this->assertStringStartsWith( 'INSERT IGNORE INTO `wp_yaymatik_run_emails`', $queries[1] );
    }
}
