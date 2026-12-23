<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Storage\RunStore;

/** Cancelling a workflow's waiting runs gives back the claim of a due run that never got past its start check. */
final class CancellationDueTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    public function test_only_due_runs_without_step_rows_are_read_and_their_claims_returned(): void {
        $this->db->results = [
            [
                [
                    'workflow_id' => '9',
                    'scope'       => wp_json_encode(
                        [
                            'trigger' => [
                                'due_item'  => '1',
                                'claim_key' => 'due:abc',
                            ],
                        ]
                    ),
                ],
                [
                    'workflow_id' => '9',
                    'scope'       => wp_json_encode( [ 'trigger' => [ 'claim_key' => 'user:5' ] ] ),
                ],
            ],
        ];

        $this->assertSame( [ [ 9, 'due:abc' ] ], RunStore::unstarted_due_claims( [ 4, 5 ], 'The workflow was updated.' ) );
        $sql = $this->db->last_sql();
        $this->assertStringContainsString( "r.id IN (4,5) AND r.status = 'cancelled' AND r.error = 'The workflow was updated.' AND NOT EXISTS ( SELECT 1 FROM `wp_yaymatik_run_steps` s WHERE s.run_id = r.id )", $sql );
    }

    public function test_cancelling_waiting_runs_releases_those_claims(): void {
        $this->db->result  = [];
        $this->db->results = [
            [ 4 ],
            1,
            1,
            [
                [
                    'workflow_id' => '9',
                    'scope'       => wp_json_encode(
                        [
                            'trigger' => [
                                'due_item'  => '1',
                                'claim_key' => 'due:abc',
                            ],
                        ]
                    ),
                ],
            ],
        ];

        $this->assertSame( 1, Cancellation::waiting( 9, Cancellation::updated() ) );
        $this->assertContains(
            [
                'delete',
                'wp_yaymatik_trigger_claims',
                [
                    'workflow_id' => 9,
                    'subject'     => 'due:abc',
                ],
            ],
            $this->db->calls
        );
    }

    public function test_nothing_cancelled_reads_no_claims(): void {
        $this->db->result  = [];
        $this->db->results = [ [ 4 ], 0 ];
        Cancellation::waiting( 9, Cancellation::updated() );

        $this->assertNotContains( 'get_results', array_column( $this->db->calls, 0 ) );
    }
}
