<?php
namespace YayMatik\Tests\Unit\Core\Steps;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\ProCatalog;
use YayMatik\Workflow\ModuleRegistry;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Actions\AddOrderNote;
use YayMatik\Workflow\Actions\ChangeOrderStatus;
use YayMatik\Workflow\Actions\GenerateCoupon;
use YayMatik\Workflow\Actions\SendEmail;
use YayMatik\Workflow\Actions\SendInternalEmail;
use YayMatik\Workflow\Actions\SetVariable;
use YayMatik\Workflow\Actions\Stop;
use YayMatik\Workflow\Actions\Wait;
use YayMatik\Workflow\Conditions\Criteria;
use YayMatik\Workflow\Conditions\SwitchCases;
use YayMatik\Workflow\Core\Steps\Condition;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepIcons;
use YayMatik\Workflow\Triggers\Interval;
use YayMatik\Workflow\Triggers\OrderCreated;
use YayMatik\Workflow\Triggers\OrderNoteAdded;
use YayMatik\Workflow\Triggers\OrderPaid;
use YayMatik\Workflow\Triggers\OrderRefunded;
use YayMatik\Workflow\Triggers\OrderStatusChanged;
use YayMatik\Workflow\Triggers\ReviewPosted;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The declarative step contract, for each core step. */
final class StepContractTest extends TestCase {


    /** @return Step[] Keyed by id: core's, then Pro's when the run loads them. */
    private static function steps(): array {
        $steps = [];
        foreach ( [ new Interval(), new OrderCreated(), new OrderStatusChanged(), new OrderPaid(), new OrderRefunded(), new OrderNoteAdded(), new ReviewPosted(), new Criteria(), new SendEmail(), new SendInternalEmail(), new ChangeOrderStatus(), new AddOrderNote(), new GenerateCoupon(), new Wait(), new SetVariable(), new Stop(), new SwitchCases() ] as $step ) {
            $steps[ $step->id() ] = $step;
        }
        return $steps + array_intersect_key( ModuleRegistry::steps( ModuleRegistry::from( ModuleRegistry::classes() ) ), ProCatalog::STEPS );
    }

    public function steps_provider(): array {
        return array_map( fn( Step $step ) => [ $step ], self::steps() );
    }

    /**
     * @dataProvider steps_provider
     *
     * @param Step $step
     */
    public function test_declares_its_identity( Step $step ): void {
        $this->assertNotSame( '', $step->label() );
        $this->assertNotSame( '', $step->description() );
        $this->assertContains( $step->on_error(), [ Step::ON_ERROR_STOP, Step::ON_ERROR_CONTINUE ] );
    }

    /**
     * @dataProvider steps_provider
     *
     * @param Step $step
     */
    public function test_a_condition_has_yes_and_no_and_other_steps_no_handles( Step $step ): void {
        $handles = $step->handles( $step->sanitize( [] ) );
        if ( $step instanceof Condition ) {
            $this->assertSame( [ 'then', 'otherwise' ], array_keys( $handles ) );
            $this->assertSame( [ 'Yes', 'No' ], array_values( $handles ) );
        } elseif ( Step::KIND_CONDITION === $step->kind() ) {
            // Switch and A/B split: paths from their settings, at least one with the defaults.
            $this->assertNotSame( [], $handles );
        } else {
            $this->assertSame( [], $handles );
        }
        $this->assertNotInstanceOf( Container::class, $step );
    }

    /**
     * @dataProvider steps_provider
     *
     * @param Step $step
     */
    public function test_icon_is_a_name_from_core_list( Step $step ): void {
        $this->assertContains( $step->icon(), StepIcons::NAMES, $step->icon() . ' is not in StepIcons::NAMES' );
        $this->assertMatchesRegularExpression( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $step->icon(), 'a name, never SVG or a URL' );
    }

    public function test_icon_list_holds_only_names(): void {
        $this->assertSame( array_values( array_unique( StepIcons::NAMES ) ), StepIcons::NAMES );
        foreach ( StepIcons::NAMES as $name ) {
            $this->assertMatchesRegularExpression( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $name );
        }
    }

    /**
     * @dataProvider steps_provider
     *
     * @param Step $step
     */
    public function test_fields_have_unique_keys_and_summary_names_only_them( Step $step ): void {
        $keys = array_map( fn( Field $field ) => $field->key(), $step->fields() );
        $this->assertSame( array_unique( $keys ), $keys );

        $config = array_map( fn( string $key ) => 'config.' . $key, $keys );
        $this->assertSame( [], array_diff( ( new Template() )->placeholders( $step->summary() ), $config ), 'summary placeholders are {{ config.<field key> }}' );
        $this->assertStringNotContainsString( '%', $step->summary(), 'no % placeholders' );
    }

    /**
     * @dataProvider steps_provider
     *
     * @param Step $step
     */
    public function test_outputs_are_typed( Step $step ): void {
        $this->assertIsArray( $step->outputs( $step->sanitize( [] ) ) );
        foreach ( $step->outputs( $step->sanitize( [] ) ) as $key => $output ) {
            $this->assertMatchesRegularExpression( '/^[a-z_]+$/', $key );
            $this->assertNotSame( '', $output['label'] );
            $this->assertInstanceOf( Type::class, $output['type'] );
        }
    }

