<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\Twilio;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Apps\Accounts;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\AccountStore;

defined( 'ABSPATH' ) || exit;

/** A text message from the store's Twilio number; people who replied STOP are skipped. */
class SendTwilioSms extends SendChatMessage {

    public const ID = 'send_twilio_sms';

    // The person replied STOP to this number.
    private const UNSUBSCRIBED = 21610;

    // E.164: a plus, then up to 15 digits, never starting with 0.
    private const E164 = '/^\+[1-9][0-9]{6,14}$/D';

    /** @var string The sealed token of the last request built, so a refusal marks only that token. */
    private $sealed = '';

    /** @var bool The last answer was Twilio's STOP list. */
    private $stopped = false;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send SMS (Twilio)', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Text the customer from your Twilio number.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'message-square';
    }

    public function category(): string {
        return self::CATEGORY_CUSTOMER;
    }

    public function retry_note(): string {
        return __( 'If Twilio answers slowly, a retry may send the text twice.', 'yaymatik-automation-for-woocommerce' );
    }

    public function fields(): array {
        $message = parent::fields()[1]
            /* translators: keep {{ … }} as it is. */
            ->placeholder( __( 'Hi {{ customer.first_name }}, your order #{{ order.number }} is on its way.', 'yaymatik-automation-for-woocommerce' ) )
            ->help( __( 'Texts about an order are fine to send. Marketing texts need the customer’s consent first.', 'yaymatik-automation-for-woocommerce' ) );
        return [
            Field::account( __( 'Connection', 'yaymatik-automation-for-woocommerce' ), Twilio::ID )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Twilio connection.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select( 'from', __( 'From', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'numbers' )
                ->help( __( 'Your Twilio numbers that can send SMS.', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a number to send from.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::text( 'to', __( 'To', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                ->default( '{{ customer.phone }}' )
                ->help( __( 'A number without + gets the calling code of the customer’s billing country.', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a phone number.', 'yaymatik-automation-for-woocommerce' ) ),
            $message,
        ];
    }

    public function summary(): string {
        /* translators: {{ config.to }}: the phone number; keep {{ … }} as it is. */
        return __( 'Text {{ config.to }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        return $this->field_error( $config ) ?? true;
    }

    /**
     * No phone number: skipped, and the run goes on.
     *
     * @param Scope $scope
     * @param array $config
     */
    protected function precheck( Scope $scope, array $config ): ?StepResult {
        if ( '' === trim( self::render( $config['to'], $scope ) ) ) {
            return StepResult::skipped( __( 'No phone number to text.', 'yaymatik-automation-for-woocommerce' ) );
        }
        return null;
    }

    /**
     * Someone on Twilio's STOP list: skipped, with Twilio's answer as the detail.
     *
     * @param Scope $scope
     * @param array $config
     */
    public function run( Scope $scope, array $config ): StepResult {
        $skip = $this->precheck( $scope, $config );
        if ( $skip ) {
            return $skip;
        }
        $this->stopped = false;
        $result        = parent::run( $scope, $config );
        if ( ! $this->stopped ) {
            return $result;
        }
        $message        = __( 'This person replied STOP to your Twilio number, so Twilio won’t text them.', 'yaymatik-automation-for-woocommerce' );
        $detail         = $result->detail();
        $detail['line'] = $message;
        return StepResult::skipped( $message )->with_detail( $detail );
    }

    /**
     * A form POST to `Messages.json`, signed in with the SID and token.
     *
     * @param Values       $values
     * @param Trigger|null $trigger
     * @param array        $config
     * @return array|string
     */
    public function request( Values $values, ?Trigger $trigger, array $config ) {
        // Checked by the field: the account exists.
        $account      = (array) AccountStore::find( (int) $config['account'] );
        $this->sealed = (string) ( $account['secret'] ?? '' );
        $token        = SecretBox::open( $this->sealed );
        $sid          = Twilio::sid( (array) ( $account['meta'] ?? [] ) );
        if ( null === $token || '' === $sid ) {
            /* translators: %s: account name, e.g. "Store texts" */
            return sprintf( __( 'Update the Auth Token of “%s” in Integrations › Twilio.', 'yaymatik-automation-for-woocommerce' ), (string) ( $account['label'] ?? '' ) );
        }
        $typed = trim( self::render( $config['to'], $values ) );
        $to    = self::e164( $typed, self::render( '{{ customer.billing_country }}', $values ) );
        if ( '' === $to ) {
            /* translators: %s: the phone number once its variables are filled in */
            return sprintf( __( '“%s” isn’t a phone number Twilio can text. Use the international format, e.g. +14155550123.', 'yaymatik-automation-for-woocommerce' ), $typed );
        }
        $message = $this->message( $values, $config );
        if ( '' === trim( $message ) ) {
            return __( 'The message is empty once its variables are filled in. Add some fixed text.', 'yaymatik-automation-for-woocommerce' );
        }
        $body = http_build_query(
            [
                'To'   => $to,
                'From' => (string) ( $config['from']['value'] ?? '' ),
                'Body' => $message,
            ],
            '',
            '&',
            PHP_QUERY_RFC3986
        );
        return [
            'POST',
            Twilio::API . $sid . '/Messages.json',
            [
                'Authorization' => Twilio::authorization( $sid, $token ),
                'Content-Type'  => 'application/x-www-form-urlencoded',
            ],
            $body,
            [],
            true,
        ];
    }

    /**
     * Twilio's refusal in plain words. A refused token asks for it again in Integrations.
     *
     * @param array $sent
     * @param array $config
     */
    public function answered( array $sent, array $config ): array {
        $this->stopped = false;
        if ( $sent['ok'] ) {
            Accounts::accepted( (int) $config['account'] );
            return $sent;
        }
        if ( 0 === $sent['status'] ) {
            return $sent;
        }
        $answer = json_decode( $sent['body'], true );
        $code   = is_array( $answer ) ? (int) ( $answer['code'] ?? 0 ) : 0;
        if ( 401 === $sent['status'] || Twilio::AUTH_ERROR === $code ) {
            Accounts::refused( (int) $config['account'], $this->sealed );
        } elseif ( $sent['status'] < 500 ) {
            // Any other refusal means Twilio took the token.
            Accounts::accepted( (int) $config['account'] );
        }
        $this->stopped          = self::UNSUBSCRIBED === $code;
        $message                = Twilio::error_message( $sent['status'], $code, is_array( $answer ) ? (string) ( $answer['message'] ?? '' ) : '' );
        $sent['message']        = $message;
        $sent['detail']['line'] = $message;
        return $sent;
    }

    /**
     * A phone number as Twilio takes it: `+` and digits. A number without + or 00 loses one leading 0 and gets the calling code of the country (the store's when the customer has none); '' when it can't be one.
     *
     * @param string $phone
     * @param string $country
     */
    public static function e164( string $phone, string $country ): string {
        $digits = (string) preg_replace( '/\D/', '', $phone );
        if ( '' === $digits ) {
            return '';
        }
        if ( 0 === strpos( ltrim( $phone ), '+' ) ) {
            $number = '+' . $digits;
        } elseif ( 0 === strpos( $digits, '00' ) ) {
            $number = '+' . substr( $digits, 2 );
        } else {
            $country = '' !== $country ? $country : ( function_exists( 'WC' ) ? (string) WC()->countries->get_base_country() : '' );
            $code    = function_exists( 'WC' ) && '' !== $country ? WC()->countries->get_country_calling_code( $country ) : '';
            $code    = is_array( $code ) ? (string) reset( $code ) : (string) $code;
            if ( '' === $code ) {
                return '';
            }
            $number = '+' . preg_replace( '/\D/', '', $code ) . ( 0 === strpos( $digits, '0' ) ? substr( $digits, 1 ) : $digits );
        }
        return preg_match( self::E164, $number ) ? $number : '';
    }

    protected function url_placeholder(): string {
        return '';
    }

    protected function url_help(): string {
        return '';
    }

    /**
     * @param string $message
     */
    protected function payload( string $message ): array {
        return [ 'Body' => $message ];
    }

    /**
     * A text has no formatting, so a variable's text goes as it is.
     *
     * @param string $text
     */
    protected function escape( string $text ): string {
        return $text;
    }
}
