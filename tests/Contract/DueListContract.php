<?php
namespace YayMatik\Tests\Contract;

use PHPUnit\Framework\TestCase;

/**
 * What a due-date trigger's `list` and `find` must do (docs/extension-api.md, "Due-date triggers"), for a plugin's own
 * PHPUnit: copy this file, extend it, and fill in the four methods over the plugin's real storage (and `reporting_trigger()` when
 * your changes fire `yaymatik_due_changed`). Needs no YayMatik class.
 */
abstract class DueListContract extends TestCase {

    /** The trigger's `due` declaration: `type`, `list`, `find`. */
    abstract protected function due(): array;

    /**
     * Saves open items due on these days (Y-m-d for `date`, UTC Y-m-d H:i:s for `datetime`), several on one day.
     *
     * @param string[] $days
     * @return string[] Their ids, in the same order.
     */
    abstract protected function make_items( array $days ): array;

    /**
     * Settles an item (used, paid, accepted): it is no longer due.
     *
     * @param string $id
     */
    abstract protected function settle( string $id ): void;

    /**
     * Moves an item's due date.
     *
     * @param string $id
     * @param string $due
     */
    abstract protected function move( string $id, string $due ): void;

    /** The trigger's id when `settle()` and `move()` go through your code that reports the change; null skips that check. */
    protected function reporting_trigger(): ?string {
        return null;
    }

    /**
     * Three items on day one, one on day two, one on day three.
     *
     * @return string[][] [ id, due ] each.
     */
    private function items(): array {
        $date = 'date' === $this->due()['type'];
        $days = $date ? [ '2031-05-01', '2031-05-01', '2031-05-01', '2031-05-02', '2031-05-03' ] : [ '2031-05-01 10:00:00', '2031-05-01 10:00:00', '2031-05-01 23:30:00', '2031-05-02 09:00:00', '2031-05-03 09:00:00' ];
        return array_map( null, array_map( 'strval', $this->make_items( $days ) ), $days );
    }

    /**
     * The ids of the items due on a day.
     *
     * @param string[][] $items
     * @param string     $day
     * @return string[]
     */
    private function on( array $items, string $day ): array {
        return array_column( array_filter( $items, fn( $item ) => $this->day_of( $item[1] ) === $day ), 0 );
    }

    /**
     * The store day of a due value: core counts a `datetime` (UTC) on the store's calendar.
     *
     * @param string $due
     */
    private function day_of( string $due ): string {
        if ( 'date' === $this->due()['type'] ) {
            return $due;
        }
        return ( new \DateTimeImmutable( $due, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
    }

    /**
     * Every page of a store day's list after a cursor, as core reads it.
     *
     * @param string $day
     * @param int    $limit
     */
    private function read_day( string $day, int $limit ): array {
        $all   = [];
        $after = null;
        // The store day's midnight to the next, in UTC.
        $start = new \DateTimeImmutable( "{$day} 00:00:00", wp_timezone() );
        $utc   = new \DateTimeZone( 'UTC' );
        do {
            $page = ( $this->due()['list'] )(
                [
                    'from'     => $day,
                    'to'       => $day,
                    'from_utc' => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
                    'to_utc'   => $start->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
                    'after'    => $after,
                    'limit'    => $limit,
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
            // A full page means there may be more.
            $full = count( $page ) === $limit;
        } while ( $full );
        return $all;
    }

    public function test_items_have_the_shape_core_reads(): void {
        $this->items();
        foreach ( $this->read_day( '2031-05-01', 200 ) as $item ) {
            $this->assertSame( [ 'id', 'due', 'payload' ], array_keys( $item ) );
            $this->assertMatchesRegularExpression( '/^[A-Za-z0-9_.:-]{1,64}$/', $item['id'], 'an id is 1–64 of A-Z a-z 0-9 _ . : -' );
            $this->assertMatchesRegularExpression( 'date' === $this->due()['type'] ? '/^\d{4}-\d{2}-\d{2}$/' : '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $item['due'] );
            $this->assertIsArray( $item['payload'] );
            $this->assertArrayNotHasKey( 'event_id', $item['payload'] );
            $this->assertArrayNotHasKey( 'due_date', $item['payload'], 'core owns the due_date fact' );
        }
    }

    public function test_a_day_lists_only_its_items_once_each_across_pages_in_due_then_id_order(): void {
        $items = $this->items();
        $first = $this->on( $items, '2031-05-01' );
        foreach ( [ 200, 1, 2 ] as $limit ) {
            $read = $this->read_day( '2031-05-01', $limit );
            $this->assertEqualsCanonicalizing( $first, array_column( $read, 'id' ), "limit {$limit}: each item of the day once" );
            $order = array_map( fn( $item ) => $item['due'] . '|' . $item['id'], $read );
            $this->assertSame( array_values( array_unique( $order ) ), $order, "limit {$limit}: no item twice" );
            $sorted = $read;
            // By due, then id; a numeric id as a number ("10" after "9").
            usort( $sorted, fn( $a, $b ) => 0 !== strcmp( $a['due'], $b['due'] ) ? strcmp( $a['due'], $b['due'] ) : strnatcmp( $a['id'], $b['id'] ) );
            $this->assertSame( array_column( $sorted, 'id' ), array_column( $read, 'id' ), "limit {$limit}: in due, then id order" );
        }
        $this->assertSame( $this->on( $items, '2031-05-02' ), array_column( $this->read_day( '2031-05-02', 200 ), 'id' ), 'another day: its own items only' );
    }

    public function test_find_gives_the_listed_item_and_null_once_settled(): void {
        $ids  = array_column( $this->items(), 0 );
        $read = array_column( $this->read_day( '2031-05-01', 200 ), null, 'id' );
        $item = $read[ $ids[0] ];
        $this->assertSame(
            [
                'due'     => $item['due'],
                'payload' => $item['payload'],
            ],
            ( $this->due()['find'] )( $ids[0] )
        );

        $this->settle( $ids[0] );
        $this->assertNull( ( $this->due()['find'] )( $ids[0] ), 'a settled item is gone' );
        $this->assertNotContains( $ids[0], array_column( $this->read_day( '2031-05-01', 200 ), 'id' ), 'the list returns open items only' );
    }

    public function test_a_moved_item_is_found_and_listed_on_its_new_day(): void {
        $ids = array_column( $this->items(), 0 );
        $new = 'date' === $this->due()['type'] ? '2031-05-09' : '2031-05-09 09:00:00';
        $this->move( $ids[1], $new );
        $this->assertSame( $new, ( $this->due()['find'] )( $ids[1] )['due'] ?? null );
        $this->assertNotContains( $ids[1], array_column( $this->read_day( '2031-05-01', 200 ), 'id' ) );
        $this->assertContains( $ids[1], array_column( $this->read_day( $this->day_of( $new ), 200 ), 'id' ) );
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
        $this->move( $ids[1], 'date' === $this->due()['type'] ? '2031-05-09' : '2031-05-09 09:00:00' );
        $this->settle( $ids[0] );
        remove_action( 'yaymatik_due_changed', $listen, 10 );
        $this->assertSame( [ [ $trigger, $ids[1] ], [ $trigger, $ids[0] ] ], $reported, 'the trigger id and the item id, no date' );
    }
}
