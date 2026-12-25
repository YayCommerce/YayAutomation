<?php
namespace YayMatik\Workflow\Core\Definition;

use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Actions\CallWorkflow;
use YayMatik\Workflow\Actions\ForEachItem;
use YayMatik\Workflow\Actions\GetCustomers;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Query\Lists;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Templates\TemplateRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Utils\Logger;
use YayMatik\Workflow\Extension\Health\StepIndex;
use YayMatik\Workflow\Triggers\CalledBy;
use YayMatik\Workflow\Triggers\CartTrigger;

defined( 'ABSPATH' ) || exit;

/**
 * Turns REST input into storable workflow parts, and finds the issues that block Activate and applying a draft.
 */
final class Validator {

    /**
     * New workflow from the POST body; `status` is ignored, it's created inactive.
     *
     * @param mixed $input { name?, graph?, template? }.
     * @return array|\WP_Error [ 'name' => string, 'graph' => array, 'template' => string|null ]
     */
    public static function prepare_new( $input ) {
        $input = is_array( $input ) ? $input : [];
        $graph = GraphSchema::prepare( $input['graph'] ?? GraphSchema::blank() );
        if ( is_wp_error( $graph ) ) {
            return $graph;
        }
        return [
            'name'     => array_key_exists( 'name', $input ) ? self::prepare_name( $input['name'] ) : __( 'New workflow', 'yaymatik-automation-for-woocommerce' ),
            'graph'    => $graph,
            // Any other id (a stale tab, a template that is hidden now) is dropped: the draft is still created.
            'template' => is_string( $input['template'] ?? null ) && null !== TemplateRegistry::group( $input['template'] ) ? $input['template'] : null,
        ];
    }

    /**
     * Fields present in a PUT body; `status` is ignored (it changes only through activate / deactivate).
     *
     * @param mixed   $input  { name?, graph?, settings? }.
     * @param array[] $stored The workflow's saved nodes, live then draft (`GraphSchema::prepare()`).
     * @return array|\WP_Error [ 'name'? => string, 'graph'? => array, 'runLimit'? => array{perHour: int|null, perDay: int|null}, 'transactional'? => bool ]
     */
    public static function prepare_changes( $input, array $stored = [] ) {
        if ( ! is_array( $input ) ) {
            return self::error( __( 'Invalid workflow.', 'yaymatik-automation-for-woocommerce' ) );
        }
        $changes = [];
        if ( array_key_exists( 'name', $input ) ) {
            $changes['name'] = self::prepare_name( $input['name'] );
            // The name applies at once, also to an active workflow, which must stay free of issues.
            if ( '' === $changes['name'] ) {
                return self::issues_error(
                    [
                        [
                            'code'    => 'name_required',
                            'message' => Messages::get( 'nameRequired' ),
                        ],
                    ],
                    'apply'
                );
            }
        }
        if ( array_key_exists( 'graph', $input ) ) {
            $graph = GraphSchema::prepare( $input['graph'], $stored );
            if ( is_wp_error( $graph ) ) {
                return $graph;
            }
            $changes['graph'] = $graph;
        }
        if ( array_key_exists( 'settings', $input ) ) {
            $settings = $input['settings'];
            if ( ! is_array( $settings ) || ! $settings || array_diff_key(
                $settings,
                [
                    'runLimit'      => true,
                    'transactional' => true,
                ]
            ) || ( array_key_exists( 'transactional', $settings ) && ! is_bool( $settings['transactional'] ) ) ) {
                return self::invalid_settings();
            }
            if ( array_key_exists( 'runLimit', $settings ) ) {
                $run_limit = self::prepare_run_limit( $settings['runLimit'] );
                if ( is_wp_error( $run_limit ) ) {
                    return $run_limit;
                }
                $changes['runLimit'] = $run_limit;
            }
            if ( array_key_exists( 'transactional', $settings ) ) {
                $changes['transactional'] = $settings['transactional'];
            }
        }
        return $changes;
    }

    private static function invalid_settings(): \WP_Error {
        return new \WP_Error(
            'yaymatik_invalid_settings',
            __( 'Invalid settings.', 'yaymatik-automation-for-woocommerce' ),
            [
                'status' => 400,
                'field'  => 'settings',
            ]
        );
    }

    /**
     * `{ perHour, perDay }`, each a whole number 1–100,000 or null; nothing is clamped.
     *
     * @param mixed $limit
     * @return array|\WP_Error
     */
    private static function prepare_run_limit( $limit ) {
        if ( ! is_array( $limit ) || array_diff_key(
            $limit,
            [
                'perHour' => true,
                'perDay'  => true,
            ]
        ) ) {
            return self::invalid_settings();
        }
        $prepared = [];
        foreach ( [ 'perHour', 'perDay' ] as $field ) {
            $value = array_key_exists( $field, $limit ) ? $limit[ $field ] : false;
            if ( null !== $value && null === WorkflowSettings::limit( $value ) ) {
                return new \WP_Error(
                    'yaymatik_invalid_settings',
                    __( 'A run limit is a whole number from 1 to 100,000, or empty.', 'yaymatik-automation-for-woocommerce' ),
                    [
                        'status' => 400,
                        'field'  => "settings.runLimit.{$field}",
                    ]
                );
            }
            $prepared[ $field ] = $value;
        }
        return $prepared;
    }

