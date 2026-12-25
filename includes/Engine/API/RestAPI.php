<?php
namespace YayMatik\Engine\API;

use YayMatik\Engine\BEPages\AdminPage;
use YayMatik\Utils\SingletonTrait;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Core\Email\EmailPreview;
use YayMatik\Workflow\Core\Email\TestRecipient;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Runtime\DbRunRepository;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Runtime\RefusedStarts;
use YayMatik\Workflow\Core\Runtime\RunPresenter;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Runtime\StaleTest;
use YayMatik\Workflow\Core\Runtime\TestSubject;
use YayMatik\Workflow\Core\Runtime\VersionGraphSource;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Core\Templates\SimilarWorkflows;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Triggers\Manual;
use YayMatik\Workflow\Extension\Register\ExtensionAction;
use YayMatik\Workflow\Extension\Run\Handovers;

defined( 'ABSPATH' ) || exit;

/** REST routes under yaymatik/v1 */
class RestAPI {

    use SingletonTrait;

    public const REST_NAMESPACE = 'yaymatik/v1';

    protected function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes() {
        register_rest_route(
            self::REST_NAMESPACE,
            '/health',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_health' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'list_workflows' ],
                    'permission_callback' => [ $this, 'can_manage' ],
                ],
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [ $this, 'create_workflow' ],
                    'permission_callback' => [ $this, 'can_manage' ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'get_workflow' ],
                    'permission_callback' => [ $this, 'can_manage' ],
                ],
                [
                    'methods'             => \WP_REST_Server::EDITABLE,
                    'callback'            => [ $this, 'update_workflow' ],
                    'permission_callback' => [ $this, 'can_manage' ],
                ],
                [
                    'methods'             => \WP_REST_Server::DELETABLE,
                    'callback'            => [ $this, 'delete_workflow' ],
                    'permission_callback' => [ $this, 'can_manage' ],
                ],
            ]
        );

        foreach ( [ 'activate', 'deactivate', 'apply' ] as $action ) {
            register_rest_route(
                self::REST_NAMESPACE,
                '/workflows/(?P<id>\d+)/' . $action,
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [ $this, $action . '_workflow' ],
                    'permission_callback' => [ $this, 'can_manage' ],
                ]
            );
        }

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/upgrade',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'upgrade_to_workflow' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/handover',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'hand_over' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/draft',
            [
                'methods'             => \WP_REST_Server::DELETABLE,
                'callback'            => [ $this, 'discard_draft' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/similar',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'similar_workflows' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/versions',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_versions' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args'                => [
                    'page' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/runs',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_runs' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args'                => [
                    // Comma-separated, e.g. `waiting,failed`; empty = all.
                    'status' => [
                        'type'              => 'string',
                        'default'           => '',
                        'validate_callback' => fn( $value ) => ! array_diff( self::statuses( (string) $value ), RunStore::STATUSES ),
                    ],
                    'page'   => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                    ],
                    // Empty = live and test runs.
                    'mode'   => [
                        'type'    => 'string',
                        'enum'    => [ '', RunStore::MODE_LIVE, RunStore::MODE_TEST ],
                        'default' => '',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/run-now',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'run_now' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/test-run',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'test_run' ],
                'permission_callback' => [ $this, 'can_test' ],
                'args'                => [
                    // The picked order or user id; 0 when the trigger picks nothing. Not `id`: a body `id` would replace the workflow's.
                    'subject' => [
                        'type'    => 'integer',
                        'minimum' => 0,
                        'default' => 0,
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/test-subject',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'test_subject' ],
                'permission_callback' => [ $this, 'can_test' ],
                'args'                => [
                    // 0: the latest order.
                    'subject' => [
                        'type'    => 'integer',
                        'minimum' => 0,
                        'default' => 0,
                    ],
                ],
            ]
        );

        // Body: { nodeId, config, graph? } — the editor's unsaved step and graph; graph defaults to the
        // workflow's draft, else its live graph.
        foreach ( [
            'preview'   => 'preview_email',
            'send-test' => 'send_test_email',
        ] as $route => $callback ) {
            register_rest_route(
                self::REST_NAMESPACE,
                '/workflows/(?P<id>\d+)/' . $route,
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [ $this, $callback ],
                    'permission_callback' => [ $this, 'can_email' ],
                ]
            );
        }

        // Body: { email } — where this user's test emails go.
        register_rest_route(
            self::REST_NAMESPACE,
            '/test-email',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'save_test_email' ],
                'permission_callback' => [ $this, 'can_email' ],
            ]
        );

        // Body: { nodeId, config, graph? } — as for preview: the URL of the step's iframe editor.
        register_rest_route(
            self::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/editor',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'open_editor' ],
                'permission_callback' => [ $this, 'can_email' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/runs/(?P<id>\d+)',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_run' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/runs/(?P<id>\d+)/replay',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'replay_run' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/runs/(?P<id>\d+)/items',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'get_run_items' ],
                'permission_callback' => [ $this, 'can_manage' ],
                'args'                => [
                    'row'  => [
                        'type'     => 'integer',
                        'required' => true,
                    ],
                    'page' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'default' => 1,
                    ],
                ],
            ]
        );
    }

    public function can_manage() {
        return current_user_can( AdminPage::CAPABILITY );
    }

    /** Previews read store orders; a test email goes out from the store. */
    public function can_email() {
        return current_user_can( 'manage_woocommerce' );
    }

    /** A test run reads store orders and composes customer email, as a preview does. */
    public function can_test() {
        return $this->can_manage() && $this->can_email();
    }

    /**
     * Starts a live run of a Manual workflow, queued like any run; answers with the run as `get_run()` does.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function run_now( \WP_REST_Request $request ) {
        $workflow = WorkflowStore::find( (int) $request['id'] );
        if ( ! $workflow ) {
            return $this->not_found();
        }
        $trigger    = StepRegistry::get( Manual::ID );
        $dispatcher = Runtime::dispatcher();
        $refusal    = (string) self::run_now_refusal( $workflow );
        if ( '' === $refusal && ( ! $trigger instanceof Trigger || ! $dispatcher ) ) {
            $refusal = __( 'The workflow engine is not running.', 'yaymatik-automation-for-woocommerce' );
        }
        $run_id = '' === $refusal ? $dispatcher->start( $workflow, $trigger, Manual::event(), $refusal ) : 0;
        if ( ! $run_id ) {
            return new \WP_Error( 'yaymatik_run_refused', '' !== $refusal ? $refusal : __( 'The run could not be started.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
        }
        $run = RunStore::find( $run_id );
        return $run ? rest_ensure_response( self::run_detail( $run ) ) : new \WP_Error( 'yaymatik_not_found', __( 'Run not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }

    /**
     * Why Run now can't start this workflow; null when it can.
     *
     * @param array $workflow
     */
    public static function run_now_refusal( array $workflow ): ?string {
        if ( Manual::ID !== ( GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] )['data']['block'] ?? '' ) ) {
            return __( 'Only a workflow that starts with Manual can run now.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 'active' !== $workflow['status'] ) {
            return __( 'Turn the workflow on to run it.', 'yaymatik-automation-for-woocommerce' );
        }
        return ProUsage::of( $workflow['graph'] ) ? __( 'This workflow needs YayMatik Pro.', 'yaymatik-automation-for-woocommerce' ) : null;
    }

    /**
     * Runs the latest saved version in this request, with no effects: `{ run, matched }`, `run` as `get_run()` gives it.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function test_run( \WP_REST_Request $request ) {
        $workflow = WorkflowStore::find( (int) $request['id'] );
        if ( ! $workflow ) {
            return $this->not_found();
        }
        $errors = Validator::errors( [ 'graph' => $workflow['draft'] ?? $workflow['graph'] ] + $workflow );
        if ( $errors ) {
            return Validator::issues_error( $errors, 'test' );
        }
        $dispatcher = Runtime::dispatcher();
        $worker     = Runtime::worker();
        if ( ! $dispatcher || ! $worker ) {
            return new \WP_Error( 'yaymatik_engine_off', __( 'The workflow engine is not running.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 503 ] );
        }
        $refusal = '';
        $matched = true;
        $run_id  = $dispatcher->start_test( $workflow, (int) $request->get_param( 'subject' ), $refusal, $matched );
        if ( ! $run_id ) {
            return new \WP_Error( 'yaymatik_test_refused', $refusal, [ 'status' => 409 ] );
        }
        $worker->run( $run_id );
        $run = RunStore::find( $run_id );
        if ( ! $run ) {
            return new \WP_Error( 'yaymatik_not_found', __( 'Run not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        return rest_ensure_response(
            [
                'run'     => self::run_detail( $run ),
                'matched' => $matched,
            ]
        );
    }

    /**
     * What a test run would start on: `{ pick, subject, line }`; `line` null when there is no such order or customer.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function test_subject( \WP_REST_Request $request ) {
        $workflow = WorkflowStore::find( (int) $request['id'] );
        if ( ! $workflow ) {
            return $this->not_found();
        }
        $graph   = $workflow['draft'] ?? $workflow['graph'];
        $trigger = StepRegistry::get( (string) ( GraphSchema::trigger( $graph['nodes'] ?? [] )['data']['block'] ?? '' ) );
        $pick    = $trigger instanceof Trigger ? $trigger->test_pick() : null;
        $id      = (int) $request['subject'];
        if ( 'order' === $pick && ! $id ) {
            $id = TestSubject::latest_order();
        }
        return rest_ensure_response(
            [
                'pick'    => $pick,
                'subject' => $id,
                'line'    => in_array( $pick, [ 'order', 'customer' ], true ) ? TestSubject::line( $pick, $id ) : null,
            ]
        );
    }

    /**
     * The email a step would send, rendered with a recent order or sample data.
     *
     * @param \WP_REST_Request $request
     */
    public function preview_email( \WP_REST_Request $request ) {
        $input = $this->email_input( $request );
        if ( is_wp_error( $input ) ) {
            return $input;
        }
        // An iframe editor's unsaved design (postMessage `preview`): rendered, never stored.
        $design = ( (array) $request->get_json_params() )['design'] ?? null;
        if ( null !== $design && ( ! is_array( $design ) || ! is_string( $design['html'] ?? null ) || ! is_string( $design['subject'] ?? '' ) ) ) {
            return new \WP_Error( 'yaymatik_invalid_design', __( 'The editor sent a design that can’t be previewed.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $design = null === $design ? null : [
            'subject' => (string) ( $design['subject'] ?? '' ),
            'html'    => $design['html'],
        ];
        list( $graph, $node_id, $config, $transactional ) = $input;
        return rest_ensure_response( EmailPreview::render( $graph, $node_id, $config, null, $design, $transactional ) );
    }

    /**
     * Sends that email to the user's test address, subject prefixed "[Test]".
     *
     * @param \WP_REST_Request $request
     */
    public function send_test_email( \WP_REST_Request $request ) {
        $input = $this->email_input( $request );
        if ( is_wp_error( $input ) ) {
            return $input;
        }
        list( $graph, $node_id, $config, $transactional ) = $input;
        return rest_ensure_response( EmailPreview::send_test( $graph, $node_id, $config, TestRecipient::of( get_current_user_id() ), null, $transactional ) );
    }

    /**
     * `{ testEmail }` once saved.
     *
     * @param \WP_REST_Request $request
     */
    public function save_test_email( \WP_REST_Request $request ) {
        $email = TestRecipient::save( get_current_user_id(), $request->get_param( 'email' ) );
        return is_wp_error( $email ) ? $email : rest_ensure_response( [ 'testEmail' => $email ] );
    }

    /**
     * Another plugin's editor for a step: `{ url, sample: { orderId, userId } }`.
     *
     * @param \WP_REST_Request $request
     */
    public function open_editor( \WP_REST_Request $request ) {
        $input = $this->email_input( $request );
        if ( is_wp_error( $input ) ) {
            return $input;
        }
        list( $graph, $node_id, $config ) = $input;
        $node                             = is_array( $graph['nodes'] ?? null ) ? ( GraphSchema::by_id( array_filter( $graph['nodes'], 'is_array' ) )[ $node_id ] ?? null ) : null;
        $step                             = is_string( $node['data']['block'] ?? null ) ? StepRegistry::get( $node['data']['block'] ) : null;
        $field                            = $step instanceof ExtensionAction ? ( $step->client_meta()['editor']['field'] ?? '' ) : '';
        if ( '' === $field ) {
            return new \WP_Error( 'yaymatik_no_editor', __( 'This step has no editor.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        // As Preview and a run read it: only the step's fields, cleaned.
        $config = $step->sanitize( is_array( $config ) ? $config : [] );
        $url    = $step->editor_url(
            [
                'value'       => is_scalar( $config[ $field ] ?? null ) ? (string) $config[ $field ] : '',
                'workflow_id' => (int) $request['id'],
                'node_id'     => $node_id,
                'step'        => $step->id(),
                'config'      => $config,
                'variables'   => array_column( Validator::variables( $graph, $node_id ), 'key' ),
            ]
        );
        if ( is_wp_error( $url ) ) {
            return $url;
        }
        return rest_ensure_response(
            [
                'url'    => $url,
                'sample' => EmailPreview::sample_ids( $graph ),
            ]
        );
    }

    /**
     * [ graph, nodeId, config, the workflow's stored Transactional emails only ] from a preview / send-test request.
     *
     * @param \WP_REST_Request $request
     * @return array|\WP_Error
     */
    private function email_input( \WP_REST_Request $request ) {
        $workflow = WorkflowStore::find( (int) $request['id'] );
        if ( ! $workflow ) {
            return $this->not_found();
        }
        $body    = (array) $request->get_json_params();
        $node_id = is_string( $body['nodeId'] ?? null ) ? $body['nodeId'] : '';
        if ( '' === $node_id ) {
            return new \WP_Error( 'yaymatik_no_node', __( 'Choose an email step to preview.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $graph = $body['graph'] ?? ( $workflow['draft'] ?? $workflow['graph'] );
        return [ $graph, $node_id, $body['config'] ?? [], $workflow['settings']['transactional'] ];
    }

    public function get_health() {
        return rest_ensure_response(
            [
                'ok'      => true,
                'version' => YAYMATIK_VERSION,
            ]
        );
    }

    /** Every workflow with its issues and run stats. */
    public function list_workflows() {
        $workflows = WorkflowStore::all();
        $stats     = RunStore::stats( array_column( $workflows, 'id' ) );
        $by_id     = array_column( $workflows, null, 'id' );
        $find      = fn( int $id ) => $by_id[ $id ] ?? null;
        return rest_ensure_response(
            array_map(
                fn( array $workflow ) => self::for_client( $workflow ) + [
                    'issues'    => Validator::list_issues( $workflow ),
                    'warnings'  => Validator::list_warnings( $workflow, $find ),
                    'handovers' => Handovers::of_workflow( $workflow ),
                ] + RunPresenter::stats( $stats[ (int) $workflow['id'] ] ?? null, IntervalJob::skips( $workflow ), RefusedStarts::of( $workflow ) ),
                $workflows
            )
        );
    }

    /**
     * One workflow with the issues of its live graph and draft, and its run stats.
     *
     * @param \WP_REST_Request $request
     */
    public function get_workflow( \WP_REST_Request $request ) {
        $workflow = WorkflowStore::find( (int) $request['id'] );
        return $workflow ? self::for_client( $workflow ) + [
            'issues'    => Validator::list_issues( $workflow ),
            'warnings'  => Validator::list_warnings( $workflow, [ WorkflowStore::class, 'find' ] ),
            'handovers' => Handovers::of_workflow( $workflow ),
        ] + self::stats( $workflow ) : $this->not_found();
    }

    /**
     * Always inactive; issues are allowed.
     *
     * @param \WP_REST_Request $request
     */
    public function create_workflow( \WP_REST_Request $request ) {
        $workflow = Validator::prepare_new( $request->get_json_params() );
        if ( is_wp_error( $workflow ) ) {
            return $workflow;
        }
        $created = WorkflowStore::create( $workflow['name'], $workflow['graph'], false, $workflow['template'] );
        if ( is_wp_error( $created ) ) {
            return $created;
        }
        return new \WP_REST_Response( self::with_issues( $created ), 201 );
    }

    /**
     * `{ name?, graph?, settings? }`, issues allowed; `settings` applies at once, like a rename.
     *
     * @param \WP_REST_Request $request
     */
    public function update_workflow( \WP_REST_Request $request ) {
        // Saved nodes, so a step of a plugin that's off is kept; the lock section below reads the workflow again.
        $saved   = WorkflowStore::find( (int) $request['id'] );
        $stored  = $saved ? array_merge( $saved['graph']['nodes'] ?? [], $saved['draft']['nodes'] ?? [] ) : [];
        $changes = Validator::prepare_changes( $request->get_json_params(), $stored );
        if ( is_wp_error( $changes ) ) {
            return $changes;
        }

        $updated = $this->with_workflow(
            (int) $request['id'],
            function ( int $id, array $current ) use ( $changes ) {
                if ( ! empty( $changes['transactional'] ) ) {
                    foreach ( [ $changes['graph'] ?? null, $current['graph'], $current['draft'] ] as $graph ) {
                        if ( $graph && Validator::has_cart_trigger( $graph ) ) {
                            return new \WP_Error(
                                'yaymatik_transactional_cart',
                                Messages::get( 'transactionalCart' ),
                                [
                                    'status' => 400,
                                    'field'  => 'settings.transactional',
                                ]
                            );
                        }
                    }
                }
                // No-op changes aren't written, so they don't move "Last updated" or the draft time.
                $name       = isset( $changes['name'] ) && $changes['name'] !== $current['name'] ? $changes['name'] : null;
                $live_graph = null;
                if ( isset( $changes['graph'] ) ) {
                    $graph   = $changes['graph'];
                    $editing = $current['draft'] ?? $current['graph'];
                    $saved   = true;
                    // Moving steps isn't an edit: it makes no draft and no version.
                    if ( GraphSchema::same( $graph, $editing ) ) {
                        if ( GraphSchema::layout( $graph ) !== GraphSchema::layout( $editing ) ) {
                            $saved = WorkflowStore::save_layout( $id, $graph );
                        }
                    } elseif ( $current['everActivated'] ) {
                        // Once turned on, the saved content only changes through Apply: edits go to the draft.
                        // A draft edited back to the live logic is cleared, and its positions go to the live graph.
                        $saved = GraphSchema::same( $graph, $current['graph'] )
                            ? WorkflowStore::revert_draft( $id, $graph )
                            : WorkflowStore::save_draft( $id, $graph );
                    } else {
                        $live_graph = $graph;
                    }
                    if ( is_wp_error( $saved ) ) {
                        return $saved;
                    }
                }
                if ( null !== $name || null !== $live_graph ) {
                    $saved = WorkflowStore::update_live( $id, $name, $live_graph );
                    if ( is_wp_error( $saved ) ) {
                        return $saved;
                    }
                }
                if ( isset( $changes['runLimit'] ) && $changes['runLimit'] !== $current['settings']['runLimit'] ) {
                    $saved = WorkflowStore::save_run_limit( $id, $changes['runLimit'] );
                    if ( is_wp_error( $saved ) ) {
                        return $saved;
                    }
                }
                if ( isset( $changes['transactional'] ) && $changes['transactional'] !== $current['settings']['transactional'] ) {
                    return WorkflowStore::save_transactional( $id, $changes['transactional'] );
                }
                return true;
            }
        );
        return self::with_issues( $updated );
    }

    /**
     * Turns the saved graph on when it and the draft have no issues; the draft is kept.
     *
     * @param \WP_REST_Request $request
     */
    public function activate_workflow( \WP_REST_Request $request ) {
        $hand_over = $request['handOver'] ?? [];
        $give_back = $request['giveBack'] ?? [];
        foreach ( [ $hand_over, $give_back ] as $list ) {
            if ( ! is_array( $list ) || count( array_filter( $list, 'is_string' ) ) !== count( $list ) ) {
                return new \WP_Error( 'yaymatik_invalid', __( 'Send `handOver` and `giveBack` as lists of feature ids.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
            }
        }
        return self::with_issues(
            $this->with_workflow(
                (int) $request['id'],
                function ( int $id, array $current ) use ( $hand_over, $give_back ) {
                    if ( 'active' === $current['status'] ) {
                        return true;
                    }
                    $errors = Validator::errors( $current );
                    // A broken draft shouldn't sit behind a running workflow.
                    if ( ! $errors && null !== $current['draft'] ) {
                        $errors = Validator::errors(
                            [
                                'name'     => $current['name'],
                                'graph'    => $current['draft'],
                                'status'   => $current['status'],
                                'settings' => $current['settings'],
                            ]
                        );
                    }
                    if ( $errors ) {
                        return Validator::issues_error( $errors, 'activate' );
                    }
                    // Only what the live graph sends: a stale choice from the dialog is dropped, not refused.
                    return WorkflowStore::activate( $id, Handovers::held_after( $current['settings']['replaces'], Handovers::overlaps( $current['graph'] ), $hand_over, $give_back ) );
                }
            )
        );
    }

    /**
     * Always allowed, even with issues; the draft stays. Waiting runs are cancelled (`cancelledRuns`).
     *
     * @param \WP_REST_Request $request
     */
    public function deactivate_workflow( \WP_REST_Request $request ) {
        $cancelled = 0;
        $workflow  = $this->with_workflow(
            (int) $request['id'],
            function ( int $id, array $current ) use ( &$cancelled ) {
                if ( 'active' !== $current['status'] ) {
                    return true;
                }
                $done = WorkflowStore::deactivate( $id );
                if ( true === $done ) {
                    $cancelled = Cancellation::waiting( $id, Cancellation::turned_off() );
                }
                return $done;
            }
        );
        return self::with_cancelled( self::with_issues( $workflow ), $cancelled );
    }

    /**
     * The draft replaces the saved graph when it has no issues; waiting runs are cancelled (`cancelledRuns`).
     *
     * @param \WP_REST_Request $request
     */
    public function apply_workflow( \WP_REST_Request $request ) {
        $cancelled = 0;
        $workflow  = $this->with_workflow(
            (int) $request['id'],
            function ( int $id, array $current ) use ( &$cancelled ) {
                if ( null === $current['draft'] ) {
                    return new \WP_Error( 'yaymatik_no_draft', __( 'There are no draft changes to update.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
                }
                $errors = Validator::errors(
                    [
                        'name'       => $current['name'],
                        'graph'      => $current['draft'],
                        'live_graph' => $current['graph'],
                        'settings'   => $current['settings'],
                    ]
                );
                if ( $errors ) {
                    return Validator::issues_error( $errors, 'apply' );
                }
                $done = WorkflowStore::apply_draft( $id, $current['draft'] );
                if ( true === $done ) {
                    $cancelled = Cancellation::waiting( $id, Cancellation::updated() );
                }
                return $done;
            }
        );
        return self::with_cancelled( self::with_issues( $workflow ), $cancelled );
    }

    /**
     * `{ feature }`: a new inactive workflow copied from a plugin feature's settings (its `draft`); 201 with the workflow.
     *
     * @param \WP_REST_Request $request
     */
    public function upgrade_to_workflow( \WP_REST_Request $request ) {
        $key   = $request['feature'];
        $graph = is_string( $key ) ? Handovers::draft( $key ) : 'unknown';
        if ( 'unknown' === $graph ) {
            return new \WP_Error( 'yaymatik_unknown_feature', __( 'That plugin feature can’t be moved to a workflow. Is the plugin active?', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        if ( is_string( $graph ) ) {
            return new \WP_Error( 'yaymatik_draft_failed', __( 'The plugin couldn’t build the workflow. Details are in Settings › Health check.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
        }
        $workflow = Validator::prepare_new(
            [
                'name'  => Handovers::features()[ $key ]['label'],
                'graph' => $graph,
            ]
        );
        $created  = is_wp_error( $workflow ) ? $workflow : WorkflowStore::create( $workflow['name'], $workflow['graph'] );
        return is_wp_error( $created ) ? $created : new \WP_REST_Response( self::with_issues( $created ), 201 );
    }

    /**
     * `{ feature, handOver }`: the workflow sends a plugin feature in the plugin's place, or gives it back. Handing over needs the live graph to send it.
     *
     * @param \WP_REST_Request $request
     */
    public function hand_over( \WP_REST_Request $request ) {
        $feature = $request['feature'];
        $on      = $request['handOver'];
        if ( ! is_string( $feature ) || ! is_bool( $on ) ) {
            return new \WP_Error( 'yaymatik_invalid', __( 'Send `feature` as text and `handOver` as true or false.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        return self::with_issues(
            $this->with_workflow(
                (int) $request['id'],
                function ( int $id, array $current ) use ( $feature, $on ) {
                    $replaces = $current['settings']['replaces'];
                    $held     = in_array( $feature, $replaces, true );
                    if ( $held === $on ) {
                        return true;
                    }
                    if ( $on && ! in_array( $feature, Handovers::overlaps( $current['graph'] ), true ) ) {
                        return new \WP_Error( 'yaymatik_no_overlap', __( 'This workflow doesn’t send what that plugin sends, so it can’t take it over.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 409 ] );
                    }
                    return WorkflowStore::save_replaces( $id, $on ? array_merge( $replaces, [ $feature ] ) : array_diff( $replaces, [ $feature ] ) );
                }
            )
        );
    }

    /**
     * Drops unapplied changes; the live graph is untouched.
     *
     * @param \WP_REST_Request $request
     */
    public function discard_draft( \WP_REST_Request $request ) {
        return self::with_issues(
            $this->with_workflow(
                (int) $request['id'],
                fn( int $id ) => WorkflowStore::save_draft( $id, null )
            )
        );
    }

    /**
     * Active workflows doing the same job, `[ { id, name } ]`: the Activate dialog's notice.
     *
     * @param \WP_REST_Request $request
     */
    public function similar_workflows( \WP_REST_Request $request ) {
        $workflow = WorkflowStore::find( (int) $request['id'] );
        return $workflow ? rest_ensure_response( SimilarWorkflows::of( $workflow ) ) : $this->not_found();
    }

    /**
     * One page of versions, newest first: `{ items, hasMore }`.
     *
     * @param \WP_REST_Request $request
     */
    public function list_versions( \WP_REST_Request $request ) {
        $id = (int) $request['id'];
        if ( ! WorkflowStore::find( $id ) ) {
            return $this->not_found();
        }
        return rest_ensure_response( WorkflowStore::versions( $id, (int) $request['page'] ) );
    }

    /**
     * One page of a workflow's runs, newest first: `{ items, total, perPage }` (`RunPresenter::item()`).
     *
     * @param \WP_REST_Request $request
     */
    public function list_runs( \WP_REST_Request $request ) {
        $id = (int) $request['id'];
        if ( ! WorkflowStore::find( $id ) ) {
            return $this->not_found();
        }
        $filter = [
            'workflow_id' => $id,
            'status'      => self::statuses( (string) $request['status'] ),
            'mode'        => (string) $request['mode'],
        ];
        $rows   = RunStore::list( $filter + [ 'page' => (int) $request['page'] ] );
        $closed = array_map( fn( array $run ) => StaleTest::close( new DbRunRepository(), $run, time() ), $rows );
        // A run that ended here may have left the status filter: read the page again.
        $rows  = $closed === $rows ? $rows : RunStore::list( $filter + [ 'page' => (int) $request['page'] ] );
        $steps = RunStepStore::counts( array_column( $rows, 'id' ) );
        return rest_ensure_response(
            [
                'items'   => array_map( fn( array $run ) => RunPresenter::item( $run, $steps[ $run['id'] ] ?? 0 ), $rows ),
                'total'   => RunStore::count( $filter ),
                'perPage' => RunStore::PER_PAGE,
            ]
        );
    }

    /**
     * `waiting, failed` → [ 'waiting', 'failed' ]; '' → [].
     *
     * @param string $statuses
     * @return string[]
     */
    private static function statuses( string $statuses ): array {
        return array_values( array_filter( array_map( 'trim', explode( ',', $statuses ) ), 'strlen' ) );
    }

    /**
     * One run with its step rows (`RunPresenter::detail()`).
     *
     * @param \WP_REST_Request $request
     */
    public function get_run( \WP_REST_Request $request ) {
        $run = RunStore::find( (int) $request['id'] );
        if ( ! $run ) {
            return new \WP_Error( 'yaymatik_not_found', __( 'Run not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        return rest_ensure_response( self::run_detail( StaleTest::close( new DbRunRepository(), $run, time() ) ) );
    }

    /**
     * Runs a failed run again from the step that failed; answers with the run as `get_run()` does.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function replay_run( \WP_REST_Request $request ) {
        $run    = RunStore::find( (int) $request['id'] );
        $replay = Runtime::replay();
        if ( ! $run ) {
            return new \WP_Error( 'yaymatik_not_found', __( 'Run not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        $reason = $replay ? $replay->run( $run ) : __( 'The workflow engine is not running.', 'yaymatik-automation-for-woocommerce' );
        if ( null !== $reason ) {
            return new \WP_Error( 'yaymatik_replay_refused', $reason, [ 'status' => 409 ] );
        }
        return rest_ensure_response( self::run_detail( RunStore::find( (int) $run['id'] ) ?? $run ) );
    }

    /**
     * A run for the app, with whether it can be run again.
     *
     * @param array $run
     */
    private static function run_detail( array $run ): array {
        $graph = ( new VersionGraphSource() )->graph( (int) $run['version_id'] );
        // Without the graph no row is known as a loop, so loop items are listed among the other rows.
        $steps   = $graph ? RunStepStore::top_level( (int) $run['id'] ) : RunStepStore::for_run( (int) $run['id'] );
        $replay  = Runtime::replay();
        $blocked = null;
        if ( RunStore::STATUS_FAILED === $run['status'] ) {
            $blocked = $replay ? $replay->blocked( $run, $graph ) : __( 'The workflow engine is not running.', 'yaymatik-automation-for-woocommerce' );
        }
        return RunPresenter::detail( $run, $steps, $graph, self::item_pages( (int) $run['id'] ) ) + [
            'canReplay'     => RunStore::STATUS_FAILED === $run['status'] && ! $blocked,
            'replayBlocked' => $blocked,
        ];
    }

    /**
     * One page of the items of a loop's row in a run (`RunPresenter::items()`).
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function get_run_items( \WP_REST_Request $request ) {
        $run = RunStore::find( (int) $request['id'] );
        $row = $run ? RunStepStore::row( (int) $run['id'], (int) $request['row'] ) : null;
        if ( ! $run || ! $row ) {
            return new \WP_Error( 'yaymatik_not_found', __( 'Run not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        $graph = ( new VersionGraphSource() )->graph( (int) $run['version_id'] );
        return rest_ensure_response( RunPresenter::items( $run, $row, $graph, self::item_pages( (int) $run['id'] ), (int) $request['page'] ) );
    }

    /**
     * Reads a page of a loop's items of one run.
     *
     * @param int $run_id
     */
    private static function item_pages( int $run_id ): callable {
        return fn( array $body, string $prefix, int $page ) => RunStepStore::item_page( $run_id, $body, $prefix, $page, RunPresenter::ITEMS_PER_PAGE );
    }

    /**
     * Runs `$change( $id, $current )` under a per-workflow lock, then returns the workflow as stored.
     *
     * @param int      $id
     * @param callable $change Returns true, a WP_Error, or a WP_REST_Response to send as is.
     * @return array|\WP_Error|\WP_REST_Response
     */
    private function with_workflow( int $id, callable $change ) {
        return WorkflowStore::locked(
            $id,
            function () use ( $id, $change ) {
                // Read inside the lock, so the change sees what the previous request wrote.
                $current = WorkflowStore::find( $id );
                if ( ! $current ) {
                    return $this->not_found();
                }
                $result = $change( $id, $current );
                if ( is_wp_error( $result ) || $result instanceof \WP_REST_Response ) {
                    return $result;
                }
                return WorkflowStore::find( $id ) ?? $this->not_found();
            }
        );
    }

    /**
     * Permanent delete of an inactive workflow.
     *
     * @param \WP_REST_Request $request
     */
    public function delete_workflow( \WP_REST_Request $request ) {
        return $this->with_workflow(
            (int) $request['id'],
            function ( int $id, array $current ) {
                // A running automation can't disappear by accident.
                if ( 'active' === $current['status'] ) {
                    return new \WP_Error(
                        'yaymatik_delete_active',
                        Messages::get( 'deleteActive' ),
                        [ 'status' => 409 ]
                    );
                }
                if ( is_wp_error( WorkflowStore::delete( $id ) ) ) {
                    return new \WP_Error( 'yaymatik_delete_failed', __( 'Couldn’t delete the workflow. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
                }
                return rest_ensure_response( [ 'deleted' => true ] );
            }
        );
    }

    /**
     * Adds `issues` and `warnings`, each `{ live, draft }`, and the run stats to a workflow; anything else passes through.
     *
     * @param array|\WP_Error|\WP_REST_Response $workflow
     * @return array|\WP_Error|\WP_REST_Response
     */
    private static function with_issues( $workflow ) {
        return is_array( $workflow ) ? self::for_client( $workflow ) + [
            'issues'    => Validator::issues( $workflow ),
            'warnings'  => Validator::list_warnings( $workflow, [ WorkflowStore::class, 'find' ] ),
            'handovers' => Handovers::of_workflow( $workflow ),
        ] + self::stats( $workflow ) : $workflow;
    }

    /**
     * The workflow with its live graph and draft as `GraphSchema::for_client()` gives them.
     *
     * @param array $workflow
     */
    private static function for_client( array $workflow ): array {
        foreach ( [ 'graph', 'draft' ] as $key ) {
            if ( is_array( $workflow[ $key ] ?? null ) ) {
                $workflow[ $key ] = GraphSchema::for_client( $workflow[ $key ] );
            }
        }
        return $workflow;
    }

    /**
     * Every workflow response carries them, so a saved response can replace the cached workflow.
     *
     * @param array $workflow
     */
    private static function stats( array $workflow ): array {
        $id = (int) $workflow['id'];
        return RunPresenter::stats( RunStore::stats( [ $id ] )[ $id ] ?? null, IntervalJob::skips( $workflow ), RefusedStarts::of( $workflow ) );
    }

    /**
     * Adds `cancelledRuns` to a workflow; anything else passes through.
     *
     * @param array|\WP_Error|\WP_REST_Response $workflow
     * @param int                               $cancelled
     * @return array|\WP_Error|\WP_REST_Response
     */
    private static function with_cancelled( $workflow, int $cancelled ) {
        return is_array( $workflow ) ? $workflow + [ 'cancelledRuns' => $cancelled ] : $workflow;
    }

    private function not_found(): \WP_Error {
        return new \WP_Error( 'yaymatik_not_found', __( 'Workflow not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }
}
