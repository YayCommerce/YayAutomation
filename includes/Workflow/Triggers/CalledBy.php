<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\Actions\SetVariable;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** Another workflow calls this one with typed inputs; no event starts it. Event args hold `inputs` (typed values) and `call` (the calling step's key). */
class CalledBy extends Trigger {

    public const ID = 'called_by';

    public const MAX_INPUTS = 10;

    public const LABEL_MAX = 60;

    public const KEY_MAX = 30;

    private const KEY = '/^[a-z][a-z0-9_]*$/D';

    private const TYPE_TEXT   = 'text';
    private const TYPE_NUMBER = 'number';
    private const TYPE_BOOL   = 'boolean';
    private const TYPE_EMAIL  = 'email';

    /** @var array[] Declared inputs of the node this copy was made for, as `sanitize()` leaves them. */
    private $inputs = [];

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Called by workflow', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Starts when another workflow calls this one, with the inputs you declare.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'arrow-right-left';
    }

    public function category(): string {
        return 'flow';
    }

    public function summary(): string {
        return __( 'When another workflow calls this one', 'yaymatik-automation-for-woocommerce' );
    }

    public function provides(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::inputs( 'inputs', __( 'Inputs', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    /** Input type => label. */
    private static function types(): array {
        return [
            self::TYPE_TEXT   => __( 'Text', 'yaymatik-automation-for-woocommerce' ),
            self::TYPE_NUMBER => __( 'Number', 'yaymatik-automation-for-woocommerce' ),
            self::TYPE_BOOL   => __( 'Yes / no', 'yaymatik-automation-for-woocommerce' ),
            self::TYPE_EMAIL  => __( 'Email', 'yaymatik-automation-for-woocommerce' ),
        ];
    }

    /**
     * @param array $config
     */
    public function configured( array $config ): self {
        $copy         = clone $this;
        $copy->inputs = $this->sanitize( $config )['inputs'];
        return $copy;
    }

    /**
     * Entries made into `{ key, label, type, required, default }`; a missing key is made from the label.
     *
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config  = parent::sanitize( $config );
        $entries = array_values( array_filter( $config['inputs'], 'is_array' ) );
        $taken   = [];
        foreach ( $entries as $entry ) {
            $taken[] = strtolower( self::text_of( $entry['key'] ?? '' ) );
        }
        $inputs = [];
        foreach ( $entries as $i => $entry ) {
            $label = mb_substr( Field::single_line( self::text_of( $entry['label'] ?? '' ) ), 0, self::LABEL_MAX );
            $key   = strtolower( self::text_of( $entry['key'] ?? '' ) );
            $type  = self::text_of( $entry['type'] ?? '' );
            if ( '' === $key ) {
                $key         = self::key_for( $label, $taken );
                $taken[ $i ] = $key;
            }
            $inputs[] = [
                'key'      => $key,
                'label'    => $label,
                'type'     => isset( self::types()[ $type ] ) ? $type : self::TYPE_TEXT,
                'required' => ! empty( $entry['required'] ),
                'default'  => mb_substr( Field::single_line( self::text_of( $entry['default'] ?? '' ) ), 0, SetVariable::TEXT_MAX ),
            ];
        }
        $config['inputs'] = $inputs;
        return $config;
    }

    /**
     * A key for a label that no other input has and no data uses: accents dropped, other characters `_`, a suffix when taken or reserved.
     *
     * @param string   $label
     * @param string[] $taken
     */
    public static function key_for( string $label, array $taken ): string {
        $base = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( $label ) ) ), '_' );
        if ( '' === $base ) {
            $base = 'input';
        } elseif ( ! preg_match( '/^[a-z]/', $base ) ) {
            $base = 'input_' . $base;
        }
        $key = rtrim( substr( $base, 0, self::KEY_MAX ), '_' );
        $n   = 0;
        while ( self::reserved( $key ) || in_array( $key, $taken, true ) ) {
            ++$n;
            $suffix = '_' . $n;
            $key    = rtrim( substr( $base, 0, self::KEY_MAX - strlen( $suffix ) ), '_' ) . $suffix;
        }
        return $key;
    }

    /**
     * @param string $key
     */
    private static function reserved( string $key ): bool {
        return 'email' === $key || '_id' === substr( $key, -3 ) || isset( DataRegistry::items()[ $key ] );
    }

    /**
     * @param mixed $value
     */
    private static function text_of( $value ): string {
        return is_scalar( $value ) ? trim( (string) $value ) : '';
    }

    /**
     * Each input's key, label, type and default must work.
     *
     * @param array $config
     */
    public function validate( array $config ) {
        $inputs = (array) ( $config['inputs'] ?? [] );
        if ( count( $inputs ) > self::MAX_INPUTS ) {
            /* translators: %d: most inputs allowed */
            return $this->invalid( sprintf( __( 'Declare at most %d inputs.', 'yaymatik-automation-for-woocommerce' ), self::MAX_INPUTS ), 'inputs' );
        }
        $seen = [];
        foreach ( $inputs as $input ) {
            if ( '' === $input['label'] ) {
                return $this->invalid( __( 'Give every input a name.', 'yaymatik-automation-for-woocommerce' ), 'inputs' );
            }
            $key = $input['key'];
            if ( ! preg_match( self::KEY, $key ) || strlen( $key ) > self::KEY_MAX || self::reserved( $key ) || isset( $seen[ $key ] ) ) {
                /* translators: %s: an input's name */
                return $this->invalid( sprintf( __( 'The input “%s” has a key that can’t be used.', 'yaymatik-automation-for-woocommerce' ), $input['label'] ), 'inputs' );
            }
            $seen[ $key ] = true;
            if ( '' !== $input['default'] && null !== self::coerce( $input, $input['default'], null )['error'] ) {
                /* translators: %s: an input's name */
                return $this->invalid( sprintf( __( 'The default of “%s” doesn’t fit its type.', 'yaymatik-automation-for-woocommerce' ), $input['label'] ), 'inputs' );
            }
        }
        return true;
    }

    public function facts(): array {
        $facts = [];
        foreach ( $this->inputs as $input ) {
            // A half-filled input has no name yet, so there is nothing to read.
            if ( '' === $input['label'] ) {
                continue;
            }
            $facts[ $input['key'] ] = DataItem::with_defaults(
                [
                    'label' => $input['label'],
                    'type'  => self::TYPE_NUMBER === $input['type'] ? DataItem::TYPE_NUMBER : ( self::TYPE_BOOL === $input['type'] ? DataItem::TYPE_BOOLEAN : DataItem::TYPE_STRING ),
                ]
            );
        }
        return $facts;
    }

    public function sample_facts(): array {
        $samples = [
            self::TYPE_TEXT   => __( 'Sample text', 'yaymatik-automation-for-woocommerce' ),
            self::TYPE_NUMBER => 10,
            self::TYPE_BOOL   => true,
            self::TYPE_EMAIL  => 'customer@example.com',
        ];
        $facts   = [];
        foreach ( $this->inputs as $input ) {
            $facts[ $input['key'] ] = $samples[ $input['type'] ];
        }
        return $facts;
    }

    /**
     * What a call gives each declared input, typed; keys the workflow doesn't declare are dropped.
     *
     * @param array $given
     * @return array
     */
    public function accept( array $given ): array {
        $values = [];
        foreach ( $this->inputs as $input ) {
            $text   = (string) ( $given[ $input['key'] ]['text'] ?? '' );
            $result = self::coerce( $input, $text, $given[ $input['key'] ]['value'] ?? null );
            if ( $result['empty'] && '' !== $input['default'] ) {
                $result = self::coerce( $input, $input['default'], null );
            }
            if ( $result['empty'] ) {
                if ( $input['required'] ) {
                    /* translators: %s: an input's name */
                    return $this->refused( 'skipped', sprintf( __( 'Input “%s” is empty.', 'yaymatik-automation-for-woocommerce' ), $input['label'] ) );
                }
                continue;
            }
            if ( null !== $result['error'] ) {
                return $this->refused( 'failed', $result['error'] );
            }
            $values[ $input['key'] ] = $result['value'];
        }
        return [
            'values'  => $values,
            'skipped' => null,
            'failed'  => null,
        ];
    }

    /**
     * @param string $kind
     * @param string $reason
     */
    private function refused( string $kind, string $reason ): array {
        return [
            'values'  => [],
            'skipped' => 'skipped' === $kind ? $reason : null,
            'failed'  => 'failed' === $kind ? $reason : null,
        ];
    }

    /**
     * One value as its input's type; a number or yes/no takes the raw value of a single tag (a money tag's text is "$12.00").
     *
     * @param array  $input
     * @param string $text
     * @param mixed  $raw
     * @return array `empty`, `error` (text or null), `value`.
     */
    private static function coerce( array $input, string $text, $raw ): array {
        $out  = [
            'empty' => false,
            'error' => null,
            'value' => null,
        ];
        $type = $input['type'];
        $text = trim( $text );
        if ( in_array( $type, [ self::TYPE_NUMBER, self::TYPE_BOOL ], true ) && ( is_int( $raw ) || is_float( $raw ) || is_bool( $raw ) ) ) {
            $picked = $raw;
        } else {
            $picked = is_string( $raw ) && '' !== trim( $raw ) && in_array( $type, [ self::TYPE_NUMBER, self::TYPE_BOOL ], true ) ? trim( $raw ) : $text;
        }
        if ( '' === $picked ) {
            $out['empty'] = true;
            return $out;
        }
        $shown = is_string( $picked ) ? $picked : ( is_bool( $picked ) ? ( $picked ? 'true' : 'false' ) : (string) $picked );
        switch ( $type ) {
            case self::TYPE_NUMBER:
                // 1e999 is numeric and becomes INF, which JSON can't hold.
                if ( is_numeric( $picked ) && is_finite( $picked + 0 ) ) {
                    $out['value'] = $picked + 0;
                } else {
                    /* translators: 1: an input's name, 2: the value */
                    $out['error'] = sprintf( __( 'Input “%1$s”: “%2$s” isn’t a number here.', 'yaymatik-automation-for-woocommerce' ), $input['label'], $shown );
                }
                break;
            case self::TYPE_BOOL:
                $yes = [ 'yes', 'true', '1', 'on' ];
                $no  = [ 'no', 'false', '0', 'off' ];
                $low = strtolower( $shown );
                if ( in_array( $low, $yes, true ) || true === $picked ) {
                    $out['value'] = true;
                } elseif ( in_array( $low, $no, true ) || false === $picked ) {
                    $out['value'] = false;
                } else {
                    /* translators: 1: an input's name, 2: the value */
                    $out['error'] = sprintf( __( 'Input “%1$s”: “%2$s” isn’t yes or no here.', 'yaymatik-automation-for-woocommerce' ), $input['label'], $shown );
                }
                break;
            case self::TYPE_EMAIL:
                $email = sanitize_email( $text );
                if ( is_email( $email ) ) {
                    $out['value'] = $email;
                } else {
                    /* translators: 1: an input's name, 2: the value */
                    $out['error'] = sprintf( __( 'Input “%1$s”: “%2$s” isn’t an email address here.', 'yaymatik-automation-for-woocommerce' ), $input['label'], mb_substr( $text, 0, 100 ) );
                }
                break;
            default:
                $out['value'] = mb_substr( $text, 0, SetVariable::TEXT_MAX );
        }
        return $out;
    }

    public function test_pick(): ?string {
        return '';
    }

    /**
     * A call that gives each input its default, else its sample, through the same coercion as a real call.
     *
     * @param int $id
     */
    public function test_args( int $id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- nothing is picked.
        $samples = $this->sample_facts();
        $given   = [];
        foreach ( $this->inputs as $input ) {
            $sample = $samples[ $input['key'] ];
            // Empty takes the default in accept().
            $given[ $input['key'] ] = [
                'text'  => '' !== $input['default'] ? '' : ( is_bool( $sample ) ? ( $sample ? 'yes' : 'no' ) : (string) $sample ),
                'value' => null,
            ];
        }
        return [
            'call'   => 'test',
            'inputs' => $this->accept( $given )['values'],
        ];
    }

    public function listen( callable $emit ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- `Dispatcher::call()` starts the runs, nothing hooks this trigger.

    /**
     * Never empty: the Dispatcher takes an empty context for a subject that is gone.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        return [ 'call' => (string) ( $args['call'] ?? '' ) ];
    }

    /**
     * The typed inputs; they are the run's `trigger.<key>` values.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        return (array) ( $args['inputs'] ?? [] );
    }

    /**
     * One subject per call, so a loop of calls never counts as one subject.
     *
     * @param array $args
     */
    public function subject( array $args ): string {
        return 'call:' . (string) ( $args['call'] ?? '' );
    }

    /**
     * Nothing it does can start it again.
     *
     * @param array $config
     */
    public function fires_for_own_runs( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every trigger shares.
        return false;
    }
}
