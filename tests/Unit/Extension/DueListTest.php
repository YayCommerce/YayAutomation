<?php
namespace YayMatik\Tests\Unit\Extension;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Run\DueList;
use YayMatik\Workflow\Extension\Run\DueUnavailable;

/** A due-date trigger's `list` and `find`: what core passes them, and what it accepts back. */
final class DueListTest extends TestCase {

    /** @var FakeDueItems */
    private $plugin;

    /** @var FakeClock */
    private $clock;

    /** @var DueList */
    private $due;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'timezone_string' => 'Europe/Berlin' ];
        $this->plugin                     = new FakeDueItems();
        $this->clock                      = new FakeClock();
        $this->due                        = new DueList( $this->clock );
        $recorded                         = new \ReflectionProperty( Diagnostics::class, 'recorded' );
        $recorded->setAccessible( true );
        $recorded->setValue( null, [] );
    }

    /** @return string[] Messages recorded since setUp. */
    private static function diagnostics(): array {
        return array_column( Diagnostics::recorded(), 'message' );
    }

    /**
     * A page from a `list` that returns `$items`.
     *
     * @param array      $items
     * @param array|null $after
     * @param string     $type
     */
    private function page_of( array $items, ?array $after = null, string $type = 'date' ): ?array {
        $this->plugin->list = fn() => $items;
        return $this->due->page( $this->plugin->trigger( $type ), '2027-03-10', $after );
    }

    /**
     * @param string $id
     * @param string $due
     */
    private static function raw( string $id, string $due = '2027-03-10' ): array {
        return [
            'id'      => $id,
            'due'     => $due,
            'payload' => [ 'user_id' => 5 ],
        ];
    }

    public function test_the_range_is_one_store_day_in_both_forms(): void {
        $this->plugin->items = [ '7' => [ 'due' => '2027-03-10' ] ];
        $page                = $this->due->page( $this->plugin->trigger(), '2027-03-10', null );

        $this->assertSame(
            [
                'from'     => '2027-03-10',
                'to'       => '2027-03-10',
                'from_utc' => '2027-03-09 23:00:00',
                'to_utc'   => '2027-03-10 23:00:00',
                'after'    => null,
                'limit'    => 200,
            ],
            $this->plugin->lists[0]
        );
        $this->assertSame( [ '7' ], array_column( $page['items'], 'id' ) );
        $this->assertNull( $page['after'], 'a short page ends the day' );
        $this->assertSame(
            [
                'user_id' => 5,
                'points'  => 100,
            ],
            $page['items'][0]['args'],
            'the payload mapped as yaymatik_fire maps it'
        );
    }

    public function test_a_range_over_a_dst_change_is_23_hours(): void {
        $this->due->page( $this->plugin->trigger(), '2027-03-28', null );

        $this->assertSame( '2027-03-27 23:00:00', $this->plugin->lists[0]['from_utc'] );
        $this->assertSame( '2027-03-28 22:00:00', $this->plugin->lists[0]['to_utc'] );
    }

    public function test_a_datetime_due_counts_on_its_store_day(): void {
        // 23:30 UTC on the 9th is 00:30 on the 10th in Berlin.
        $page = $this->page_of( [ self::raw( '1', '2027-03-09 23:30:00' ), self::raw( '2', '2027-03-10 23:30:00' ) ], null, 'datetime' );

        $this->assertSame( [ '1' ], array_column( $page['items'], 'id' ) );
        $this->assertSame( '2027-03-10', $page['items'][0]['day'] );
        $this->assertSame( (int) strtotime( '2027-03-09 23:30:00 UTC' ), $page['items'][0]['at'] );
        $this->assertStringContainsString( 'Item "2" is due on 2027-03-11, outside the range', implode( "\n", self::diagnostics() ) );
    }

    public function test_bad_items_are_skipped_with_a_diagnostic_and_the_rest_go_on(): void {
        $page = $this->page_of(
            [
                self::raw( 'a@b.test' ),
                self::raw( str_repeat( 'x', 65 ) ),
                self::raw( '3', '10/03/2027' ),
                self::raw( '4', '2027-02-30' ),
                [
                    'id'  => '5',
                    'due' => '2027-03-10',
                ],
                [
                    'id'      => '6',
                    'due'     => '2027-03-10',
                    'payload' => [ 'points' => 3 ],
                ],
                'junk',
                self::raw( '8' ),
            ]
        );

        $this->assertSame( [ '8' ], array_column( $page['items'], 'id' ) );
        $messages = implode( "\n", self::diagnostics() );
        $this->assertStringContainsString( 'Item "?" has an "id" that is not 1–64 letters', $messages );
        $this->assertStringContainsString( 'Item "3" has a "due" that is not a date, Y-m-d', $messages );
        $this->assertStringContainsString( 'Item "4" has a "due" that is not a date', $messages, 'a day that does not exist' );
        $this->assertStringContainsString( 'Item "5" has no "payload" array', $messages );
        $this->assertStringContainsString( 'Item "6" has a payload without what the trigger provides', $messages );
        $this->assertStringContainsString( 'Item "?" is not [ id, due, payload ]', $messages );
    }

    /**
     * A full page whose last item is `$last`.
     *
     * @param mixed $last
     */
    private static function full_page( $last ): array {
        $items = [];
        for ( $i = 1; $i < DueList::LIMIT; $i++ ) {
            $items[] = self::raw( (string) $i );
        }
        $items[] = $last;
        return $items;
    }

    public function test_a_bad_last_item_still_moves_the_cursor(): void {
        $last = [
            'id'      => '200',
            'due'     => '2027-03-10',
            'payload' => 'nope',
        ];
        $page = $this->page_of( self::full_page( $last ) );

        $this->assertCount( 199, $page['items'] );
        $this->assertSame(
            [
                'due' => '2027-03-10',
                'id'  => '200',
            ],
            $page['after']
        );
    }

    public function test_a_last_item_with_no_text_due_or_id_starts_the_page_then_ends_the_list_unfinished(): void {
        $no_id  = self::raw( '1' );
        $int_id = array_merge( self::raw( '1' ), [ 'id' => 7 ] );
        $no_due = self::raw( '1' );
        $no_due = array_merge( $no_due, [ 'due' => null ] );
        unset( $no_id['id'] );
        foreach ( [ $no_id, $int_id, $no_due, 'junk' ] as $last ) {
            $page = $this->page_of( self::full_page( $last ) );
            $this->assertCount( DueList::LIMIT - 1, $page['items'] );
            $this->assertNull( $page['after'] );
            $this->assertTrue( $page['stopped'] );
        }
        $this->assertStringContainsString( 'has no text "due" and "id" to go on from', implode( "\n", self::diagnostics() ) );
    }

    public function test_a_page_that_ends_on_its_cursor_or_before_it_starts_its_items_then_ends_the_list(): void {
        $after = [
            'due' => '2027-03-10',
            'id'  => '200',
        ];

        $again = $this->page_of( self::full_page( self::raw( '200' ) ), $after );
        $this->assertCount( DueList::LIMIT, $again['items'], 'the cursor item again' );
        $this->assertNull( $again['after'] );
        $this->assertTrue( $again['stopped'] );
        $before = $this->page_of( self::full_page( self::raw( '300', '2027-03-09' ) ), $after );
        $this->assertCount( DueList::LIMIT - 1, $before['items'], 'a due before the cursor, outside the day, is skipped' );
        $this->assertNull( $before['after'] );
        $this->assertTrue( $before['stopped'] );
        $this->assertStringContainsString( 'ended on or before the item it was asked to start after', implode( "\n", self::diagnostics() ) );
    }

    public function test_the_cursor_goes_back_exactly_as_the_plugin_gave_it(): void {
        // A numeric id sorts as a number in the plugin's SQL ("10" after "9"); core never compares ids.
        $this->plugin->items = [];
        for ( $i = 1; $i <= 205; $i++ ) {
            $this->plugin->items[ (string) $i ] = [ 'due' => '2027-03-10' ];
        }
        $trigger = $this->plugin->trigger();

        $first  = $this->due->page( $trigger, '2027-03-10', null );
        $second = $this->due->page( $trigger, '2027-03-10', $first['after'] );

        $this->assertSame(
            [
                'due' => '2027-03-10',
                'id'  => '200',
            ],
            $first['after']
        );
        $this->assertSame( $first['after'], $this->plugin->lists[1]['after'] );
        $this->assertSame( [ '201', '202', '203', '204', '205' ], array_column( $second['items'], 'id' ) );
        $this->assertNull( $second['after'] );
    }

    public function test_over_the_limit_the_rest_is_dropped_and_the_next_page_starts_after_the_200th(): void {
        $items   = self::full_page( self::raw( '200' ) );
        $items[] = self::raw( '201' );
        $page    = $this->page_of( $items );

        $this->assertCount( 200, $page['items'] );
        $this->assertSame( '200', $page['after']['id'] );
        $this->assertStringContainsString( '"list" returned 201 items; only the first 200 are read', implode( "\n", self::diagnostics() ) );
    }

    public function test_a_throw_or_a_non_list_ends_the_list_unfinished(): void {
        $this->plugin->list_throws = new \RuntimeException( 'table gone' );
        $this->assertNull( $this->due->page( $this->plugin->trigger(), '2027-03-10', null ) );
        $this->assertContains( 'table gone', self::diagnostics() );

        $this->plugin->list_throws = null;
        $this->assertNull( $this->page_of( [ 'a' => self::raw( '1' ) ] ), 'keyed, not a list' );
        $this->plugin->list = fn() => 'nothing';
        $this->assertNull( $this->due->page( $this->plugin->trigger(), '2027-03-10', null ) );
        $this->assertStringContainsString( '"list" must return a list of items', implode( "\n", self::diagnostics() ) );
    }

    public function test_a_slow_list_page_writes_a_diagnostic(): void {
        $this->clock->tick = 11.0;
        $this->due->page( $this->plugin->trigger(), '2027-03-10', null );

        $this->assertContains( 'It took 11.0 s, over 10 s.', self::diagnostics() );
        $this->assertSame( 'list acme_reward_expires slow', Diagnostics::recorded()[0]['callback'] );
    }

    public function test_find_gives_the_item_now_or_null_when_gone(): void {
        $this->plugin->items = [ '7' => [ 'due' => '2027-03-12' ] ];
        $trigger             = $this->plugin->trigger();

        $item = $this->due->find( $trigger, '7' );
        $this->assertSame( '7', $item['id'] );
        $this->assertSame( '2027-03-12', $item['day'] );
        $this->assertNull( $this->due->find( $trigger, '8' ) );
        $this->assertSame( [ '7', '8' ], $this->plugin->finds );
    }

    public function test_a_find_that_throws_or_gives_what_cant_be_read_is_unavailable_never_gone(): void {
        $trigger = $this->plugin->trigger();
        $answers = [
            'throws'      => null,
            'false'       => fn() => false,
            'a string'    => fn() => 'gone',
            'bad due'     => fn() => [
                'due'     => 'soon',
                'payload' => [ 'user_id' => 5 ],
            ],
            'no payload'  => fn() => [ 'due' => '2027-03-12' ],
            'bad payload' => fn() => [
                'due'     => '2027-03-12',
                'payload' => [ 'points' => 1 ],
            ],
        ];
        foreach ( $answers as $case => $answer ) {
            $this->plugin->find_throws = null === $answer ? new \RuntimeException( 'db down' ) : null;
            $this->plugin->find        = $answer;
            try {
                $this->due->find( $trigger, '7' );
                $this->fail( "{$case}: no DueUnavailable" );
            } catch ( DueUnavailable $e ) {
                $this->assertSame( null === $answer ? 'db down' : 'It gave an answer that can’t be read.', $e->getMessage(), $case );
            }
        }
        $this->assertContains( '"find" must return [ due, payload ] or null.', self::diagnostics() );
    }

    public function test_a_slow_find_writes_a_diagnostic(): void {
        $this->clock->tick = 2.5;
        $this->due->find( $this->plugin->trigger(), '7' );

        $this->assertContains( 'It took 2.5 s, over 2 s.', self::diagnostics() );
    }

    public function test_store_days_of_both_types(): void {
        $this->assertSame( '2027-03-10', DueList::day( 'date', '2027-03-10' ) );
        $this->assertNull( DueList::day( 'date', '2027-03-10 08:00:00' ) );
        $this->assertNull( DueList::day( 'date', 20270310 ) );
        $this->assertSame( '2027-03-11', DueList::day( 'datetime', '2027-03-10 23:00:00' ) );
        $this->assertSame( '2027-03-10', DueList::day( 'datetime', '2027-03-10 22:59:59' ) );
        $this->assertNull( DueList::day( 'datetime', '2027-03-10' ) );
    }

    public function test_a_payload_due_date_is_dropped_for_cores_own(): void {
        $page = $this->page_of(
            [
                [
                    'id'      => '1',
                    'due'     => '2027-03-10',
                    'payload' => [
                        'user_id'  => 5,
                        'due_date' => 'soon',
                    ],
                ],
            ]
        );

        $this->assertArrayNotHasKey( 'due_date', $page['items'][0]['args'] );
    }

    public function test_a_diagnostic_never_repeats_an_id_that_breaks_the_rule(): void {
        $this->page_of( [ self::raw( 'jane@example.com' ), self::raw( str_repeat( 'x', 5000 ) ) ] );

        $messages = implode( "\n", self::diagnostics() );
        $this->assertStringNotContainsString( 'jane', $messages );
        $this->assertStringNotContainsString( 'xxxx', $messages );
        $this->assertStringContainsString( 'Item "?" has an "id" that is not', $messages );
    }
}
