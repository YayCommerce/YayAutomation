<?php
namespace YayMatik\Workflow\Extension\Run;

use YayMatik\Extension\Step;
use YayMatik\Workflow\Core\Cart\SavedCart;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\DataItems\CartData;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\DataItems\OrderData;
use YayMatik\Workflow\Extension\Register\ExtensionDataItem;

defined( 'ABSPATH' ) || exit;

/**
 * A run's values as the public `Step`: no Ref or other internal object gets out.
 *
 * @internal
 */
final class RunAdapter implements Step {

    /** @var Values */
    private $values;

    /** @var array [ 'preview' => bool, 'test' => bool ] */
    private $mode;

    /** @var string An email's unsubscribe link (`#` when not sending); '' outside an email's `build`. */
    private $unsubscribe;

    /** @var bool */
    private $asked_for_unsubscribe = false;

    /**
     * @param Values $values
     * @param array  $mode        `preview`, `test`.
     * @param string $unsubscribe
     */
    public function __construct( Values $values, array $mode = [], string $unsubscribe = '' ) {
        $this->values      = $values;
        $this->mode        = $mode + [
            'preview' => false,
            'test'    => false,
        ];
        $this->unsubscribe = $unsubscribe;
    }

    public function order() {
        return $this->entity( OrderData::ID );
    }

    public function user() {
        $customer = $this->entity( CustomerData::ID );
        $user_id  = $customer ? CustomerData::user_id( $customer ) : 0;
        if ( ! $user_id && ! $this->customer_from_loop() ) {
            $user_id = (int) $this->values->get( 'trigger.user_id' );
        }
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        return $user ? $user : null;
    }

    public function customer_email(): string {
        return (string) $this->values->get( CustomerData::ID . '.email' );
    }

    public function cart() {
        $cart = $this->entity( CartData::ID );
        return $cart instanceof SavedCart ? new CartViewAdapter( $cart ) : null;
    }

    /**
     * Only another plugin's own data item: core items have their own getters.
     *
     * @param string $id
     */
    public function item( string $id ) {
        return ( DataRegistry::entities()[ $id ] ?? null ) instanceof ExtensionDataItem ? $this->entity( $id ) : null;
    }

    /**
     * A value, never an entity: a path to one (`order`) is null, and so is each entity in a list.
     *
     * @param string $path
     */
    public function get( string $path ) {
        return self::plain( $this->values->get( $path ) );
    }

    /**
     * @param string $text
     * @param bool   $html
     */
    public function render( string $text, bool $html = false ): string {
        static $template = null;
        $template        = $template ?? new Template();
        return $template->render( $text, $this->values, $html );
    }

    /**
     * The loaded entity of a data item, or null: inside a loop, the loop item's when it provides this one.
     *
     * @param string $id
     * @return object|null
     */
    private function entity( string $id ) {
        // Preview's made-up values have no entities. A deleted one throws `GoneEntity`: the step is skipped.
        return $this->values instanceof Scope ? $this->values->entity( $id ) : null;
    }

    private function customer_from_loop(): bool {
        return $this->values instanceof Scope && in_array( CustomerData::ID, $this->values->loop_provides(), true );
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function plain( $value ) {
        if ( $value instanceof Ref ) {
            return null;
        }
        return is_array( $value ) ? array_map( [ self::class, 'plain' ], $value ) : $value;
    }

    public function is_preview(): bool {
        return $this->mode['preview'];
    }

    public function unsubscribe_url(): string {
        $this->asked_for_unsubscribe = true;
        return $this->unsubscribe;
    }

    /** Whether the email's `build` read `unsubscribe_url()`. */
    public function asked_for_unsubscribe(): bool {
        return $this->asked_for_unsubscribe;
    }

    public function is_test(): bool {
        return $this->mode['test'] || ( $this->values instanceof Scope && $this->values->is_test() );
    }

    /** The step's key: what a grant is stored by, and an email's mark. */
    public function key(): string {
        return $this->values instanceof Scope ? $this->values->step_key() : '';
    }

    /**
     * @param array $outputs
     */
    public function done( array $outputs = [] ) {
        return StepResult::ok( $outputs );
    }

    /**
     * @param string $reason
     */
    public function skip( string $reason ) {
        return StepResult::skipped( $reason );
    }

    /**
     * @param string $reason
     * @param bool   $retry
     */
    public function fail( string $reason, bool $retry = false ) {
        return StepResult::failed( $reason, $retry );
    }
}
