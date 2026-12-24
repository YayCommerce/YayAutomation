<?php
namespace YayMatik\Workflow\Core\Definition;

use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\EndsRun;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;

defined( 'ABSPATH' ) || exit;

/**
 * What a save accepts, `{ schemaVersion, nodes, edges }`, and its one normalized form; Activate checks are the Validator's.
 */
final class GraphSchema {

    // A version 1 graph has no `parentId` and only condition handles, so it reads as version 2 unchanged.
    public const VERSION = 2;

    private const KINDS = [ Step::KIND_TRIGGER, Step::KIND_CONDITION, Step::KIND_ACTION ];

    /**
     * The saved config of a node whose step isn't registered, when a saved node has the same id, kind
     * and step; null otherwise. The draft's wins over the live one: it is listed after.
     *
     * @param array[] $stored
     * @param string  $id
     * @param string  $kind
     * @param string  $step_id
     */
    private static function kept_config( array $stored, string $id, string $kind, string $step_id ): ?array {
        $data = self::kept_data( $stored, $id, $kind, $step_id );
        return null === $data ? null : (array) ( $data['config'] ?? [] );
    }

    /**
     * The saved `data` of the node `kept_config()` finds, or null.
     *
     * @param array[] $stored
     * @param string  $id
     * @param string  $kind
     * @param string  $step_id
     */
    private static function kept_data( array $stored, string $id, string $kind, string $step_id ): ?array {
        $data = null;
        foreach ( $stored as $node ) {
            if ( ( $node['id'] ?? null ) === $id && ( $node['kind'] ?? null ) === $kind && ( $node['data']['block'] ?? null ) === $step_id ) {
                $data = is_array( $node['data'] ?? null ) ? $node['data'] : [];
            }
        }
        return $data;
    }

