<?php
namespace YayMatik\Tests\Unit\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Runtime\RunPresenter;
use YayMatik\Workflow\Triggers\CalledBy;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** The Called by workflow trigger: its declared inputs, their keys, what a call gives them, and the configured copy that reads them. */
final class CalledByTest extends TestCase {

    private static function trigger( array $inputs ): CalledBy {
        return ( new CalledBy() )->configured( [ 'inputs' => $inputs ] );
    }

    private static function input( string $key, string $type = 'text', array $more = [] ): array {
        return $more + [
            'key'   => $key,
            'label' => ucfirst( $key ),
            'type'  => $type,
        ];
    }

    /** @return array[] The label lists of tests/fixtures/variables.json, shared with the admin app. */
    public function key_cases(): array {
        $cases = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/variables.json' ), true )['inputKeys']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $sets  = [];
        foreach ( $cases as $case ) {
            $sets[ $case['name'] ] = [ $case['labels'], $case['keys'] ];
        }
        return $sets;
    }

    public function test_an_input_without_a_name_is_not_a_fact(): void {
        $trigger = ( new CalledBy() )->configured(
            [
                'inputs' => [
                    [ 'label' => '' ],
                    [ 'label' => 'Qty' ],
                ],
            ]
        );

        $this->assertSame( [ 'qty' ], array_keys( $trigger->facts() ) );
    }

    /**
     * @dataProvider key_cases
     * @param string[] $labels
     * @param string[] $keys
     */
    public function test_a_key_is_made_from_the_label( array $labels, array $keys ): void {
        $config = ( new CalledBy() )->sanitize( [ 'inputs' => array_map( fn( $label ) => [ 'label' => $label ], $labels ) ] );
        $this->assertSame( $keys, array_column( $config['inputs'], 'key' ) );
    }

    public function test_a_key_that_was_written_stays_and_is_checked_by_validate(): void {
        $step   = new CalledBy();
        $config = $step->sanitize( [ 'inputs' => [ self::input( 'Phone-No' ) ] ] );
        $this->assertSame( 'phone-no', $config['inputs'][0]['key'] );
        $this->assertSame( 'inputs', $step->validate( $config )->get_error_data()['field'] );
    }

    public function test_sanitize_cleans_every_entry(): void {
        $config = ( new CalledBy() )->sanitize(
            [
                'inputs' => [
                    'nonsense',
                    [
                        'label'    => "  Coupon\npercent  ",
                        'type'     => 'colour',
                        'required' => 1,
                        'default'  => 10,
                    ],
                ],
            ]
        );
        $this->assertSame(
            [
                [
                    'key'      => 'coupon_percent',
                    'label'    => 'Coupon percent',
                    'type'     => 'text',
                    'required' => true,
                    'default'  => '10',
                ],
            ],
            $config['inputs']
        );
    }

    public function test_validate_refuses_each_broken_declaration(): void {
        $step  = new CalledBy();
        $check = fn( array $inputs ) => $step->validate( $step->sanitize( [ 'inputs' => $inputs ] ) );
        $this->assertTrue( $check( [] ) );
        $this->assertTrue( $check( [ self::input( 'percent', 'number', [ 'default' => '10' ] ) ] ) );
        $this->assertSame( 'Declare at most 10 inputs.', $check( array_map( fn( $n ) => self::input( 'in' . $n ), range( 1, 11 ) ) )->get_error_message() );
        $this->assertSame( 'Give every input a name.', $check( [ [ 'key' => 'a' ] ] )->get_error_message() );
        foreach ( [ 'email', 'order_id', 'order', 'product', '1st', str_repeat( 'a', 31 ) ] as $key ) {
            $this->assertInstanceOf( \WP_Error::class, $check( [ self::input( $key ) ] ), $key );
        }
        $this->assertInstanceOf( \WP_Error::class, $check( [ self::input( 'a' ), self::input( 'a' ) ] ) );
        $this->assertSame( 'The default of “Percent” doesn’t fit its type.', $check( [ self::input( 'percent', 'number', [ 'default' => 'ten' ] ) ] )->get_error_message() );
    }

