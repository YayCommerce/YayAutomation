<?php
namespace YayMatik\Workflow\Extension\Run;

use YayMatik\Workflow\Core\Runtime\Clock;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;

defined( 'ABSPATH' ) || exit;

/**
 * Calls a due-date trigger's `list` and `find` (§5.3) through Guard and checks what they return.
 *
 * @internal
 */
final class DueList {

    public const BEFORE = 'before';
    public const ON     = 'on';
    public const AFTER  = 'after';
    public const WHEN   = [ self::BEFORE, self::ON, self::AFTER ];

    public const DATE     = 'date';
    public const DATETIME = 'datetime';
    public const TYPES    = [ self::DATE, self::DATETIME ];

    /** The core fact every run of a due-date trigger holds: the store day of the item's due date. */
    public const FACT = 'due_date';

    /** The most days before or after. */
    public const MAX_DAYS = 365;

    /** Items per page. */
    public const LIMIT = 200;

    /** Items a test run's list asks for: the first good one is taken. */
    public const TEST_PAGE = 20;

    /** Seconds after which a call writes a "slow" diagnostic; PHP can't stop it. */
    private const LIST_SLOW = 10.0;
    private const FIND_SLOW = 2.0;

    private const ID = '/^[A-Za-z0-9_.:-]{1,64}$/';

    /** @var Clock */
    private $clock;

    /**
     * @param Clock $clock
     */
    public function __construct( Clock $clock ) {
        $this->clock = $clock;
    }

    /**
     * One page of the items due on a store day, after the cursor.
     *
     * @param ExtensionTrigger $trigger
     * @param string           $day   Store date `Y-m-d`.
     * @param array|null       $after The cursor: `[ 'due', 'id' ]` of the previous page's last item, as the plugin gave them.
     * @return array|null `[ 'items' => item[], 'after' => cursor|null, 'stopped' => bool ]`: `after` null when the day is done, or with
     *                    `stopped` when no next page can be asked for (its items still start); null when the page can't be read.
     */
    public function page( ExtensionTrigger $trigger, string $day, ?array $after ): ?array {
        $due    = (array) $trigger->due();
        $what   = 'list ' . $trigger->id();
        $failed = false;
        $start  = $this->clock->elapsed();
        $page   = Guard::call(
            $trigger->module(),
            $what,
            fn() => ( $due['list'] )( self::range( $day, $day, $after, self::LIMIT ) ),
            function () use ( &$failed ) {
                $failed = true;
                return [];
            }
        );
        $this->note_slow( $trigger, $what, $start, self::LIST_SLOW );
        if ( $failed ) {
            return null;
        }
        if ( ! is_array( $page ) || array_values( $page ) !== $page ) {
            Diagnostics::record( $trigger->module(), $what, '"list" must return a list of items; this list stops for today.' );
            return null;
        }
        if ( count( $page ) > self::LIMIT ) {
            Diagnostics::record( $trigger->module(), $what, sprintf( '"list" returned %d items; only the first %d are read, the next page starts after them.', count( $page ), self::LIMIT ) );
            $page = array_slice( $page, 0, self::LIMIT );
        }
        $items = [];
        foreach ( $page as $raw ) {
            $item = $this->item( $trigger, $what, $raw );
            if ( null === $item ) {
                continue;
            }
            if ( $item['day'] !== $day ) {
                Diagnostics::record( $trigger->module(), $what, sprintf( 'Item "%s" is due on %s, outside the range asked for; it was skipped.', $item['id'], $item['day'] ) );
                continue;
            }
            $items[] = $item;
        }
        $done = [
            'items'   => $items,
            'after'   => null,
            'stopped' => false,
        ];
        if ( count( $page ) < self::LIMIT ) {
            return $done;
        }
        $last = end( $page );
        $next = is_array( $last ) && is_string( $last['due'] ?? null ) && is_string( $last['id'] ?? null ) ? [
            'due' => $last['due'],
            'id'  => $last['id'],
        ] : null;
        // The page's good items still start; claims keep an item read twice from starting twice.
        if ( null === $next ) {
            Diagnostics::record( $trigger->module(), $what, 'The last item of a full page has no text "due" and "id" to go on from; this list stops for today after this page.' );
            return [ 'stopped' => true ] + $done;
        }
        if ( $after && ( $next === $after || strcmp( $next['due'], (string) $after['due'] ) < 0 ) ) {
            Diagnostics::record( $trigger->module(), $what, 'A page ended on or before the item it was asked to start after; this list stops for today after this page.' );
            return [ 'stopped' => true ] + $done;
        }
        return [ 'after' => $next ] + $done;
    }