    public function test_outputs_are_what_run_history_shows(): void {
        $outputs = array_map( fn( Step $step ) => array_keys( $step->outputs( $step->sanitize( [] ) ) ), array_diff_key( self::steps(), ProCatalog::STEPS ) );

        $this->assertSame(
            [
                'interval'             => [],
                'order_created'        => [],
                'order_status_changed' => [],
                'order_paid'           => [],
                'order_refunded'       => [],
                'order_note_added'     => [],
                'review_posted'        => [],
                'condition'            => [ 'result' ],
                'send_email'           => [ 'to' ],
                'send_internal_email'  => [ 'to' ],
                'change_order_status'  => [ 'from', 'to' ],
                'add_order_note'       => [ 'type' ],
                'generate_coupon'      => [ 'code', 'amount', 'expires_at', 'box' ],
                'wait'                 => [],
                'set_variable'         => [ 'value' ],
                'stop'                 => [],
                'switch'               => [],
            ],
            $outputs
        );
        $this->assertSame(
            [ 'yes', 'no' ],
            array_keys( self::steps()['condition']->outputs( [] )['result']['options'] )
        );
    }

    public function test_email_from_is_a_notice(): void {
        $steps = self::steps();

        $from = $steps['send_internal_email']->fields()[0];
        $this->assertSame( 'from', $from->key() );
        $this->assertSame( Field::NOTICE, $from->type() );
        // Site title "Tom &amp; Jerry&#039;s" (stored escaped) and no sender address: the admin's.
        $this->assertSame( "Tom & Jerry's <admin@shop.test>", $from->to_array()['text'], 'the WooCommerce sender, as plain text' );
        $this->assertArrayNotHasKey( 'from', $steps['send_internal_email']->sanitize( [ 'from' => 'x@y.z' ] ) );
    }

    public function test_recipients_take_no_variables(): void {
        $recipients = self::steps()['send_internal_email']->fields()[1];
        $this->assertArrayNotHasKey( 'variables', $recipients->to_array() );
    }

    /**
     * @dataProvider steps_provider
     *
     * @param Step $step
     */
    public function test_sanitize_never_fails_and_is_stable( Step $step ): void {
        $junk = [ null, true, 3, 'text', [], [ 'x' ] ];
        foreach ( $step->fields() as $field ) {
            foreach ( [ [ 'x' ], new \stdClass(), true, 7, null ] as $value ) {
                $junk[] = [ $field->key() => $value ];
            }
        }
        foreach ( $junk as $raw ) {
            $config = $step->sanitize( $raw );
            $this->assertSame( $config, $step->sanitize( $config ), 'sanitizing twice changes nothing' );
            $result = $step->validate( $config );
            $this->assertTrue( true === $result || $result instanceof \WP_Error );
        }
    }

    /**
     * @dataProvider steps_provider
     *
     * @param Step $step
     */
    public function test_errors_name_a_field_of_the_step( Step $step ): void {
        $keys = array_map( fn( Field $field ) => $field->key(), $step->fields() );
        $bad  = [
            'order_status_changed'         => [ 'to' => [ 'gone' ] ],
            'condition'                    => [
                'rules' => [
                    [
                        'field'    => 'order.total',
                        'operator' => 'equal',
                    ],
                ],
            ],
            'send_internal_email'          => [ 'recipients' => 'bad' ],
            'send_email'                   => [ 'to' => 'a@x.com, b@x.com' ],
            'change_order_status'          => [],
            'customer_total_spend_reaches' => [],
            'add_order_note'               => [ 'note' => '' ],
            'update_order_meta'            => [ 'key' => '' ],
            'update_customer_meta'         => [ 'key' => '' ],
            'change_customer_role'         => [ 'role' => '' ],
            'resend_wc_email'              => [ 'email' => '' ],
            'send_http_request'            => [ 'url' => '' ],
            'send_to_zapier_make'          => [ 'url' => '' ],
            'send_slack_message'           => [ 'url' => '' ],
            'send_discord_message'         => [ 'url' => '' ],
            'send_google_chat_message'     => [ 'url' => '' ],
            'send_telegram_message'        => [ 'account' => 0 ],
            'add_mailchimp_contact'        => [ 'account' => 0 ],
            'add_mailchimp_tags'           => [ 'account' => 0 ],
            'add_brevo_contact'            => [ 'account' => 0 ],
            'send_twilio_sms'              => [ 'account' => 0 ],
            'wait_until'                   => [ 'hour' => '9' ],
            'interval'                     => [],
            'set_variable'                 => [ 'name' => '' ],
            'switch'                       => [],
            'ab_split'                     => [ 'variants' => [] ],
            'wait'                         => [
                'delay' => [
                    'value' => 0,
                    'unit'  => 'days',
                ],
            ],
        ];
        if ( ! isset( $bad[ $step->id() ] ) ) {
            $this->assertTrue( $step->validate( $step->sanitize( [] ) ) );
            return;
        }

        $error = $step->validate( $step->sanitize( $bad[ $step->id() ] ) );
        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertContains( $error->get_error_data()['field'] ?? null, $keys );
    }

    public function test_status_error_names_the_list_it_is_in(): void {
        $step = new OrderStatusChanged();
        $this->assertSame( 'from', $step->validate( $step->sanitize( [ 'from' => [ 'gone' ] ] ) )->get_error_data()['field'] );
        $this->assertSame( 'to', $step->validate( $step->sanitize( [ 'to' => [ 'gone' ] ] ) )->get_error_data()['field'] );
    }
}