    public function test_the_bare_trigger_has_no_facts_and_the_configured_copy_has_the_inputs(): void {
        $bare       = new CalledBy();
        $configured = self::trigger( [ self::input( 'percent', 'number' ), self::input( 'ok', 'boolean' ), self::input( 'to', 'email' ) ] );
        $this->assertSame( [], $bare->facts() );
        $this->assertSame( [ 'percent', 'ok', 'to' ], array_keys( $configured->facts() ) );
        $this->assertSame( 'number', $configured->facts()['percent']['type'] );
        $this->assertSame( 'boolean', $configured->facts()['ok']['value_type']->to_string() );
        $this->assertSame(
            [
                'percent' => 10,
                'ok'      => true,
                'to'      => 'customer@example.com',
            ],
            $configured->sample_facts()
        );
        $this->assertSame( [], $bare->facts(), 'making the copy leaves the trigger it came from alone' );
    }

    public function test_the_event_is_one_call(): void {
        $trigger = new CalledBy();
        $args    = [
            'inputs' => [ 'percent' => 12.5 ],
            'call'   => '41.1790000000',
        ];
        $this->assertSame( 'call:41.1790000000', $trigger->subject( $args ) );
        $this->assertSame( [ 'percent' => 12.5 ], $trigger->refs( $args ) );
        $this->assertNotEmpty( $trigger->context( $args ) );
        $this->assertFalse( $trigger->fires_for_own_runs( [] ) );
    }

    public function test_a_money_tag_gives_the_number_to_a_number_input_and_the_text_to_a_text_input(): void {
        $step  = self::trigger( [ self::input( 'total', 'number' ), self::input( 'label' ) ] );
        $given = [
            'total' => [
                'text'  => '$12.50',
                'value' => 12.5,
            ],
            'label' => [
                'text'  => '$12.50',
                'value' => 12.5,
            ],
        ];
        $this->assertSame(
            [
                'total' => 12.5,
                'label' => '$12.50',
            ],
            $step->accept( $given )['values']
        );
    }

    public function test_a_filtered_tag_is_text_and_fails_a_number_input(): void {
        $step   = self::trigger( [ self::input( 'total', 'number' ) ] );
        $result = $step->accept(
            [
                'total' => [
                    'text'  => '$12.50',
                    'value' => null,
                ],
            ]
        );
        $this->assertSame( 'Input “Total”: “$12.50” isn’t a number here.', $result['failed'] );
        $this->assertNull( $result['skipped'] );
    }

    public function test_each_type_and_the_value_it_takes(): void {
        $step = self::trigger( [ self::input( 'n', 'number' ), self::input( 'b', 'boolean' ), self::input( 'e', 'email' ), self::input( 't' ) ] );
        $got  = $step->accept(
            [
                'n'     => [ 'text' => ' 7 ' ],
                'b'     => [
                    'text'  => 'Yes',
                    'value' => null,
                ],
                'e'     => [ 'text' => 'a@b.co' ],
                't'     => [ 'text' => str_repeat( 'x', 1200 ) ],
                'other' => [ 'text' => 'dropped' ],
            ]
        );
        $this->assertSame( 7, $got['values']['n'] );
        $this->assertTrue( $got['values']['b'] );
        $this->assertSame( 'a@b.co', $got['values']['e'] );
        $this->assertSame( 1000, strlen( $got['values']['t'] ) );
        $this->assertSame( [ 'n', 'b', 'e', 't' ], array_keys( $got['values'] ) );
        foreach ( [
            'n' => 'abc',
            'b' => 'maybe',
            'e' => 'not an email',
        ] as $key => $bad ) {
            $this->assertNotNull( $step->accept( [ $key => [ 'text' => $bad ] ] )['failed'], $key );
        }
    }

    public function test_a_number_too_big_for_json_is_not_a_number(): void {
        $step = self::trigger( [ self::input( 'n', 'number' ) ] );
        $this->assertNotNull( $step->accept( [ 'n' => [ 'text' => '1e999' ] ] )['failed'] );
        $this->assertSame( [ 'n' => 1000.0 ], $step->accept( [ 'n' => [ 'text' => '1e3' ] ] )['values'] );
    }