    /**
     * A due-date trigger's timing, `{ when, days }` (`days` only before or after, 1–365); null when it has none.
     * `when` must be one the trigger offers; an unusable `days` is left out, so the Validator asks for it.
     *
     * @param mixed    $value
     * @param string[] $offered
     */
    private static function due( $value, array $offered ): ?array {
        $when = is_array( $value ) ? ( $value['when'] ?? null ) : null;
        if ( ! in_array( $when, $offered, true ) ) {
            return null;
        }
        if ( DueList::ON === $when ) {
            return [ 'when' => $when ];
        }
        $days = $value['days'] ?? null;
        return [ 'when' => $when ] + ( is_numeric( $days ) && (int) $days == $days && $days >= 1 && $days <= DueList::MAX_DAYS ? [ 'days' => (int) $days ] : [] ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- a whole number, '3' and 3.0 included.
    }

    /** Tries after the first, 0 to MAX_RETRIES. */
    private const MAX_RETRIES = 5;

    /**
     * @param mixed $value
     */
    private static function retries( $value ): int {
        return is_numeric( $value ) ? max( 0, min( self::MAX_RETRIES, (int) $value ) ) : 0;
    }

    /**
     * The normalized graph: fixed key order and types, configs sanitized, unknown keys dropped.
     *
     * @param mixed   $graph
     * @param array[] $stored Saved nodes (live, then draft): a node whose step isn't registered, or whose settings need
     *                        YayMatik Pro, is kept with its saved config when one of them has it.
     * @return array|\WP_Error 400 for a malformed graph.
     */
    public static function prepare( $graph, array $stored = [] ) {
        if ( ! is_array( $graph ) || ! is_array( $graph['nodes'] ?? null ) || ! is_array( $graph['edges'] ?? null ) ) {
            return self::error( __( 'Invalid workflow graph.', 'yaymatik-automation-for-woocommerce' ) );
        }
        $version = self::version( $graph );
        if ( null === $version ) {
            return self::error( __( 'Invalid workflow graph.', 'yaymatik-automation-for-woocommerce' ) );
        }
        if ( $version > self::VERSION ) {
            return self::error( __( 'This workflow was saved by a newer version of YayMatik. Update the plugin to edit it.', 'yaymatik-automation-for-woocommerce' ) );
        }

        $nodes    = [];
        $triggers = 0;
        foreach ( $graph['nodes'] as $raw ) {
            $id = is_array( $raw ) ? (string) ( $raw['id'] ?? '' ) : '';
            if ( ! self::is_valid_id( $id ) || isset( $nodes[ $id ] ) ) {
                return self::error( __( 'Invalid or duplicate step id.', 'yaymatik-automation-for-woocommerce' ) );
            }

            $kind    = (string) ( $raw['kind'] ?? '' );
            $data    = is_array( $raw['data'] ?? null ) ? $raw['data'] : [];
            $step_id = $data['block'] ?? null;
            // A trigger or action may be added before its step is chosen; a condition has just one step.
            $step  = null === $step_id ? null : StepRegistry::get( (string) $step_id );
            $known = $step ? $step->kind() === $kind : ( null === $step_id && Step::KIND_CONDITION !== $kind );
            // A step this site can't read, or saved settings that need YayMatik Pro: kept as saved, so moving back to Pro loses nothing.
            $kept = null === $step_id ? null : self::kept_config( $stored, $id, $kind, (string) $step_id );
            if ( $step && null !== $kept && ! ProUsage::node(
                [
                    'data' => [
                        'block'  => (string) $step_id,
                        'config' => $kept,
                    ],
                ]
            ) ) {
                $kept = null;
            }
            if ( ! in_array( $kind, self::KINDS, true ) || ( ! $known && null === $kept ) ) {
                return self::error( __( 'Unknown step type.', 'yaymatik-automation-for-woocommerce' ), $id );
            }
            if ( Step::KIND_TRIGGER === $kind ) {
                ++$triggers;
            }

            $position = is_array( $raw['position'] ?? null ) ? $raw['position'] : [];
            // Beside the config, not in it: a step of a plugin that's off keeps its count too.
            $retries = Step::KIND_ACTION === $kind && ( $step ? $step->retryable() : null !== $kept ) ? self::retries( $data['retries'] ?? 0 ) : 0;
            // A trigger whose plugin is off keeps its saved timing, as its config.
            $due = null;
            if ( $step instanceof ExtensionTrigger && $step->due() ) {
                $due = self::due( $data['due'] ?? null, $step->due()['when'] );
            } elseif ( ! $step && null !== $kept && Step::KIND_TRIGGER === $kind ) {
                $due = self::due( self::kept_data( $stored, $id, $kind, (string) $step_id )['due'] ?? null, DueList::WHEN );
            }
            $node = [
                'id'   => $id,
                'kind' => $kind,
            ];
            if ( isset( $raw['parentId'] ) ) {
                if ( Step::KIND_TRIGGER === $kind || ! is_string( $raw['parentId'] ) || $id === $raw['parentId'] || ! self::is_valid_id( $raw['parentId'] ) ) {
                    return self::error( __( 'Invalid step container.', 'yaymatik-automation-for-woocommerce' ), $id );
                }
                $node['parentId'] = $raw['parentId'];
            }
            $nodes[ $id ] = $node + [
                'position' => [
                    'x' => is_numeric( $position['x'] ?? null ) ? (float) $position['x'] : 0.0,
                    'y' => is_numeric( $position['y'] ?? null ) ? (float) $position['y'] : 0.0,
                ],
                'data'     => [
                    'block'  => $step ? $step->id() : ( null === $kept ? null : (string) $step_id ),
                    'config' => $kept ?? ( $step ? $step->sanitize( $data['config'] ?? [] ) : [] ),
                ] + ( $retries ? [ 'retries' => $retries ] : [] )
                    + ( Step::KIND_ACTION === $kind && Step::ON_ERROR_CONTINUE === ( $data['onError'] ?? null ) ? [ 'onError' => Step::ON_ERROR_CONTINUE ] : [] )
                    + ( Step::KIND_ACTION === $kind && true === ( $data['allItems'] ?? null ) ? [ 'allItems' => true ] : [] )
                    + ( $due ? [ 'due' => $due ] : [] ),
            ];
        }

        if ( 1 !== $triggers ) {
            return self::error( __( 'A workflow needs exactly one trigger.', 'yaymatik-automation-for-woocommerce' ) );
        }
        foreach ( $nodes as $node ) {
            $seen = [];
            for ( $at = $node; isset( $at['parentId'] ); $at = $nodes[ $at['parentId'] ] ) {
                $seen[ $at['id'] ] = true;
                if ( ! self::is_container( $nodes[ $at['parentId'] ] ?? null ) || isset( $seen[ $at['parentId'] ] ) ) {
                    return self::error( __( 'Invalid step container.', 'yaymatik-automation-for-woocommerce' ), $node['id'] );
                }
            }
        }

        $edges = [];
        // Each step has at most one parent, and each handle at most one child. Rejecting anything
        // else also rules out cycles among steps reached from the trigger.
        $has_parent = [];
        $used_slots = [];
        foreach ( $graph['edges'] as $raw ) {
            $id     = is_array( $raw ) ? (string) ( $raw['id'] ?? '' ) : '';
            $source = $nodes[ (string) ( $raw['source'] ?? '' ) ] ?? null;
            $target = $nodes[ (string) ( $raw['target'] ?? '' ) ] ?? null;
            $handle = $raw['sourceHandle'] ?? null;

            $valid = self::is_valid_id( $id ) && ! isset( $edges[ $id ] )
                && $source && $target && $source['id'] !== $target['id']
                && Step::KIND_TRIGGER !== $target['kind']
                && ! self::step( $source ) instanceof EndsRun
                && self::has_handle( $source, $handle )
                // A step reached through a container's body sits in it; any other step sits where its parent does.
                && ( $target['parentId'] ?? null ) === ( Container::BODY === $handle && self::is_container( $source ) ? $source['id'] : ( $source['parentId'] ?? null ) )
                && ! isset( $has_parent[ $target['id'] ] )
                && ! isset( $used_slots[ $source['id'] . '|' . $handle ] );
            if ( ! $valid ) {
                return self::error( __( 'Invalid connection between steps.', 'yaymatik-automation-for-woocommerce' ) );
            }

            $has_parent[ $target['id'] ]                 = true;
            $used_slots[ $source['id'] . '|' . $handle ] = true;

            $edges[ $id ] = [
                'id'     => $id,
                'source' => $source['id'],
                'target' => $target['id'],
            ];
            if ( null !== $handle ) {
                $edges[ $id ]['sourceHandle'] = $handle;
            }
        }

        return [
            'schemaVersion' => self::VERSION,
            'nodes'         => array_values( $nodes ),
            'edges'         => array_values( $edges ),
        ];
    }

    /**
     * The registered step of a prepared node, or null.
     *
     * @param array|null $node
     */
    private static function step( ?array $node ): ?Step {
        $id = $node['data']['block'] ?? null;
        return null === $id ? null : StepRegistry::get( (string) $id );
    }

    /**
     * A container, or a kept action this site can't read, which keeps the shape it was saved with.
     *
     * @param array|null $node
     */
    private static function is_container( ?array $node ): bool {
        if ( ! $node ) {
            return false;
        }
        $step = self::step( $node );
        return $step ? $step instanceof Container : null !== $node['data']['block'] && Step::KIND_ACTION === $node['kind'];
    }

    /**
     * Whether an edge may leave the node by this handle; a kept step this site can't read keeps its saved handles.
     *
     * @param array $node
     * @param mixed $handle
     */
    private static function has_handle( array $node, $handle ): bool {
        if ( null === $handle ) {
            $step = self::step( $node );
            return ! $step || ! $step->handles( $node['data']['config'] );
        }
        if ( ! is_string( $handle ) || ! self::is_valid_id( $handle ) ) {
            return false;
        }
        $step = self::step( $node );
        return $step ? isset( $step->handles( $node['data']['config'] )[ $handle ] ) : null !== $node['data']['block'];
    }

    /**
     * A new workflow's graph: one trigger step, not chosen yet.
     */
    public static function blank(): array {
        return [
            'nodes' => [
                [
                    'id'       => 'trigger',
                    'kind'     => Step::KIND_TRIGGER,
                    'position' => [
                        'x' => 0,
                        'y' => 0,
                    ],
                    'data'     => [
                        'block'  => null,
                        'config' => [],
                    ],
                ],
            ],
            'edges' => [],
        ];
    }

    /**
     * True when both have the same logic; where the steps sit on the canvas doesn't count.
     *
     * @param array|null $a Null = none.
     * @param array|null $b Null = none.
     */
    public static function same( ?array $a, ?array $b ): bool {
        if ( null === $a || null === $b ) {
            return $a === $b;
        }
        // After `prepare()` strict === holds: unlike ==, '500' and '5e2' or '' and null stay different. A missing
        // `schemaVersion` is filled in, so a graph with and without it compares equal.
        // Both are saved graphs: a node of a plugin that's off is kept as it is.
        $a = self::prepare( $a, (array) ( $a['nodes'] ?? [] ) );
        $b = self::prepare( $b, (array) ( $b['nodes'] ?? [] ) );
        return ! is_wp_error( $a ) && ! is_wp_error( $b ) && self::logic( $a ) === self::logic( $b );
    }

    /**
     * The graph without step positions: what a version stores as `graph`.
     *
     * @param array $graph From `prepare()`.
     */
    public static function logic( array $graph ): array {
        $graph['nodes'] = array_map(
            function ( array $node ) {
                unset( $node['position'] );
                return $node;
            },
            $graph['nodes']
        );
        return $graph;
    }

    /**
     * The logic with each secret field sealed: what a version row stores.
     *
     * @param array $graph From `logic()`.
     */
    public static function sealed( array $graph ): array {
        foreach ( $graph['nodes'] as &$node ) {
            $step = StepRegistry::get( (string) ( $node['data']['block'] ?? '' ) );
            if ( $step && is_array( $node['data']['config'] ?? null ) ) {
                $node['data']['config'] = Field::seal_all( $step->fields(), $node['data']['config'] );
            }
        }
        unset( $node );
        return $graph;
    }

    /**
     * The graph with each secret field as `Field::for_client()` gives it: the admin app never gets one in the clear.
     *
     * @param array $graph
     */
    public static function for_client( array $graph ): array {
        foreach ( $graph['nodes'] as &$node ) {
            $step = StepRegistry::get( (string) ( $node['data']['block'] ?? '' ) );
            if ( $step && is_array( $node['data']['config'] ?? null ) ) {
                $node['data']['config'] = Field::for_client_all( $step->fields(), $node['data']['config'] );
            }
        }
        unset( $node );
        return $graph;
    }

    /**
     * Step positions by step id: what a version stores as `layout`.
     *
     * @param array $graph From `prepare()`.
     * @return array<string, array{x: float, y: float}>
     */
    public static function layout( array $graph ): array {
        return array_column( $graph['nodes'], 'position', 'id' );
    }

    /**
     * The logic with its step positions put back; a step missing from `$layout` sits at 0,0.
     *
     * @param array $logic
     * @param array $layout
     */
    public static function with_layout( array $logic, array $layout ): array {
        foreach ( $logic['nodes'] as &$node ) {
            $position         = $layout[ $node['id'] ?? '' ] ?? null;
            $node['position'] = [
                'x' => is_numeric( $position['x'] ?? null ) ? (float) $position['x'] : 0.0,
                'y' => is_numeric( $position['y'] ?? null ) ? (float) $position['y'] : 0.0,
            ];
        }
        unset( $node );
        return $logic;
    }

    /**
     * The trigger step, or null.
     *
     * @param array[] $nodes
     */
    public static function trigger( array $nodes ): ?array {
        foreach ( $nodes as $node ) {
            if ( Step::KIND_TRIGGER === ( $node['kind'] ?? '' ) ) {
                return $node;
            }
        }
        return null;
    }

    /**
     * Each step's parent step id, by step id.
     *
     * @param array[] $edges
     * @return array<string, string>
     */
    public static function parents( array $edges ): array {
        return array_column( $edges, 'source', 'target' );
    }

    /**
     * Steps by id.
     *
     * @param array[] $nodes
     * @return array<string, array>
     */
    public static function by_id( array $nodes ): array {
        return array_column( $nodes, null, 'id' );
    }

    /**
     * The graph's shape version: missing reads as 1. Null when set but not a whole number ≥ 1.
     *
     * @param array $graph
     */
    public static function version( array $graph ): ?int {
        // A missing `schemaVersion` reads as 1: the app never sends it. `prepare()` always puts it first, so a graph
        // with and without it compares equal.
        if ( ! array_key_exists( 'schemaVersion', $graph ) ) {
            return 1;
        }
        $version = $graph['schemaVersion'];
        return is_int( $version ) && $version >= 1 ? $version : null;
    }

    /**
     * Step and edge ids: letters, digits, `_` and `-`.
     *
     * @param string $id
     */
    public static function is_valid_id( string $id ): bool {
        return (bool) preg_match( '/^[A-Za-z0-9_-]{1,200}$/', $id );
    }

    private static function error( string $message, ?string $node_id = null ): \WP_Error {
        $data = [ 'status' => 400 ];
        if ( null !== $node_id ) {
            $data['nodeId'] = $node_id;
        }
        return new \WP_Error( 'yaymatik_invalid_workflow', $message, $data );
    }
}
