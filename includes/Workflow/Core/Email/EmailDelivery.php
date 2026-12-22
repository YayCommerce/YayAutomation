<?php
namespace YayMatik\Workflow\Core\Email;

use YayMatik\Workflow\Core\Consent\Consent;
use YayMatik\Workflow\Core\Consent\OptIn;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one email step's email at run time: recipient, consent check, link, send, output `to`.
 */
final class EmailDelivery {

    /** @var UnsubscribeLink|null Null = from the stored secret, when first needed. */
    private $links;

    /** @var callable fn( string $email ): ?string, as `ConsentStore::status()`. */
    private $consent;

    /** @var callable fn(): bool, as `OptIn::on()`. */
    private $opt_in;

    /**
     * @param UnsubscribeLink|null $links   Null = with the stored secret.
     * @param callable|null        $consent fn( string $email ): ?string; null = `ConsentStore::status()`.
     * @param callable|null        $opt_in  fn(): bool; null = `OptIn::on()`.
     */
    public function __construct( ?UnsubscribeLink $links = null, ?callable $consent = null, ?callable $opt_in = null ) {
        $this->links   = $links;
        $this->consent = $consent ?? [ ConsentStore::class, 'status' ];
        $this->opt_in  = $opt_in ?? [ OptIn::class, 'on' ];
    }

    /**
     * @param EmailStep $step
     * @param array     $config
     * @param Scope     $scope
     * @throws \YayMatik\Workflow\Core\Consent\ConsentUnavailable When the consent read fails: the Executor retries.
     */
    public function deliver( EmailStep $step, array $config, Scope $scope ): StepResult {
        $to = $step->email_recipient( $config, $scope );
        if ( '' === $to ) {
            return StepResult::failed( __( 'No valid email address.', 'yaymatik-automation-for-woocommerce' ) );
        }
        if ( self::went( $scope ) ) {
            return StepResult::ok( [ 'to' => $to ] );
        }
        // A transactional-only workflow emails every customer, unsubscribed or not, with no link to unsubscribe.
        $marketing = EmailStep::AUDIENCE_CUSTOMER === $step->email_audience() && ! $scope->is_transactional();
        // Opt-in is the customer's to give: an address typed in To (a partner, a supplier) is held back only by an unsubscribe.
        $block = $marketing ? Consent::delivery_block( ( $this->consent )( $to ), ( $this->opt_in )() && self::is_customer( $to, $scope ) ) : null;
        if ( null !== $block ) {
            return StepResult::skipped( $block );
        }

        $email = $step->compose_email( $config, $scope, EmailStep::MODE_SEND, $marketing ? $this->links()->url( $to ) : '' );
        // Built, so an error in it shows; a test run sends nothing, so no delivery mark.
        if ( $scope->is_test() ) {
            return StepResult::ok( [ 'to' => $to ] );
        }
        if ( ! self::send( $to, $email, $scope->step_key() ) ) {
            return StepResult::failed( __( 'Couldn’t send the email.', 'yaymatik-automation-for-woocommerce' ), true );
        }
        return StepResult::ok( [ 'to' => $to ] );
    }

    /**
     * Whether the address is the run's customer's (in a For each, the loop item's), by address, not by how To was written.
     * A run with no customer has none; a customer that can't be read counts as the recipient.
     *
     * @param string $to Normalized.
     * @param Scope  $scope
     */
    private static function is_customer( string $to, Scope $scope ): bool {
        try {
            if ( null === $scope->get( CustomerData::ID ) ) {
                return false;
            }
            return UnsubscribeLink::normalize( (string) $scope->get( CustomerData::ID . '.email' ) ) === $to;
        } catch ( \Throwable $e ) {
            return true;
        }
    }

    /**
     * Whether an earlier try of this step already got its mail accepted; a failed mark doesn't count.
     *
     * @param Scope $scope
     */
    public static function went( Scope $scope ): bool {
        $status = $scope->reopened()['delivery']['status'] ?? null;
        return null !== $status && ! in_array( $status, [ DeliveryStatus::FAILED, DeliveryStatus::BOUNCED ], true );
    }

    /**
     * Sends through WooCommerce's mailer (its sender name and address), marked with the step's key or `TEST`.
     *
     * @param string|string[] $to
     * @param array           $email `EmailStep::compose_email()` output.
     * @param string          $mark
     */
    public static function send( $to, array $email, string $mark ): bool {
        $email['headers'] .= DeliveryStatus::header( $mark );
        $sent              = self::dispatch( $to, $email );
        if ( $sent ) {
            DeliveryStatus::sent( $mark, $to );
        }
        return $sent;
    }

    /**
     * @param string|string[] $to
     * @param array           $email
     */
    private static function dispatch( $to, array $email ): bool {
        if ( empty( $email['raw'] ) ) {
            return (bool) WC()->mailer()->send( $to, $email['subject'], $email['body'], $email['headers'] );
        }
        // A plugin's own HTML document: WooCommerce would inline its email styles into it.
        $as_built = fn() => fn( $content ) => $content;
        add_filter( 'woocommerce_mail_style_inline_callback', $as_built );
        try {
            return (bool) WC()->mailer()->send( $to, $email['subject'], $email['body'], $email['headers'] );
        } finally {
            remove_filter( 'woocommerce_mail_style_inline_callback', $as_built );
        }
    }

    private function links(): UnsubscribeLink {
        $this->links = $this->links ?? UnsubscribeLink::from_options();
        return $this->links;
    }
}
