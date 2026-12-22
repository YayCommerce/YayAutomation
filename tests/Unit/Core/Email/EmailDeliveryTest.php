<?php
namespace YayMatik\Tests\Unit\Core\Email;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeMailer;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Email\EmailDelivery;
use YayMatik\Workflow\Core\Email\EmailStep;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\DataItems\CustomerData;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/fake-wc.php';

/** Run-time sending for any email step: recipient, unsubscribed, link, send, `to`. */
final class EmailDeliveryTest extends TestCase {

    /** @var string[] */
    private $unsubscribed = [ 'gone@example.test' ];

    /** @var array|null What the step got: [ unsubscribe, test ]. */
    private $composed = null;

    protected function setUp(): void {
        FakeMailer::$current = new FakeMailer();
    }

    private function delivery(): EmailDelivery {
        return new EmailDelivery( new UnsubscribeLink( 'secret' ), fn( string $email ) => in_array( $email, $this->unsubscribed, true ) ? 'unsubscribed' : null );
    }

    /**
     * @param string $audience
     * @param string $to
     * @param bool   $raw
     */
    private function step( string $audience, string $to, bool $raw = false ): EmailStep {
        $test = $this;
        return new class( $audience, $to, $raw, $test ) implements EmailStep {
            /** @var string */
            private $audience;
            /** @var string */
            private $to;
            /** @var bool */
            private $raw;
            /** @var EmailDeliveryTest */
            private $test;

            /**
             * @param string            $audience
             * @param string            $to
             * @param bool              $raw
             * @param EmailDeliveryTest $test
             */
            public function __construct( string $audience, string $to, bool $raw, EmailDeliveryTest $test ) {
                $this->audience = $audience;
                $this->to       = $to;
                $this->raw      = $raw;
                $this->test     = $test;
            }

            public function email_audience(): string {
                return $this->audience;
            }

            /**
             * @param array  $config
             * @param Values $values
             * @param string $mode
             * @param string $unsubscribe
             */
            public function compose_email( array $config, Values $values, string $mode, string $unsubscribe ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- EmailStep's signature.
                $this->test->composed( $unsubscribe, $mode );
                return [
                    'subject' => 'Hi',
                    'heading' => 'Hi',
                    'body'    => '<p>Body</p>',
                    'headers' => "Content-Type: text/html\r\n",
                    'raw'     => $this->raw,
                ];
            }

            /**
             * @param array  $config
             * @param Values $values
             */
            public function email_recipient( array $config, Values $values ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- EmailStep's signature.
                return $this->to;
            }
        };
    }

    /**
     * @param string $unsubscribe
     * @param string $mode
     */
    public function composed( string $unsubscribe, string $mode ): void {
        $this->composed = [ $unsubscribe, $mode ];
    }

    public function test_a_customer_email_gets_its_unsubscribe_link_and_outputs_to(): void {
        $result = $this->delivery()->deliver( $this->step( 'customer', 'ann@example.test' ), [], new Scope() );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame( [ 'to' => 'ann@example.test' ], $result->outputs() );
        $this->assertSame( [ ( new UnsubscribeLink( 'secret' ) )->url( 'ann@example.test' ), 'send' ], $this->composed );
        $this->assertSame( [ 'ann@example.test', 'Hi', '<p>Body</p>' ], FakeMailer::$current->sent[0] );
    }

    public function test_a_staff_email_has_no_link_and_ignores_the_unsubscribe_list(): void {
        $result = $this->delivery()->deliver( $this->step( 'staff', 'gone@example.test' ), [], new Scope() );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame( [ '', 'send' ], $this->composed, 'a real send without a link, not a preview' );
    }

    public function test_a_transactional_workflow_emails_an_unsubscribed_customer_with_no_link_and_reads_no_consent(): void {
        $scope = new Scope();
        $scope->set_transactional( true );
        $read     = 0;
        $delivery = new EmailDelivery(
            new UnsubscribeLink( 'secret' ),
            function () use ( &$read ) {
                ++$read;
                return 'unsubscribed';
            }
        );

        $result = $delivery->deliver( $this->step( 'customer', 'gone@example.test' ), [], $scope );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame( [ '', 'send' ], $this->composed );
        $this->assertSame( 0, $read, 'no consent read: a failed one can’t hold it up' );
        $this->assertSame( 'gone@example.test', FakeMailer::$current->sent[0][0] );
    }

    public function test_an_unsubscribed_customer_is_skipped_and_nothing_is_built(): void {
        $result = $this->delivery()->deliver( $this->step( 'customer', 'gone@example.test' ), [], new Scope() );

        $this->assertTrue( $result->is_skipped() );
        $this->assertSame( 'The customer unsubscribed from these emails.', $result->message() );
        $this->assertNull( $this->composed );
        $this->assertSame( [], FakeMailer::$current->sent );
    }

