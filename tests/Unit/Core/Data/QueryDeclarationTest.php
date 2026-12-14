<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Extension\Register\ExtensionDataItem;
use YayMatik\Workflow\DataItems\OrderData;

/** Only core's and Pro's own definitions say how a field reads in SQL. */
final class QueryDeclarationTest extends TestCase {

    /** @var callable|null */
    private $filter = null;

    protected function tearDown(): void {
        if ( $this->filter ) {
            remove_filter( 'yaymatik_data_item_order_fields', $this->filter );
            $this->filter = null;
        }
    }

    public function test_core_fields_keep_their_declaration_and_others_have_none(): void {
        $fields = ( new OrderData() )->fields();
        $this->assertSame( [ 'column' => 'total' ], $fields['total']['query'] );
        $this->assertNull( $fields['subtotal']['query'] );
        $this->assertNull( $fields['items']['query'] );
    }

    public function test_the_app_is_told_which_fields_a_query_reads_but_not_how(): void {
        $client = array_column( DataRegistry::to_client(), null, 'id' )['order'];
        $fields = array_column( $client['fields'], null, 'key' );

        $this->assertTrue( $fields['order.total']['queryable'] );
        $this->assertArrayNotHasKey( 'queryable', $fields['order.subtotal'] );
        $this->assertStringNotContainsString( '"query"', (string) wp_json_encode( $client ) );
    }

    public function test_a_declaration_added_by_a_filter_is_dropped(): void {
        $this->filter = function ( array $fields ): array {
            $fields['subtotal']['query']   = [ 'column' => 'total' ];
            $fields['plugin_field']        = [
                'label' => 'x',
                'type'  => DataItem::TYPE_STRING,
                'value' => fn() => '',
                'query' => [ 'column' => 'status' ],
            ];
            return $fields;
        };
        add_filter( 'yaymatik_data_item_order_fields', $this->filter );
        $fields = ( new OrderData() )->fields();
        $this->assertNull( $fields['subtotal']['query'] );
        $this->assertNull( $fields['plugin_field']['query'] );
        $this->assertSame( [ 'column' => 'total' ], $fields['total']['query'] );
    }

    public function test_a_data_item_of_another_plugin_declares_none(): void {
        $item = new ExtensionDataItem(
            'acme',
            'acme_thing',
            [
                'label'       => 'Thing',
                'description' => 'A thing',
                'fields'      => [
                    'name' => [
                        'label' => 'Name',
                        'type'  => DataItem::TYPE_STRING,
                        'value' => fn() => '',
                        'query' => [ 'column' => 'total' ],
                    ],
                ],
            ]
        );
        $this->assertNull( $item->fields()['name']['query'] );
    }

    public function test_an_entity_field_source_reads_that_entity_only(): void {
        $source = FieldSource::entity( 'order' );
        $this->assertSame( 'Order total', $source->field( 'order.total' )['label'] );
        $this->assertNull( $source->field( 'customer.email' ) );
        $this->assertNull( $source->field( 'trigger.anything' ) );
        $this->assertNull( $source->field( 'steps.a.b' ) );
        $this->assertNull( $source->field( 'order.total.extra' ) );
    }
}
