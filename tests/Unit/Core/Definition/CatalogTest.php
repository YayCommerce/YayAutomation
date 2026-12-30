<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\Edition;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Definition\Catalog;
use YayMatik\Workflow\Core\Steps\StepIcons;
use YayMatik\Workflow\Core\Steps\StepRegistry;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The step catalog sent to the admin app: JSON-safe, camelCase. */
final class CatalogTest extends TestCase {

    private function steps(): array {
        return Catalog::steps( StepRegistry::all() );
    }

    public function test_each_step_keeps_its_v01_keys_first_then_the_contract(): void {
        $steps = $this->steps();

        $this->assertSame( [ 'kind', 'plugin', 'provides', 'category', 'label' ], array_slice( array_keys( $steps['order_created'] ), 0, 5 ) );
        $this->assertSame( [ 'kind', 'plugin', 'category', 'requires', 'label' ], array_slice( array_keys( $steps['add_order_note'] ), 0, 5 ) );
        foreach ( $steps as $id => $step ) {
            foreach ( [ 'kind', 'plugin', 'label', 'description', 'icon', 'summary', 'onError', 'handles', 'container', 'fields', 'outputs' ] as $key ) {
                $this->assertArrayHasKey( $key, $step, "$id.$key" );
            }
        }
        $this->assertSame( 'yaymatik', $steps['condition']['plugin'] );
    }

    public function test_each_step_sends_its_handles_in_order_and_whether_it_is_a_container(): void {
        $steps = $this->steps();

        $this->assertSame(
            [
                [
                    'id'    => 'then',
                    'label' => 'Yes',
                ],
                [
                    'id'    => 'otherwise',
                    'label' => 'No',
                ],
            ],
            $steps['condition']['handles']
        );
        $this->assertSame( [], $steps['add_order_note']['handles'] );
        $this->assertSame( [ 'for_each' ], array_keys( array_filter( array_map( fn( array $step ) => $step['container'], $steps ) ) ) );
        $this->assertSame(
            [
                [
                    'id'    => 'body',
                    'label' => 'Each item',
                ],
                [
                    'id'    => 'done',
                    'label' => 'After the last item',
                ],
            ],
            $steps['for_each']['handles']
        );
    }

    public function test_each_action_says_whether_it_has_effects(): void {
        $effects  = [
            'send_email'               => true,
            'send_internal_email'      => true,
            'resend_wc_email'          => true,
            'generate_coupon'          => true,
            'add_order_note'           => true,
            'change_order_status'      => true,
            'update_order_meta'        => true,
            'update_customer_meta'     => true,
            'change_customer_role'     => true,
            'call_workflow'            => true,
            'stop_waiting_runs'        => true,
            'send_http_request'        => true,
            'send_to_zapier_make'      => true,
            'send_slack_message'       => true,
            'send_discord_message'     => true,
            'send_google_chat_message' => true,
            'send_telegram_message'    => true,
            'add_mailchimp_contact'    => true,
            'add_mailchimp_tags'       => true,
            'add_brevo_contact'        => true,
            'send_twilio_sms'          => true,
            'add_order_tag'            => true,
            'remove_order_tag'         => true,
            'add_customer_tag'         => true,
            'remove_customer_tag'      => true,
            'unsubscribe_customer'     => true,
            'get_orders'               => false,
            'get_customers'            => false,
            'get_products'             => false,
            'get_coupons'              => false,
            'find_coupon'              => false,
            'set_variable'             => false,
            'for_each'                 => false,
            'stop'                     => false,
            'wait'                     => false,
            'wait_until'               => false,
        ];
        $sent     = array_map( fn( array $step ) => $step['effects'], array_filter( $this->steps(), fn( array $step ) => array_key_exists( 'effects', $step ) ) );
        $expected = array_intersect_key( $effects, $sent );
        ksort( $sent );
        ksort( $expected );

        $this->assertSame( $expected, $sent, 'a new action goes in this table' );
        $this->assertArrayNotHasKey( 'condition', $sent, 'only actions say it' );
    }