    /**
     * A scope whose customer is `customer@example.test` (a trigger fact), with a loop over another customer when asked,
     * no customer, or one that was deleted.
     *
     * @param string $customer `trigger`, `loop`, `none` or `gone`.
     */
    private static function customer_scope( string $customer ): Scope {
        $entities = [ 'customer' => new CustomerData( fn() => [], fn() => null ) ];
        $resolver = new RefResolver( [ 'customer' => fn( string $id ) => 'order:8' === $id ? new FakeOrder( [ 'billing_email' => 'Looped@Example.test' ] ) : null ] );
        $trigger  = [
            'trigger' => 'none' === $customer ? [] : [ 'customer' => 'gone' === $customer ? new Ref( 'customer', 'order:404' ) : [ 'email' => 'Customer@Example.test' ] ],
        ];
        $scope    = new Scope( $trigger, $resolver, $entities );
        if ( 'loop' === $customer ) {
            $scope->set_loop( [ new Ref( 'customer', 'order:8' ) ], 1 );
        }
        return $scope;
    }

    /**
     * @dataProvider opt_in_table
     * @param string      $to            The rendered recipient.
     * @param string      $customer      As `customer_scope()`.
     * @param string|null $status        The recipient's stored status.
     * @param bool        $opt_in
     * @param bool        $transactional
     * @param string|null $skipped       The Skipped reason, or null = sent.
     */
    public function test_opt_in_holds_back_only_the_runs_customer_and_unsubscribe_every_recipient( string $to, string $customer, ?string $status, bool $opt_in, bool $transactional, ?string $skipped ): void {
        $scope = self::customer_scope( $customer );
        $scope->set_transactional( $transactional );
        $delivery = new EmailDelivery( new UnsubscribeLink( 'secret' ), fn() => $status, fn() => $opt_in );

        $result = $delivery->deliver( $this->step( 'customer', $to ), [], $scope );

        $this->assertSame( $skipped, $result->is_skipped() ? $result->message() : null );
        $this->assertCount( null === $skipped ? 1 : 0, FakeMailer::$current->sent );
    }

    public function opt_in_table(): array {
        $no_opt_in = 'The customer hasn’t opted in to marketing emails.';
        $unsub     = 'The customer unsubscribed from these emails.';
        return [
            'the customer, not opted in'                => [ 'customer@example.test', 'trigger', null, true, false, $no_opt_in ],
            'the customer, opted in'                    => [ 'customer@example.test', 'trigger', 'subscribed', true, false, null ],
            'the customer, mode off'                    => [ 'customer@example.test', 'trigger', null, false, false, null ],
            'the customer, unsubscribed, mode off'      => [ 'customer@example.test', 'trigger', 'unsubscribed', false, false, $unsub ],
            'the customer, transactional'               => [ 'customer@example.test', 'trigger', 'unsubscribed', true, true, null ],
            'a fixed address'                           => [ 'partner@example.test', 'trigger', null, true, false, null ],
            'a fixed address that unsubscribed'         => [ 'partner@example.test', 'trigger', 'unsubscribed', true, false, $unsub ],
            'a fixed address equal to the customer’s'   => [ 'customer@example.test', 'trigger', null, true, false, $no_opt_in ],
            'no customer in the run'                    => [ 'partner@example.test', 'none', null, true, false, null ],
            'the loop item’s customer'                  => [ 'looped@example.test', 'loop', null, true, false, $no_opt_in ],
            'the trigger’s customer inside the loop'    => [ 'customer@example.test', 'loop', null, true, false, null ],
            'a customer that can’t be read: strict'     => [ 'partner@example.test', 'gone', null, true, false, $no_opt_in ],
        ];
    }

    public function test_a_staff_email_ignores_opt_in(): void {
        $delivery = new EmailDelivery( new UnsubscribeLink( 'secret' ), fn() => null, fn() => true );

        $this->assertTrue( $delivery->deliver( $this->step( 'staff', 'customer@example.test' ), [], self::customer_scope( 'trigger' ) )->is_ok() );
    }

    public function test_no_address_or_a_failed_send_fails(): void {
        $none                          = $this->delivery()->deliver( $this->step( 'customer', '' ), [], new Scope() );
        FakeMailer::$current->succeeds = false;
        $down                          = $this->delivery()->deliver( $this->step( 'customer', 'ann@example.test' ), [], new Scope() );

        $this->assertSame( 'No valid email address.', $none->message() );
        $this->assertTrue( $down->is_failed() );
        $this->assertSame( 'Couldn’t send the email.', $down->message() );
    }

    public function test_a_raw_document_is_sent_without_woocommerce_styles_inlined(): void {
        $seen                         = null;
        FakeMailer::$current->on_send = function () use ( &$seen ) {
            $seen = apply_filters( 'woocommerce_mail_style_inline_callback', 'inline', '<p>x</p>', null );
        };

        $this->delivery()->deliver( $this->step( 'customer', 'ann@example.test', true ), [], new Scope() );

        $this->assertIsCallable( $seen, 'kept as built while sending' );
        $this->assertSame( '<p>x</p>', $seen( '<p>x</p>' ) );
        $this->assertSame( 'inline', apply_filters( 'woocommerce_mail_style_inline_callback', 'inline', '', null ), 'removed after' );
    }
}
