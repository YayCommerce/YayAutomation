<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Utils\Logger;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** `due_runs`: which item each due run follows, and on which due day. */
final class DueRunStore {

    /** `move()`'s answers. */
    public const MOVED  = 'moved';
    public const SAME   = 'same';
    public const ENDED  = 'ended';
    public const LEFT   = 'left';
    public const LOST   = 'lost';
    public const TAKEN  = 'taken';
    public const FAILED = 'failed';

    /**
     * The key of an item across due runs: one length, and never a plain id or email.
     *
     * @param string $trigger_id
     * @param string $item_id
     */
    public static function hash( string $trigger_id, string $item_id ): string {
        return hash( 'sha256', $trigger_id . '|' . $item_id );
    }

    /**
     * Writes the run's link; a row left by an earlier run with the same id is replaced.
     *
     * @param int    $run_id
     * @param int    $workflow_id
     * @param string $item_hash
     * @param string $due_on Store date `Y-m-d`.
     */
    public static function link( int $run_id, int $workflow_id, string $item_hash, string $due_on ): bool {
        global $wpdb;
        $done = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (run_id, workflow_id, item_hash, due_on) VALUES (%d, %d, %s, %s) ON DUPLICATE KEY UPDATE workflow_id = VALUES(workflow_id), item_hash = VALUES(item_hash), due_on = VALUES(due_on)', self::table(), $run_id, $workflow_id, $item_hash, $due_on ) );
        if ( false === $done ) {
            Logger::error( 'Could not link a due run: ' . $wpdb->last_error, [ 'run_id' => $run_id ] );
        }
        return false !== $done;
    }

    /**
     * Moves a due run to its item's new date, or ends it, as `$build` decides on the run row locked for the transaction.
     *
     * @param int      $run_id
     * @param string   $expect
     * @param callable $build
     */
    public static function move( int $run_id, string $expect, callable $build ): array {
        global $wpdb;
        $answer = self::FAILED;
        $scope  = null;
        $done   = Transaction::run(
            function () use ( $wpdb, $run_id, $expect, $build, &$answer, &$scope ): bool {
                // Every caller locks in this order: the runs row, `trigger_claims`, `due_runs`, `run_steps`. A Worker check locks
                // its own `running` row too, so no request holds a claim while it waits for a runs row.
                $wpdb->last_error = '';
                $row              = $wpdb->get_row( $wpdb->prepare( 'SELECT id, workflow_id, version_id, trigger_id, status, position, scope, wait_until, mode FROM %i WHERE id = %d FOR UPDATE', RunStore::table(), $run_id ), ARRAY_A );
                if ( '' !== $wpdb->last_error ) {
                    return false;
                }
                if ( ! $row || $row['status'] !== $expect ) {
                    $answer = self::LOST;
                    return true;
                }
                $steps = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE run_id = %d LIMIT 1', RunStepStore::table(), $run_id ) );
                if ( '' !== $wpdb->last_error ) {
                    return false;
                }
                $decoded         = json_decode( (string) $row['scope'], true );
                $row['scope']    = is_array( $decoded ) ? $decoded : [];
                $row['position'] = json_decode( (string) $row['position'], true );
                $plan            = $build( $row, null !== $steps );
                switch ( $plan['do'] ?? '' ) {
                    case 'move':
                        return self::write_move( $row, null !== $steps, $plan, $answer, $scope );
                    case 'end':
                        $answer = self::ENDED;
                        return self::end( $row, null !== $steps, (string) $plan['reason'] );
                    case 'same':
                        $answer = self::SAME;
                        return true;
                    default:
                        $answer = self::LEFT;
                        return true;
                }
            },
            'move a due run to its new date'
        );
        if ( ! $done ) {
            return [ 'answer' => self::FAILED ];
        }
        return self::MOVED === $answer ? [
            'answer' => $answer,
            'scope'  => $scope,
        ] : [ 'answer' => $answer ];
    }

    /**
     * The new claim, the old one gone, the link, the run and its waiting row; a held new key writes nothing but the end it asks for.
     *
     * @param array      $run
     * @param bool       $steps
     * @param array      $plan
     * @param string     $answer
     * @param array|null $scope
     */
    private static function write_move( array $run, bool $steps, array $plan, string &$answer, ?array &$scope ): bool {
        global $wpdb;
        $claims  = Schema::table( Schema::TRIGGER_CLAIMS );
        $old_key = (string) ( $run['scope']['trigger']['claim_key'] ?? '' );
        $key     = (string) $plan['key'];
        if ( $key !== $old_key ) {
            $inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (workflow_id, subject, claimed_at, expires_on) VALUES (%d, %s, %s, %s)', $claims, (int) $run['workflow_id'], $key, gmdate( 'Y-m-d H:i:s' ), (string) $plan['expires'] ) );
            if ( false === $inserted ) {
                return false;
            }
            if ( 0 === $inserted ) {
                $answer = self::TAKEN;
                return isset( $plan['taken'] ) ? self::end( $run, $steps, (string) $plan['taken'] ) : true;
            }
            // A claim that already expired matches no row: 0 is not a failure.
            if ( '' !== $old_key && false === $wpdb->delete(
                $claims,
                [
                    'workflow_id' => (int) $run['workflow_id'],
                    'subject'     => $old_key,
                ],
                [ '%d', '%s' ]
            ) ) {
                return false;
            }
        }
        $base            = isset( $plan['base'] ) ? (array) $plan['base'] : $run['scope'];
        $base['trigger'] = (array) $plan['trigger'];
        if ( ! self::link( (int) $run['id'], (int) $run['workflow_id'], (string) $plan['item_hash'], (string) $plan['due_on'] )
            || ! RunStore::save( (int) $run['id'], [ 'scope' => $base ] + (array) ( $plan['fields'] ?? [] ) )
            || ( isset( $plan['row'] ) && ! RunStepStore::update( (int) $plan['row']['id'], $plan['row'] ) ) ) {
            return false;
        }
        $answer = self::MOVED;
        $scope  = $base['trigger'];
        return true;
    }

    /**
     * The run ends cancelled with its open rows; its link stays with it, its claim goes only when no step ran.
     *
     * @param array  $run
     * @param bool   $steps
     * @param string $reason
     */
    private static function end( array $run, bool $steps, string $reason ): bool {
        global $wpdb;
        if ( ! RunStore::save(
            (int) $run['id'],
            [
                'status'     => RunStore::STATUS_CANCELLED,
                'error'      => $reason,
                'wait_until' => null,
            ]
        ) ) {
            return false;
        }
        $key = (string) ( $run['scope']['trigger']['claim_key'] ?? '' );
        if ( ! $steps && '' !== $key && false === $wpdb->delete(
            Schema::table( Schema::TRIGGER_CLAIMS ),
            [
                'workflow_id' => (int) $run['workflow_id'],
                'subject'     => $key,
            ],
            [ '%d', '%s' ]
        ) ) {
            return false;
        }
        return RunStepStore::close_open( (int) $run['id'], RunStepStore::STATUS_CANCELLED, $reason );
    }

    public static function table(): string {
        return Schema::table( Schema::DUE_RUNS );
    }
}
