<?php
namespace YayMatik\Workflow\Extension\Run;

use YayMatik\Utils\Logger;
use YayMatik\Utils\OptionCache;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProCatalog;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Core\Email\EmailStep;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Register\TemplateBuilder;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Extension\Register\ExtensionModule;
use YayMatik\Workflow\Extension\Register\Extensions;
use YayMatik\Workflow\ModuleRegistry;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Plugin features handed over to workflows. The answer is built when workflows change, so a plugin's check before each send reads one option.
 *
 * @internal
 */
final class Handovers {

    public const OPTION = 'yaymatik_handovers';

    /** @var string|null */
    private static $hash = null;

    /** @var bool */
    private static $rebuilt = false;

    /** @var array[]|null */
    private static $features = null;

    /** @var string[]|null */
    private static $emails = null;

    /** @var int When this process last read the map from the database. */
    private static $read_at = 0;

    /**
     * Whether a workflow that can run sends this feature now; false on any doubt, so the plugin sends.
     *
     * @param string $key
     */
    public static function is_replaced( string $key ): bool {
        // During `yaymatik_register` the features are incomplete, so the hash would differ and force a rebuild.
        if ( Extensions::registering() ) {
            return false;
        }
        // A queue batch or WP-CLI run lives longer than a request: re-read now and then, so a workflow turned off elsewhere lets the plugin send again.
        if ( time() - self::$read_at > 30 ) {
            OptionCache::forget( self::OPTION );
            self::$read_at = time();
        }
        $map = self::map();
        return null !== $map && ! empty( $map['features'][ $key ] );
    }

    /**
     * The features a workflow sends in their plugin's place now; none on any doubt, as `is_replaced()`.
     *
     * @param int $workflow_id
     * @return string[]
     */
    public static function held_by( int $workflow_id ): array {
        if ( $workflow_id <= 0 || Extensions::registering() ) {
            return [];
        }
        $map  = self::map();
        $held = [];
        foreach ( null === $map ? [] : $map['features'] as $key => $ids ) {
            if ( in_array( $workflow_id, array_map( 'intval', (array) $ids ), true ) ) {
                $held[] = (string) $key;
            }
        }
        return $held;
    }

    /**
     * The map, rebuilt once per process when outdated; null when it can't be trusted.
     *
     * @return array|null
     */
    private static function map(): ?array {
        $map = get_option( self::OPTION );
        if ( ! self::current( $map ) && ! self::$rebuilt ) {
            self::$rebuilt = true;
            $map           = self::rebuild();
        }
        return self::current( $map ) ? $map : null;
    }

