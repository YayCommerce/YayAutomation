<?php
namespace YayMatik\Tests\Unit\Core\Templates;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Definition\WorkflowSettings;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** A workflow made from a template keeps the template's id: kept only for a template in the catalog, never changed after. */
final class TemplateIdTest extends TestCase {

    protected function tearDown(): void {
        global $wpdb;
        $wpdb = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    public function test_settings_read_the_id_or_null(): void {
        $this->assertSame( 'cart-reminder', WorkflowSettings::read( '{"template":"cart-reminder"}' )['template'] );
        foreach ( [ null, '', '{"runLimit":{"perHour":5,"perDay":null},"transactional":true}', '{"template":""}', '{"template":5}', '{"template":["cart-reminder"]}', '{"template":null}' ] as $column ) {
            $this->assertNull( WorkflowSettings::read( $column )['template'], (string) $column );
        }
    }

    public function test_every_settings_writer_keeps_the_id(): void {
        $column = '{"template":"cart-reminder"}';
        foreach ( [
            WorkflowSettings::with_run_limit(
                $column,
                [
                    'perHour' => 3,
                    'perDay'  => null,
                ]
            ),
            WorkflowSettings::with_transactional( $column, true ),
            WorkflowSettings::with_replaces( $column, [ 'yaymail_review' ] ),
        ] as $written ) {
            $this->assertSame( 'cart-reminder', WorkflowSettings::read( $written )['template'], $written );
        }
    }

    public function test_a_new_workflow_keeps_a_catalog_id_and_drops_any_other(): void {
        $id = fn( $template ) => Validator::prepare_new( [ 'template' => $template ] )['template'];

        $this->assertSame( 'cart-reminder', $id( 'cart-reminder' ) );
        $this->assertSame( YAYMATIK_TEST_LITE ? null : 'cross-sell-coupon', $id( 'cross-sell-coupon' ) );
        foreach ( [ 'no-such-template', '', 5, [ 'cart-reminder' ], null ] as $junk ) {
            $this->assertNull( $id( $junk ) );
        }
        $this->assertNull( Validator::prepare_new( [] )['template'] );
    }

    public function test_create_writes_the_id_only_when_there_is_one(): void {
        global $wpdb;
        $graph = [
            'nodes' => [],
            'edges' => [],
        ];
        foreach ( [
            'cart-reminder' => '{"template":"cart-reminder"}',
            ''              => null,
        ] as $template => $column ) {
            $wpdb         = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
            $wpdb->result = [];
            WorkflowStore::create( 'Draft', $graph, false, '' === $template ? null : $template );
            $row = array_values( array_filter( $wpdb->calls, fn( array $call ) => 'insert' === $call[0] ) )[0];
            $this->assertSame( $column, $row[2]['settings'] ?? null );
            $this->assertCount( count( $row[2] ), $row[3] );
        }
    }
}