    /**
     * 400 listing everything `errors()` found.
     *
     * @param array[] $errors
     * @param string  $action `activate`, `apply` or `test`.
     */
    public static function issues_error( array $errors, string $action ): \WP_Error {
        $count = count( $errors );
        switch ( $action ) {
            case 'apply':
                /* translators: %d: number of issues */
                $message = _n( 'Fix %d issue before you update this workflow.', 'Fix %d issues before you update this workflow.', $count, 'yaymatik-automation-for-woocommerce' );
                break;
            case 'test':
                /* translators: %d: number of issues */
                $message = _n( 'Fix %d issue before you test this workflow.', 'Fix %d issues before you test this workflow.', $count, 'yaymatik-automation-for-woocommerce' );
                break;
            default:
                /* translators: %d: number of issues */
                $message = _n( 'Fix %d issue before you activate this workflow.', 'Fix %d issues before you activate this workflow.', $count, 'yaymatik-automation-for-woocommerce' );
        }
        return new \WP_Error(
            'yaymatik_invalid_workflow',
            sprintf( $message, $count ),
            [
                'status' => 400,
                'errors' => $errors,
            ]
        );
    }

    /**
     * Empty is allowed here; `errors()` reports it as name_required.
     *
     * @param mixed $name
     */
    private static function prepare_name( $name ): string {
        return sanitize_text_field( is_scalar( $name ) ? (string) $name : '' );
    }

    /**
     * Issues of a stored workflow's live graph and of its draft.
     *
     * @param array $workflow name, graph, draft.
     * @return array [ 'live' => issue[], 'draft' => issue[]|null ]
     */
    public static function issues( array $workflow ): array {
        $draft = $workflow['draft'] ?? null;
        return [
            'live'  => self::errors(
                [
                    'name'     => $workflow['name'],
                    'graph'    => $workflow['graph'],
                    'status'   => $workflow['status'] ?? null,
                    'settings' => $workflow['settings'] ?? null,
                ]
            ),
            'draft' => null === $draft ? null : self::errors(
                [
                    'name'       => $workflow['name'],
                    'graph'      => $draft,
                    'status'     => $workflow['status'] ?? null,
                    'live_graph' => $workflow['graph'],
                    'settings'   => $workflow['settings'] ?? null,
                ]
            ),
        ];
    }

    /**
     * `issues()` that never throws, so a workflow that can't be checked can still be listed, opened and fixed.
     *
     * @param array $workflow id, name, graph, draft.
     * @return array [ 'live' => issue[], 'draft' => issue[] ]
     */
    public static function list_issues( array $workflow ): array {
        try {
            return self::issues( $workflow );
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not check workflow ' . ( $workflow['id'] ?? '?' ) . ': ' . $e->getMessage(), [ 'workflow_id' => $workflow['id'] ?? null ] );
            return [
                'live'  => [],
                'draft' => [],
            ];
        }
    }

