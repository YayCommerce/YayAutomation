<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Storage\RunScrub;

/** What erase blanks in a run's steps and scope. */
final class RunScrubTest extends TestCase {

    private static function json( array $value ): string {
        return (string) wp_json_encode( $value );
    }

    public function test_a_text_variable_is_blanked_in_its_row_and_the_scope(): void {
        $input            = self::json(
            [
                'name'  => 'Contact',
                'type'  => 'text',
                'value' => 'Contact {{ customer.full_name }}',
            ]
        );
        list( , $output ) = RunScrub::step( $input, self::json( [ 'value' => 'Contact Ann Lee' ] ) );
        $this->assertSame( [ 'value' => '[deleted]' ], json_decode( $output, true ) );
        $this->assertTrue( RunScrub::is_text_variable( json_decode( $input, true ) ) );

        $scope = self::json(
            [
                'steps' => [
                    'v1' => [ 'value' => 'Contact Ann Lee' ],
                    'n1' => [ 'value' => 12 ],
                    'm1' => [ 'value' => 'other step' ],
                ],
            ]
        );
        $this->assertSame(
            [
                'v1' => [ 'value' => '[deleted]' ],
                'n1' => [ 'value' => 12 ],
                'm1' => [ 'value' => 'other step' ],
            ],
            json_decode( RunScrub::scope( $scope, [ 'v1', 'n1' ] ), true )['steps']
        );
    }

    public function test_a_number_variable_and_its_value_stay(): void {
        $input  = self::json(
            [
                'name'  => 'Total',
                'type'  => 'money',
                'value' => '{{ order.total }}',
            ]
        );
        $output = self::json( [ 'value' => 42.5 ] );
        $this->assertFalse( RunScrub::is_text_variable( json_decode( $input, true ) ) );
        $this->assertSame( [ $input, $output ], RunScrub::step( $input, $output ) );
    }

    public function test_free_text_rule_values_are_blanked_and_typed_ones_stay(): void {
        $condition     = self::json(
            [
                'match' => 'all',
                'rules' => [
                    [
                        'field'     => 'customer.full_name',
                        'operator'  => 'is',
                        'value'     => 'Bea Hill',
                        'valueType' => 'value',
                    ],
                    [
                        'field'     => 'order.total',
                        'operator'  => 'greater_than',
                        'value'     => '100',
                        'valueType' => 'value',
                    ],
                    [
                        'field'     => 'order.status',
                        'operator'  => 'is_any_of',
                        'value'     => [ 'processing', 'completed' ],
                        'valueType' => 'value',
                    ],
                    [
                        'field'     => 'customer.full_name',
                        'operator'  => 'is',
                        'value'     => 'order.billing_first_name',
                        'valueType' => 'variable',
                    ],
                    [
                        'match' => 'any',
                        'rules' => [
                            [
                                'field'    => 'trigger.note',
                                'operator' => 'contains_any',
                                'value'    => [ 'bea@y.test', 'Hill' ],
                            ],
                        ],
                    ],
                ],
            ]
        );
        list( $input ) = RunScrub::step( $condition, '[]' );
        $rules         = json_decode( $input, true )['rules'];
        $this->assertSame( '[deleted]', $rules[0]['value'], 'a text field' );
        $this->assertSame( '100', $rules[1]['value'], 'a number field' );
        $this->assertSame( [ 'processing', 'completed' ], $rules[2]['value'], 'a key field' );
        $this->assertSame( 'order.billing_first_name', $rules[3]['value'], 'another field named' );
        $this->assertSame( [ '[deleted]', '[deleted]' ], $rules[4]['rules'][0]['value'], 'a group, an unknown field: each item' );
    }

    public function test_switch_cases_and_the_get_data_descriptor_are_walked(): void {
        $rule          = [
            'field'    => 'customer.full_name',
            'operator' => 'is',
            'value'    => 'Bea Hill',
        ];
        list( $input ) = RunScrub::step( self::json( [ 'cases' => [ [ 'rules' => [ $rule ] ], [ 'rules' => [] ] ] ] ), '[]' );
        $this->assertSame( '[deleted]', json_decode( $input, true )['cases'][0]['rules'][0]['value'] );

        $scope = self::json(
            [
                'steps' => [
                    'g1' => [
                        'count'  => 2,
                        'orders' => [
                            'match' => 'all',
                            'rules' => [ $rule ],
                            'sort'  => 'newest',
                        ],
                    ],
                ],
            ]
        );
        $steps = json_decode( RunScrub::scope( $scope, [] ), true )['steps'];
        $this->assertSame( '[deleted]', $steps['g1']['orders']['rules'][0]['value'] );
        $this->assertSame( 2, $steps['g1']['count'] );
    }

    public function test_a_called_runs_text_inputs_are_blanked_and_typed_ones_stay(): void {
        $scope = self::json(
            [
                'trigger' => [
                    'note'    => 'Gift for Ann Lee',
                    'total'   => 12.5,
                    'gift'    => true,
                    'partner' => 'partner@shop.test',
                ],
                'steps'   => [ 's1' => [ 'value' => 'kept' ] ],
            ]
        );
        $this->assertSame(
            [
                'trigger' => [
                    'note'    => '[deleted]',
                    'total'   => 12.5,
                    'gift'    => true,
                    'partner' => 'partner@shop.test',
                ],
                'steps'   => [ 's1' => [ 'value' => 'kept' ] ],
            ],
            json_decode( RunScrub::inputs( $scope ), true )
        );
    }

    public function test_nothing_to_blank_keeps_the_exact_json(): void {
        $json = '{"to":"[deleted]","steps":{"g1":{"count":0}}}';
        $this->assertSame( $json, RunScrub::scope( $json, [] ) );
        $this->assertSame( [ 'not json', '' ], RunScrub::step( 'not json', '' ) );
    }
}
