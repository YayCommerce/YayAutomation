<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Data\CustomerStats;

require_once dirname( __DIR__, 3 ) . '/Support/order-util-stub.php';

/** The accounts of an email: any order billed to it, on both order stores; a failed read is never "none". */
final class CustomerStatsTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_hpos'] );
    }

    public function store(): array {
        return [
            'hpos'  => [ true ],
            'posts' => [ false ],
        ];
    }

    /**
     * @dataProvider store
     * @param bool $hpos
     */
    public function test_accounts_are_read_by_the_lowercased_email_in_any_status( bool $hpos ): void {
        $GLOBALS['yaymatik_test_hpos'] = $hpos;
        $this->db->result              = [ '7', '0', '7', '9' ];

        $this->assertSame( [ 7, 9 ], CustomerStats::accounts( ' Ann@X.test ' ) );
        $sql = $this->db->last_sql();
        $this->assertStringContainsString( "'ann@x.test'", $sql );
        $this->assertStringNotContainsString( 'status', $sql, 'any status' );
    }

    /**
     * @dataProvider store
     * @param bool $hpos
     */
    public function test_a_failed_read_throws_instead_of_reading_no_accounts( bool $hpos ): void {
        $GLOBALS['yaymatik_test_hpos'] = $hpos;
        $this->db->result              = [];
        $this->db->last_error          = 'Lost connection';

        $this->expectException( \RuntimeException::class );
        CustomerStats::accounts( 'ann@x.test' );
    }

    public function test_no_email_reads_nothing(): void {
        $this->assertSame( [], CustomerStats::accounts( '  ' ) );
        $this->assertSame( [], $this->db->calls );
    }
}
