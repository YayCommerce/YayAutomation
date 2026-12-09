<?php
namespace YayMatik\Tests\Unit\Conditions;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Conditions\SwitchCases;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Extension\Health\StepIndex;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** Switch: cases by stored id, first match wins, Otherwise; rules are the Condition's. */
final class SwitchCasesTest extends TestCase {

    /**
     * @param string $id
     * @param string $label
     * @param float  $above The order total the case needs to exceed.
     */
    private static function case_over( string $id, string $label, float $above ): array {
        return [
            'id'    => $id,
            'label' => $label,
            'match' => 'all',
            'rules' => [
                [
                    'field'     => 'order.total',
                    'operator'  => 'greater_than',
                    'value'     => (string) $above,
                    'valueType' => 'value',
                ],
            ],
        ];
    }

    /**
     * The handle a run of an order of this total takes.
     *
     * @param array[] $cases
     * @param float   $total
     */
    private static function taken( array $cases, float $total ): ?string {
        $step   = new SwitchCases();
        $config = $step->sanitize( [ 'cases' => $cases ] );
        $scope  = new Scope(
            [ 'trigger' => [ 'order' => new Ref( 'order', 1 ) ] ],
            new RefResolver( [ 'order' => fn() => new \WC_Order( [ 'total' => $total ] ) ] )
        );
        return $step->run( $scope, $config )->handle();
    }

    public function test_the_first_matching_case_wins_else_otherwise(): void {
        $cases = [ self::case_over( 'case-big', 'Big', 500 ), self::case_over( 'case-mid', 'Mid', 100 ) ];

        $this->assertSame( 'case-big', self::taken( $cases, 900 ), 'both match: the first' );
        $this->assertSame( 'case-mid', self::taken( $cases, 200 ) );
        $this->assertSame( SwitchCases::DEFAULT, self::taken( $cases, 50 ) );
        $this->assertSame( 'case-mid', self::taken( array_reverse( $cases ), 900 ), 'order decides' );
    }

    public function test_handles_keep_their_ids_through_reorder_and_rename(): void {
        $step  = new SwitchCases();
        $cases = [ self::case_over( 'case-a', 'VIP', 500 ), self::case_over( 'case-b', '', 100 ) ];

        $this->assertSame(
            [
                'case-a'  => 'VIP',
                'case-b'  => 'Case 2',
                'default' => 'Otherwise',
            ],
            $step->handles( $step->sanitize( [ 'cases' => $cases ] ) )
        );
        $cases[0]['label'] = 'Gold';
        $this->assertSame(
            [ 'case-b', 'case-a', 'default' ],
            array_keys( $step->handles( $step->sanitize( [ 'cases' => array_reverse( $cases ) ] ) ) )
        );
    }

    public function test_cases_need_rules_and_their_own_ids(): void {
        $step    = new SwitchCases();
        $message = function ( array $cases ) use ( $step ) {
            $error = $step->validate( $step->sanitize( [ 'cases' => $cases ] ) );
            return true === $error ? true : [ $error->get_error_message(), $error->get_error_data() ];
        };
        $ok      = self::case_over( 'case-a', '', 1 );

        $this->assertTrue( $message( [ $ok ] ) );
        $this->assertSame( [ 'Add a case.', [ 'field' => 'cases' ] ], $message( [] ) );
        $this->assertSame( 'Each case needs its own id.', $message( [ $ok, $ok ] )[0] );
        $this->assertSame( 'Each case needs its own id.', $message( [ [ 'id' => 'default' ] + $ok ] )[0] );
        $this->assertSame( 'Each case needs its own id.', $message( [ [ 'id' => '' ] + $ok ] )[0] );
        $this->assertSame( 'Each case needs its own id.', $message( [ [ 'id' => 'case a' ] + $ok ] )[0] );
        $this->assertSame( [ 'Case-A', 'default' ], array_keys( $step->handles( $step->sanitize( [ 'cases' => [ [ 'id' => 'Case-A' ] + $ok ] ] ) ) ), 'ids keep their case, as edges do' );
        $this->assertSame( 'Use at most 10 cases.', $message( array_map( fn( int $i ) => self::case_over( "case-$i", '', $i ), range( 1, 11 ) ) )[0] );
        $this->assertSame( 'Use at most 40 characters for a case name.', $message( [ [ 'label' => str_repeat( 'x', 41 ) ] + $ok ] )[0] );

        $no_rules = [ 'rules' => [] ] + $ok;
        $this->assertSame(
            [
                'field' => 'cases',
                'case'  => 1,
            ],
            $message( [ $ok + [], [ 'id' => 'case-b' ] + $no_rules ] )[1]
        );
    }

    public function test_an_edge_on_a_deleted_case_is_refused(): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
                [
                    'id'   => 's',
                    'kind' => 'condition',
                    'data' => [
                        'block'  => 'switch',
                        'config' => [ 'cases' => [ self::case_over( 'case-a', '', 1 ) ] ],
                    ],
                ],
                [
                    'id'   => 'n',
                    'kind' => 'action',
                    'data' => [
                        'block'  => 'add_order_note',
                        'config' => [ 'note' => 'Hi' ],
                    ],
                ],
            ],
            'edges' => [
                [
                    'id'     => 't-s',
                    'source' => 't',
                    'target' => 's',
                ],
                [
                    'id'           => 's-n',
                    'source'       => 's',
                    'target'       => 'n',
                    'sourceHandle' => 'case-a',
                ],
            ],
        ];
        $this->assertIsArray( GraphSchema::prepare( $graph ) );

        $graph['edges'][1]['sourceHandle'] = 'case-gone';
        $this->assertSame( 'Invalid connection between steps.', GraphSchema::prepare( $graph )->get_error_message() );
    }

    public function test_a_case_on_an_inactive_plugins_data_names_that_plugin(): void {
        $GLOBALS['yaymatik_test_options'][ StepIndex::OPTION ] = [
            'fingerprint' => 'x',
            'plugins'     => [ 'acme' => 'Acme Rewards' ],
            'steps'       => [],
        ];
        $index = new \ReflectionProperty( StepIndex::class, 'stored' );
        $index->setAccessible( true );
        $index->setValue( null, null );
        try {
            $step  = new SwitchCases();
            $acme  = [ 'rules' => [ [ 'field' => 'customer.acme_points' ] + self::case_over( 'x', '', 1 )['rules'][0] ] ] + self::case_over( 'case-b', '', 1 );
            $plain = self::case_over( 'case-a', '', 1 );
            $this->assertNull( $step->inactive_plugin( $step->sanitize( [ 'cases' => [ $plain ] ] ) ) );
            $this->assertSame( 'Acme Rewards', $step->inactive_plugin( $step->sanitize( [ 'cases' => [ $plain, $acme ] ] ) ) );
        } finally {
            $index->setValue( null, null );
            unset( $GLOBALS['yaymatik_test_options'][ StepIndex::OPTION ] );
        }
    }

    public function test_a_case_with_a_group_needs_pro_in_the_free_edition(): void {
        $group          = self::case_over( 'case-a', '', 1 );
        $group['rules'] = [
            [
                'match' => 'any',
                'rules' => $group['rules'],
            ],
        ];
        $node           = [
            'id'   => 's',
            'kind' => 'condition',
            'data' => [
                'block'  => 'switch',
                'config' => [ 'cases' => [ self::case_over( 'case-b', '', 1 ), $group ] ],
            ],
        ];
        $this->assertSame( YAYMATIK_TEST_LITE, ProUsage::node( $node ) );
    }
}
