<?php
namespace YayMatik\Tests\Contract;

use PHPUnit\Framework\TestCase;

/**
 * What a yearly due-date trigger's `list` and `find` must do (docs/extension-api.md, "Due-date triggers", type `yearly`), for a
 * plugin's own PHPUnit: copy this file, extend it, and fill in the four methods over the plugin's real storage (and
 * `reporting_trigger()` when your changes fire `yaymatik_due_changed`). Needs no YayMatik class.
 */
abstract class YearlyDueListContract extends TestCase {

    /** The trigger's `due` declaration: `type` `yearly`, `list`, `find`. */
    abstract protected function due(): array;

    /**
     * Saves open items on these month-days, each with its base year or null for none, several on one month-day.
     *
     * @param array[] $dates `[ 'MM-DD', ?int $year ]` each.
     * @return string[] Their ids, in the same order.
     */
    abstract protected function make_items( array $dates ): array;

    /**
     * Settles an item (the customer is gone, or has no such date any more): it is no longer due.
     *
     * @param string $id
     */
    abstract protected function settle( string $id ): void;

    /**
     * Moves an item's month-day.
     *
     * @param string $id
     * @param string $md
     */
    abstract protected function move( string $id, string $md ): void;

    /** The trigger's id when `settle()` and `move()` go through your code that reports the change; null skips that check. */
    protected function reporting_trigger(): ?string {
        return null;
    }

    /**
     * Three items on 05-01, one on 05-02, one on 05-03, and 28 and 29 February.
     *
     * @return array[] [ id, md, year ] each.
     */
    private function items(): array {
        $dates = [ [ '05-01', null ], [ '05-01', 2020 ], [ '05-01', null ], [ '05-02', 2019 ], [ '05-03', null ], [ '02-28', null ], [ '02-29', 2016 ] ];
        return array_map( fn( $id, $date ) => [ (string) $id, $date[0], $date[1] ], $this->make_items( $dates ), $dates );
    }

    /**
     * The ids of the items from one month-day to another.
     *
     * @param array[] $items
     * @param string  $from
     * @param string  $to
     * @return string[]
     */
    private function between( array $items, string $from, string $to ): array {
        return array_column( array_filter( $items, fn( $item ) => $item[1] >= $from && $item[1] <= $to ), 0 );
    }

    /**
     * Every page of a month-day range after a cursor, as core reads it.
     *
     * @param string $from
     * @param string $to
     * @param int    $limit
     */
    private function read( string $from, string $to, int $limit ): array {
        $all   = [];
        $after = null;
        do {
            $page = ( $this->due()['list'] )(
                [
                    'from'  => $from,
                    'to'    => $to,
                    'after' => $after,
                    'limit' => $limit,
                ]
            );
            $this->assertIsArray( $page );
            $this->assertLessThanOrEqual( $limit, count( $page ), 'a page holds at most limit items' );
            $all   = array_merge( $all, $page );
            $last  = end( $page );
            $after = $last ? [
                'due' => $last['due'],
                'id'  => $last['id'],
            ] : null;
            $this->assertLessThan( 50, count( $all ), 'the cursor moves on' );
            $full = count( $page ) === $limit;
        } while ( $full );
        return $all;
    }

    public function test_items_have_the_shape_core_reads(): void {
        $this->items();
        foreach ( $this->read( '01-01', '12-31', 200 ) as $item ) {
            $this->assertSame( [], array_diff( array_keys( $item ), [ 'id', 'due', 'year', 'payload' ] ), 'id, due, payload and an optional year' );
            $this->assertMatchesRegularExpression( '/^[A-Za-z0-9_.:-]{1,64}$/', $item['id'], 'an id is 1–64 of A-Z a-z 0-9 _ . : -' );
            $this->assertMatchesRegularExpression( '/^\d{2}-\d{2}$/D', $item['due'], 'a due is MM-DD' );
            $year = $item['year'] ?? null;
            $this->assertTrue( null === $year || ( is_int( $year ) && $year >= 1 && $year <= 9999 ), 'a year is an int from 1 to 9999, or null or absent: cast what $wpdb gives' );
            $this->assertIsArray( $item['payload'] );
            $this->assertArrayNotHasKey( 'due_date', $item['payload'], 'core owns the due_date fact' );
            $this->assertArrayNotHasKey( 'due_years', $item['payload'], 'core owns the due_years fact' );
        }
    }

