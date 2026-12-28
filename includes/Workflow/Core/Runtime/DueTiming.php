<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Extension\Run\DueList;

defined( 'ABSPATH' ) || exit;

/** Store days of a due-date trigger: when an item's run starts, whether it is still ahead, when its claim expires. */
final class DueTiming {

    /** Run scope keys of a due run's trigger section, beside its refs and facts. */
    public const ITEM      = 'due_item';
    public const CLAIM_KEY = 'claim_key';

    /** The store hour the daily sweep starts runs at. */
    public const HOUR = 8;

    /** The last day a store date can hold. */
    private const LAST_DAY = '9999-12-31';

    /** Days a claim outlives the later of its due day and fire day: more than the sweep looks back. */
    private const CLAIM_DAYS = 2;

    /**
     * A workflow's timing, `{ when, days }`, from its trigger node; null when it has none it can run with.
     *
     * @param array|null $node
     */
    public static function of( ?array $node ): ?array {
        $due  = is_array( $node['data']['due'] ?? null ) ? $node['data']['due'] : [];
        $when = $due['when'] ?? null;
        if ( DueList::ON === $when ) {
            return [
                'when' => $when,
                'days' => 0,
            ];
        }
        $days = (int) ( $due['days'] ?? 0 );
        return in_array( $when, [ DueList::BEFORE, DueList::AFTER ], true ) && $days >= 1 && $days <= DueList::MAX_DAYS ? [
            'when' => $when,
            'days' => $days,
        ] : null;
    }

    /**
     * The workflow's timing, from the graph's trigger node.
     *
     * @param array|null $graph
     */
    public static function of_graph( ?array $graph ): ?array {
        return self::of( GraphSchema::trigger( (array) ( $graph['nodes'] ?? [] ) ) );
    }

    /**
     * The store day the run of an item due on `$due_day` starts.
     *
     * @param array  $timing From `of()`.
     * @param string $due_day
     */
    public static function fire_day( array $timing, string $due_day ): string {
        $sign = [
            DueList::BEFORE => -1,
            DueList::ON     => 0,
            DueList::AFTER  => 1,
        ][ $timing['when'] ];
        return self::shift( $due_day, $sign * (int) $timing['days'] );
    }

    /**
     * The due day whose items start on `$fire_day`.
     *
     * @param array  $timing
     * @param string $fire_day
     */
    public static function due_day( array $timing, string $fire_day ): string {
        $sign = [
            DueList::BEFORE => 1,
            DueList::ON     => 0,
            DueList::AFTER  => -1,
        ][ $timing['when'] ];
        return self::shift( $fire_day, $sign * (int) $timing['days'] );
    }

    /**
     * Whether a run may still act for the item: a date already past is over for "before" and "on"; "after" always is ahead.
     *
     * @param string $when
     * @param array  $item  From `DueList`: `day`, and `at` for a `datetime` due.
     * @param string $today
     * @param int    $now
     */
    public static function ahead( string $when, array $item, string $today, int $now ): bool {
        if ( DueList::AFTER === $when ) {
            return true;
        }
        return null === ( $item['at'] ?? null ) ? strcmp( (string) $item['day'], $today ) >= 0 : (int) $item['at'] > $now;
    }

    /**
     * The claim of a run of `$item_id` due on `$due_day`: `[ key, expires ]`; a yearly one per year, so an edit inside it keeps it.
     *
     * @param string $type
     * @param string $trigger_id
     * @param string $item_id
     * @param string $due_day
     * @param string $fire_day
     */
    public static function claim( string $type, string $trigger_id, string $item_id, string $due_day, string $fire_day ): array {
        if ( DueList::YEARLY !== $type ) {
            return [ TriggerClaimStore::due_key( $trigger_id, $item_id, $due_day ), self::expires( $due_day, $fire_day ) ];
        }
        $year = (int) substr( $due_day, 0, 4 );
        // A fire day is at most a year from its due day: 2 January two years on outlives it and the catch-up after it.
        return [ TriggerClaimStore::due_key( $trigger_id, $item_id, (string) $year ), $year + 2 > 9999 ? self::LAST_DAY : sprintf( '%04d-01-02', $year + 2 ) ];
    }

    /**
     * The store day after which the claim may go.
     *
     * @param string $due_day
     * @param string $fire_day
     */
    public static function expires( string $due_day, string $fire_day ): string {
        return self::shift( max( $due_day, $fire_day ), self::CLAIM_DAYS );
    }

    /**
     * The store day of a Unix time.
     *
     * @param int $time
     */
    public static function today( int $time ): string {
        return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
    }

    /**
     * When the sweep of a store day starts: 08:00 store time, never in a DST gap.
     *
     * @param string $day
     */
    public static function sweep_time( string $day ): int {
        return WallClock::at( wp_timezone(), $day, self::HOUR, 0 );
    }

    /**
     * Capped at 9999-12-31: a five-digit year sorts before any day as text, and no MySQL `date` holds it.
     *
     * @param string $day
     * @param int    $days
     */
    public static function shift( string $day, int $days ): string {
        $shifted = ( new \DateTimeImmutable( $day, new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) );
        return (int) $shifted->format( 'Y' ) > 9999 ? self::LAST_DAY : $shifted->format( 'Y-m-d' );
    }
}
