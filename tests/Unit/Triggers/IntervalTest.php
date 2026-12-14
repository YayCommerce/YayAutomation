<?php
namespace YayMatik\Tests\Unit\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Runtime\Schedule;
use YayMatik\Workflow\Triggers\Interval;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** The Interval trigger: its settings, its run context and what a workflow on it can use. */
final class IntervalTest extends TestCase {

    private static function config( array $config = [] ): array {
        $step = new Interval();
        return $step->sanitize( $config );
    }

    public function test_the_defaults_are_a_daily_run_that_still_needs_a_time(): void {
        $step   = new Interval();
        $config = self::config();
        $this->assertSame( 'days', $config['unit'] );
        $this->assertSame( '1', $config['every_days'] );
        $this->assertSame( '', $config['time'] );
        $this->assertSame( 'Enter a time, e.g. 09:00.', $step->validate( $config )->get_error_message() );
        $this->assertSame( 'time', $step->validate( $config )->get_error_data()['field'] );
        $this->assertTrue( $step->validate( self::config( [ 'time' => '09:00' ] ) ) );
    }

    public function test_only_the_listed_counts_are_choices(): void {
        $step = new Interval();
        foreach ( [
            [ 'minutes', 'every_minutes', [ '15', '20', '30' ], [ '5', '10', '45', '60' ] ],
            [ 'hours', 'every_hours', [ '1', '2', '3', '4', '6', '8', '12' ], [ '5', '7', '24' ] ],
        ] as list( $unit, $key, $good, $bad ) ) {
            foreach ( $good as $count ) {
                $this->assertTrue(
                    $step->validate(
                        self::config(
                            [
                                'unit' => $unit,
                                $key   => $count,
                            ]
                        )
                    ),
                    "{$unit} {$count}"
                );
            }
            foreach ( $bad as $count ) {
                // A value outside the list reads as the field's default, never as that value.
                $this->assertContains(
                    self::config(
                        [
                            'unit' => $unit,
                            $key   => $count,
                        ]
                    )[ $key ],
                    $good,
                    "{$unit} {$count}"
                );
            }
        }
        $this->assertSame( [ '15', '20', '30' ], array_map( 'strval', array_keys( $step->fields()[1]->options() ) ) );
        $this->assertSame( 30, count( $step->fields()[3]->options() ) );
    }

    public function test_a_time_is_hh_mm(): void {
        $step = new Interval();
        foreach ( [ '9:15', '24:00', '09:60', '09:15:00', '' ] as $time ) {
            $error = $step->validate( self::config( [ 'time' => $time ] ) );
            $this->assertInstanceOf( \WP_Error::class, $error, $time );
            $this->assertSame( 'time', $error->get_error_data()['field'] );
        }
        foreach ( [ '00:00', '09:07', '23:59' ] as $time ) {
            $this->assertTrue( $step->validate( self::config( [ 'time' => $time ] ) ), $time );
        }
        $this->assertTrue( $step->validate( self::config( [ 'unit' => 'hours' ] ) ), 'a time only matters for days' );
    }

    public function test_days_of_the_week_need_every_day_for_days_and_always_work_for_hours(): void {
        $step = new Interval();
        $this->assertTrue(
            $step->validate(
                self::config(
                    [
                        'time'     => '09:00',
                        'weekdays' => [ '1', '2' ],
                    ]
                )
            )
        );
        $error = $step->validate(
            self::config(
                [
                    'time'       => '09:00',
                    'every_days' => '2',
                    'weekdays'   => [ '1' ],
                ]
            )
        );
        $this->assertSame( 'Choose days of the week only when it repeats every 1 day.', $error->get_error_message() );
        $this->assertSame( 'weekdays', $error->get_error_data()['field'] );
        $this->assertTrue(
            $step->validate(
                self::config(
                    [
                        'time'       => '09:00',
                        'every_days' => '2',
                    ]
                )
            )
        );
        $this->assertTrue(
            $step->validate(
                self::config(
                    [
                        'unit'        => 'hours',
                        'every_hours' => '6',
                        'weekdays'    => [ '6', '7' ],
                    ]
                )
            )
        );
    }