    /**
     * Rebuilds only the map, under the active-trigger lock without waiting: a plugin asks right before it sends.
     *
     * @return array|null
     */
    private static function rebuild(): ?array {
        global $wpdb;
        $lock = $wpdb->prefix . WorkflowStore::ACTIVE_TRIGGERS_OPTION;
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) {
            return null;
        }
        try {
            self::write();
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
        }
        $map = get_option( self::OPTION );
        return is_array( $map ) ? $map : null;
    }

    /**
     * For the plugin's settings: the workflows the owner handed the feature to, and whether one sends it now.
     *
     * @param string $key
     * @return array `replaced`, `workflows`: `id`, `name`, `active`, `url`.
     */
    public static function state( string $key ): array {
        return [
            'replaced'  => self::is_replaced( $key ),
            'workflows' => array_map(
                fn( array $workflow ) => [
                    'id'     => (int) $workflow['id'],
                    'name'   => $workflow['name'],
                    'active' => 'active' === $workflow['status'],
                    'url'    => admin_url( 'admin.php?page=yaymatik#/workflows/' . (int) $workflow['id'] ),
                ],
                WorkflowStore::replacing( $key )
            ),
        ];
    }

    /**
     * The features a workflow sends or was handed, for its editor.
     *
     * @param array $workflow
     * @return array[] As the TS `WorkflowHandover`.
     */
    public static function of_workflow( array $workflow ): array {
        $features = self::features();
        $overlaps = self::overlaps( $workflow['graph'] );
        $keys     = array_values( array_unique( array_merge( $overlaps, array_intersect( $workflow['settings']['replaces'], array_keys( $features ) ) ) ) );
        if ( ! $keys ) {
            return [];
        }
        $map = get_option( self::OPTION );
        $map = self::current( $map ) ? $map['features'] : [];
        return array_map(
            function ( string $key ) use ( $workflow, $features, $overlaps, $map ) {
                $others = array_diff( $map[ $key ] ?? [], [ (int) $workflow['id'] ] );
                return [
                    'feature'     => $key,
                    'label'       => $features[ $key ]['label'],
                    'plugin'      => $features[ $key ]['plugin'],
                    'settingsUrl' => esc_url_raw( $features[ $key ]['settings_url'] ),
                    'ideas'       => $features[ $key ]['ideas'],
                    'docsUrl'     => esc_url_raw( $features[ $key ]['docs_url'] ),
                    'overlaps'    => in_array( $key, $overlaps, true ),
                    'conditional' => in_array( $key, $overlaps, true ) && ! self::sends_to_everyone( $workflow['graph'] ),
                    'handedOver'  => in_array( $key, $workflow['settings']['replaces'], true ),
                    'alsoSentBy'  => array_values(
                        array_filter(
                            array_map(
                                function ( int $id ) {
                                    $other = WorkflowStore::find( $id );
                                    return $other ? [
                                        'id'   => (string) $id,
                                        'name' => $other['name'],
                                    ] : null;
                                },
                                array_values( $others )
                            )
                        )
                    ),
                ];
            },
            $keys
        );
    }

    /**
     * Writes the map from the active workflows; called under the active-trigger lock. A map that can't be built is removed, so plugins send.
     */
    public static function write(): void {
        global $wpdb;
        try {
            $active = WorkflowStore::active();
            if ( null === $active ) {
                Logger::error( 'Could not build the handover map: a database error.' );
                delete_option( self::OPTION );
                return;
            }
            // update_option() skips the write when the value matches this request's cached copy, which another request may have outdated.
            OptionCache::forget( self::OPTION );
            update_option( self::OPTION, self::build( $active ), true );
            if ( '' !== $wpdb->last_error ) {
                Logger::error( 'Could not write the handover map: ' . $wpdb->last_error );
                delete_option( self::OPTION );
            }
        } catch ( \Throwable $e ) {
            // Runs after a workflow change is committed, and inside a run on a rate-limit pause: a failure here must not undo either.
            Logger::error( 'Could not build the handover map: ' . $e->getMessage() );
            delete_option( self::OPTION );
        }
    }

    /**
     * @param array[] $active
     * @return array `hash`, `features`: feature key => workflow ids that send it.
     */
    public static function build( array $active ): array {
        $features = [];
        foreach ( $active as $workflow ) {
            $graph = $workflow['graph'];
            if ( ! $workflow['settings']['replaces'] || ProUsage::of( $graph ) || ! self::runs( $graph ) ) {
                continue;
            }
            foreach ( array_intersect( $workflow['settings']['replaces'], self::overlaps( $graph ) ) as $key ) {
                $features[ $key ][] = (int) $workflow['id'];
            }
        }
        return [
            'hash'     => self::hash(),
            'features' => $features,
        ];
    }

    /**
     * The features a workflow holds after Activate, or null when they don't change. Only a feature the dialog showed
     * and the owner unchecked is given back: one it didn't show (stale data, another tab) keeps its state.
     *
     * @param string[] $held
     * @param string[] $overlaps
     * @param string[] $hand_over
     * @param string[] $give_back
     */
    public static function held_after( array $held, array $overlaps, array $hand_over, array $give_back ): ?array {
        $after  = array_values( array_unique( array_merge( array_diff( $held, $give_back ), array_intersect( $hand_over, $overlaps ) ) ) );
        $sorted = $after;
        sort( $sorted );
        sort( $held );
        return $sorted === $held ? null : $after;
    }

    /**
     * The features a graph also sends: its trigger is one of theirs and a step emails the customer.
     *
     * @param array $graph
     * @return string[] Feature keys.
     */
    public static function overlaps( array $graph ): array {
        $trigger = (string) ( GraphSchema::trigger( $graph['nodes'] ?? [] )['data']['block'] ?? '' );
        $sends   = array_filter( $graph['nodes'] ?? [], fn( $node ) => in_array( (string) ( $node['data']['block'] ?? '' ), self::customer_emails(), true ) );
        if ( '' === $trigger || ! $sends ) {
            return [];
        }
        return array_keys( array_filter( self::features(), fn( array $feature ) => in_array( $trigger, $feature['triggers'], true ) ) );
    }

    /**
     * Every declared feature with the module's label.
     *
     * @return array[] Key => the declared args, `plugin` (label), `module` (id).
     */
    public static function features(): array {
        if ( null !== self::$features ) {
            return self::$features;
        }
        $features = [];
        foreach ( ModuleRegistry::modules() as $module ) {
            if ( $module instanceof ExtensionModule ) {
                foreach ( $module->features() as $key => $feature ) {
                    $features[ $key ] = $feature + [
                        'plugin' => $module->label(),
                        'module' => $module->id(),
                    ];
                }
            }
        }
        // During `yaymatik_register` the list is incomplete, so it isn't kept.
        if ( ! Extensions::registering() ) {
            self::$features = $features;
        }
        return $features;
    }

    /**
     * The graph for a feature's Upgrade, from the plugin's `draft` callback; why not, as a string.
     *
     * @param string $key
     * @return array|string
     */
    public static function draft( string $key ) {
        $feature = self::features()[ $key ] ?? null;
        if ( ! $feature || ! $feature['draft'] ) {
            return 'unknown';
        }
        $steps = Guard::call( $feature['module'], 'draft', fn() => ( $feature['draft'] )(), fn() => false );
        if ( ! is_array( $steps ) ) {
            // A throw is recorded by Guard; a wrong return isn't.
            if ( false !== $steps ) {
                Diagnostics::record( $feature['module'], 'draft', '"draft" must return a list of steps.' );
            }
            return 'failed';
        }
        $graph = TemplateBuilder::graph( $steps );
        if ( is_string( $graph ) ) {
            Diagnostics::record( $feature['module'], 'draft', $graph );
            return 'failed';
        }
        return $graph;
    }

    /**
     * Every path from the trigger reaches a step that emails the customer: a condition counts when each of its branches does.
     *
     * @param array $graph
     */
    private static function sends_to_everyone( array $graph ): bool {
        $nodes = array_column( $graph['nodes'] ?? [], null, 'id' );
        $next  = [];
        foreach ( $graph['edges'] ?? [] as $edge ) {
            $next[ $edge['source'] ][ (string) ( $edge['sourceHandle'] ?? '' ) ][] = $edge['target'];
        }
        $covered = function ( string $id, array $seen ) use ( &$covered, $nodes, $next ): bool {
            $node = $nodes[ $id ] ?? null;
            if ( ! $node || isset( $seen[ $id ] ) ) {
                return false;
            }
            $seen[ $id ] = true;
            $block       = (string) ( $node['data']['block'] ?? '' );
            if ( in_array( $block, self::customer_emails(), true ) ) {
                return true;
            }
            $out  = $next[ $id ] ?? [];
            $step = StepRegistry::get( $block );
            // Branches (a condition) and a For each body reach only some runs: each handle must reach an email.
            $handles = $step ? array_keys( $step->handles( is_array( $node['data']['config'] ?? null ) ? $node['data']['config'] : [] ) ) : [];
            if ( $handles ) {
                foreach ( $handles as $handle ) {
                    $targets = $out[ (string) $handle ] ?? [];
                    if ( ! $targets || ! array_filter( $targets, fn( $target ) => $covered( $target, $seen ) ) ) {
                        return false;
                    }
                }
                return true;
            }
            $targets = $out ? array_merge( ...array_values( $out ) ) : [];
            return (bool) array_filter( $targets, fn( $target ) => $covered( $target, $seen ) );
        };
        return $covered( (string) ( GraphSchema::trigger( $graph['nodes'] ?? [] )['id'] ?? '' ), [] );
    }

    /**
     * Every step is registered now: one from a plugin that is off is skipped, so the email may never go.
     *
     * @param array $graph
     */
    private static function runs( array $graph ): bool {
        foreach ( $graph['nodes'] ?? [] as $node ) {
            if ( null === StepRegistry::get( (string) ( $node['data']['block'] ?? '' ) ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Changes when what decides the answer changes: the features' triggers, the registered steps, or the edition.
     */
    private static function hash(): string {
        if ( null === self::$hash ) {
            self::$hash = md5(
                (string) wp_json_encode(
                    [
                        array_map( fn( array $feature ) => $feature['triggers'], self::features() ),
                        array_keys( StepRegistry::all() ),
                        (bool) array_filter( ProCatalog::missing() ),
                    ]
                )
            );
        }
        return self::$hash;
    }

    /**
     * @param mixed $map
     */
    private static function current( $map ): bool {
        return is_array( $map ) && ( $map['hash'] ?? null ) === self::hash() && is_array( $map['features'] ?? null );
    }

    /** @return string[] Ids of the steps that email the run's customer. */
    private static function customer_emails(): array {
        if ( null !== self::$emails ) {
            return self::$emails;
        }
        $ids = [];
        foreach ( StepRegistry::all() as $id => $step ) {
            if ( $step instanceof EmailStep && EmailStep::AUDIENCE_CUSTOMER === $step->email_audience() ) {
                $ids[] = (string) $id;
            }
        }
        sort( $ids );
        if ( ! Extensions::registering() ) {
            self::$emails = $ids;
        }
        return $ids;
    }
}
