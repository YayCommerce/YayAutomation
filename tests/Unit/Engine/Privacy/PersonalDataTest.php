<?php
namespace YayMatik\Tests\Unit\Engine\Privacy;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\Privacy\PersonalData;
use YayMatik\Tests\Support\FakeWpdb;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The consent record in export and erase: every row exported; erase keeps an unsubscribe and deletes an opt-in. */
final class PersonalDataTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_options'] = [];
        unset( $GLOBALS['yaymatik_test_order_ids'], $GLOBALS['yaymatik_test_users'], $GLOBALS['yaymatik_test_comment_queries'], $GLOBALS['yaymatik_test_order_queries'] );
    }

    public function test_a_waiting_run_about_several_people_goes_on_and_the_persons_own_is_cancelled(): void {
        $GLOBALS['yaymatik_test_order_ids']       = [ 12 ];
        $GLOBALS['yaymatik_test_users']           = [];
        $GLOBALS['yaymatik_test_comment_queries'] = [];
        // Carts twice (strict, waiting), the ids by index and by subject, then the runs found: 4 an Interval loop over Ann's and Bea's orders, 5 Ann's.
        $this->db->results = [
            [],
            [],
            [ '4', '5' ],
            [],
            [
                [
                    'id'     => '4',
                    'status' => 'waiting',
                ],
                [
                    'id'     => '5',
                    'status' => 'waiting',
                ],
            ],
            [ '4' ],
            1,
            1,
            [ '4' ],
            [],
            [],
            1,
            [ '4' ],
            1,
        ];
        $result            = PersonalData::get_instance()->erase( 'ann@x.test', 2 );
        $sql               = array_column( $this->db->calls, 1 );
        $cancel            = array_values( array_filter( $sql, fn( $query ) => is_string( $query ) && 0 === strpos( $query, 'UPDATE' ) && false !== strpos( $query, "status = 'cancelled'" ) ) );
        $this->assertCount( 2, $cancel );
        $this->assertStringContainsString( 'IN (5)', $cancel[0], 'the run and its steps: only her own run' );
        $this->assertStringContainsString( 'IN (5)', $cancel[1] );
        $this->assertTrue( $result['items_retained'] );
        $this->assertContains( 'A workflow run about several customers is waiting; erase again after it ends.', $result['messages'] );
    }

    /**
     * A private method of the exporter, called.
     *
     * @param string $name
     * @param array  $args
     * @return mixed
     */
    private static function call( string $name, array $args ) {
        $method = new \ReflectionMethod( PersonalData::class, $name );
        $method->setAccessible( true );
        return $method->invokeArgs( PersonalData::get_instance(), $args );
    }

    private static function empty_result(): array {
        return [
            'items_removed'  => false,
            'items_retained' => false,
            'messages'       => [],
            'done'           => true,
        ];
    }

    /**
     * @param string $status
     */
    private static function row( string $status ): array {
        return [
            'channel'    => 'email',
            'status'     => $status,
            'source'     => 'subscribed' === $status ? 'checkout' : 'link',
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-02 10:00:00',
        ];
    }

    public function test_export_shows_each_status_with_its_source_and_dates(): void {
        foreach ( [
            'unsubscribed' => [ 'Unsubscribed', 'Email link' ],
            'subscribed'   => [ 'Opted in to marketing emails', 'Checkout' ],
        ] as $status => list( $label, $source ) ) {
            $item   = self::call( 'consent_item', [ self::row( $status ), 'ann@example.test' ] );
            $values = array_column( $item['data'], 'value', 'name' );

            $this->assertSame( 'yaymatik-consent', $item['group_id'] );
            $this->assertSame(
                [
                    'Email'        => 'ann@example.test',
                    'Channel'      => 'Email',
                    'Status'       => $label,
                    'Source'       => $source,
                    'Recorded'     => '2026-11-01 10:00:00',
                    'Last changed' => '2026-11-02 10:00:00',
                ],
                $values
            );
        }
    }

    public function test_a_10_unsubscribe_with_no_update_date_shows_its_own_date(): void {
        $item = self::call( 'consent_item', [ [ 'updated_at' => null ] + self::row( 'unsubscribed' ), 'ann@example.test' ] );

        $this->assertSame( '2026-11-01 10:00:00', array_column( $item['data'], 'value', 'name' )['Last changed'], 'not the export’s date' );
    }

    public function test_erase_keeps_an_unsubscribe_and_deletes_an_opt_in(): void {
        $this->db->results = [ [ self::row( 'unsubscribed' ) ], 0 ];
        $kept              = self::call( 'erase_consent', [ 'ann@example.test', self::empty_result() ] );
        $this->assertTrue( $kept['items_retained'] );
        $this->assertFalse( $kept['items_removed'] );
        $this->assertSame( [ 'The unsubscribe record is kept so this address gets no more workflow emails.' ], $kept['messages'] );
        $this->assertStringContainsString( "AND status = 'subscribed'", $this->db->last_sql(), 'only opt-ins are deleted' );

        $this->db->results = [ [ self::row( 'subscribed' ) ], 1 ];
        $gone              = self::call( 'erase_consent', [ 'bob@example.test', self::empty_result() ] );
        $this->assertTrue( $gone['items_removed'] );
        $this->assertFalse( $gone['items_retained'] );
        $this->assertSame( [], $gone['messages'] );
    }

    public function test_a_failed_read_or_delete_is_retained_with_its_message(): void {
        $this->db->results = [ false ];
        $read              = self::call( 'erase_consent', [ 'ann@example.test', self::empty_result() ] );
        $this->assertTrue( $read['items_retained'] );
        $this->assertSame( [ 'The email consent record couldn’t be read. Erase again in a few minutes.' ], $read['messages'] );
        $this->assertCount( 1, $this->db->calls, 'nothing deleted after a failed read' );

        $this->db->results = [ [ self::row( 'subscribed' ) ], false ];
        $delete            = self::call( 'erase_consent', [ 'bob@example.test', self::empty_result() ] );
        $this->assertTrue( $delete['items_retained'] );
        $this->assertFalse( $delete['items_removed'] );
        $this->assertSame( [ 'The marketing opt-in couldn’t be erased. Erase again in a few minutes.' ], $delete['messages'] );
    }
}
