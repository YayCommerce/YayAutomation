<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\Brevo;
use YayMatik\Pro\Workflow\Core\Http\OutgoingRequest;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Apps\Accounts;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\AccountStore;
use YayMatik\Workflow\Core\Storage\ConsentStore;

defined( 'ABSPATH' ) || exit;

/** Adds a customer to a Brevo list, or updates their name; customers who unsubscribed from the store are skipped. */
class AddBrevoContact extends Action {

    public const ID = 'add_brevo_contact';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Add or update Brevo contact', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Add the customer to a list, or update them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'user-plus';
    }

    public function category(): string {
        return self::CATEGORY_CUSTOMER;
    }

    public function requires(): array {
        return [];
    }

    public function retryable(): bool {
        return true;
    }

    public function fields(): array {
        return [
            Field::account( __( 'Connection', 'yaymatik-automation-for-woocommerce' ), Brevo::ID )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Brevo connection.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select( 'list', __( 'List', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'lists' )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a list.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::text( 'email', __( 'Email', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                ->default( '{{ customer.email }}' )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs an email.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::text( 'first_name', __( 'First name (FIRSTNAME)', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                ->default( '{{ customer.first_name }}' ),
            Field::text( 'last_name', __( 'Last name (LASTNAME)', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                ->default( '{{ customer.last_name }}' ),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.email }}: the contact's email, {{ config.list }}: a Brevo list; keep {{ … }} as it is. */
        return __( '{{ config.email }} to {{ config.list }}', 'yaymatik-automation-for-woocommerce' );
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
     * No email, or a customer who unsubscribed from the store: skipped, and the run goes on.
     *
     * @param Scope $scope
     * @param array $config
     */
    protected function precheck( Scope $scope, array $config ): ?StepResult {
        $email = trim( self::render( $config['email'], $scope ) );
        if ( '' === $email ) {
            return StepResult::skipped( __( 'No email to send to Brevo.', 'yaymatik-automation-for-woocommerce' ) );
        }
        if ( ConsentStore::UNSUBSCRIBED === ConsentStore::status( $email ) ) {
            return StepResult::skipped( __( 'The customer unsubscribed from your store’s emails, so Brevo isn’t told about them.', 'yaymatik-automation-for-woocommerce' ) );
        }
        return null;
    }

    /**
     * `POST /contacts` with `updateEnabled`: a new contact joins the list, an existing one joins it too and keeps their status. A blank name leaves Brevo's as it is.
     *
     * @param Scope $scope
     * @param array $config
     */
    public function run( Scope $scope, array $config ): StepResult {
        $skip = $this->precheck( $scope, $config );
        if ( $skip ) {
            return $skip;
        }
        $email = trim( self::render( $config['email'], $scope ) );
        if ( ! is_email( $email ) ) {
            /* translators: %s: the email once its variables are filled in */
            return StepResult::failed( sprintf( __( '“%s” isn’t an email address.', 'yaymatik-automation-for-woocommerce' ), $email ) );
        }
        $account = AccountStore::find( (int) $config['account'] );
        if ( ! $account ) {
            return StepResult::failed( __( 'This step’s Brevo connection was deleted. Choose another one in the step.', 'yaymatik-automation-for-woocommerce' ) );
        }
        $sealed = (string) $account['secret'];
        $key    = SecretBox::open( $sealed );
        if ( null === $key ) {
            /* translators: %s: account name, e.g. "Acme Store" */
            return StepResult::failed( sprintf( __( 'Update the API key of “%s” in Integrations › Brevo.', 'yaymatik-automation-for-woocommerce' ), (string) $account['label'] ) );
        }
        $attributes = array_filter(
            [
                'FIRSTNAME' => self::render( $config['first_name'], $scope ),
                'LASTNAME'  => self::render( $config['last_name'], $scope ),
            ],
            'strlen'
        );
        $body       = [
            'email'         => $email,
            'listIds'       => [ (int) ( $config['list']['value'] ?? 0 ) ],
            'updateEnabled' => true,
        ];
        if ( $attributes ) {
            $body['attributes'] = $attributes;
        }
        $sent = OutgoingRequest::send(
            'POST',
            Brevo::API . 'contacts',
            [
                'api-key'      => $key,
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
            [ 'api-key' ]
        );
        if ( $sent['ok'] ) {
            Accounts::accepted( (int) $config['account'] );
            return StepResult::ok( [] )->with_detail( $sent['detail'] );
        }
        $answer = json_decode( $sent['body'], true );
        $reason = is_array( $answer ) ? (string) ( $answer['message'] ?? '' ) : '';
        if ( 401 === $sent['status'] && ! Brevo::unknown_ip( $reason ) ) {
            Accounts::refused( (int) $config['account'], $sealed );
        } elseif ( $sent['status'] > 0 && $sent['status'] < 500 && 401 !== $sent['status'] ) {
            // Any other refusal means Brevo took the key.
            Accounts::accepted( (int) $config['account'] );
        }
        $message = 0 === $sent['status'] ? $sent['message'] : $this->refusal( $sent['status'], $reason );

        $sent['detail']['line'] = $message;
        return StepResult::failed( $message, $sent['retry'] )->with_detail( $sent['detail'] );
    }

    /**
     * Brevo's refusal in plain words; a list that's gone asks to pick it again.
     *
     * @param int    $status
     * @param string $reason
     */
    private function refusal( int $status, string $reason ): string {
        if ( 404 === $status ) {
            return __( 'Brevo can’t find this list. Click Refresh and choose it again.', 'yaymatik-automation-for-woocommerce' );
        }
        return Brevo::error_message( $status, $reason );
    }
}
