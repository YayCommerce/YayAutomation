<?php
namespace YayMatik\Workflow\Core\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one row per order and target.

/** Rows of the `slack_threads` table: where the first Slack message about an order went. */
final class SlackThreadStore {

    /**
     * @param int    $account_id
     * @param string $target
     * @param int    $order_id
     * @return array|null `channel`, `ts`.
     */
    public static function find( int $account_id, string $target, int $order_id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare( 'SELECT channel, ts FROM %i WHERE account_id = %d AND target = %s AND order_id = %d', self::table(), $account_id, $target, $order_id ),
            ARRAY_A
        );
        return $row ? [
            'channel' => (string) $row['channel'],
            'ts'      => (string) $row['ts'],
        ] : null;
    }

    /**
     * The first message's place. Two runs racing for the same order: the second row is refused and its message stays on its own.
     *
     * @param int    $account_id
     * @param string $target
     * @param int    $order_id
     * @param string $channel
     * @param string $ts
     */
    public static function insert( int $account_id, string $target, int $order_id, string $channel, string $ts ): void {
        global $wpdb;
        $wpdb->insert(
            self::table(),
            [
                'account_id' => $account_id,
                'target'     => $target,
                'order_id'   => $order_id,
                'channel'    => $channel,
                'ts'         => $ts,
                'created_at' => current_time( 'mysql', true ),
            ],
            [ '%d', '%s', '%d', '%s', '%s', '%s' ]
        );
    }

    /**
     * A thread Slack no longer takes: the next message starts a new one.
     *
     * @param int    $account_id
     * @param string $target
     * @param int    $order_id
     */
    public static function delete( int $account_id, string $target, int $order_id ): void {
        global $wpdb;
        $wpdb->delete(
            self::table(),
            [
                'account_id' => $account_id,
                'target'     => $target,
                'order_id'   => $order_id,
            ],
            [ '%d', '%s', '%d' ]
        );
    }

    private static function table(): string {
        return Schema::table( Schema::SLACK_THREADS );
    }
}
