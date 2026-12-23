<?php
namespace YayMatik\Tests\Unit\Engine\API;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\API\SettingsRoutes;
use YayMatik\Tests\Support\FakeWpdb;

/** What the opt-in dialog lists: who emails customers, which workflows are cart reminders, how many opted in. */
final class SettingsRoutesTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the stores read the global.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '14' ];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_options'] = [];
    }

    /**
     * An active workflow row starting with the trigger, then the steps.
     *
     * @param int      $id
     * @param string   $trigger
     * @param string[] $steps
     * @param bool     $transactional
     */
    private static function row( int $id, string $trigger, array $steps, bool $transactional = false ): array {
        $nodes = [
            [
                'id'   => 't',
                'kind' => 'trigger',
                'data' => [ 'block' => $trigger ],
            ],
        ];
        foreach ( $steps as $index => $block ) {
            $nodes[] = [
                'id'   => "s{$index}",
                'kind' => 'action',
                'data' => [ 'block' => $block ],
            ];
        }
        return [
            'id'           => (string) $id,
            'name'         => "Workflow {$id}",
            'status'       => 'active',
            'settings'     => $transactional ? '{"transactional":true}' : null,
            'live_graph'   => (string) wp_json_encode(
                [
                    'nodes' => $nodes,
                    'edges' => [],
                ]
            ),
            'live_layout'  => null,
            'updated_at'   => '2026-12-01 08:00:00',
            'activated_at' => '2026-12-01 08:00:00',
        ];
    }

    public function test_the_impact_lists_customer_emails_cart_workflows_and_the_count(): void {
        $this->db->results = [
            [
                self::row( 1, 'order_completed', [ 'send_email' ] ),
                self::row( 2, 'order_completed', [ 'send_email' ], true ),
                self::row( 3, 'order_completed', [ 'send_internal_email' ] ),
                self::row( 4, 'cart_abandoned', [ 'send_email' ] ),
                self::row( 5, 'order_completed', [ 'add_order_note' ] ),
            ],
            [ [ 'n' => '12' ] ],
        ];

        $data = SettingsRoutes::get_instance()->opt_in_impact();

        $this->assertSame(
            [
                'workflows'     => [
                    [
                        'id'   => '1',
                        'name' => 'Workflow 1',
                    ],
                ],
                'cartWorkflows' => [
                    [
                        'id'   => '4',
                        'name' => 'Workflow 4',
                    ],
                ],
                'optedIn'       => 12,
            ],
            $data,
            'transactional-only, staff-only and no-email workflows aren’t held back'
        );
        $this->assertStringContainsString( "status = 'subscribed'", $this->db->last_sql() );
        $this->assertStringContainsString( "channel = 'email'", $this->db->last_sql() );
    }

    public function test_an_unreadable_count_is_null_and_unreadable_workflows_an_error(): void {
        $this->db->results = [ [], false ];
        $this->assertNull( SettingsRoutes::get_instance()->opt_in_impact()['optedIn'] );

        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '13' ];
        $this->db->results                = [ [] ];
        $this->assertNull( SettingsRoutes::get_instance()->opt_in_impact()['optedIn'], 'another load is installing' );

        $this->db->results    = [ [] ];
        $this->db->last_error = 'gone';
        $this->assertSame( 'yaymatik_db_error', SettingsRoutes::get_instance()->opt_in_impact()->get_error_code() );
    }
}
