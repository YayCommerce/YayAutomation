<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Runtime\PersonSubjects;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** Ends the customer's waiting runs in the chosen workflows, e.g. a follow-up once they have ordered again. */
class StopWaitingRuns extends Action {

    public const ID = 'stop_waiting_runs';

    /** Workflows one step can name. */
    public const WORKFLOWS_MAX = 50;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Stop waiting runs', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'End the customer’s waiting runs in the workflows you choose, so those runs send them nothing more.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'hourglass';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [ CustomerData::ID ];
    }

    public function fields(): array {
        // No options: the editor lists the workflows itself, so their names stay out of the page's catalog.
        return [ Field::multiselect( 'workflows', __( 'Workflows', 'yaymatik-automation-for-woocommerce' ), [] ) ];
    }

    public function summary(): string {
        /* translators: {{ config.workflows }}: how many workflows, e.g. "2 workflows"; keep {{ … }} as it is. */
        return __( 'In {{ config.workflows }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param array $config
     */
    public function outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the same outputs for any settings.
        return [
            'count' => [
                'label' => __( 'Runs stopped', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::from_condition_type( 'number' ),
            ],
        ];
    }

    /**
     * @param array $config
     */
    public function sample_outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the same sample for any settings.
        return [ 'count' => 1 ];
    }

    /**
     * Workflow ids: positive, once each, at most `WORKFLOWS_MAX`.
     *
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $raw = is_array( $config ) && is_array( $config['workflows'] ?? null ) ? $config['workflows'] : [];
        $ids = array_filter( array_map( fn( $id ) => is_numeric( $id ) ? (int) $id : 0, $raw ), fn( int $id ) => $id > 0 );
        return [ 'workflows' => array_slice( array_values( array_unique( $ids ) ), 0, self::WORKFLOWS_MAX ) ];
    }

    /**
     * @param array $config
     * @return true|\WP_Error
     */
    public function validate( array $config ) {
        return $config['workflows'] ? true : $this->invalid( __( 'Stop waiting runs needs at least one workflow.', 'yaymatik-automation-for-woocommerce' ), 'workflows' );
    }

    /**
     * @param Scope $scope
     * @param array $config
     */
    protected function precheck( Scope $scope, array $config ): ?StepResult { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the contract every action shares.
        list( $email, $user_id ) = self::person( $scope );
        return '' === $email && 0 === $user_id ? StepResult::skipped( __( 'The customer has no email address or account.', 'yaymatik-automation-for-woocommerce' ) ) : null;
    }

    public function run( Scope $scope, array $config ): StepResult {
        $stop = $this->precheck( $scope, $config );
        if ( $stop ) {
            return $stop;
        }
        $run_id = (int) $scope->get( 'run.id' );
        $ids    = self::waiting( $scope, $config, $run_id );
        $count  = $ids ? Cancellation::stopped_by( $ids, Cancellation::stopped_by_step( RunStore::workflow_name( $run_id ), $run_id ) ) : 0;
        return StepResult::ok( [ 'count' => $count ] );
    }

    /**
     * The runs it would stop, counted; none is ended.
     *
     * @param Scope $scope
     * @param array $config
     */
    public function test( Scope $scope, array $config ): StepResult {
        return $this->precheck( $scope, $config ) ?? StepResult::ok( [ 'count' => count( self::waiting( $scope, $config, (int) $scope->get( 'run.id' ) ) ) ] );
    }

    /**
     * @param Scope $scope
     * @param array $config
     * @param int   $run_id
     * @return int[]
     */
    private static function waiting( Scope $scope, array $config, int $run_id ): array {
        list( $email, $user_id ) = self::person( $scope );
        return RunStore::waiting_for_person( PersonSubjects::for_stop( $email, $user_id ), $config['workflows'], $run_id );
    }

    /**
     * The customer's normalized email ('' for none) and account (0 for a guest).
     *
     * @param Scope $scope
     * @return array{0: string, 1: int}
     */
    private static function person( Scope $scope ): array {
        $customer = $scope->entity( CustomerData::ID );
        return [
            UnsubscribeLink::normalize( (string) $scope->get( CustomerData::ID . '.email' ) ),
            $customer ? CustomerData::user_id( $customer ) : 0,
        ];
    }
}
