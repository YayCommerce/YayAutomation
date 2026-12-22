<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Tags\TagKey;
use YayMatik\Workflow\Core\Tags\TagsNotReady;
use YayMatik\Workflow\Core\Tags\TagStore;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\DataItems\OrderData;

defined( 'ABSPATH' ) || exit;

/** Adds or removes one tag on the customer or the order. */
abstract class TagAction extends Action {

    /** Whether the action adds the tag. */
    abstract protected function adds(): bool;

    /** TagStore::CUSTOMER or TagStore::ORDER. */
    abstract protected function target(): string;

    public function icon(): string {
        return 'tag';
    }

    public function category(): string {
        return TagStore::CUSTOMER === $this->target() ? self::CATEGORY_CUSTOMER : self::CATEGORY_ORDER;
    }

    public function requires(): array {
        return [ TagStore::CUSTOMER === $this->target() ? CustomerData::ID : OrderData::ID ];
    }

    public function retryable(): bool {
        return true;
    }

    public function fields(): array {
        // No merge tags: a name from data would make a new tag per value.
        return [
            /* translators: {{ step }}: step name, e.g. "Add customer tag"; keep {{ … }} as it is. */
            Field::text( 'tag', __( 'Tag', 'yaymatik-automation-for-woocommerce' ) )->required( __( '{{ step }} needs a tag.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::text( 'name', __( 'Tag name', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        return '{{ config.name }}';
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        $error = $this->field_error( $config );
        if ( $error ) {
            return $error;
        }
        if ( ! preg_match( TagKey::PATTERN, $config['tag'] ) ) {
            return $this->invalid( __( 'Choose a tag.', 'yaymatik-automation-for-woocommerce' ), 'tag' );
        }
        return mb_strlen( $config['name'] ) > TagKey::MAX_NAME ? $this->invalid( __( 'A tag name can have up to 100 characters.', 'yaymatik-automation-for-woocommerce' ), 'name' ) : true;
    }

    /**
     * @param array $config
     */
    public function outputs( array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every step shares.
        return [
            'changed' => [
                'label' => $this->adds() ? __( 'Tag added', 'yaymatik-automation-for-woocommerce' ) : __( 'Tag removed', 'yaymatik-automation-for-woocommerce' ),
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
        if ( TagStore::ORDER === $this->target() ) {
            $order = $scope->entity( OrderData::ID );
            if ( ! $order || ! $order->get_id() ) {
                return StepResult::skipped( __( 'There is no order to tag.', 'yaymatik-automation-for-woocommerce' ) );
            }
        } else {
            $customer = $scope->entity( CustomerData::ID );
            if ( ! $customer || ! TagStore::owner( $customer ) ) {
                $email = $customer ? (string) $customer->get_billing_email() : '';
                return StepResult::skipped(
                    strlen( trim( $email ) ) > TagStore::MAX_EMAIL
                        ? __( 'This customer’s email is too long to store a tag for.', 'yaymatik-automation-for-woocommerce' )
                        : __( 'This customer has no account or email.', 'yaymatik-automation-for-woocommerce' )
                );
            }
        }
        return \YayMatik\Workflow\Core\Storage\Schema::tags_ready() ? null : self::not_ready();
    }

    public function run( Scope $scope, array $config ): StepResult {
        $stop = $this->precheck( $scope, $config );
        if ( $stop ) {
            return $stop;
        }
        try {
            return StepResult::ok( [ 'changed' => $this->apply( $scope, $config ) ] );
        } catch ( TagsNotReady $e ) {
            return self::not_ready();
        } catch ( \RuntimeException $e ) {
            return StepResult::failed( $e->getMessage(), true );
        }
    }

    /**
     * Whether a link was made or removed.
     *
     * @param Scope $scope
     * @param array $config
     * @throws \RuntimeException When the tag can't be saved.
     */
    private function apply( Scope $scope, array $config ): bool {
        $customer = TagStore::CUSTOMER === $this->target();
        $subject  = $customer ? TagStore::owner( $scope->entity( CustomerData::ID ) ) : (int) $scope->entity( OrderData::ID )->get_id();
        if ( ! $this->adds() ) {
            return $customer ? TagStore::remove_customer( $subject, $config['tag'] ) : TagStore::remove_order( $subject, $config['tag'] );
        }
        $tag = TagStore::ensure( $config['tag'], $config['name'] );
        if ( is_wp_error( $tag ) ) {
            throw new \RuntimeException( esc_html( $tag->get_error_message() ) );
        }
        return $customer ? TagStore::add_customer( $subject, $tag ) : TagStore::add_order( $subject, $tag );
    }

    private static function not_ready(): StepResult {
        return StepResult::failed( __( 'Tags are being set up. Try again in a minute.', 'yaymatik-automation-for-woocommerce' ), true );
    }
}
