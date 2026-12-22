<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Runtime\CallResult;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Triggers\CalledBy;

defined( 'ABSPATH' ) || exit;

/** Starts a workflow that begins with "Called by workflow" and goes on; the called run's result never comes back. */
class CallWorkflow extends Action {

    public const ID = 'call_workflow';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Call workflow', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Start another workflow with inputs and go on without waiting for it.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'git-branch';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::text( 'workflow', __( 'Workflow', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name, e.g. "Call workflow"; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a workflow.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::input_values( 'inputs', __( 'Inputs', 'yaymatik-automation-for-woocommerce' ) )->variables(),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.workflow }}: the called workflow's id; keep {{ … }} as it is. */
        return __( 'Call workflow #{{ config.workflow }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param array $config
     */
    public function outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every step shares.
        return [
            'run_id' => [
                'label' => __( 'Called run', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::from_condition_type( DataItem::TYPE_NUMBER ),
            ],
        ];
    }

    /**
     * Each mapped value is a single line with its merge tags kept (the rendered text is cut by the called trigger); keys that can't be an input's are dropped.
     *
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config = parent::sanitize( $config );
        $values = [];
        foreach ( array_slice( $config['inputs'], 0, CalledBy::MAX_INPUTS, true ) as $key => $text ) {
            if ( is_string( $key ) && preg_match( '/^[a-z][a-z0-9_]*$/D', $key ) && is_scalar( $text ) ) {
                $values[ $key ] = Field::single_line( (string) $text );
            }
        }
        $config['inputs'] = $values;
        return $config;
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        $error = $this->field_error( $config );
        if ( $error ) {
            return $error;
        }
        return preg_match( '/^[1-9]\d*$/D', $config['workflow'] ) ? true : $this->invalid( __( 'Choose a workflow.', 'yaymatik-automation-for-woocommerce' ), 'workflow' );
    }

    /**
     * No run is started without a real call.
     *
     * @param array $config
     */
    public function sample_outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every step shares.
        return [ 'run_id' => 0 ];
    }

    /**
     * In a test: what a live call would say about the called workflow and these inputs, without starting it.
     *
     * @param Scope $scope
     * @param array $config
     */
    protected function precheck( Scope $scope, array $config ): ?StepResult {
        $dispatcher = $this->dispatcher();
        if ( ! $dispatcher ) {
            return self::no_dispatcher();
        }
        $refused = $dispatcher->call_check( (int) $config['workflow'], self::given( $scope, $config ) );
        return $refused ? self::result( $refused ) : null;
    }

    /**
     * Not through precheck(): a reopened Call looks for the child it started before every other check.
     *
     * @param Scope $scope
     * @param array $config
     */
    public function run( Scope $scope, array $config ): StepResult {
        $dispatcher = $this->dispatcher();
        if ( ! $dispatcher ) {
            return self::no_dispatcher();
        }
        return self::result( $dispatcher->call( (int) $config['workflow'], self::given( $scope, $config ), (int) $scope->get( 'run.id' ), $scope->step_key(), null !== $scope->reopened(), self::about( $scope ) ) );
    }

    /**
     * Who the call is for, as index keys: the innermost loop item that is a person (a loop over an order's products
     * inside a loop over orders gives the order), else the caller's trigger refs.
     *
     * @param Scope $scope
     * @return string[]
     */
    private static function about( Scope $scope ): array {
        foreach ( array_reverse( $scope->loop_items() ) as $item ) {
            $key = RunStore::person_key( $item );
            if ( null !== $key ) {
                return [ $key ];
            }
        }
        $refs = array_filter( $scope->trigger_data(), fn( $value ) => $value instanceof Ref );
        return array_values( array_unique( array_filter( array_map( [ RunStore::class, 'person_key' ], $refs ) ) ) );
    }

    private static function no_dispatcher(): StepResult {
        return StepResult::skipped( __( 'Workflows can’t be started right now.', 'yaymatik-automation-for-woocommerce' ) );
    }

    /**
     * Each input as the called trigger reads it: the rendered text, and the raw value of a sole merge tag.
     *
     * @param Scope $scope
     * @param array $config
     */
    private static function given( Scope $scope, array $config ): array {
        $given = [];
        foreach ( $config['inputs'] as $key => $template ) {
            $tag = Template::sole_tag( $template );
            // A number or yes/no reads the raw value; a tag with a filter is text, as filters give text.
            $raw           = $tag && ! $tag['filters'] ? $scope->get( $tag['path'] ) : null;
            $given[ $key ] = [
                'text'  => self::render( $template, $scope ),
                'value' => is_scalar( $raw ) ? $raw : null,
            ];
        }
        return $given;
    }

    private static function result( CallResult $result ): StepResult {
        if ( $result->run_id() ) {
            return StepResult::ok( [ 'run_id' => $result->run_id() ] );
        }
        return $result->is_failed() ? StepResult::failed( $result->reason() ) : StepResult::skipped( $result->reason() );
    }

    protected function dispatcher(): ?Dispatcher {
        return Runtime::dispatcher();
    }
}