    /**
     * Problems that block turning a workflow on or applying a draft.
     *
     * @param array $workflow Graph from `GraphSchema::prepare()`. `status`, `live_graph`: when `setup_checked()` applies. `settings`: Transactional emails only.
     * @return array[] [ [ 'code' => string, 'message' => string, 'field'? => string, 'nodeId'? => string, 'nodeIds'? => string[] ], … ]
     */
    public static function errors( array $workflow ): array {
        // Mirrors `validateWorkflow()` in apps/admin-page/src/routes/workflows/model/validation.ts.
        $errors       = [];
        $nodes        = $workflow['graph']['nodes'];
        $trigger_step = self::trigger_step( $nodes );

        if ( '' === $workflow['name'] ) {
            $errors[] = [
                'code'    => 'name_required',
                'message' => Messages::get( 'nameRequired' ),
            ];
        }
        // A step of a plugin that's off, a condition on its data, or a step that needs YayMatik Pro: the workflow keeps it, but can't be turned on.
        $missing = [];
        $pro     = ProUsage::of( $workflow['graph'] );
        foreach ( $nodes as $node ) {
            $inactive = in_array( $node['id'], $pro, true ) ? null : self::inactive_plugin( $node );
            if ( in_array( $node['id'], $pro, true ) ) {
                $missing[ $node['id'] ] = true;
                $errors[]               = [
                    'code'    => 'needs_pro',
                    'message' => Messages::get( 'needsPro' ),
                    'nodeId'  => $node['id'],
                ];
            } elseif ( $inactive ) {
                $missing[ $node['id'] ] = true;
                $errors[]               = [
                    'code'    => 'missing_plugin',
                    'message' => Messages::get( 'missingPlugin', $inactive ),
                    'nodeId'  => $node['id'],
                ];
            }
        }
        // Workflow-level: there is no step to point at.
        if ( ! $trigger_step && ! isset( $missing[ GraphSchema::trigger( $nodes )['id'] ?? '' ] ) ) {
            $errors[] = [
                'code'    => 'no_trigger',
                'message' => Messages::get( 'noTrigger' ),
            ];
        }
        if ( $trigger_step && self::setup_checked( $trigger_step, $workflow ) ) {
            $setup = $trigger_step->setup_issue();
            if ( null !== $setup ) {
                $errors[] = [
                    'code'    => $trigger_step->setup_issue_code(),
                    'message' => $setup,
                    'nodeId'  => GraphSchema::trigger( $nodes )['id'],
                ];
            }
        }
        // A cart claim runs once for every cart workflow, so one transactional workflow would let it skip consent for all.
        if ( ! empty( $workflow['settings']['transactional'] ) && $trigger_step instanceof CartTrigger ) {
            $errors[] = [
                'code'    => 'transactional_cart',
                'message' => Messages::get( 'transactionalCart' ),
                'nodeId'  => GraphSchema::trigger( $nodes )['id'],
            ];
        }
        if ( ! in_array( Step::KIND_ACTION, array_column( $nodes, 'kind' ), true ) ) {
            $errors[] = [
                'code'    => 'no_action',
                'message' => Messages::get( 'noAction' ),
            ];
        }

        $reachable = self::reachable( $workflow['graph'] );
        $unlinked  = array_values( array_diff( array_column( $nodes, 'id' ), array_keys( $reachable ) ) );
        if ( $unlinked ) {
            $errors[] = [
                'code'    => 'unlinked',
                'nodeIds' => $unlinked,
                'message' => Messages::get( 'unlinked' ),
            ];
        }

        // Data items the steps can read. Unknown until a trigger is chosen; no_trigger covers that case.
        $available = $trigger_step ? array_merge( $trigger_step->resolved_provides(), DataRegistry::ALWAYS ) : null;
        $by_id     = GraphSchema::by_id( $nodes );
        foreach ( $nodes as $node ) {
            // Its settings are YayMatik Pro's to check, or its plugin's.
            if ( isset( $missing[ $node['id'] ] ) ) {
                continue;
            }
            $error = self::step_error( $node, $available, self::fields( $workflow['graph'], $node['id'], $trigger_step instanceof Trigger ? $trigger_step : null ), $by_id, self::context( $workflow['graph'], $node['id'] ), self::variable_paths( $workflow['graph'], $node['id'] ) );
            if ( $error ) {
                $errors[] = $error + [ 'nodeId' => $node['id'] ];
            }
            $setup = Step::KIND_TRIGGER === $node['kind'] ? null : self::node_setup_issue( $node, $workflow );
            if ( null !== $setup ) {
                $errors[] = $setup + [ 'nodeId' => $node['id'] ];
            }
        }
        return $errors;
    }

    /**
     * Things to know that never block Activate: a step that can refire its trigger, or a Call workflow step that will be skipped.
     *
     * @param array    $graph
     * @param callable $find
     * @param int      $self_id
     * @return array[] [ [ 'code' => string, 'nodeId' => string, 'message' => string ], … ]
     */
    public static function warnings( array $graph, callable $find, int $self_id = 0 ): array {
        $node     = GraphSchema::trigger( $graph['nodes'] );
        $trigger  = self::trigger_step( $graph['nodes'] );
        $refires  = $trigger instanceof Trigger && $trigger->fires_for_own_runs( $node['data']['config'] );
        $warnings = [];
        foreach ( $graph['nodes'] as $action ) {
            $step = $action['data']['block'] ? StepRegistry::get( $action['data']['block'] ) : null;
            if ( $refires && $step instanceof Action && in_array( $trigger->id(), $step->emits(), true ) ) {
                $warnings[] = [
                    'code'    => 'may_refire',
                    'nodeId'  => $action['id'],
                    'message' => Messages::get( 'mayRefire' ),
                ];
            }
            if ( $step instanceof Action && $step->needs_account() && self::loops_over_guests( $graph, $action['id'] ) ) {
                $warnings[] = [
                    'code'    => 'guests_skipped',
                    'nodeId'  => $action['id'],
                    'message' => Messages::get( 'guestsSkipped' ),
                ];
            }
            $call = CallWorkflow::ID === $action['data']['block'] ? self::call_warning( $action['data']['config'], $find, $self_id ) : null;
            if ( $call ) {
                $warnings[] = [
                    'code'    => $call,
                    'nodeId'  => $action['id'],
                    'message' => Messages::get( lcfirst( str_replace( '_', '', ucwords( $call, '_' ) ) ) ),
                ];
            }
        }
        return $warnings;
    }

