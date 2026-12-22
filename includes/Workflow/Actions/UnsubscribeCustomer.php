<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Consent\Consent;
use YayMatik\Workflow\Core\Consent\ConsentUnavailable;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** Unsubscribes the customer's billing email, as the email's link does, and stops its cart reminders. */
class UnsubscribeCustomer extends Action {

    public const ID = 'unsubscribe_customer';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Unsubscribe customer', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Stop workflow emails to the customer’s email address, as their unsubscribe link does. Transactional-only workflows still email them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'bell';
    }

    public function category(): string {
        return self::CATEGORY_CUSTOMER;
    }

    public function requires(): array {
        return [ CustomerData::ID ];
    }

    public function fields(): array {
        return [];
    }

    public function summary(): string {
        return '';
    }

    /**
     * @param array $config
     */
    public function outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every step shares.
        return [
            'changed' => [
                'label' => __( 'Newly unsubscribed', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::boolean(),
            ],
        ];
    }

    /**
     * @param array $config
     */
    public function sample_outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every step shares.
        return [ 'changed' => true ];
    }

    /**
     * @param Scope $scope
     * @param array $config
     */
    protected function precheck( Scope $scope, array $config ): ?StepResult { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the contract every action shares.
        $email = self::email( $scope );
        if ( '' === $email ) {
            return StepResult::skipped( __( 'The customer has no email address.', 'yaymatik-automation-for-woocommerce' ) );
        }
        if ( strlen( $email ) > ConsentStore::MAX_EMAIL ) {
            return StepResult::skipped( __( 'This customer’s email is too long to store an unsubscribe for.', 'yaymatik-automation-for-woocommerce' ) );
        }
        return Schema::consent_ready() ? null : StepResult::unavailable( ConsentUnavailable::step_message() );
    }

    /**
     * @param Scope $scope
     * @param array $config
     * @throws ConsentUnavailable When the status can't be read: the Executor tries again.
     */
    public function run( Scope $scope, array $config ): StepResult {
        $stop = $this->precheck( $scope, $config );
        if ( $stop ) {
            return $stop;
        }
        $email   = self::email( $scope );
        $changed = ConsentStore::UNSUBSCRIBED !== ConsentStore::status( $email );
        if ( ! Consent::unsubscribe( $email, 'workflow' ) ) {
            return StepResult::unavailable( ConsentUnavailable::step_message() );
        }
        return StepResult::ok( [ 'changed' => $changed ] );
    }

    /**
     * The billing email, the address workflow emails go to; '' when it has none.
     *
     * @param Scope $scope
     */
    private static function email( Scope $scope ): string {
        $customer = $scope->entity( CustomerData::ID );
        return $customer ? UnsubscribeLink::normalize( (string) $customer->get_billing_email() ) : '';
    }
}