    public function test_plugins_and_step_identity_match_the_app_fixture(): void {
        $fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 4 ) . '/apps/admin-page/src/test/fixtures/' . ( YAYMATIK_TEST_LITE ? 'meta-lite.json' : 'meta.json' ) ), true )['automation']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a fixture in a test.
        $catalog = Catalog::to_client();

        $without_active = fn( array $plugins ) => array_map( fn( array $plugin ) => array_diff_key( $plugin, [ 'active' => true ] ), $plugins );
        $this->assertSame( $without_active( $fixture['plugins'] ), $without_active( $catalog['plugins'] ) );
        $identity       = fn( array $steps ) => array_map(
            fn( array $step ) => [
                'kind'   => $step['kind'],
                'plugin' => $step['plugin'],
                'keys'   => array_keys( $step ),
            ],
            $steps
        );
        $this->assertSame( $identity( $fixture['steps'] ), $identity( $catalog['steps'] ) );
    }

    public function test_it_is_plain_json_in_camel_case(): void {
        $steps = $this->steps();
        $this->assertIsString( wp_json_encode( $steps ), 'no closures or objects' );

        $keys = [];
        foreach ( $steps as $step ) {
            $keys = array_merge( $keys, array_keys( $step ) );
            foreach ( array_merge( $step['fields'], $step['outputs'] ) as $entry ) {
                $keys = array_merge( $keys, array_keys( $entry ), array_keys( $entry['showIf'] ?? [] ) );
                foreach ( $entry['options'] ?? [] as $option ) {
                    $keys = array_merge( $keys, array_keys( $option ) );
                }
            }
        }
        foreach ( array_unique( $keys ) as $key ) {
            $this->assertMatchesRegularExpression( '/^[a-z]+([A-Z][a-z]+)*$/', $key );
        }
    }

    public function test_fields_carry_widgets_and_options_as_value_label_lists(): void {
        $note = $this->steps()['add_order_note']['fields'];

        $this->assertSame( [ 'type', 'note' ], array_column( $note, 'key' ) );
        $this->assertSame(
            [
                [
                    'value' => 'private',
                    'label' => 'Private note',
                ],
                [
                    'value' => 'customer',
                    'label' => 'Note to customer',
                ],
            ],
            $note[0]['options']
        );
        $this->assertTrue( $note[1]['required'] );
        $this->assertSame( '{{ step }} needs a note.', $note[1]['requiredMessage'] );
        $this->assertTrue( $note[1]['variables'] );
        $this->assertSame( 'notice', $this->steps()['send_internal_email']['fields'][0]['type'] );
        $this->assertSame( 'pending', $this->steps()['change_order_status']['fields'][0]['options'][0]['value'], 'statuses read when the catalog is built' );
    }

    public function test_outputs_are_a_list_with_type_strings(): void {
        $steps = $this->steps();

        $this->assertSame(
            [
                [
                    'key'     => 'result',
                    'label'   => 'Result',
                    'type'    => 'enum',
                    'options' => [
                        [
                            'value' => 'yes',
                            'label' => 'Yes',
                        ],
                        [
                            'value' => 'no',
                            'label' => 'No',
                        ],
                    ],
                ],
            ],
            $steps['condition']['outputs']
        );
        $this->assertSame( 'list<string>', $steps['send_internal_email']['outputs'][0]['type'] );
        $this->assertSame( [ 'from', 'to' ], array_column( $steps['change_order_status']['outputs'], 'key' ) );
        $this->assertSame(
            [
                'key'   => 'box',
                'label' => 'Coupon box',
                'type'  => 'string',
                'block' => true,
            ],
            $steps['generate_coupon']['outputs'][3],
            'a block says so; its display callback stays on the server'
        );
        $this->assertArrayNotHasKey( 'block', $steps['generate_coupon']['outputs'][0] );
    }

    public function test_data_items_list_relations_apart_from_fields(): void {
        $order = array_column( DataRegistry::to_client(), null, 'id' )['order'];

        $this->assertSame(
            [
                [
                    'key'   => 'order.customer',
                    'label' => 'Customer',
                    'item'  => 'customer',
                ],
            ],
            $order['relations'],
            'one entity: a relation; a list (`order.items`) stays a field'
        );
        $this->assertNotContains( 'order.customer', array_column( $order['fields'], 'key' ) );
        $this->assertContains( 'order.items', array_column( $order['fields'], 'key' ) );
    }

    public function test_only_block_data_fields_say_so_and_they_are_not_conditional(): void {
        $fields = [];
        foreach ( DataRegistry::to_client() as $item ) {
            $fields += array_column( $item['fields'], null, 'key' );
        }
        $blocks = array_keys( array_filter( $fields, fn( array $field ) => ! empty( $field['block'] ) ) );

        $this->assertSame( Edition::keys( [ 'site.welcome_links', 'site.shop_button', 'site.account_button', 'site.reset_password_button', 'site.new_products', 'order.payment_button', 'order.cross_sell_products', 'order.upsell_products', 'order.review_products', 'cart.items', 'cart.restore_button' ] ), $blocks );
        $this->assertFalse( $fields['order.review_products']['conditional'] );
        if ( ! YAYMATIK_TEST_LITE ) {
            $this->assertSame( 'boolean', $fields['order.has_cross_sells']['type'] );
            $this->assertTrue( $fields['order.has_cross_sells']['conditional'] );
            $this->assertSame( 'number', $fields['customer.paid_order_count']['type'] );
        }
    }

    public function test_search_lists_send_their_kind_and_no_values(): void {
        $fields = [];
        foreach ( DataRegistry::to_client() as $item ) {
            $fields += array_column( $item['fields'], null, 'key' );
        }
        $searched = [
            'order.product_ids'              => 'product',
            'order.category_ids'             => 'category',
            'order.coupon_codes'             => 'coupon',
            'customer.purchased_product_ids' => 'product',
        ];
        foreach ( array_intersect_key( $searched, array_flip( Edition::keys( array_keys( $searched ) ) ) ) as $key => $search ) {
            $this->assertSame( $search, $fields[ $key ]['search'], $key );
            $this->assertArrayNotHasKey( 'options', $fields[ $key ], $key );
        }
        $this->assertArrayNotHasKey( 'search', $fields['order.total'] );
    }

    public function test_data_items_name_a_step_icon(): void {
        foreach ( DataRegistry::to_client() as $item ) {
            $this->assertContains( $item['icon'], StepIcons::NAMES, $item['id'] );
        }
    }
}