    public function test_an_explicit_key_and_a_generated_one_do_not_meet_across_case(): void {
        $config = ( new CalledBy() )->sanitize(
            [
                'inputs' => [
                    [
                        'key'   => 'Name',
                        'label' => 'A',
                    ],
                    [ 'label' => 'Name' ],
                ],
            ]
        );
        $this->assertSame( [ 'name', 'name_1' ], array_column( $config['inputs'], 'key' ) );
    }

    public function test_false_and_zero_are_values_not_empty(): void {
        $step = self::trigger( [ self::input( 'b', 'boolean', [ 'required' => true ] ), self::input( 'n', 'number', [ 'required' => true ] ) ] );
        $got  = $step->accept(
            [
                'b' => [
                    'text'  => '',
                    'value' => false,
                ],
                'n' => [
                    'text'  => '0',
                    'value' => 0,
                ],
            ]
        );
        $this->assertSame(
            [
                'b' => false,
                'n' => 0,
            ],
            $got['values']
        );
    }

    public function test_an_empty_input_takes_its_default_else_skips_when_required(): void {
        $step = self::trigger(
            [
                self::input( 'percent', 'number', [ 'default' => '10' ] ),
                self::input( 'reason' ),
            ]
        );
        $this->assertSame( [ 'percent' => 10 ], $step->accept( [ 'reason' => [ 'text' => '  ' ] ] )['values'] );

        $required = self::trigger( [ self::input( 'phone', 'text', [ 'required' => true ] ) ] );
        $result   = $required->accept( [ 'phone' => [ 'text' => '' ] ] );
        $this->assertSame( 'Input “Phone” is empty.', $result['skipped'] );
        $this->assertNull( $result['failed'] );
    }

    public function test_variables_and_tag_checks_read_the_declared_inputs(): void {
        $graph = GraphSchema::prepare(
            [
                'nodes' => [
                    [
                        'id'       => 't',
                        'kind'     => 'trigger',
                        'position' => [
                            'x' => 0,
                            'y' => 0,
                        ],
                        'data'     => [
                            'block'  => CalledBy::ID,
                            'config' => [ 'inputs' => [ self::input( 'percent', 'number' ) ] ],
                        ],
                    ],
                    [
                        'id'       => 'mail',
                        'kind'     => 'action',
                        'position' => [
                            'x' => 0,
                            'y' => 0,
                        ],
                        'data'     => [
                            'block'  => 'send_internal_email',
                            'config' => [],
                        ],
                    ],
                ],
                'edges' => [
                    [
                        'id'     => 't-mail',
                        'source' => 't',
                        'target' => 'mail',
                    ],
                ],
            ]
        );
        $keys  = array_column( Validator::variables( $graph, 'mail' ), 'key' );
        $this->assertSame( 'trigger.percent', $keys[0] );
        $this->assertSame( [], Validator::tag_messages( $graph, 'mail', '{{ trigger.percent }}' ) );
        $this->assertNotSame( [], Validator::tag_messages( $graph, 'mail', '{{ trigger.nope }}' ) );
    }

    public function test_run_detail_prints_the_inputs_with_their_labels(): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => CalledBy::ID,
                        'config' => [ 'inputs' => [ self::input( 'reason', 'text', [ 'label' => 'Reason' ] ) ] ],
                    ],
                ],
            ],
            'edges' => [],
        ];
        $run   = [
            'id'            => 5,
            'workflow_id'   => 2,
            'version_id'    => 3,
            'trigger_id'    => CalledBy::ID,
            'subject'       => 'call:9.1',
            'status'        => 'completed',
            'position'      => [],
            'scope'         => [ 'trigger' => [ 'reason' => 'Late parcel' ] ],
            'wait_until'    => null,
            'error'         => null,
            'parent_run_id' => 4,
            'root_run_id'   => 4,
            'depth'         => 1,
            'started_at'    => '2026-10-12 08:03:04',
            'finished_at'   => null,
        ];
        $facts = RunPresenter::detail( $run, [], $graph, fn() => [] )['facts'];
        $this->assertSame(
            [
                [
                    'label' => 'Reason',
                    'value' => 'Late parcel',
                ],
            ],
            $facts
        );
    }
}