    /**
     * The first good item due from today to a year ahead, for a test run; null when there is none.
     *
     * @param ExtensionTrigger $trigger
     * @throws DueUnavailable When `list` threw or returned what can't be read.
     */
    public function first( ExtensionTrigger $trigger ): ?array {
        $due   = (array) $trigger->due();
        $what  = 'list ' . $trigger->id();
        $error = null;
        $today = ( new \DateTimeImmutable( '@' . $this->clock->now() ) )->setTimezone( wp_timezone() );
        $page  = Guard::call(
            $trigger->module(),
            $what,
            fn() => ( $due['list'] )( self::range( $today->format( 'Y-m-d' ), $today->modify( '+' . self::MAX_DAYS . ' days' )->format( 'Y-m-d' ), null, self::TEST_PAGE ) ),
            function ( \Throwable $e ) use ( &$error ) {
                $error = $e->getMessage();
                return [];
            }
        );
        if ( null !== $error ) {
            throw new DueUnavailable( $error );
        }
        if ( ! is_array( $page ) || array_values( $page ) !== $page ) {
            Diagnostics::record( $trigger->module(), $what, '"list" must return a list of items.' );
            throw new DueUnavailable( __( 'It gave an answer that can’t be read.', 'yaymatik-automation-for-woocommerce' ) );
        }
        foreach ( array_slice( $page, 0, self::TEST_PAGE ) as $raw ) {
            $item = $this->item( $trigger, $what, $raw );
            if ( null !== $item ) {
                return $item;
            }
        }
        return null;
    }

    /**
     * The id rule a plugin's item ids follow.
     *
     * @param string $id
     */
    public static function valid_id( string $id ): bool {
        return (bool) preg_match( self::ID, $id );
    }

    /**
     * The item now, or null when it is gone or settled.
     *
     * @param ExtensionTrigger $trigger
     * @param string           $id
     * @return array|null An item, as `page()` gives them.
     * @throws DueUnavailable When `find` threw or returned what can't be read.
     */
    public function find( ExtensionTrigger $trigger, string $id ): ?array {
        $due   = (array) $trigger->due();
        $what  = 'find ' . $trigger->id();
        $error = null;
        $start = $this->clock->elapsed();
        $found = Guard::call(
            $trigger->module(),
            $what,
            fn() => ( $due['find'] )( $id ),
            function ( \Throwable $e ) use ( &$error ) {
                $error = $e->getMessage();
                return null;
            }
        );
        $this->note_slow( $trigger, $what, $start, self::FIND_SLOW );
        if ( null !== $error ) {
            throw new DueUnavailable( $error );
        }
        if ( null === $found ) {
            return null;
        }
        $item = is_array( $found ) ? $this->item( $trigger, $what, [ 'id' => $id ] + $found ) : null;
        if ( null === $item ) {
            if ( ! is_array( $found ) ) {
                Diagnostics::record( $trigger->module(), $what, '"find" must return [ due, payload ] or null.' );
            }
            throw new DueUnavailable( __( 'It gave an answer that can’t be read.', 'yaymatik-automation-for-woocommerce' ) );
        }
        return $item;
    }