    public function test_the_schedule_comes_from_the_unit_and_its_own_count(): void {
        $since = 1_700_000_000;
        $hours = Interval::schedule(
            self::config(
                [
                    'unit'          => 'hours',
                    'every_hours'   => '6',
                    'every_minutes' => '15',
                ]
            ),
            $since
        );
        $this->assertInstanceOf( Schedule::class, $hours );
        $this->assertSame( 0, $hours->next( $since ) % ( 6 * 3600 ) );
        $this->assertNull( Interval::schedule( self::config( [ 'unit' => 'days' ] ), $since ), 'a daily config with no time has none' );
        $this->assertNull( Interval::schedule( [ 'unit' => 'weeks' ] + self::config(), $since ) );
    }

    public function test_provides_nothing_and_a_run_is_about_its_tick(): void {
        $step = new Interval();
        $this->assertSame( [], $step->provides() );
        $this->assertSame( 'interval:1700000000', $step->subject( [ 'tick' => 1_700_000_000 ] ) );
        $this->assertNotEmpty( $step->context( [ 'tick' => 1_700_000_000 ] ), 'the Dispatcher drops an empty context' );
        $refs = $step->refs(
            [
                'tick' => 1_700_000_000,
                'at'   => 1_700_000_090,
            ]
        );
        $this->assertSame( '2023-11-14 22:13', $refs['scheduled_at'] );
        $this->assertSame( '2023-11-14 22:14', $refs['started_at'] );
        $this->assertSame( 1_700_000_000, $refs['tick'] );
        $this->assertNull( $step->refs( [] ) );
        $this->assertSame( [ 'scheduled_at', 'started_at' ], array_keys( $step->facts() ) );
    }

    /**
     * Issues of an Interval workflow with one action.
     *
     * @param string $block
     * @param array  $config
     */
    private static function issue( string $block, array $config ): ?array {
        $graph  = GraphSchema::prepare(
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
                            'block'  => 'interval',
                            'config' => self::config( [ 'time' => '09:00' ] ),
                        ],
                    ],
                    [
                        'id'       => 'a',
                        'kind'     => 'action',
                        'position' => [
                            'x' => 0,
                            'y' => 100,
                        ],
                        'data'     => [
                            'block'  => $block,
                            'config' => $config,
                        ],
                    ],
                ],
                'edges' => [
                    [
                        'id'     => 't-a',
                        'source' => 't',
                        'target' => 'a',
                    ],
                ],
            ]
        );
        $issues = Validator::errors(
            [
                'name'  => 'Digest',
                'graph' => $graph,
            ]
        );
        return $issues[0] ?? null;
    }

    public function test_steps_that_need_an_order_or_customer_are_refused(): void {
        $note = self::issue( 'add_order_note', [ 'note' => 'Hello' ] );
        $this->assertSame( 'missing_data', $note['code'] );
        $this->assertSame( 'a', $note['nodeId'] );

        $tag = self::issue(
            'send_internal_email',
            [
                'subject' => 'Order {{ order.number }}',
                'message' => 'Hi',
            ]
        );
        $this->assertSame( 'missing_data', $tag['code'] );

        $mail = self::issue(
            'send_email',
            [
                'to'      => '{{ customer.email }}',
                'subject' => 'Hi',
                'message' => 'Hi',
            ]
        );
        $this->assertSame( 'missing_data', $mail['code'] );
    }

    public function test_an_email_to_the_team_with_no_order_is_fine(): void {
        $this->assertNull(
            self::issue(
                'send_internal_email',
                [
                    'subject' => 'Digest on {{ site.name }}',
                    'message' => 'Orders: {{ trigger.scheduled_at }}',
                ]
            )
        );
        $this->assertNull(
            self::issue(
                'send_email',
                [
                    'to'      => 'owner@example.test',
                    'subject' => 'Hi',
                    'message' => 'Hi',
                ]
            )
        );
    }
}
