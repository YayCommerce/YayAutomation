<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Conditions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Conditions\AbSplit;
use YayMatik\Workflow\Core\Data\Scope;

/** A/B split: share checks, and a pick fixed by run, step and item position. */
final class AbSplitTest extends TestCase {

    /**
     * @param int[] $weights
     */
    private static function variants( array $weights ): array {
        $variants = [];
        foreach ( array_values( $weights ) as $index => $weight ) {
            $variants[] = [
                'id'     => 'v' . $index,
                'label'  => '',
                'weight' => $weight,
            ];
        }
        return $variants;
    }

    public function test_new_split_is_a_and_b_half_each(): void {
        $step = new AbSplit();
        $this->assertSame(
            [
                'a' => 'A',
                'b' => 'B',
            ],
            $step->handles( $step->sanitize( [] ) )
        );
        $this->assertTrue( $step->validate( $step->sanitize( [] ) ) );
    }

    public function test_shares_are_whole_numbers_adding_up_to_100(): void {
        $step  = new AbSplit();
        $check = function ( array $variants ) use ( $step ) {
            $error = $step->validate( $step->sanitize( [ 'variants' => $variants ] ) );
            return true === $error ? true : $error->get_error_message();
        };

        $this->assertTrue( $check( self::variants( [ 20, 30, 50 ] ) ) );
        $this->assertSame( 'The shares must add up to 100%.', $check( self::variants( [ 50, 40 ] ) ) );
        $this->assertSame( 'Each share is a whole number from 1 to 99.', $check( self::variants( [ 0, 100 ] ) ) );
        $this->assertSame( 'Each share is a whole number from 1 to 99.', $check( self::variants( [ 49.5, 50.5 ] ) ) );
        $this->assertTrue( $check( self::variants( [ '50.0', '50' ] ) ) );
        $this->assertSame( 'Use 2 to 5 paths.', $check( self::variants( [ 99 ] ) ) );
        $this->assertSame( 'Use 2 to 5 paths.', $check( self::variants( [ 10, 10, 10, 10, 10, 50 ] ) ) );
        $twins          = self::variants( [ 50, 50 ] );
        $twins[1]['id'] = 'v0';
        $this->assertSame( 'Each path needs its own id.', $check( $twins ) );
    }

    public function test_a_path_without_a_name_is_numbered(): void {
        $step = new AbSplit();
        $this->assertSame( [ 'Path 1', 'Path 2' ], array_values( $step->handles( $step->sanitize( [ 'variants' => self::variants( [ 50, 50 ] ) ] ) ) ) );
    }

    public function test_the_same_run_step_and_item_position_always_pick_the_same_path(): void {
        $variants = self::variants( [ 50, 50 ] );
        $picks    = [];
        foreach ( range( 1, 50 ) as $run ) {
            $picks[] = AbSplit::pick( $variants, (string) $run, 'split', '2.1' );
        }
        foreach ( range( 1, 50 ) as $run ) {
            $this->assertSame( $picks[ $run - 1 ], AbSplit::pick( $variants, (string) $run, 'split', '2.1' ) );
        }
        $this->assertCount( 2, array_unique( $picks ), 'both paths are taken' );

        $step  = new AbSplit();
        $scope = new Scope();
        $scope->set_current_step( 7, 'split', '1.1', '3' );
        $this->assertSame( AbSplit::pick( $variants, '7', 'split', '3' ), $step->run( $scope, [ 'variants' => $variants ] )->handle() );
    }

    public function test_each_loop_item_picks_on_its_own(): void {
        $variants = self::variants( [ 50, 50 ] );
        $picks    = array_map( fn( int $item ) => AbSplit::pick( $variants, '9', 'split', (string) $item ), range( 1, 40 ) );
        $this->assertCount( 2, array_unique( $picks ) );
    }

    public function test_picks_follow_the_shares(): void {
        $variants = self::variants( [ 20, 30, 50 ] );
        $counts   = [
            'v0' => 0,
            'v1' => 0,
            'v2' => 0,
        ];
        foreach ( range( 1, 10000 ) as $run ) {
            ++$counts[ AbSplit::pick( $variants, (string) $run, 'split', '' ) ];
        }
        foreach ( [
            'v0' => 2000,
            'v1' => 3000,
            'v2' => 5000,
        ] as $id => $expected ) {
            $this->assertEqualsWithDelta( $expected, $counts[ $id ], 200, "$id within 2 points" );
        }
    }
}