    /**
     * Whether a step runs for each customer of a Get customers step whose rules let guests in.
     *
     * @param array  $graph
     * @param string $node_id
     */
    private static function loops_over_guests( array $graph, string $node_id ): bool {
        $by_id = GraphSchema::by_id( $graph['nodes'] );
        foreach ( array_keys( self::enclosing( $by_id, $node_id ) ) as $container_id ) {
            $config = (array) ( $by_id[ $container_id ]['data']['config'] ?? [] );
            if ( ForEachItem::ID !== ( $by_id[ $container_id ]['data']['block'] ?? '' ) ) {
                continue;
            }
            // The innermost loop's items are the customers the step reads.
            $list   = Lists::parse( (string) ( $config['source'] ?? '' ) );
            $source = $list ? ( $by_id[ $list['step'] ] ?? null ) : null;
            if ( ! $source || GetCustomers::ID !== ( $source['data']['block'] ?? '' ) ) {
                return false;
            }
            $rules = (array) ( $source['data']['config']['rules'] ?? [] );
            $all   = 'any' !== ( $source['data']['config']['match'] ?? 'all' ) || 1 === count( $rules );
            foreach ( $rules as $rule ) {
                $field    = $rule['field'] ?? '';
                $operator = $rule['operator'] ?? '';
                if ( $all && ( ( 'customer.has_account' === $field && 'is_true' === $operator ) || ( 'customer.is_guest' === $field && 'is_false' === $operator ) ) ) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * The warning code for a Call workflow step's config, or null.
     *
     * @param array    $config
     * @param callable $find
     * @param int      $self_id
     */
    private static function call_warning( array $config, callable $find, int $self_id ): ?string {
        $id = (int) ( $config['workflow'] ?? 0 );
        if ( $id < 1 ) {
            return null;
        }
        if ( $id === $self_id ) {
            return 'call_self';
        }
        $target = $find( $id );
        if ( ! $target ) {
            return 'call_target_gone';
        }
        if ( 'active' !== ( $target['status'] ?? '' ) ) {
            return 'call_target_off';
        }
        $node = GraphSchema::trigger( $target['graph']['nodes'] ?? [] );
        if ( CalledBy::ID !== ( $node['data']['block'] ?? '' ) ) {
            return 'call_not_called_by';
        }
        $declared = [];
        foreach ( ( new CalledBy() )->sanitize( $node['data']['config'] )['inputs'] as $input ) {
            $declared[ $input['key'] ] = $input['required'] && '' === $input['default'];
        }
        $mapped = array_filter( (array) ( $config['inputs'] ?? [] ), fn( $text ) => '' !== trim( (string) $text ) );
        if ( array_diff_key( (array) ( $config['inputs'] ?? [] ), $declared ) || array_diff_key( array_filter( $declared ), $mapped ) ) {
            return 'call_inputs_changed';
        }
        return null;
    }

    /**
     * `warnings()` of a stored workflow's live graph and draft; never throws, as they never block anything.
     *
     * @param array    $workflow id, graph, draft.
     * @param callable $find
     * @return array [ 'live' => warning[], 'draft' => warning[]|null ]
     */
    public static function list_warnings( array $workflow, callable $find ): array {
        try {
            $id = (int) ( $workflow['id'] ?? 0 );
            return [
                'live'  => self::warnings( $workflow['graph'], $find, $id ),
                'draft' => isset( $workflow['draft'] ) ? self::warnings( $workflow['draft'], $find, $id ) : null,
            ];
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not check workflow ' . ( $workflow['id'] ?? '?' ) . ': ' . $e->getMessage(), [ 'workflow_id' => $workflow['id'] ?? null ] );
            return [
                'live'  => [],
                'draft' => null,
            ];
        }
    }

    /**
     * Variables one step can use, in the order "Insert variable" lists them; mirrors the TS `availableVariables()`.
     *
     * @param array  $graph From `GraphSchema::prepare()`.
     * @param string $node_id
     * @return array[] [ [ 'key' => string, 'label' => string, 'type' => string ], … ]
     */
    public static function variables( array $graph, string $node_id ): array {
        $trigger_step = self::trigger_step( $graph['nodes'] );
        $context      = self::context( $graph, $node_id );
        $items        = array_unique( array_merge( $trigger_step ? $trigger_step->resolved_provides() : [], DataRegistry::ALWAYS, $context['provided'] ) );

        $list = [];
        foreach ( $trigger_step ? $trigger_step->facts() : [] as $key => $fact ) {
            $list[] = [
                'key'   => "trigger.$key",
                'label' => $fact['label'],
                'type'  => $fact['value_type']->to_string(),
            ];
        }
        if ( null !== $context['loop'] ) {
            $list[] = [
                'key'   => 'loop.index',
                'label' => __( 'Item number', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::NUMBER,
            ];
            $entity = DataRegistry::entities()[ (string) $context['loop']['item'] ] ?? null;
            if ( $entity ) {
                $list = array_merge( $list, self::entity_variables( $entity, 'loop.item', [ $entity->id() => true ] ) );
            }
        }
        foreach ( $items as $id ) {
            $item = DataRegistry::items()[ $id ] ?? null;
            if ( $item ) {
                $list = array_merge( $list, self::entity_variables( $item, $id, [ $id => true ] ) );
            }
        }

        $by_id = GraphSchema::by_id( $graph['nodes'] );
        foreach ( self::readable_in_order( $graph, $node_id ) as $id => $last_item ) {
            foreach ( self::outputs_of( $by_id[ $id ] ?? null ) as $key => $output ) {
                // A list a step hands on stays for For each: it has no text to insert.
                if ( ! empty( $output['list'] ) ) {
                    continue;
                }
                /** @var Type $type */
                $type   = $output['type'];
                $list[] = [
                    'key'   => "steps.$id.$key",
                    /* translators: %s: a step output's name, e.g. "Coupon code" */
                    'label' => $last_item ? sprintf( __( '%s (last item)', 'yaymatik-automation-for-woocommerce' ), $output['label'] ) : $output['label'],
                    'type'  => $type->to_string(),
                ];
            }
        }
        return $list;
    }

    /**
     * What a rule may compare at a step: data items, the trigger's facts, the loop's item and the outputs it can read.
     *
     * @param array        $graph
     * @param string       $node_id
     * @param Trigger|null $trigger
     */
    public static function fields( array $graph, string $node_id, ?Trigger $trigger ): FieldSource {
        $by_id   = GraphSchema::by_id( $graph['nodes'] );
        $outputs = [];
        foreach ( self::readable_in_order( $graph, $node_id ) as $id => $last_item ) {
            foreach ( self::outputs_of( $by_id[ $id ] ?? null ) as $key => $output ) {
                // A list made inside a finished loop is the last pass's.
                if ( $last_item && ! empty( $output['list'] ) ) {
                    continue;
                }
                $outputs[ "steps.$id.$key" ] = $output;
            }
        }
        return new FieldSource( $trigger, self::context( $graph, $node_id )['loop'], $outputs );
    }

    /**
     * A node's outputs with its settings; none for a step this site doesn't have.
     *
     * @param array|null $node
     */
    private static function outputs_of( ?array $node ): array {
        $step = $node && ! empty( $node['data']['block'] ) ? StepRegistry::get( $node['data']['block'] ) : null;
        return $step ? $step->outputs( (array) $node['data']['config'] ) : [];
    }

    /**
     * Ids of the steps whose outputs a step reads, from the trigger down => true for a finished loop's body step.
     *
     * @param array  $graph
     * @param string $node_id
     * @return bool[]
     */
    private static function readable_in_order( array $graph, string $node_id ): array {
        $by_id     = GraphSchema::by_id( $graph['nodes'] );
        $enclosing = [];
        foreach ( array_keys( $by_id ) as $id ) {
            $enclosing[ $id ] = self::enclosing( $by_id, (string) $id );
        }
        $readable = [];
        // `ancestors()` walks up from the step, so reverse it to list from the trigger down. A loop the step is in has no outputs yet.
        foreach ( array_reverse( array_keys( self::ancestors( $node_id, GraphSchema::parents( $graph['edges'] ) ) ) ) as $id ) {
            if ( isset( $enclosing[ $node_id ][ $id ] ) ) {
                continue;
            }
            $readable[ $id ] = false;
            foreach ( $enclosing as $body_id => $containers ) {
                if ( isset( $containers[ $id ] ) ) {
                    $readable[ (string) $body_id ] = true;
                }
            }
        }
        return $readable;
    }

    /**
     * The containers whose body a node is in, innermost first, by id => true.
     *
     * @param array[] $by_id
     * @param string  $node_id
     */
    private static function enclosing( array $by_id, string $node_id ): array {
        $found = [];
        $id    = $by_id[ $node_id ]['parentId'] ?? null;
        while ( is_string( $id ) && ! isset( $found[ $id ] ) ) {
            $found[ $id ] = true;
            $id           = $by_id[ $id ]['parentId'] ?? null;
        }
        return $found;
    }

    /**
     * The steps a step can read (`readable`), the loop it is in (`loop`, null outside one), and the data items the items of every loop it is in provide (`provided`).
     *
     * @param array  $graph
     * @param string $node_id
     * @return array{readable: array, loop: array|null, provided: string[]}
     */
    private static function context( array $graph, string $node_id ): array {
        $by_id    = GraphSchema::by_id( $graph['nodes'] );
        $loops    = [];
        $provided = [];
        foreach ( array_keys( self::enclosing( $by_id, $node_id ) ) as $container_id ) {
            $container = $by_id[ $container_id ] ?? null;
            $step      = $container && ! empty( $container['data']['block'] ) ? StepRegistry::get( $container['data']['block'] ) : null;
            $loops[]   = $step instanceof Container ? $step->item_type( $step->sanitize( $container['data']['config'] ) ) : null;
            $provided  = array_merge( $provided, array_keys( DataRegistry::loop_provides( (string) end( $loops ) ) ) );
        }
        return [
            'readable' => array_fill_keys( array_keys( self::readable_in_order( $graph, $node_id ) ), true ),
            'loop'     => $loops ? [ 'item' => $loops[0] ] : null,
            'provided' => array_values( array_unique( $provided ) ),
        ];
    }

    /**
     * What's wrong with the merge tags of a text at a step, one message each: malformed tags, then paths it can't read.
     *
     * @param array  $graph
     * @param string $node_id
     * @param string $text
     * @return string[]
     */
    public static function tag_messages( array $graph, string $node_id, string $text ): array {
        $template     = new Template();
        $trigger_step = self::trigger_step( $graph['nodes'] );
        $available    = $trigger_step ? array_merge( $trigger_step->resolved_provides(), DataRegistry::ALWAYS ) : null;
        $by_id        = GraphSchema::by_id( $graph['nodes'] );
        $context      = self::context( $graph, $node_id );
        $messages     = $template->errors( $text );
        foreach ( $template->paths( $text ) as $path ) {
            $problem = self::reach( $path, $available, $by_id, $context );
            if ( $problem ) {
                $messages[] = $problem[1];
            }
        }
        return $messages;
    }

    /**
     * The paths of `variables()`, read when called.
     *
     * @param array  $graph
     * @param string $node_id
     * @return callable fn(): string[]
     */
    public static function variable_paths( array $graph, string $node_id ): callable {
        return fn() => array_column( self::variables( $graph, $node_id ), 'key' );
    }

    /**
     * Fields of an entity under a path prefix: its own first, then each relation's. A relation back to a type
     * already on the path isn't followed.
     *
     * @param DataItem $entity
     * @param string   $prefix Path so far, e.g. `order.customer`.
     * @param array    $seen   Entity type ids on the path => true.
     */
    private static function entity_variables( DataItem $entity, string $prefix, array $seen ): array {
        $list    = [];
        $related = [];
        foreach ( $entity->fields() as $key => $field ) {
            /** @var Type $type */
            $type = $field['value_type'];
            if ( ! $field['merge_tag'] ) {
                continue;
            }
            if ( ! $type->is( Type::ENTITY ) ) {
                $list[] = [
                    'key'   => "$prefix.$key",
                    'label' => $field['label'],
                    'type'  => $type->to_string(),
                ];
                continue;
            }
            $target = DataRegistry::entities()[ $type->entity_type() ] ?? null;
            if ( $target && ! isset( $seen[ $target->id() ] ) ) {
                $related[] = self::entity_variables( $target, "$prefix.$key", $seen + [ $target->id() => true ] );
            }
        }
        return array_merge( $list, ...$related );
    }

    /**
     * The chosen trigger step, or null.
     *
     * @param array[] $nodes
     */
    /**
     * Turning on, or a draft that changes the trigger; an active workflow keeps its trigger editable with tracking off.
     *
     * @param Step  $trigger
     * @param array $workflow
     */
    private static function setup_checked( Step $trigger, array $workflow ): bool {
        if ( isset( $workflow['status'] ) && 'active' !== $workflow['status'] ) {
            return true;
        }
        return isset( $workflow['live_graph'] ) && $trigger->id() !== ( GraphSchema::trigger( $workflow['live_graph']['nodes'] )['data']['block'] ?? null );
    }

    /**
     * The step index entry of a node whose step is another plugin's that isn't active now, or YayMatik Pro's; null otherwise.
     *
     * @param array $node
     */
    private static function inactive_step( array $node ): ?array {
        $block = (string) $node['data']['block'];
        if ( '' === $block ) {
            return null;
        }
        $inactive = StepIndex::inactive( $block );
        $pro      = $inactive || ! in_array( $block, ProCatalog::missing()['steps'], true ) ? null : ProCatalog::step( $block );
        // YayMatik Pro's step, kept while Pro isn't here: its outputs read like an inactive plugin's.
        return $pro ? [ 'outputs' => array_column( $pro['outputs'], 'label', 'key' ) ] + $pro : $inactive;
    }

    /**
     * The plugin, off now, whose step a node is or whose data its condition reads; null otherwise.
     *
     * @param array $node
     */
    public static function inactive_plugin( array $node ): ?string {
        $block = (string) ( $node['data']['block'] ?? '' );
        $step  = '' === $block ? null : StepRegistry::get( $block );
        if ( $step ) {
            // A stored graph read as is (Health check) may hold a config the step never saved, e.g. a condition without rules.
            return $step->inactive_plugin( $step->sanitize( is_array( $node['data']['config'] ?? null ) ? $node['data']['config'] : [] ) );
        }
        return '' === $block ? null : ( StepIndex::inactive( $block )['plugin'] ?? null );
    }

    /**
     * A step's setup issue (`code`, `message`), checked like the trigger's: on turning on, or for a step the draft adds.
     *
     * @param array $node
     * @param array $workflow
     */
    private static function node_setup_issue( array $node, array $workflow ): ?array {
        $step = $node['data']['block'] ? StepRegistry::get( $node['data']['block'] ) : null;
        if ( ! $step ) {
            return null;
        }
        $checked = isset( $workflow['status'] ) && 'active' !== $workflow['status'];
        if ( ! $checked && isset( $workflow['live_graph'] ) ) {
            $live    = GraphSchema::by_id( $workflow['live_graph']['nodes'] )[ $node['id'] ] ?? null;
            $checked = ! $live || $live['data']['block'] !== $node['data']['block'];
        }
        $issue = $checked ? $step->setup_issue() : null;
        return null === $issue ? null : [
            'code'    => $step->setup_issue_code(),
            'message' => $issue,
        ];
    }

    /**
     * Whether the graph starts with a cart trigger, which a transactional-only workflow can't use.
     *
     * @param array $graph
     */
    public static function has_cart_trigger( array $graph ): bool {
        return self::trigger_step( $graph['nodes'] ?? [] ) instanceof CartTrigger;
    }

    /**
     * @param array[] $nodes
     */
    private static function trigger_step( array $nodes ): ?Step {
        $node = GraphSchema::trigger( $nodes );
        $step = ( $node['data']['block'] ?? null ) ? StepRegistry::get( $node['data']['block'] ) : null;
        return $step instanceof Trigger ? $step->configured( (array) $node['data']['config'] ) : $step;
    }

    /**
     * The one issue of a step, or null: its settings first, then its merge tags, then data it needs.
     *
     * @param array       $node
     * @param array|null  $available Data item ids; null without a trigger.
     * @param FieldSource $fields
     * @param array[]     $by_id
     * @param array       $context
     * @param callable    $variables
     */
    private static function step_error( array $node, ?array $available, FieldSource $fields, array $by_id, array $context, callable $variables ): ?array {
        $step = $node['data']['block'] ? StepRegistry::get( $node['data']['block'] ) : null;
        if ( ! $step && self::inactive_step( $node ) ) {
            return null;
        }
        if ( ! $step ) {
            return Step::KIND_ACTION === $node['kind'] ? [
                'code'    => 'no_block',
                'message' => Messages::get( 'noBlock' ),
            ] : null;
        }

        if ( $step instanceof ExtensionTrigger && $step->due() ) {
            // A plugin update may drop a choice a stored graph still holds.
            $timing = DueTiming::of( $node );
            if ( ! $timing || ! in_array( $timing['when'], (array) $step->due()['when'], true ) ) {
                return self::issue( 'invalid_config', Messages::get( 'dueRequired' ), 'due' );
            }
        }
        $config = $node['data']['config'];
        $valid  = $step->validate( $config );
        if ( is_wp_error( $valid ) ) {
            return self::config_issue( $valid );
        }
        // What the loops the step is in add to what the trigger gives.
        $here     = null === $available ? null : array_values( array_unique( array_merge( $available, $context['provided'] ) ) );
        $settings = null === $here ? null : $step->context_error( $config, $here, $fields, $variables );
        if ( $settings ) {
            return self::config_issue( $settings );
        }

        $tags = self::tag_error( $step, $config, $available, $by_id, $context );
        if ( $tags ) {
            return $tags;
        }

        $missing = null === $here ? [] : array_diff( $step->uses( $config ), $here );
        if ( $missing ) {
            $item = DataRegistry::items()[ reset( $missing ) ] ?? null;
            // Only a rules field, or a paths field holding rules, reads data items besides the ones a step always needs.
            $rules = array_filter( $step->fields(), fn( Field $field ) => in_array( $field->type(), [ Field::RULES, Field::PATHS ], true ) );
            return self::issue( 'missing_data', Messages::missing_data( $item ? $item->id() : (string) reset( $missing ), $item ? $item->label() : reset( $missing ) ), $rules ? reset( $rules )->key() : null );
        }
        return null;
    }

    /**
     * First problem with the merge tags in a step's text fields, or null; any invalid_config before missing_data.
     *
     * @param Step       $step
     * @param array      $config
     * @param array|null $available Data item ids; null without a trigger.
     * @param array[]    $by_id
     * @param array      $context
     */
    private static function tag_error( Step $step, array $config, ?array $available, array $by_id, array $context ): ?array {
        static $template = null;
        $template        = $template ?? new Template();

        $missing = null;
        foreach ( $step->fields() as $field ) {
            $value = $config[ $field->key() ] ?? null;
            if ( ! $field->accepts_variables() ) {
                continue;
            }
            // A mapping (key => text) holds one template per entry.
            foreach ( Field::INPUT_VALUES === $field->type() && is_array( $value ) ? $value : [ $value ] as $text ) {
                if ( ! is_string( $text ) ) {
                    continue;
                }
                $errors = $template->errors( $text );
                if ( $errors ) {
                    return self::issue( 'invalid_config', $errors[0], $field->key() );
                }
                foreach ( $template->paths( $text ) as $path ) {
                    $problem = self::reach( $path, $available, $by_id, $context );
                    if ( null === $problem ) {
                        continue;
                    }
                    if ( 'invalid_config' === $problem[0] ) {
                        return self::issue( 'invalid_config', $problem[1], $field->key() );
                    }
                    $missing = $missing ?? self::issue( 'missing_data', $problem[1], $field->key() );
                }
            }
        }
        return $missing;
    }

    /**
     * Why a step can't read a path, or null when it can: invalid_config when nothing defines it, missing_data
     * when the data or step isn't above it.
     *
     * @param string     $path
     * @param array|null $available Data item ids; null without a trigger (not reported then).
     * @param array[]    $by_id
     * @param array      $context
     * @return array{0: string, 1: string}|null
     */
    private static function reach( string $path, ?array $available, array $by_id, array $context ) {
        $segments = explode( '.', $path );
        $explicit = 'trigger' === $segments[0];
        if ( $explicit ) {
            array_shift( $segments );
            $node     = GraphSchema::trigger( array_values( $by_id ) );
            $step     = self::trigger_step( array_values( $by_id ) );
            $inactive = $node ? self::inactive_step( $node ) : null;
            $facts    = $step instanceof Trigger ? $step->facts() : ( $inactive['facts'] ?? [] );
            // A fact learned from a nested body is keyed with dots (`customer.email`).
            if ( isset( $facts[ implode( '.', $segments ) ] ) ) {
                return null;
            }
            // A trigger that needs YayMatik Pro defines its facts there; the workflow already says it needs Pro.
            if ( $node && ProUsage::node( $node ) ) {
                return null;
            }
        }

        $tag     = '{{ ' . $path . ' }}';
        $unknown = [ 'invalid_config', Messages::get( 'unknownVariable', $tag ) ];

        if ( Scope::LOOP === $segments[0] ) {
            if ( null === $context['loop'] ) {
                return [ 'missing_data', Messages::get( 'loopOutside', $tag ) ];
            }
            $entity = DataRegistry::entities()[ (string) $context['loop']['item'] ] ?? null;
            $item   = 'item' === ( $segments[1] ?? '' ) && $entity && self::has_field( $entity, array_slice( $segments, 2 ) );
            return 'loop.index' === $path || $item ? null : $unknown;
        }
        if ( 'steps' === $segments[0] ) {
            if ( 3 !== count( $segments ) ) {
                return $unknown;
            }
            $node = $by_id[ $segments[1] ] ?? null;
            if ( ! $node ) {
                return [ 'invalid_config', Messages::get( 'stepGone', $tag ) ];
            }
            $step     = $node['data']['block'] ? StepRegistry::get( $node['data']['block'] ) : null;
            $inactive = $step ? null : self::inactive_step( $node );
            if ( $inactive && isset( $inactive['outputs'][ $segments[2] ] ) ) {
                return isset( $context['readable'][ $node['id'] ] ) ? null : [ 'missing_data', Messages::get( 'stepNotAbove', $tag, $inactive['label'] ) ];
            }
            if ( ! $step || ! isset( $step->outputs( $node['data']['config'] )[ $segments[2] ] ) ) {
                return $unknown;
            }
            return isset( $context['readable'][ $node['id'] ] ) ? null : [ 'missing_data', Messages::get( 'stepNotAbove', $tag, $step->label() ) ];
        }

        $item = DataRegistry::items()[ $segments[0] ] ?? null;
        if ( ! $item || ! self::has_field( $item, array_slice( $segments, 1 ) ) ) {
            return $unknown;
        }
        // `trigger.order.id` reads the trigger even inside a loop over orders.
        $here = null === $available || $explicit ? $available : array_merge( $available, $context['provided'] );
        return null === $here || in_array( $item->id(), $here, true ) ? null : [ 'missing_data', Messages::missing_data( $item->id(), $item->label() ) ];
    }

    /**
     * Whether a field path exists on an entity, following relations.
     *
     * @param DataItem $entity
     * @param string[] $segments
     */
    private static function has_field( DataItem $entity, array $segments ): bool {
        $field = $segments ? ( $entity->fields()[ $segments[0] ] ?? null ) : null;
        if ( ! $field ) {
            return false;
        }
        if ( 1 === count( $segments ) ) {
            return $field['merge_tag'];
        }
        /** @var Type $type */
        $type   = $field['value_type'];
        $target = $type->is( Type::ENTITY ) ? ( DataRegistry::entities()[ $type->entity_type() ] ?? null ) : null;
        return $target ? self::has_field( $target, array_slice( $segments, 1 ) ) : false;
    }

    /**
     * Ids of the steps above a step, from the trigger down.
     *
     * @param array  $graph
     * @param string $node_id
     * @return string[]
     */
    public static function steps_above( array $graph, string $node_id ): array {
        $parents = GraphSchema::parents( $graph['edges'] );
        return array_map( 'strval', array_reverse( array_keys( self::ancestors( $node_id, $parents ) ) ) );
    }

    /**
     * Ids of the steps above a step => true, walking up to the trigger.
     *
     * @param string $id
     * @param array  $parents Target id => source id.
     */
    private static function ancestors( string $id, array $parents ): array {
        $above = [];
        while ( isset( $parents[ $id ] ) && ! isset( $above[ $parents[ $id ] ] ) ) {
            $id           = $parents[ $id ];
            $above[ $id ] = true;
        }
        return $above;
    }

    /**
     * A settings error as an invalid_config issue, with the field, rule, case or path it is about.
     *
     * @param \WP_Error $error
     */
    private static function config_issue( \WP_Error $error ): array {
        $issue = self::issue( 'invalid_config', $error->get_error_message(), $error->get_error_data()['field'] ?? null );
        $data  = (array) $error->get_error_data();
        if ( is_array( $data['rule'] ?? null ) ) {
            $issue['rule'] = array_map( 'intval', $data['rule'] );
        }
        foreach ( [ 'case', 'path' ] as $key ) {
            if ( isset( $data[ $key ] ) ) {
                $issue[ $key ] = (int) $data[ $key ];
            }
        }
        return $issue;
    }

    private static function issue( string $code, string $message, ?string $field ): array {
        $issue = [
            'code'    => $code,
            'message' => $message,
        ];
        if ( null !== $field && '' !== $field ) {
            $issue['field'] = $field;
        }
        return $issue;
    }

    /**
     * Node ids reachable from the trigger.
     *
     * @param array $graph
     */
    private static function reachable( array $graph ): array {
        $trigger = GraphSchema::trigger( $graph['nodes'] );
        $queue   = $trigger ? [ $trigger['id'] ] : [];
        $seen    = [];
        while ( $queue ) {
            $id = array_shift( $queue );
            if ( isset( $seen[ $id ] ) ) {
                continue;
            }
            $seen[ $id ] = true;
            foreach ( $graph['edges'] as $edge ) {
                if ( $edge['source'] === $id ) {
                    $queue[] = $edge['target'];
                }
            }
        }
        return $seen;
    }

    private static function error( string $message ): \WP_Error {
        return new \WP_Error( 'yaymatik_invalid_workflow', $message, [ 'status' => 400 ] );
    }
}
