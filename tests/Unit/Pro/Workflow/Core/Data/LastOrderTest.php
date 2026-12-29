<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Core\Data\LastOrder;

/** What "placed after" means for Customer inactive. */
final class LastOrderTest extends TestCase {

    public function test_a_later_second_is_newer_whatever_the_id(): void {
        $this->assertTrue( LastOrder::is_newer( [ 200, 5 ], [ 100, 9 ] ) );
        $this->assertFalse( LastOrder::is_newer( [ 100, 9 ], [ 200, 5 ] ), 'an older order with a higher id' );
    }

    public function test_the_same_second_goes_by_id(): void {
        $this->assertTrue( LastOrder::is_newer( [ 100, 10 ], [ 100, 9 ] ) );
        $this->assertFalse( LastOrder::is_newer( [ 100, 8 ], [ 100, 9 ] ) );
        $this->assertFalse( LastOrder::is_newer( [ 100, 9 ], [ 100, 9 ] ), 'the order itself' );
    }
}
