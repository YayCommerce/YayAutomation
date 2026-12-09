<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;

defined( 'ABSPATH' ) || exit;

/** Saves a typed value at `steps.<id>.value`, once per pass, for the steps below it. */
class SetVariable extends Action {

    public const ID = 'set_variable';

    public const NAME_MAX = 40;

    /** Run history keeps the value as it was set, until the run is deleted. */
    public const TEXT_MAX = 1000;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Set variable', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Save a value under a name for later steps.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'pencil';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::text( 'name', __( 'Name', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name, e.g. "Set variable"; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a name.', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Later steps list the value under this name.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select( 'type', __( 'Type', 'yaymatik-automation-for-woocommerce' ), self::types() )->default( 'text' ),
            Field::text( 'value', __( 'Value', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name, e.g. "Set variable"; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a value.', 'yaymatik-automation-for-woocommerce' ) )
                ->variables(),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.name }}: the variable's name, {{ config.value }}: its value; keep {{ … }} as it is. */
        return __( '{{ config.name }} = {{ config.value }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * The value, labelled with the variable's name.
     *
     * @param array $config
     */
    public function outputs( array $config ): array {
        $name = trim( (string) ( $config['name'] ?? '' ) );
        $type = (string) ( $config['type'] ?? 'text' );
        return [
            'value' => [
                'label' => '' === $name ? __( 'Value', 'yaymatik-automation-for-woocommerce' ) : $name,
                'type'  => 'money' === $type ? Type::money() : ( 'number' === $type ? Type::from_condition_type( DataItem::TYPE_NUMBER ) : Type::string() ),
            ],
        ];
    }

    /**
     * A value without variables is its own sample.
     *
     * @param array $config
     */
    public function sample_outputs( array $config ): array {
        $value = (string) ( $config['value'] ?? '' );
        if ( false !== strpos( $value, '{{' ) || ( 'text' !== ( $config['type'] ?? 'text' ) && ! is_numeric( trim( $value ) ) ) ) {
            return [];
        }
        return [ 'value' => 'text' === ( $config['type'] ?? 'text' ) ? $value : trim( $value ) + 0 ];
    }

    public function validate( array $config ) {
        $error = $this->field_error( $config );
        if ( $error ) {
            return $error;
        }
        if ( mb_strlen( $config['name'] ) > self::NAME_MAX ) {
            /* translators: %d: most characters allowed */
            return $this->invalid( sprintf( __( 'Use at most %d characters for the name.', 'yaymatik-automation-for-woocommerce' ), self::NAME_MAX ), 'name' );
        }
        $tag = self::tag( $config['value'] );
        // A filter gives text (a formatted amount, a date), never the raw number.
        if ( 'text' !== $config['type'] && ( $tag ? $tag['filters'] : ! is_numeric( trim( $config['value'] ) ) ) ) {
            return $this->invalid( __( 'Enter a number or one variable.', 'yaymatik-automation-for-woocommerce' ), 'value' );
        }
        return true;
    }

    public function run( Scope $scope, array $config ): StepResult {
        if ( 'text' === $config['type'] ) {
            return StepResult::ok( [ 'value' => mb_substr( self::render( $config['value'], $scope ), 0, self::TEXT_MAX ) ] );
        }
        $tag = self::tag( $config['value'] );
        // Raw, not as text: a money tag prints through wc_price(), in the store's separators and currency.
        $value = $tag ? $scope->get( $tag['path'] ) : trim( $config['value'] );
        if ( ! is_numeric( $value ) ) {
            /* translators: %s: the value as entered, e.g. {{ order.total }} */
            return StepResult::failed( sprintf( __( '“%s” isn’t a number here.', 'yaymatik-automation-for-woocommerce' ), trim( $config['value'] ) ) );
        }
        return StepResult::ok( [ 'value' => 'money' === $config['type'] ? (float) $value : $value + 0 ] );
    }

    /**
     * The one well-formed tag a value is made of, or null.
     *
     * @param string $value
     */
    private static function tag( string $value ): ?array {
        static $template = null;
        $template        = $template ?? new Template();
        $tokens          = $template->parse( trim( $value ) );
        return 1 === count( $tokens ) && 'tag' === $tokens[0]['type'] && null === $tokens[0]['error'] ? $tokens[0] : null;
    }

    private static function types(): array {
        return [
            'text'   => __( 'Text', 'yaymatik-automation-for-woocommerce' ),
            'number' => __( 'Number', 'yaymatik-automation-for-woocommerce' ),
            'money'  => __( 'Money', 'yaymatik-automation-for-woocommerce' ),
        ];
    }
}
