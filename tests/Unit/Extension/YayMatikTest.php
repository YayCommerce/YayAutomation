<?php
namespace YayMatik\Tests\Unit\Extension;

use PHPUnit\Framework\TestCase;
use YayMatik\Extension\YayMatik;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

/** `YayMatik::is_trigger_active()` over the stored list; check-catalog covers a real activate and deactivate. */
final class YayMatikTest extends TestCase {

    /** @var mixed */
    private $wpdb;

    protected function setUp(): void {
        $this->wpdb                       = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb']                  = $this->wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [];
    }

    public function test_a_trigger_is_active_while_the_list_has_it(): void {
        update_option( WorkflowStore::ACTIVE_TRIGGERS_OPTION, [ 'order_created' ] );
        $this->assertFalse( YayMatik::is_trigger_active( 'acme_points' ) );

        update_option( WorkflowStore::ACTIVE_TRIGGERS_OPTION, [ 'order_created', 'acme_points' ] );
        $this->assertTrue( YayMatik::is_trigger_active( 'acme_points' ) );

        update_option( WorkflowStore::ACTIVE_TRIGGERS_OPTION, [] );
        $this->assertFalse( YayMatik::is_trigger_active( 'acme_points' ) );
        $this->assertSame( [], $GLOBALS['wpdb']->calls, 'no query' );
    }

    public function test_a_list_that_cannot_be_read_counts_as_active(): void {
        $GLOBALS['wpdb']->result     = [];
        $GLOBALS['wpdb']->last_error = 'Table is gone.';

        $this->assertTrue( YayMatik::is_trigger_active( 'acme_points' ) );
    }
}
