<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Utils\Logger;
use YayMatik\Utils\OptionCache;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Core\Definition\WorkflowSettings;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Run\Handovers;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** Workflows over the `workflows` table, input prepared by `Validator`; arrays match the TS `Workflow` type. */
final class WorkflowStore {

    public const ACTIVE_TRIGGERS_OPTION = 'yaymatik_active_triggers';

    public static function all(): array {
        global $wpdb;
        $versions  = VersionStore::table();
        $rows      = $wpdb->get_results(
            $wpdb->prepare( 'SELECT w.*, l.graph AS live_graph, l.layout AS live_layout, d.graph AS draft_graph, d.layout AS draft_layout, d.updated_at AS draft_updated_at, (SELECT MAX(v.updated_at) FROM %i v WHERE v.workflow_id = w.id) AS last_version_at FROM %i w LEFT JOIN %i l ON l.id = w.live_version_id LEFT JOIN %i d ON d.id = w.draft_version_id WHERE w.hidden = 0 ORDER BY w.updated_at DESC, w.id DESC', $versions, self::table(), $versions, $versions ),
            ARRAY_A
        );
        $workflows = array_map( [ self::class, 'to_array' ], (array) $rows );
        // Newest "Last updated" first, the date the list shows. ISO dates in UTC sort as strings.
        usort( $workflows, fn( array $a, array $b ) => strcmp( $b['lastVersionAt'], $a['lastVersionAt'] ) );
        return $workflows;
    }

    /**
     * @param int  $id
     * @param bool $hidden Also a broadcast's hidden workflow: only the runtime and broadcasts read those.
     */
    public static function find( int $id, bool $hidden = false ): ?array {
        global $wpdb;
        $versions = VersionStore::table();
        $rows     = $hidden
            ? $wpdb->get_results( $wpdb->prepare( 'SELECT w.*, l.graph AS live_graph, l.layout AS live_layout, d.graph AS draft_graph, d.layout AS draft_layout, d.updated_at AS draft_updated_at, (SELECT MAX(v.updated_at) FROM %i v WHERE v.workflow_id = w.id) AS last_version_at FROM %i w LEFT JOIN %i l ON l.id = w.live_version_id LEFT JOIN %i d ON d.id = w.draft_version_id WHERE w.id = %d', $versions, self::table(), $versions, $versions, $id ), ARRAY_A )
            : $wpdb->get_results( $wpdb->prepare( 'SELECT w.*, l.graph AS live_graph, l.layout AS live_layout, d.graph AS draft_graph, d.layout AS draft_layout, d.updated_at AS draft_updated_at, (SELECT MAX(v.updated_at) FROM %i v WHERE v.workflow_id = w.id) AS last_version_at FROM %i w LEFT JOIN %i l ON l.id = w.live_version_id LEFT JOIN %i d ON d.id = w.draft_version_id WHERE w.id = %d AND w.hidden = 0', $versions, self::table(), $versions, $versions, $id ), ARRAY_A );
        return $rows ? self::to_array( $rows[0] ) : null;
    }

    /**
     * Read fresh: a run's slice must see a Deactivate from another request.
     *
     * @param int $id
     * @throws \RuntimeException When the query fails, so a database error never reads as "turned off".
     */
    public static function is_active( int $id ): bool {
        global $wpdb;
        $status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', self::table(), $id ) );
        if ( null === $status && '' !== $wpdb->last_error ) {
            throw new \RuntimeException( esc_html( 'Could not read the workflow status: ' . $wpdb->last_error ) );
        }
        return 'active' === $status;
    }

    /**
     * Version row holding the live graph, which a new run pins; 0 when the workflow doesn't exist.
     *
     * @param int $id
     */
    public static function live_version_id( int $id ): int {
        return (int) ( self::row( $id )['live_version_id'] ?? 0 );
    }

    /**
     * Version row of the latest saved graph, which a test run pins: the draft, else the live one; 0 when the workflow doesn't exist.
     *
     * @param int $id
     */
    public static function latest_version_id( int $id ): int {
        $row = self::row( $id );
        return (int) ( $row['draft_version_id'] ?? 0 ) ? (int) $row['draft_version_id'] : (int) ( $row['live_version_id'] ?? 0 );
    }

