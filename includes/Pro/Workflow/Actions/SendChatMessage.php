<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** Posts a message to a chat channel by its webhook URL, kept encrypted; each app only shapes the body. */
abstract class SendChatMessage extends SendHttpRequest {

    public function retry_note(): string {
        return __( 'If the app answers slowly, a retry may post the message twice.', 'yaymatik-automation-for-woocommerce' );
    }


    /** `post_with` of an app that also posts with an account: its bot, or the webhook URL. */
    public const POST_ACCOUNT = 'account';
    public const POST_URL     = 'url';

    /**
     * The JSON body the app takes for a message.
     *
     * @param string $message
     */
    abstract protected function payload( string $message ): array;

    /**
     * A variable's text, unable to mention people or make a link.
     *
     * @param string $text
     */
    abstract protected function escape( string $text ): string;

    abstract protected function url_placeholder(): string;

    /** Where the app makes the webhook URL. */
    abstract protected function url_help(): string;

    public function fields(): array {
        return [
            Field::text( 'url', __( 'Webhook URL', 'yaymatik-automation-for-woocommerce' ) )
                ->secret()
                ->placeholder( $this->url_placeholder() )
                ->help( $this->url_help() )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a webhook URL.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::textarea( 'message', __( 'Message', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                /* translators: keep {{ … }} as it is. */
                ->placeholder( __( 'New order #{{ order.number }} from {{ customer.first_name }}', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a message.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        return '{{ config.message }}';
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
        if ( ! preg_match( self::TYPED_HOST, $config['url'] ) || false !== strpos( $config['url'], '{{' ) ) {
            return $this->invalid( __( 'Paste the whole webhook URL, starting with https://.', 'yaymatik-automation-for-woocommerce' ), 'url' );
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
     * A JSON POST of the message, its address hidden in run history.
     *
     * @param Values       $values
     * @param Trigger|null $trigger
     * @param array        $config
     * @return array|string
     */
    public function request( Values $values, ?Trigger $trigger, array $config ) {
        $message = $this->message( $values, $config );
        if ( '' === trim( $message ) ) {
            return __( 'The message is empty once its variables are filled in. Add some fixed text.', 'yaymatik-automation-for-woocommerce' );
        }
        $body = (string) wp_json_encode( $this->payload( $message ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return [ 'POST', $config['url'], [ 'Content-Type' => 'application/json' ], $body, [], true ];
    }

    /**
     * The typed message with each variable's text escaped.
     *
     * @param Values $values
     * @param array  $config
     */
    protected function message( Values $values, array $config ): string {
        $template = new Template();
        $message  = '';
        foreach ( $template->parse( $config['message'] ) as $token ) {
            if ( 'text' === $token['type'] ) {
                $message .= $token['text'];
            } elseif ( null !== $token['error'] ) {
                $message .= $token['raw'];
            } else {
                $message .= $this->escape( $template->render( $token['raw'], $values ) );
            }
        }
        return $message;
    }
}
