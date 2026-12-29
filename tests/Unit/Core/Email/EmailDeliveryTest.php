<?php
namespace YayMatik\Tests\Unit\Core\Email;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeMailer;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Email\EmailDelivery;
use YayMatik\Workflow\Core\Email\EmailStep;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;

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

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_filters']['yaymatik_email_hold'], $GLOBALS['yaymatik_test_filters']['yaymatik_email_sent'] );
    }

    private function delivery(): EmailDelivery {
        return new EmailDelivery( new UnsubscribeLink( 'secret' ), fn( string $email ) => in_array( $email, $this->unsubscribed, true ) ? 'unsubscribed' : null );
    }

    /**
     * @param string $audience
     * @param string $to      The rendered recipient.
     * @param bool   $raw
     * @param string $setting To as the step stores it.
     */
    private function step( string $audience, string $to, bool $raw = false, string $setting = '{{ customer.email }}' ): EmailStep {
        $test = $this;
        return new class( $audience, $to, $raw, $test, $setting ) implements EmailStep {
            /** @var string */
            private $audience;
            /** @var string */
            private $to;
            /** @var bool */
            private $raw;
            /** @var EmailDeliveryTest */
            private $test;
            /** @var string */
            private $setting;

            /**
             * @param string            $audience
             * @param string            $to
             * @param bool              $raw
             * @param EmailDeliveryTest $test
             * @param string            $setting
             */
            public function __construct( string $audience, string $to, bool $raw, EmailDeliveryTest $test, string $setting ) {
                $this->audience = $audience;
                $this->to       = $to;
                $this->raw      = $raw;
                $this->test     = $test;
                $this->setting  = $setting;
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

            /**
             * @param array $config
             */
            public function email_recipient_typed( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- EmailStep's signature.
                return false === strpos( $this->setting, '{{' );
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
     * @dataProvider opt_in_table
     * @param string      $to            The rendered recipient.
     * @param string      $setting       To as the step stores it.
     * @param string|null $status        The recipient's stored status.
     * @param bool        $opt_in
     * @param bool        $transactional
     * @param string|null $skipped       The Skipped reason, or null = sent.
     */
    public function test_opt_in_holds_back_every_recipient_but_a_typed_address_and_unsubscribe_every_one( string $to, string $setting, ?string $status, bool $opt_in, bool $transactional, ?string $skipped ): void {
        $scope = new Scope( [ 'trigger' => [ 'email' => 'Someone@Example.test' ] ] );
        $scope->set_transactional( $transactional );
        $delivery = new EmailDelivery( new UnsubscribeLink( 'secret' ), fn() => $status, fn() => $opt_in );

        $result = $delivery->deliver( $this->step( 'customer', $to, false, $setting ), [], $scope );

        $this->assertSame( $skipped, $result->is_skipped() ? $result->message() : null );
        $this->assertCount( null === $skipped ? 1 : 0, FakeMailer::$current->sent );
    }

    public function opt_in_table(): array {
        $no_opt_in = 'The customer hasn’t opted in to marketing emails.';
        $unsub     = 'The customer unsubscribed from these emails.';
        $customer  = '{{ customer.email }}';
        return [
            'the customer, not opted in'                  => [ 'customer@example.test', $customer, null, true, false, $no_opt_in ],
            'the customer, opted in'                      => [ 'customer@example.test', $customer, 'subscribed', true, false, null ],
            'the customer, mode off'                      => [ 'customer@example.test', $customer, null, false, false, null ],
            'the customer, unsubscribed, mode off'        => [ 'customer@example.test', $customer, 'unsubscribed', false, false, $unsub ],
            'the customer, transactional'                 => [ 'customer@example.test', $customer, 'unsubscribed', true, true, null ],
            'no customer in the run: {{ trigger.email }}' => [ 'someone@example.test', '{{ trigger.email }}', null, true, false, $no_opt_in ],
            'a variable inside other text'                => [ 'someone@example.test', 'x{{ trigger.email }}', null, true, false, $no_opt_in ],
            'a typed partner address'                     => [ 'partner@example.test', 'partner@example.test', null, true, false, null ],
            'a typed partner address that unsubscribed'   => [ 'partner@example.test', 'partner@example.test', 'unsubscribed', true, false, $unsub ],
            'a typed address equal to the customer’s'     => [ 'customer@example.test', 'Customer@Example.test', null, true, false, null ],
            'a typed address equal to the customer’s, unsub' => [ 'customer@example.test', 'Customer@Example.test', 'unsubscribed', true, false, $unsub ],
        ];
    }

    public function test_a_staff_email_ignores_opt_in(): void {
        $delivery = new EmailDelivery( new UnsubscribeLink( 'secret' ), fn() => null, fn() => true );

        $this->assertTrue( $delivery->deliver( $this->step( 'staff', 'customer@example.test' ), [], new Scope() )->is_ok() );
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

    public function test_a_plugin_holds_an_email_back_and_counts_one_that_went(): void {
        $asked = [];
        $sent  = [];
        add_filter(
            'yaymatik_email_hold',
            function ( string $reason, array $send ) use ( &$asked ): string {
                $asked[] = $send;
                return 'capped@example.test' === $send['to'] ? 'Weekly limit reached.' : $reason;
            }
        );
        add_action(
            'yaymatik_email_sent',
            function ( array $send ) use ( &$sent ): void {
                $sent[] = $send;
            }
        );
        $delivery = new EmailDelivery( new UnsubscribeLink( 'secret' ), fn() => null, null, fn( int $id ) => 7 === $id ? [ 'plugin_feature' ] : [] );
        $scope    = new Scope();
        $scope->set_workflow( 7 );

        $held = $delivery->deliver( $this->step( 'customer', 'capped@example.test' ), [], $scope );
        $went = $delivery->deliver( $this->step( 'customer', 'ann@example.test' ), [], $scope );

        $this->assertTrue( $held->is_skipped() );
        $this->assertSame( 'Weekly limit reached.', $held->message() );
        $this->assertTrue( $went->is_ok() );
        $this->assertCount( 1, FakeMailer::$current->sent );
        $this->assertSame( [ 'to', 'audience', 'workflow_id', 'features', 'mark' ], array_keys( $asked[1] ) );
        $this->assertSame( [ 7, [ 'plugin_feature' ], 'customer' ], [ $asked[1]['workflow_id'], $asked[1]['features'], $asked[1]['audience'] ] );
        $this->assertSame( [ 'ann@example.test' ], array_column( $sent, 'to' ), 'only the email that went' );
    }

    public function test_a_test_run_asks_no_plugin(): void {
        $asked = false;
        add_filter(
            'yaymatik_email_hold',
            function () use ( &$asked ): string {
                $asked = true;
                return 'held';
            }
        );
        $scope = new Scope();
        $scope->set_test( true );

        $result = $this->delivery()->deliver( $this->step( 'customer', 'ann@example.test' ), [], $scope );

        $this->assertTrue( $result->is_ok() );
        $this->assertFalse( $asked );
    }
}
