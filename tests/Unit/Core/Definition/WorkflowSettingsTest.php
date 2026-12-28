<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Definition\WorkflowSettings;

/** The settings column read as a complete typed shape, merged by key, and the PATCH checks for it. */
final class WorkflowSettingsTest extends TestCase {

    private const NONE = [
        'runLimit'      => [
            'perHour' => null,
            'perDay'  => null,
        ],
        'replaces'      => [],
        'transactional' => false,
        'template'      => null,
    ];

    /**
     * @dataProvider unreadable
     * @param mixed $column
     */
    public function test_a_null_broken_or_odd_column_reads_as_no_limit( $column ): void {
        $this->assertSame( self::NONE, WorkflowSettings::read( $column ) );
        $this->assertStringStartsWith( '{"runLimit":{"perHour"', (string) wp_json_encode( WorkflowSettings::read( $column ) ) );
    }

    public function unreadable(): array {
        return [
            'null'         => [ null ],
            'empty'        => [ '' ],
            'broken'       => [ '{"runLimit":' ],
            'a list'       => [ '[1,2]' ],
            'a string'     => [ '"x"' ],
            'no limit'     => [ '{"other":1}' ],
            'strings'      => [ '{"runLimit":{"perHour":"5","perDay":"x"}}' ],
            'out of range' => [ '{"runLimit":{"perHour":0,"perDay":100001}}' ],
            'floats'       => [ '{"runLimit":{"perHour":2.5,"perDay":-3}}' ],
        ];
    }

    public function test_a_stored_limit_reads_typed(): void {
        $this->assertSame(
            [
                'runLimit'      => [
                    'perHour' => 100,
                    'perDay'  => null,
                ],
                'replaces'      => [],
                'transactional' => false,
                'template'      => null,
            ],
            WorkflowSettings::read( '{"runLimit":{"perHour":100,"perDay":null}}' )
        );
        $this->assertSame( 100000, WorkflowSettings::read( '{"runLimit":{"perHour":100000}}' )['runLimit']['perHour'] );
    }

    public function test_merging_keeps_every_other_key_known_or_not(): void {
        $column = '{"runLimit":{"perHour":1,"perDay":2},"transactionalOnly":true,"unknown":{"a":[1,2],"empty":{}},"emptyList":[]}';

        $merged = WorkflowSettings::with_run_limit(
            $column,
            [
                'perHour' => 7,
                'perDay'  => null,
            ]
        );

        $this->assertSame( '{"runLimit":{"perHour":7,"perDay":null},"transactionalOnly":true,"unknown":{"a":[1,2],"empty":{}},"emptyList":[]}', $merged );
    }

    /**
     * @dataProvider unusable_columns
     * @param mixed $column
     */
    public function test_merging_into_nothing_or_broken_json_starts_the_column( $column ): void {
        $this->assertSame(
            '{"runLimit":{"perHour":3,"perDay":null}}',
            WorkflowSettings::with_run_limit(
                $column,
                [
                    'perHour' => 3,
                    'perDay'  => null,
                ]
            )
        );
    }

    public function unusable_columns(): array {
        return [
            'null'   => [ null ],
            'broken' => [ '{"x":' ],
            'list'   => [ '[1]' ],
        ];
    }

    public function test_a_valid_run_limit_is_prepared_with_both_fields(): void {
        $prepared = Validator::prepare_changes(
            [
                'settings' => [
                    'runLimit' => [
                        'perHour' => 100,
                        'perDay'  => null,
                    ],
                ],
            ]
        );

        $this->assertSame(
            [
                'runLimit' => [
                    'perHour' => 100,
                    'perDay'  => null,
                ],
            ],
            $prepared
        );
    }

    public function test_transactional_reads_true_only_when_stored_true_and_is_prepared_alone(): void {
        $this->assertTrue( WorkflowSettings::read( '{"transactional":true}' )['transactional'] );
        $this->assertFalse( WorkflowSettings::read( '{"transactional":1}' )['transactional'] );
        $this->assertSame( [ 'transactional' => true ], Validator::prepare_changes( [ 'settings' => [ 'transactional' => true ] ] ) );
        $this->assertSame( '{"runLimit":{"perHour":1},"transactional":false}', WorkflowSettings::with_transactional( '{"runLimit":{"perHour":1},"transactional":true}', false ) );
    }

    public function test_name_or_graph_alone_prepare_no_settings(): void {
        $this->assertArrayNotHasKey( 'runLimit', Validator::prepare_changes( [ 'name' => 'Renamed' ] ) );
    }

    /**
     * @dataProvider invalid_settings
     * @param mixed  $settings
     * @param string $field
     */
    public function test_anything_else_is_a_400_naming_the_field_and_is_never_clamped( $settings, string $field ): void {
        $result = Validator::prepare_changes( [ 'settings' => $settings ] );

        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'yaymatik_invalid_settings', $result->get_error_code() );
        $this->assertSame( [ 400, $field ], [ $result->get_error_data()['status'], $result->get_error_data()['field'] ] );
    }

    public function invalid_settings(): array {
        $limit = fn( $hour, $day ) => [
            'runLimit' => [
                'perHour' => $hour,
                'perDay'  => $day,
            ],
        ];
        return [
            'zero'             => [ $limit( 0, null ), 'settings.runLimit.perHour' ],
            'negative'         => [ $limit( null, -1 ), 'settings.runLimit.perDay' ],
            'over the max'     => [ $limit( 100001, null ), 'settings.runLimit.perHour' ],
            'a float'          => [ $limit( 2.5, null ), 'settings.runLimit.perHour' ],
            'a numeric string' => [ $limit( '5', null ), 'settings.runLimit.perHour' ],
            'a bool'           => [ $limit( null, true ), 'settings.runLimit.perDay' ],
            'a field missing'  => [ [ 'runLimit' => [ 'perHour' => 5 ] ], 'settings.runLimit.perDay' ],
            'not an object'    => [ 'x', 'settings' ],
            'null'             => [ null, 'settings' ],
            'nothing'          => [ [], 'settings' ],
            'transactional 1'  => [ [ 'transactional' => 1 ], 'settings' ],
            'the template'     => [ [ 'template' => 'cart-reminder' ], 'settings' ],
            'another key'      => [ $limit( 1, 1 ) + [ 'other' => 1 ], 'settings' ],
            'a third field'    => [
                [
                    'runLimit' => [
                        'perHour' => 1,
                        'perDay'  => 1,
                        'perWeek' => 1,
                    ],
                ],
                'settings',
            ],
        ];
    }
}