    /**
     * One page of versions, newest first, shaped like the TS `WorkflowVersion`.
     *
     * @param int $id
     * @param int $page 1-based.
     * @return array{items: array[], hasMore: bool}
     */
    public static function versions( int $id, int $page ): array {
        $workflow  = self::row( $id );
        $live      = (int) ( $workflow['live_version_id'] ?? 0 );
        $draft     = (int) ( $workflow['draft_version_id'] ?? 0 );
        $activated = null !== ( $workflow['activated_at'] ?? null );
        $active    = 'active' === ( $workflow['status'] ?? '' );
        $rows      = VersionStore::page( $id, $page );
        $has_more  = count( $rows ) > VersionStore::PER_PAGE;

        $items = array_map(
            function ( array $row ) use ( $live, $draft, $activated, $active ) {
                $row_id = (int) $row['id'];
                $status = null;
                // Never turned on: its only content is a draft, even though it's stored as the live graph.
                if ( $row_id === $draft || ( $row_id === $live && ! $activated ) ) {
                    $status = 'draft';
                } elseif ( $row_id === $live && $active ) {
                    $status = 'active';
                }
                $user = get_userdata( (int) $row['user_id'] );
                return [
                    'id'        => (string) $row_id,
                    'action'    => $row['action'],
                    // Null when the user has since been deleted.
                    'user'      => $user ? $user->display_name : null,
                    'createdAt' => VersionStore::to_iso( $row['updated_at'] ),
                    'graph'     => self::decode_graph( (string) $row['graph'], $row['layout'] ),
                    'status'    => $status,
                ];
            },
            array_slice( $rows, 0, VersionStore::PER_PAGE )
        );

        return [
            'items'   => $items,
            'hasMore' => $has_more,
        ];
    }