    /**
     * The store day of a due value, or null when it isn't one of the type's format.
     *
     * @param string $type
     * @param mixed  $due
     */
    public static function day( string $type, $due ): ?string {
        $utc    = new \DateTimeZone( 'UTC' );
        $format = self::DATE === $type ? '!Y-m-d' : '!Y-m-d H:i:s';
        $at     = is_string( $due ) ? \DateTimeImmutable::createFromFormat( $format, $due, self::DATE === $type ? wp_timezone() : $utc ) : false;
        if ( ! $at || $at->format( ltrim( $format, '!' ) ) !== $due ) {
            return null;
        }
        return self::DATE === $type ? $due : $at->setTimezone( wp_timezone() )->format( 'Y-m-d' );
    }

    /**
     * `list`'s range for store days `$from` to `$to`.
     *
     * @param string     $from
     * @param string     $to
     * @param array|null $after
     * @param int        $limit
     */
    private static function range( string $from, string $to, ?array $after, int $limit ): array {
        $zone = wp_timezone();
        $utc  = new \DateTimeZone( 'UTC' );
        return [
            'from'     => $from,
            'to'       => $to,
            'from_utc' => ( new \DateTimeImmutable( $from . ' 00:00:00', $zone ) )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
            'to_utc'   => ( new \DateTimeImmutable( $to . ' 00:00:00', $zone ) )->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
            'after'    => $after,
            'limit'    => $limit,
        ];
    }

    /**
     * A checked item: `id`, `due` as given, `day` (store date), `at` (Unix time of a `datetime` due, else null) and `args`
     * (the payload mapped as `yaymatik_fire`'s); null, with a diagnostic, when it can't be used.
     *
     * @param ExtensionTrigger $trigger
     * @param string           $what
     * @param mixed            $raw
     */
    private function item( ExtensionTrigger $trigger, string $what, $raw ): ?array {
        $type = (string) ( $trigger->due()['type'] ?? self::DATE );
        $id   = is_array( $raw ) ? ( $raw['id'] ?? null ) : null;
        // An id that breaks the rule may be an email or anything long: the diagnostic doesn't repeat it.
        $label = is_string( $id ) && self::valid_id( $id ) ? $id : '?';
        $skip  = function ( string $why ) use ( $trigger, $what, $label ) {
            Diagnostics::record( $trigger->module(), $what, sprintf( 'Item "%s" %s; it was skipped.', $label, $why ) );
            return null;
        };
        if ( ! is_array( $raw ) ) {
            return $skip( 'is not [ id, due, payload ]' );
        }
        if ( ! is_string( $id ) || ! self::valid_id( $id ) ) {
            return $skip( 'has an "id" that is not 1–64 letters, digits, _ . : or -' );
        }
        $day = self::day( $type, $raw['due'] ?? null );
        if ( null === $day ) {
            return $skip( self::DATE === $type ? 'has a "due" that is not a date, Y-m-d' : 'has a "due" that is not a UTC time, Y-m-d H:i:s' );
        }
        if ( ! is_array( $raw['payload'] ?? null ) ) {
            return $skip( 'has no "payload" array' );
        }
        $payload = $raw['payload'];
        // The due date is core's fact, set from `due`.
        unset( $payload[ self::FACT ] );
        $args = $trigger->args( $payload );
        if ( null === $args ) {
            return $skip( 'has a payload without what the trigger provides' );
        }
        return [
            'id'   => $id,
            'due'  => $raw['due'],
            'day'  => $day,
            'at'   => self::DATETIME === $type ? (int) strtotime( $raw['due'] . ' UTC' ) : null,
            'args' => $args,
        ];
    }

    /**
     * @param ExtensionTrigger $trigger
     * @param string           $what
     * @param float            $start
     * @param float            $slow
     */
    private function note_slow( ExtensionTrigger $trigger, string $what, float $start, float $slow ): void {
        $took = $this->clock->elapsed() - $start;
        if ( $took > $slow ) {
            Diagnostics::record( $trigger->module(), "{$what} slow", sprintf( 'It took %1$.1f s, over %2$d s.', $took, (int) $slow ) );
        }
    }
}
