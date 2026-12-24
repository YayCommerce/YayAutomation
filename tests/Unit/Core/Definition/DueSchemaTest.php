<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Register\TemplateBuilder;
use YayMatik\Workflow\Extension\Register\TemplateCheck;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** `data.due` beside a due-date trigger's config: checked, kept while its plugin is off, and part of the logic. */
final class DueSchemaTest extends TestCase {

    /** @var \ReflectionProperty */
    private $steps;

    /** @var array|null */
    private $before;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [];
        $this->steps                      = new \ReflectionProperty( StepRegistry::class, 'steps' );
        $this->steps->setAccessible( true );
        $this->before = StepRegistry::all();
        $trigger      = ( new FakeDueItems() )->trigger( 'date', [ 'when' => [ 'before', 'on' ] ] );
        $this->steps->setValue( null, $this->before + [ $trigger->id() => $trigger ] );
    }

    protected function tearDown(): void {
        $this->steps->setValue( null, $this->before );
    }

    /**
     * A trigger node with `$due` as sent (null = none), then a note.
     *
     * @param mixed  $due
     * @param string $block
     * @param float  $x
     */
    private static function graph( $due, string $block = FakeDueItems::TRIGGER, float $x = 0 ): array {
        $data = [
            'block'  => $block,
            'config' => [],
        ];
        if ( null !== $due ) {
            $data['due'] = $due;
        }
        return [
            'nodes' => [
                [
                    'id'       => 't',
                    'kind'     => 'trigger',
                    'position' => [
                        'x' => $x,
                        'y' => 0,
                    ],
                    'data'     => $data,
                ],
            ],
            'edges' => [],
        ];
    }

    /**
     * The saved `data.due`, or null.
     *
     * @param mixed $due
     */
    private static function saved( $due ): ?array {
        return GraphSchema::prepare( self::graph( $due ) )['nodes'][0]['data']['due'] ?? null;
    }

    public function test_a_due_date_triggers_timing_is_kept_beside_its_config(): void {
        $due = [
            'when' => 'before',
            'days' => 3,
        ];

        $this->assertSame( $due, self::saved( $due + [ 'extra' => 1 ] ) );
        $this->assertSame( $due, self::saved( [ 'days' => '3' ] + $due ), 'a numeric string reads as its number' );
        $this->assertSame(
            [ 'when' => 'on' ],
            self::saved(
                [
                    'when' => 'on',
                    'days' => 4,
                ]
            ),
            'on has no days'
        );
        $saved = GraphSchema::prepare( self::graph( $due ) );
        $this->assertSame( [ 'block', 'config', 'due' ], array_keys( $saved['nodes'][0]['data'] ) );
    }

    public function test_an_unusable_timing_is_dropped_so_the_validator_asks_for_it(): void {
        $this->assertNull(
            self::saved(
                [
                    'when' => 'after',
                    'days' => 3,
                ]
            ),
            'not a choice this trigger offers'
        );
        $this->assertNull( self::saved( [ 'when' => 'during' ] ) );
        $this->assertNull( self::saved( 'before' ) );
        foreach ( [ 0, 366, 2.5, 'x', null ] as $days ) {
            $this->assertSame(
                [ 'when' => 'before' ],
                self::saved(
                    [
                        'when' => 'before',
                        'days' => $days,
                    ]
                ),
                wp_json_encode( $days )
            );
        }
        $this->assertSame(
            365,
            self::saved(
                [
                    'when' => 'before',
                    'days' => 365,
                ]
            )['days']
        );
    }

    public function test_another_trigger_drops_it(): void {
        $saved = GraphSchema::prepare(
            self::graph(
                [
                    'when' => 'before',
                    'days' => 3,
                ],
                'order_created'
            )
        );

        $this->assertArrayNotHasKey( 'due', $saved['nodes'][0]['data'] );
    }

    public function test_while_its_plugin_is_off_the_saved_timing_is_kept_and_what_is_sent_ignored(): void {
        $this->steps->setValue( null, $this->before );
        $stored = self::graph(
            [
                'when' => 'before',
                'days' => 3,
            ]
        );
        $sent   = self::graph(
            [
                'when' => 'after',
                'days' => 9,
            ]
        );

        $saved = GraphSchema::prepare( $sent, $stored['nodes'] );
        $this->assertSame(
            [
                'when' => 'before',
                'days' => 3,
            ],
            $saved['nodes'][0]['data']['due']
        );
        $this->assertArrayNotHasKey( 'due', GraphSchema::prepare( self::graph( null ), self::graph( null )['nodes'] )['nodes'][0]['data'] );
    }

    public function test_the_timing_is_logic_and_a_move_is_not(): void {
        $three = [
            'when' => 'before',
            'days' => 3,
        ];

        $this->assertFalse( GraphSchema::same( self::graph( $three ), self::graph( [ 'days' => 4 ] + $three ) ) );
        $this->assertFalse( GraphSchema::same( self::graph( $three ), self::graph( null ) ) );
        $this->assertTrue( GraphSchema::same( self::graph( $three ), self::graph( $three, FakeDueItems::TRIGGER, 120 ) ) );
    }

    public function test_a_template_trigger_step_takes_due_and_no_other_step_does(): void {
        $graph = TemplateBuilder::graph(
            [
                [
                    'id'   => 'trigger',
                    'step' => FakeDueItems::TRIGGER,
                    'due'  => [
                        'when' => 'before',
                        'days' => 3,
                    ],
                ],
            ]
        );
        $this->assertSame(
            [
                'when' => 'before',
                'days' => 3,
            ],
            GraphSchema::prepare( $graph )['nodes'][0]['data']['due']
        );

        $error = TemplateBuilder::graph(
            [
                [
                    'id'   => 'trigger',
                    'step' => FakeDueItems::TRIGGER,
                ],
                [
                    'id'   => 'note',
                    'step' => 'add_order_note',
                    'due'  => [ 'when' => 'on' ],
                ],
            ]
        );
        $this->assertSame( 'Step "note": "due" is a due-date trigger\'s [ when, days ].', $error );
    }

    public function test_a_template_refuses_due_on_a_trigger_without_dates_or_a_timing_it_cant_run(): void {
        $this->assertSame(
            'Step "trigger": "due" is a due-date trigger\'s [ when, days ].',
            TemplateBuilder::graph(
                [
                    [
                        'id'   => 'trigger',
                        'step' => 'order_created',
                        'due'  => [ 'when' => 'on' ],
                    ],
                ]
            )
        );
        foreach ( [
            [
                'when' => 'after',
                'days' => 3,
            ],
            [
                'when' => 'befor',
                'days' => 3,
            ],
            [ 'when' => 'before' ],
            [
                'when' => 'before',
                'days' => 400,
            ],
        ] as $due ) {
            $reason = TemplateCheck::reason(
                'acme',
                [
                    'label' => 'Reward expires in 3 days',
                    'steps' => [
                        [
                            'id'   => 'trigger',
                            'step' => FakeDueItems::TRIGGER,
                            'due'  => $due,
                        ],
                    ],
                ],
                [ FakeDueItems::TRIGGER => 'acme' ]
            );
            $this->assertSame( 'Step "trigger": "due" needs a "when" the trigger offers, and 1–365 "days" before or after.', $reason, wp_json_encode( $due ) );
        }
    }

    public function test_timings_match_the_editor_cases(): void {
        $fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/due-timings.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
        $this->assertSame( [ 'before', 'on' ], $fixture['offered'], 'setUp offers these' );
        foreach ( $fixture['cases'] as $case ) {
            $timing = DueTiming::of( GraphSchema::prepare( self::graph( $case['due'] ) )['nodes'][0] );
            // The editor's "on" has no days; the runtime's counts 0.
            if ( $timing && 'on' === $timing['when'] ) {
                unset( $timing['days'] );
            }
            $this->assertSame( $case['timing'], $timing, $case['name'] );
        }
    }

    public function test_a_due_date_trigger_without_a_timing_it_can_run_blocks_activate(): void {
        $issue    = function ( $due ): ?array {
            $graph = GraphSchema::prepare( self::graph( $due ) );
            foreach ( Validator::errors(
                [
                    'name'  => 'Due',
                    'graph' => $graph,
                ]
            ) as $error ) {
                if ( 't' === ( $error['nodeId'] ?? '' ) ) {
                    return $error;
                }
            }
            return null;
        };
        $expected = [
            'code'    => 'invalid_config',
            'message' => 'Choose when the workflow starts: how many days before or after the date, or on the day.',
            'field'   => 'due',
            'nodeId'  => 't',
        ];

        $this->assertSame( $expected, $issue( null ) );
        $this->assertSame( $expected, $issue( [ 'when' => 'before' ] ) );
        $this->assertNull(
            $issue(
                [
                    'when' => 'before',
                    'days' => 3,
                ]
            )
        );
        $this->assertNull( $issue( [ 'when' => 'on' ] ) );
    }

    public function test_a_stored_timing_the_trigger_no_longer_offers_blocks_activate(): void {
        // Saved while the plugin still offered "after", as a stored graph reaches Activate unprepared.
        $graph = self::graph(
            [
                'when' => 'after',
                'days' => 3,
            ]
        );
        $issue = null;
        foreach ( Validator::errors(
            [
                'name'  => 'Due',
                'graph' => $graph,
            ]
        ) as $error ) {
            if ( 't' === ( $error['nodeId'] ?? '' ) ) {
                $issue = $error;
            }
        }

        $this->assertSame( 'due', $issue['field'] ?? null );
    }
}
