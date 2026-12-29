<?php
namespace YayMatik\Workflow\Core\Email;

use YayMatik\Workflow\Core\Consent\Consent;
use YayMatik\Workflow\Core\Consent\OptIn;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Extension\Run\Handovers;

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

    /** @var callable fn( int $workflow_id ): string[], as `Handovers::held_by()`. */
    private $held;

    /**
     * @param UnsubscribeLink|null $links   Null = with the stored secret.
     * @param callable|null        $consent fn( string $email ): ?string; null = `ConsentStore::status()`.
     * @param callable|null        $opt_in  fn(): bool; null = `OptIn::on()`.
     * @param callable|null        $held    fn( int $workflow_id ): string[]; null = `Handovers::held_by()`.
     */
    public function __construct( ?UnsubscribeLink $links = null, ?callable $consent = null, ?callable $opt_in = null, ?callable $held = null ) {
        $this->links   = $links;
        $this->consent = $consent ?? [ ConsentStore::class, 'status' ];
        $this->opt_in  = $opt_in ?? [ OptIn::class, 'on' ];
        $this->held    = $held ?? [ Handovers::class, 'held_by' ];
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
        // An address typed in To (a partner, a supplier) is held back only by an unsubscribe; anything rendered from data,
        // even with no customer in the run, must have opted in. By how To was written, not by address: the typed one
        // equal to the customer's is still typed.
        $block = $marketing ? Consent::delivery_block( ( $this->consent )( $to ), ( $this->opt_in )() && ! $step->email_recipient_typed( $config ) ) : null;
        if ( null !== $block ) {
            return StepResult::skipped( $block );
        }

        $email = $step->compose_email( $config, $scope, EmailStep::MODE_SEND, $marketing ? $this->links()->url( $to ) : '' );
        // Built, so an error in it shows; a test run sends nothing, so no delivery mark.
        if ( $scope->is_test() ) {
            return StepResult::ok( [ 'to' => $to ] );
        }
        $send = [
            'to'          => $to,
            'audience'    => $step->email_audience(),
            'workflow_id' => $scope->workflow_id(),
            'features'    => ( $this->held )( $scope->workflow_id() ),
            'mark'        => $scope->step_key(),
        ];
        /**
         * Why this email must not go now, e.g. a plugin's own sending limit for a feature the workflow holds; '' sends it.
         * A reason skips the step and shows in run detail. Not asked on a test run.
         *
         * @param string $reason
         * @param array  $send `to`, `audience`, `workflow_id`, `features` (the §7.1 features the workflow holds now), `mark`.
         */
        $hold = apply_filters( 'yaymatik_email_hold', '', $send );
        if ( is_string( $hold ) && '' !== $hold ) {
            return StepResult::skipped( $hold );
        }
        if ( ! self::send( $to, $email, $scope->step_key() ) ) {
            return StepResult::failed( __( 'Couldn’t send the email.', 'yaymatik-automation-for-woocommerce' ), true );
        }
        /**
         * The email went: a plugin counts it toward its own limit. Once per step, not again on a retry of a sent step.
         *
         * @param array $send As `yaymatik_email_hold`.
         */
        do_action( 'yaymatik_email_sent', $send );
        return StepResult::ok( [ 'to' => $to ] );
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
