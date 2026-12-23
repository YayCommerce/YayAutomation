<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** Send HTTP request with all but the address fixed: POST, all trigger data as JSON, to a Zapier or Make destination URL kept encrypted. */
class SendToZapierMake extends SendHttpRequest {

    public const ID = 'send_to_zapier_make';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send to Zapier or Make', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Pass this workflow’s data to a Zap or a Make scenario.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'zap';
    }

    public function fields(): array {
        return [
            Field::text( 'url', __( 'Destination URL', 'yaymatik-automation-for-woocommerce' ) )
                ->secret()
                ->placeholder( 'https://hooks.zapier.com/hooks/catch/…' )
                ->help( __( 'Copy it from a “Webhooks by Zapier · Catch Hook” trigger in Zapier, or a “Custom webhook” module in Make.', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Destination URL.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        return __( 'Send all data from the trigger, as JSON', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        return Field::sanitize_all( $this->fields(), $config );
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        $error = $this->field_error( $config );
        if ( $error ) {
            return $error;
        }
        // No `{{`: the HTTP request it sends fills in variables, and a value from an order mustn't pick the address.
        if ( ! preg_match( '#^https?://[^/?\#{}\s]+(?:[/?\#]|$)#i', $config['url'] ) || false !== strpos( $config['url'], '{{' ) ) {
            return $this->invalid( __( 'Paste the whole Destination URL, starting with https://.', 'yaymatik-automation-for-woocommerce' ), 'url' );
        }
        return true;
    }

    /**
     * @param array $config
     */
    public function outputs( array $config ): array {
        return [];
    }

    /**
     * @param array $config
     */
    public function sample_outputs( array $config ): array {
        return [];
    }

    /**
     * The HTTP request it sends, its address hidden in run history.
     *
     * @param Values       $values
     * @param Trigger|null $trigger
     * @param array        $config Sanitized, valid.
     * @return array|string
     */
    public function request( Values $values, ?Trigger $trigger, array $config ) {
        $request = parent::request(
            $values,
            $trigger,
            [
                'method'  => 'POST',
                'url'     => $config['url'],
                'account' => null,
                'body'    => self::BODY_ALL,
                'json'    => '',
                'headers' => [],
                'fields'  => [],
            ]
        );
        return is_array( $request ) ? array_merge( $request, [ true ] ) : $request;
    }
}
