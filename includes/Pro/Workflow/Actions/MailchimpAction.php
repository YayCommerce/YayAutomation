<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\Mailchimp;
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

/** A Mailchimp step on one contact of an audience; customers who unsubscribed from the store are skipped. */
abstract class MailchimpAction extends Action {

    // Mailchimp's longest tag name.
    private const TAG_LENGTH = 100;

    private const MAX_TAGS = 50;

    // A contact who unsubscribed, bounced or asked to be forgotten: Mailchimp won't add them again.
    private const GONE = [ 'Member In Compliance State', 'Forgotten Email Not Subscribed' ];

    /**
     * The step's requests to the contact's address in the audience, sent in turn until one fails.
     *
     * @param array  $config
     * @param string $email
     * @param string $member
     * @param Scope  $scope
     * @return array[]
     */
    abstract protected function requests( array $config, string $email, string $member, Scope $scope ): array;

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
            Field::account( __( 'Connection', 'yaymatik-automation-for-woocommerce' ), Mailchimp::ID )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Mailchimp connection.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select( 'audience', __( 'Audience', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'audiences' )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs an audience.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::text( 'email', __( 'Email', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                ->default( '{{ customer.email }}' )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs an email.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    /**
     * Tags added to the contact; the step's form draws them.
     *
     * @param string $help
     */
    protected static function tags_field( string $help ): Field {
        return Field::inputs( 'tags', __( 'Tags', 'yaymatik-automation-for-woocommerce' ) )->help( $help );
    }

    /**
     * Each tag added, existing ones untouched.
     *
     * @param string[] $tags
     */
    protected static function tag_body( array $tags ): array {
        return [
            'tags' => array_map(
                fn( string $tag ) => [
                    'name'   => $tag,
                    'status' => 'active',
                ],
                $tags
            ),
        ];
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config         = parent::sanitize( $config );
        $config['tags'] = self::clean_tags( $config['tags'] );
        return $config;
    }

    /**
     * Tag names as typed, trimmed and cut to Mailchimp's length; blanks and repeats (any case) dropped.
     *
     * @param array $tags
     */
    private static function clean_tags( array $tags ): array {
        $clean = [];
        foreach ( $tags as $tag ) {
            $tag = is_scalar( $tag ) ? trim( mb_substr( sanitize_text_field( (string) $tag ), 0, self::TAG_LENGTH ) ) : '';
            if ( '' !== $tag && ! in_array( mb_strtolower( $tag ), array_map( 'mb_strtolower', $clean ), true ) && count( $clean ) < self::MAX_TAGS ) {
                $clean[] = $tag;
            }
        }
        return $clean;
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
            return StepResult::skipped( __( 'No email to send to Mailchimp.', 'yaymatik-automation-for-woocommerce' ) );
        }
        if ( ConsentStore::UNSUBSCRIBED === ConsentStore::status( $email ) ) {
            return StepResult::skipped( __( 'The customer unsubscribed from your store’s emails, so Mailchimp isn’t told about them.', 'yaymatik-automation-for-woocommerce' ) );
        }
        return null;
    }

    /**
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
            return StepResult::failed( __( 'This step’s Mailchimp connection was deleted. Choose another one in the step.', 'yaymatik-automation-for-woocommerce' ) );
        }
        $sealed = (string) $account['secret'];
        $key    = (string) SecretBox::open( $sealed );
        if ( '' === Mailchimp::data_center( $key ) ) {
            /* translators: %s: account name, e.g. "main (us21)" */
            return StepResult::failed( sprintf( __( 'Update the API key of “%s” in Integrations › Mailchimp.', 'yaymatik-automation-for-woocommerce' ), (string) $account['label'] ) );
        }
        $member  = 'lists/' . rawurlencode( (string) ( $config['audience']['value'] ?? '' ) ) . '/members/' . Mailchimp::subscriber_hash( $email );
        $details = [];
        foreach ( $this->requests( $config, $email, $member, $scope ) as list( $method, $path, $body ) ) {
            $sent      = OutgoingRequest::send(
                $method,
                Mailchimp::url( $key, $path ),
                [
                    'Authorization' => Mailchimp::authorization( $key ),
                    'Content-Type'  => 'application/json',
                ],
                (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
                []
            );
            $details[] = $sent['detail'];
            if ( ! $sent['ok'] ) {
                return $this->refused( $sent, $details, (int) $config['account'], $sealed );
            }
        }
        Accounts::accepted( (int) $config['account'] );
        return StepResult::ok( [] )->with_detail( self::joined( $details ) );
    }

    /**
     * Mailchimp's refusal in plain words: a contact it won't add again is a skip, a refused key asks for it again in Integrations.
     *
     * @param array   $sent
     * @param array[] $details
     * @param int     $account_id
     * @param string  $sealed
     */
    private function refused( array $sent, array $details, int $account_id, string $sealed ): StepResult {
        $answer = json_decode( $sent['body'], true );
        $title  = is_array( $answer ) ? (string) ( $answer['title'] ?? '' ) : '';
        $detail = is_array( $answer ) ? (string) ( $answer['detail'] ?? '' ) : '';
        if ( in_array( $title, self::GONE, true ) ) {
            Accounts::accepted( $account_id );
            $details[ count( $details ) - 1 ]['line'] = $detail;
            return StepResult::skipped( __( 'This person unsubscribed from the audience in Mailchimp, bounced or asked to be forgotten, so Mailchimp won’t add them again.', 'yaymatik-automation-for-woocommerce' ) )->with_detail( self::joined( $details ) );
        }
        if ( 401 === $sent['status'] ) {
            Accounts::refused( $account_id, $sealed );
        } elseif ( $sent['status'] > 0 && $sent['status'] < 500 ) {
            // Any other refusal means Mailchimp took the key.
            Accounts::accepted( $account_id );
        }
        $message = 0 === $sent['status'] ? $sent['message'] : $this->refusal( $sent['status'], $title, $detail );

        $details[ count( $details ) - 1 ]['line'] = $message;
        return StepResult::failed( $message, $sent['retry'] )->with_detail( self::joined( $details ) );
    }

    /**
     * A refusal the step explains itself, e.g. a contact not in the audience.
     *
     * @param int    $status
     * @param string $title
     * @param string $detail
     */
    protected function refusal( int $status, string $title, string $detail ): string {
        if ( 404 === $status ) {
            return __( 'Mailchimp can’t find this audience. Click Refresh and choose it again.', 'yaymatik-automation-for-woocommerce' );
        }
        return Mailchimp::error_message( $status, $title, $detail );
    }

    /**
     * Run history's detail of each request sent, as one.
     *
     * @param array[] $details
     */
    private static function joined( array $details ): array {
        if ( 1 === count( $details ) ) {
            return $details[0];
        }
        return [
            'line'     => implode( ' · ', array_column( $details, 'line' ) ),
            'request'  => implode( "\n\n", array_column( $details, 'request' ) ),
            'response' => implode( "\n\n", array_column( $details, 'response' ) ),
        ];
    }
}
