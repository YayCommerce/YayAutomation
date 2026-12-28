<?php
namespace YayMatik\Tests\Unit\Core\Templates;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Templates\SimilarWorkflows;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Which active workflows the Activate dialog names as doing the same job. */
final class SimilarWorkflowsTest extends TestCase {

    /**
     * @param string      $id
     * @param string|null $template
     * @param string      $status
     * @param string      $trigger
     */
    private static function workflow( string $id, ?string $template, string $status = 'active', string $trigger = 'order_status_changed' ): array {
        return [
            'id'       => $id,
            'name'     => "Workflow {$id}",
            'status'   => $status,
            'settings' => [ 'template' => $template ],
            'graph'    => [
                'nodes' => [
                    [
                        'id'   => 'trigger',
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => $trigger,
                            'config' => [],
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
    }

    /**
     * Ids of the candidates named for a workflow made from this template.
     *
     * @param string|null $template
     * @param array[]     $candidates
     */
    private static function named( ?string $template, array $candidates ): array {
        return array_column( SimilarWorkflows::among( self::workflow( '1', $template, 'inactive' ), $candidates ), 'id' );
    }

    public function test_the_same_template_counts(): void {
        $this->assertSame( [ '2' ], self::named( 'first-order-thank-you-discount', [ self::workflow( '2', 'first-order-thank-you-discount' ) ] ) );
    }

    public function test_another_version_of_the_same_workflow_counts(): void {
        $this->assertSame( [ '2' ], self::named( 'first-order-thank-you-free-shipping', [ self::workflow( '2', 'first-order-thank-you-discount' ), self::workflow( '3', 'review-request' ) ] ) );
    }

    public function test_versions_that_run_together_dont_count_unless_the_same_template(): void {
        $this->assertSame( [], self::named( 'cross-sell-first-time-buyers', [ self::workflow( '2', 'cross-sell-repeat-buyers' ), self::workflow( '3', 'upsell-after-30-days' ) ] ) );
        $this->assertSame( [ '2' ], self::named( 'cross-sell-first-time-buyers', [ self::workflow( '2', 'cross-sell-first-time-buyers' ) ] ) );
    }

    public function test_another_trigger_an_inactive_one_or_one_without_a_template_doesnt_count(): void {
        $this->assertSame(
            [],
            self::named(
                'first-order-thank-you-discount',
                [
                    self::workflow( '2', 'first-order-thank-you-discount', 'active', 'order_paid' ),
                    self::workflow( '3', 'first-order-thank-you-discount', 'inactive' ),
                    self::workflow( '4', null ),
                ]
            )
        );
    }

    public function test_a_workflow_without_a_template_names_nothing(): void {
        $this->assertSame( [], self::named( null, [ self::workflow( '2', 'first-order-thank-you-discount' ), self::workflow( '3', null ) ] ) );
    }

    public function test_a_template_not_in_the_catalog_matches_only_itself(): void {
        $this->assertSame( [ '2' ], self::named( 'acme_gone', [ self::workflow( '2', 'acme_gone' ), self::workflow( '3', 'first-order-thank-you-discount' ), self::workflow( '4', 'acme_other' ) ] ) );
    }

    public function test_named_by_name_ignoring_case_then_by_id(): void {
        $named = static fn( string $id, string $name ): array => [ 'name' => $name ] + self::workflow( $id, 'first-order-thank-you-discount' );
        $this->assertSame(
            [ '3', '2', '4' ],
            self::named(
                'first-order-thank-you-free-shipping',
                [
                    $named( '4', 'Thanks, free shipping' ),
                    $named( '2', 'Thanks, free shipping' ),
                    $named( '3', 'thanks, % off' ),
                ]
            )
        );
    }

    public function test_the_workflow_itself_never_counts(): void {
        $this->assertSame( [], SimilarWorkflows::among( self::workflow( '1', 'review-request' ), [ self::workflow( '1', 'review-request' ) ] ) );
    }
}