    public function test_a_range_lists_only_its_items_once_each_across_pages_in_due_then_id_order(): void {
        $items = $this->items();
        foreach ( [ 200, 1, 2 ] as $limit ) {
            $read = $this->read( '05-01', '05-02', $limit );
            $this->assertEqualsCanonicalizing( $this->between( $items, '05-01', '05-02' ), array_column( $read, 'id' ), "limit {$limit}: each item of the range once" );
            $order = array_map( fn( $item ) => $item['due'] . '|' . $item['id'], $read );
            $this->assertSame( array_values( array_unique( $order ) ), $order, "limit {$limit}: no item twice" );
            $sorted = $read;
            usort( $sorted, fn( $a, $b ) => 0 !== strcmp( $a['due'], $b['due'] ) ? strcmp( $a['due'], $b['due'] ) : strnatcmp( $a['id'], $b['id'] ) );
            $this->assertSame( array_column( $sorted, 'id' ), array_column( $read, 'id' ), "limit {$limit}: in due, then id order" );
        }
        $this->assertSame( $this->between( $items, '05-03', '05-03' ), array_column( $this->read( '05-03', '05-03', 200 ), 'id' ), 'one month-day: its own items only' );
    }

    public function test_28_february_of_a_common_year_asks_to_29_february(): void {
        $items = $this->items();
        $this->assertEqualsCanonicalizing( $this->between( $items, '02-28', '02-29' ), array_column( $this->read( '02-28', '02-29', 200 ), 'id' ) );
        $this->assertSame( $this->between( $items, '02-29', '02-29' ), array_column( $this->read( '02-29', '02-29', 200 ), 'id' ) );
    }

    public function test_a_year_is_given_as_saved(): void {
        $items = array_column( $this->items(), null, 0 );
        foreach ( $this->read( '01-01', '12-31', 200 ) as $item ) {
            $this->assertSame( $items[ $item['id'] ][2], $item['year'] ?? null, "item {$item['id']}" );
        }
    }

    public function test_find_gives_the_listed_item_and_null_once_settled(): void {
        $ids  = array_column( $this->items(), 0 );
        $read = array_column( $this->read( '05-01', '05-01', 200 ), null, 'id' );
        $item = $read[ $ids[1] ];
        unset( $item['id'] );
        $this->assertEquals( $item, ( $this->due()['find'] )( $ids[1] ) );

        $this->settle( $ids[1] );
        $this->assertNull( ( $this->due()['find'] )( $ids[1] ), 'a settled item is gone' );
        $this->assertNotContains( $ids[1], array_column( $this->read( '05-01', '05-01', 200 ), 'id' ), 'the list returns open items only' );
    }

    public function test_a_moved_item_is_found_and_listed_on_its_new_month_day(): void {
        $ids = array_column( $this->items(), 0 );
        $this->move( $ids[0], '05-09' );
        $this->assertSame( '05-09', ( $this->due()['find'] )( $ids[0] )['due'] ?? null );
        $this->assertNotContains( $ids[0], array_column( $this->read( '05-01', '05-01', 200 ), 'id' ) );
        $this->assertContains( $ids[0], array_column( $this->read( '05-09', '05-09', 200 ), 'id' ) );
    }

    public function test_a_settled_or_moved_item_is_reported_with_the_trigger_and_its_id(): void {
        $trigger = $this->reporting_trigger();
        if ( null === $trigger ) {
            $this->markTestSkipped( 'settle() and move() don\'t report: reporting_trigger() is null.' );
        }
        $ids      = array_column( $this->items(), 0 );
        $reported = [];
        $listen   = function ( ...$args ) use ( &$reported ) {
            $reported[] = $args;
        };
        add_action( 'yaymatik_due_changed', $listen, 10, 5 );
        $this->move( $ids[1], '05-09' );
        $this->settle( $ids[0] );
        remove_action( 'yaymatik_due_changed', $listen, 10 );
        $this->assertSame( [ [ $trigger, $ids[1] ], [ $trigger, $ids[0] ] ], $reported, 'the trigger id and the item id, no date' );
    }
}