    /**
     * Active workflows on a trigger, without their drafts: the runner only uses the live graph.
     *
     * @param string $step_id
     */
    public static function active_for_trigger( string $step_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT w.*, l.graph AS live_graph, l.layout AS live_layout FROM %i w LEFT JOIN %i l ON l.id = w.live_version_id WHERE w.status = 'active' AND w.trigger_id = %s AND w.hidden = 0 ORDER BY w.updated_at DESC, w.id DESC", self::table(), VersionStore::table(), $step_id ),
            ARRAY_A
        );
        return array_map( [ self::class, 'to_array' ], (array) $rows );
    }

    /**
     * Active workflows without their drafts; null on a query error.
     *
     * @return array[]|null
     */
    public static function active(): ?array {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT w.*, l.graph AS live_graph, l.layout AS live_layout FROM %i w LEFT JOIN %i l ON l.id = w.live_version_id WHERE w.status = 'active' AND w.hidden = 0 ORDER BY w.updated_at DESC, w.id DESC", self::table(), VersionStore::table() ),
            ARRAY_A
        );
        return '' === $wpdb->last_error ? array_map( [ self::class, 'to_array' ], (array) $rows ) : null;
    }

    /**
     * Workflows, on or off, whose settings hand them this plugin feature.
     *
     * @param string $key
     * @return array[]
     */
    public static function replacing( string $key ): array {
        global $wpdb;
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare( 'SELECT w.*, l.graph AS live_graph, l.layout AS live_layout FROM %i w LEFT JOIN %i l ON l.id = w.live_version_id WHERE w.settings LIKE %s AND w.hidden = 0 ORDER BY w.updated_at DESC, w.id DESC', self::table(), VersionStore::table(), '%' . $wpdb->esc_like( (string) wp_json_encode( $key ) ) . '%' ),
            ARRAY_A
        );
        return array_values( array_filter( array_map( [ self::class, 'to_array' ], $rows ), fn( array $workflow ) => in_array( $key, $workflow['settings']['replaces'], true ) ) );
    }

    /**
     * Trigger ids with an active workflow, from an autoloaded option built on first read.
     *
     * @return string[]|null Null on a query error, which isn't stored.
     */
    public static function active_trigger_ids(): ?array {
        global $wpdb;
        $ids = get_option( self::ACTIVE_TRIGGERS_OPTION );
        if ( is_array( $ids ) ) {
            return $ids;
        }
        $ids = self::query_active_trigger_ids();
        if ( null === $ids ) {
            return null;
        }
        // Not add_option(): after a missed read it ends in ON DUPLICATE KEY UPDATE, so a list computed
        // before an Activate would overwrite the fresh one that Activate just wrote.
        $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'yes')",
                $wpdb->options,
                self::ACTIVE_TRIGGERS_OPTION,
                maybe_serialize( $ids )
            )
        );
        OptionCache::forget( self::ACTIVE_TRIGGERS_OPTION );
        return $ids;
    }

    /** Rewrites the list and the handover map after a change, under a lock so two writers can't cross; if that fails, the next reader rebuilds them. */
    public static function refresh_active_triggers(): void {
        global $wpdb;
        $lock  = $wpdb->prefix . self::ACTIVE_TRIGGERS_OPTION;
        $taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) );
        $ids   = null;
        if ( '1' === (string) $taken ) {
            try {
                $ids = self::query_active_trigger_ids();
                if ( null !== $ids ) {
                    // update_option() skips the write when the value matches this request's cached copy, which another request may have outdated.
                    OptionCache::forget( self::ACTIVE_TRIGGERS_OPTION );
                    update_option( self::ACTIVE_TRIGGERS_OPTION, $ids, true );
                    // update_option() also returns false when nothing changed, so only the error tells.
                    $ids = '' === $wpdb->last_error ? $ids : null;
                }
                Handovers::write();
            } finally {
                $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
            }
        }
        if ( null === $ids ) {
            Logger::error( 'Could not rewrite the active trigger list: ' . ( '1' === (string) $taken ? 'a database error.' : 'its lock was not taken.' ) );
            delete_option( self::ACTIVE_TRIGGERS_OPTION );
        }
        if ( '1' !== (string) $taken ) {
            delete_option( Handovers::OPTION );
        }
        do_action( 'yaymatik_active_triggers_changed' );
    }

    /** @return string[]|null Null on a query error. */
    private static function query_active_trigger_ids(): ?array {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT trigger_id FROM %i WHERE status = 'active' AND hidden = 0 ORDER BY trigger_id", self::table() ) );
        return '' === $wpdb->last_error ? $ids : null;
    }

    /**
     * New inactive workflow.
     *
     * @param string      $name
     * @param array       $graph
     * @param bool        $hidden   A broadcast's: left out of every list, count and trigger lookup.
     * @param string|null $template The library template it is made from.
     * @return array|\WP_Error
     */
    public static function create( string $name, array $graph, bool $hidden = false, ?string $template = null ) {
        $id    = 0;
        $saved = self::transaction(
            function () use ( $name, $graph, $hidden, $template, &$id ) {
                global $wpdb;
                $time = current_time( 'mysql', true );
                $ok   = $wpdb->insert(
                    self::table(),
                    [
                        'name'       => $name,
                        'status'     => 'inactive',
                        'trigger_id' => self::trigger_id( $graph ),
                        'hidden'     => $hidden ? 1 : 0,
                        'created_at' => $time,
                        'updated_at' => $time,
                    ] + ( null === $template ? [] : [ 'settings' => (string) wp_json_encode( [ 'template' => $template ] ) ] ),
                    array_merge( [ '%s', '%s', '%s', '%d', '%s', '%s' ], null === $template ? [] : [ '%s' ] )
                );
                if ( ! $ok ) {
                    return false;
                }
                $id      = (int) $wpdb->insert_id;
                $version = VersionStore::insert( $id, VersionStore::ACTION_CREATED, $graph );
                return $version && self::write( $id, [ 'live_version_id' => $version ] );
            }
        );
        return is_wp_error( $saved ) ? $saved : self::find( $id, $hidden );
    }

    /**
     * Changes the live name and/or graph (null keeps it).
     *
     * @param int         $id
     * @param string|null $name
     * @param array|null  $graph
     * @return true|\WP_Error
     */
    public static function update_live( int $id, ?string $name, ?array $graph ) {
        return self::transaction(
            function () use ( $id, $name, $graph ) {
                $fields = null === $name ? [] : [ 'name' => $name ];
                if ( null !== $graph ) {
                    // Only a workflow never turned on edits its live graph: no run pins that version, so it's updated in place.
                    if ( ! VersionStore::update( self::live_version_id( $id ), VersionStore::ACTION_EDITED, $graph ) ) {
                        return false;
                    }
                    $fields['trigger_id'] = self::trigger_id( $graph );
                }
                return self::touch( $id, $fields );
            }
        );
    }

    /**
     * Saves the run limit alone: no draft, no version, `updated_at` stays; every other key of the column is kept.
     *
     * @param int   $id
     * @param array $run_limit `perHour`, `perDay`.
     * @return true|\WP_Error
     */
    public static function save_run_limit( int $id, array $run_limit ) {
        return self::transaction( fn() => self::write( $id, [ 'settings' => WorkflowSettings::with_run_limit( self::row( $id )['settings'] ?? null, $run_limit ) ] ) );
    }

    /**
     * Sets Transactional emails only; every other settings key is kept.
     *
     * @param int  $id
     * @param bool $transactional
     * @return true|\WP_Error
     */
    public static function save_transactional( int $id, bool $transactional ) {
        return self::transaction( fn() => self::write( $id, [ 'settings' => WorkflowSettings::with_transactional( self::row( $id )['settings'] ?? null, $transactional ) ] ) );
    }

    /**
     * Sets the plugin features this workflow sends in their place; every other settings key is kept.
     *
     * @param int      $id
     * @param string[] $replaces
     * @return true|\WP_Error
     */
    public static function save_replaces( int $id, array $replaces ) {
        return self::refreshing_triggers( self::transaction( fn() => self::write( $id, [ 'settings' => WorkflowSettings::with_replaces( self::row( $id )['settings'] ?? null, $replaces ) ] ) ), $id );
    }

    /**
     * Sets or (null) clears the draft; `updated_at` stays. Its one version row is updated in place.
     *
     * @param int        $id
     * @param array|null $graph
     * @return true|\WP_Error
     */
    public static function save_draft( int $id, ?array $graph ) {
        $version = (int) ( self::row( $id )['draft_version_id'] ?? 0 );
        if ( null === $graph && ! $version ) {
            return true;
        }
        return self::transaction(
            function () use ( $id, $graph, $version ) {
                if ( null === $graph ) {
                    return VersionStore::delete( $version ) && self::write( $id, [ 'draft_version_id' => 0 ] );
                }
                if ( $version ) {
                    return VersionStore::update( $version, VersionStore::ACTION_EDITED, $graph );
                }
                $version = VersionStore::insert( $id, VersionStore::ACTION_EDITED, $graph );
                return $version && self::write( $id, [ 'draft_version_id' => $version ] );
            }
        );
    }

    /**
     * Writes only the step positions, on the row being edited: the draft if there is one, else the live graph. No version, no time change.
     *
     * @param int   $id
     * @param array $graph From `GraphSchema::prepare()`.
     * @return true|\WP_Error
     */
    public static function save_layout( int $id, array $graph ) {
        $row     = self::row( $id );
        $draft   = (int) ( $row['draft_version_id'] ?? 0 );
        $version = $draft ? $draft : (int) ( $row['live_version_id'] ?? 0 );
        return self::transaction( fn() => $version && VersionStore::set_layout( $version, GraphSchema::layout( $graph ) ) );
    }

    /**
     * Clears a draft edited back to the live logic; its step positions go to the live row.
     *
     * @param int   $id
     * @param array $graph From `GraphSchema::prepare()`.
     * @return true|\WP_Error
     */
    public static function revert_draft( int $id, array $graph ) {
        $row = self::row( $id );
        return self::transaction(
            fn() => VersionStore::delete( (int) ( $row['draft_version_id'] ?? 0 ) )
                && self::write( $id, [ 'draft_version_id' => 0 ] )
                && VersionStore::set_layout( (int) ( $row['live_version_id'] ?? 0 ), GraphSchema::layout( $graph ) )
        );
    }

    /**
     * Turns on; `$replaces` (null keeps them) are the plugin features it takes over, written with it.
     *
     * @param int           $id
     * @param string[]|null $replaces
     * @return true|\WP_Error
     */
    public static function activate( int $id, ?array $replaces = null ) {
        return self::refreshing_triggers(
            self::transaction(
                function () use ( $id, $replaces ) {
                    $version = self::copy_live( $id, VersionStore::ACTION_ACTIVATED );
                    return $version && self::touch(
                        $id,
                        [
                            'status'          => 'active',
                            'activated_at'    => current_time( 'mysql', true ),
                            'live_version_id' => $version,
                        ] + ( null === $replaces ? [] : [ 'settings' => WorkflowSettings::with_replaces( self::row( $id )['settings'] ?? null, $replaces ) ] )
                    );
                }
            ),
            $id
        );
    }

    /**
     * Turns off; the draft is kept.
     *
     * @param int $id
     * @return true|\WP_Error
     */
    public static function deactivate( int $id ) {
        return self::refreshing_triggers(
            self::transaction(
                function () use ( $id ) {
                    $version = self::copy_live( $id, VersionStore::ACTION_DEACTIVATED );
                    return $version && self::touch(
                        $id,
                        [
                            'status'          => 'inactive',
                            'live_version_id' => $version,
                        ]
                    );
                }
            ),
            $id
        );
    }

    /**
     * Draft → live graph; its version row becomes the live one.
     *
     * @param int   $id
     * @param array $draft
     * @return true|\WP_Error
     */
    public static function apply_draft( int $id, array $draft ) {
        return self::refreshing_triggers(
            self::transaction(
                function () use ( $id, $draft ) {
                    $version = (int) ( self::row( $id )['draft_version_id'] ?? 0 );
                    return $version && VersionStore::touch( $version ) && self::touch(
                        $id,
                        [
                            'trigger_id'       => self::trigger_id( $draft ),
                            'live_version_id'  => $version,
                            'draft_version_id' => 0,
                        ]
                    );
                }
            ),
            $id
        );
    }

    /**
     * Permanent delete with its versions and incoming webhook; its runs stay. Then fires `yaymatik_workflow_deleted`.
     *
     * @param int $id
     * @return true|\WP_Error
     */
    public static function delete( int $id ) {
        $graphs = VersionStore::graphs( $id );
        $result = self::refreshing_triggers(
            self::transaction(
                function () use ( $id ) {
                    global $wpdb;
                    return VersionStore::delete_for_workflow( $id ) && false !== $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] ) && HookStore::delete_for_workflow( $id );
                }
            ),
            $id
        );
        if ( true === $result ) {
            try {
                do_action( 'yaymatik_workflow_deleted', $id, $graphs );
            } catch ( \Throwable $e ) {
                // The workflow is gone either way: a plugin's failed cleanup mustn't report the delete as failed.
                Logger::error( 'A plugin failed on a deleted workflow: ' . $e->getMessage(), [ 'workflow_id' => $id ] );
            }
        }
        return $result;
    }

    /**
     * Passes a transaction's result through; after a commit, refreshes the active trigger list and fires `yaymatik_workflow_changed`.
     *
     * @param true|\WP_Error $result
     * @param int            $id
     * @return true|\WP_Error
     */
    private static function refreshing_triggers( $result, int $id ) {
        if ( true === $result ) {
            self::refresh_active_triggers();
            do_action( 'yaymatik_workflow_changed', $id );
        }
        return $result;
    }

    /**
     * Runs `$work` under the workflow's lock, shared by REST edits and the rate-limit pause.
     *
     * @param int      $id
     * @param callable $work
     * @return mixed What `$work` returns; a 409 WP_Error when the lock wasn't taken within 10 seconds, a 500 one on a database error.
     */
    public static function locked( int $id, callable $work ) {
        global $wpdb;
        // Draft saves, apply and deactivate read then write the draft: without the lock an autosave
        // landing mid-apply could be wiped, or a draft cleared by apply could reappear. A pause racing
        // a REST Deactivate would record a second "deactivated" version.
        // Lock names are global to the MySQL server; multisite sub-sites share it and reuse workflow ids.
        $lock  = $wpdb->prefix . 'yaymatik_workflow_' . $id;
        $taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) );
        if ( null === $taken && '' !== $wpdb->last_error ) {
            Logger::error( 'Could not take the workflow lock: ' . $wpdb->last_error, [ 'workflow_id' => $id ] );
            return new \WP_Error( 'yaymatik_save_failed', __( 'Couldn’t save the workflow. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
        }
        if ( '1' !== (string) $taken ) {
            return new \WP_Error( 'yaymatik_busy', __( 'This workflow is busy. Try again in a moment.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
        }
        try {
            return $work();
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
        }
    }

    /**
     * Runs `$writes` in one transaction; when it returns false, everything it wrote is rolled back.
     *
     * @param callable $writes Returns false when a write failed.
     * @return true|\WP_Error
     */
    private static function transaction( callable $writes ) {
        return Transaction::run( $writes, 'save a workflow' )
            ? true
            : new \WP_Error( 'yaymatik_save_failed', __( 'Couldn’t save the workflow. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
    }

    /**
     * New version row with the live graph and layout; its id, 0 when a write failed.
     *
     * @param int    $id
     * @param string $action VersionStore::ACTION_ACTIVATED or ACTION_DEACTIVATED.
     */
    private static function copy_live( int $id, string $action ): int {
        $live = VersionStore::find( self::live_version_id( $id ) );
        return $live ? VersionStore::insert( $id, $action, GraphSchema::with_layout( $live['graph'], $live['layout'] ) ) : 0;
    }

    /**
     * @param int   $id
     * @param array $fields
     */
    private static function write( int $id, array $fields ): bool {
        global $wpdb;
        return false !== $wpdb->update( self::table(), $fields, [ 'id' => $id ] );
    }

    /**
     * Writes `$fields` and moves `updated_at` to now.
     *
     * @param int   $id
     * @param array $fields
     */
    private static function touch( int $id, array $fields = [] ): bool {
        return self::write( $id, $fields + [ 'updated_at' => current_time( 'mysql', true ) ] );
    }

    private static function table(): string {
        return Schema::table( Schema::WORKFLOWS );
    }

    private static function row( int $id ): ?array {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
    }

    private static function to_array( array $row ): array {
        $active     = 'active' === $row['status'];
        $updated_at = VersionStore::to_iso( $row['updated_at'] );
        return [
            'id'             => (string) $row['id'],
            'name'           => $row['name'],
            'status'         => $active ? 'active' : 'inactive',
            'graph'          => self::decode_graph( (string) $row['live_graph'], $row['live_layout'] ),
            'draft'          => isset( $row['draft_graph'] ) ? self::decode_graph( $row['draft_graph'], $row['draft_layout'] ) : null,
            'updatedAt'      => $updated_at,
            'draftUpdatedAt' => isset( $row['draft_updated_at'] ) ? VersionStore::to_iso( $row['draft_updated_at'] ) : null,
            'lastVersionAt'  => isset( $row['last_version_at'] ) ? VersionStore::to_iso( $row['last_version_at'] ) : $updated_at,
            // A column missing before the upgrade ran reads as no limit.
            'settings'       => WorkflowSettings::read( $row['settings'] ?? null ),
            'everActivated'  => null !== $row['activated_at'],
            'activatedAt'    => $active && null !== $row['activated_at'] ? VersionStore::to_iso( $row['activated_at'] ) : null,
        ];
    }

    private static function trigger_id( array $graph ): string {
        return (string) ( GraphSchema::trigger( $graph['nodes'] )['data']['block'] ?? '' );
    }

    /**
     * Logic and layout JSON → the graph with step positions.
     *
     * @param string      $json
     * @param string|null $layout_json
     */
    private static function decode_graph( string $json, ?string $layout_json ): array {
        $graph = json_decode( $json, true );
        if ( ! is_array( $graph ) || ! is_array( $graph['nodes'] ?? null ) || ! is_array( $graph['edges'] ?? null ) ) {
            return [
                'nodes' => [],
                'edges' => [],
            ];
        }
        // Stored configs go through their step's sanitize() on read, so the editor and the runner get
        // the shape today's step defines; one that needs YayMatik Pro stays as YayMatik Pro saved it.
        foreach ( $graph['nodes'] as &$node ) {
            $step = StepRegistry::get( (string) ( $node['data']['block'] ?? '' ) );
            if ( $step && ! ProUsage::node( $node ) ) {
                $node['data']['config'] = $step->sanitize( $node['data']['config'] ?? [] );
            }
        }
        unset( $node );
        $layout = json_decode( (string) $layout_json, true );
        return GraphSchema::with_layout( $graph, is_array( $layout ) ? $layout : [] );
    }
}
