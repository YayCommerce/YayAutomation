<?php
namespace YayMatik\Tests\Unit\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Actions\AddCustomerTag;
use YayMatik\Workflow\Core\Data\EmailCustomer;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Tags\TagStore;
use YayMatik\Workflow\Triggers\CustomerTagAdded;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** A customer gets a tag: one event per link made, subjects without an address, any tag or one, and loops that stop. */
final class CustomerTagAddedTest extends TestCase {

    private const VIP = [
        'id'      => '1',
        'tag_key' => 'vip',
        'name'    => 'VIP',
    ];

    /** @var array */
    private $filters = [];

    protected function setUp(): void {
        $this->filters                    = $GLOBALS['yaymatik_test_filters'] ?? [];
        $GLOBALS['yaymatik_test_filters'] = [];
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
    }

    protected function tearDown(): void {
        $GLOBALS['yaymatik_test_filters'] = $this->filters;
        $GLOBALS['yaymatik_test_options'] = [];
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb'] = new FakeWpdb();
        unset( $GLOBALS['yaymatik_test_users'] );
    }

    /**
     * @param string $tag
     */
    private static function config( string $tag = '' ): array {
        return ( new CustomerTagAdded() )->sanitize( [ 'tag' => $tag ] );
    }

    public function test_it_fires_only_for_a_link_the_store_made(): void {
        $events = [];
        ( new CustomerTagAdded() )->listen(
            function ( array $args ) use ( &$events ) {
                $events[] = $args;
            }
        );
        $db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb'] = $db;
        $guest           = TagStore::owner( new EmailCustomer( 'g@x.test' ) );
        // A new link, an existing one, one a concurrent request made first, then removed and added again.
        $db->results = [ 1, 0, 0, self::VIP, 1, 1 ];
        TagStore::add_customer( $guest, self::VIP );
        TagStore::add_customer( $guest, self::VIP );
        TagStore::add_customer( $guest, self::VIP );
        TagStore::remove_customer( $guest, 'vip' );
        TagStore::add_customer( $guest, self::VIP );

        $this->assertCount( 2, $events );
        $this->assertSame(
            [
                'user_id' => 0,
                'email'   => 'g@x.test',
                'tag'     => 'vip',
                'name'    => 'VIP',
            ],
            array_diff_key( $events[0], [ 'insert' => 0 ] )
        );
        $this->assertNotSame( $events[0], $events[1], 'a remove and re-add in one request stay two events, which the dispatcher would fold if equal' );
    }

    public function test_subjects_are_the_account_or_the_hashed_address(): void {
        $trigger = new CustomerTagAdded();
        $this->assertSame( 'user:5', $trigger->subject( [ 'user_id' => 5 ] ) );
        $subject = $trigger->subject(
            [
                'user_id' => 0,
                'email'   => 'g@x.test',
            ]
        );
        $this->assertStringStartsWith( 'email:', $subject );
        $this->assertStringNotContainsString( 'g@x.test', $subject );
    }

    public function test_it_matches_any_tag_or_the_one_chosen_and_a_test_run_leaves_the_tag_out(): void {
        $trigger = new CustomerTagAdded();
        $context = fn( string $key ) => [
            'customer' => new EmailCustomer( 'g@x.test' ),
            'tag_key'  => $key,
        ];

        $this->assertTrue( $trigger->matches( $context( 'gold' ), self::config() ) );
        $this->assertTrue( $trigger->matches( $context( 'vip' ), self::config( 'vip' ) ) );
        $this->assertFalse( $trigger->matches( $context( 'gold' ), self::config( 'vip' ) ) );
        $this->assertSame( '', $trigger->test_args( 5 )['tag'] );
        $this->assertTrue( $trigger->matches( $context( $trigger->test_args( 5 )['tag'] ), self::config( 'vip' ) ) );
        $this->assertSame( 'customer', $trigger->test_pick() );
    }

    public function test_the_run_keeps_the_name_at_the_time_and_a_guest_by_address(): void {
        $trigger = new CustomerTagAdded();
        $refs    = $trigger->refs(
            [
                'user_id' => 0,
                'email'   => 'g@x.test',
                'tag'     => 'vip',
                'name'    => 'VIP',
            ]
        );
        $this->assertEquals( new Ref( 'customer', 'g@x.test' ), $refs['customer'] );
        $this->assertSame( 'VIP', $refs['tag'] );

        $this->assertNull( $trigger->refs( [ 'user_id' => 99 ] ), 'the account is gone' );
        $this->assertNull( $trigger->context( [ 'user_id' => 99 ] ) );
        $this->assertNull( $trigger->refs( [ 'email' => 'nope' ] ) );
    }

    public function test_a_tag_setting_must_be_a_key_with_a_name_of_up_to_100(): void {
        $trigger = new CustomerTagAdded();
        $this->assertTrue( $trigger->validate( self::config() ) );
        $this->assertTrue( $trigger->validate( self::config( 'vip' ) ) );
        $this->assertSame( 'Choose a tag.', $trigger->validate( self::config( 'Not a key' ) )->get_error_message() );
        $long = $trigger->sanitize(
            [
                'tag'  => 'vip',
                'name' => str_repeat( 'x', 101 ),
            ]
        );
        $this->assertSame( 'A tag name can have up to 100 characters.', $trigger->validate( $long )->get_error_message() );
    }

    public function test_add_customer_tag_may_start_this_trigger_again(): void {
        $this->assertSame( [ CustomerTagAdded::ID ], ( new AddCustomerTag() )->emits() );
    }

    public function test_two_workflows_that_add_each_others_tags_run_once_each(): void {
        $runs      = new FakeRunRepository();
        $workflows = new FakeWorkflows();
        $trigger   = new CustomerTagAdded();
        foreach ( [ 1, 2 ] as $id ) {
            $workflows->workflows[ $id ] = [
                'id'     => (string) $id,
                'status' => 'active',
                'graph'  => [],
            ];
            $workflows->versions[ $id ]  = 10 + $id;
        }
        $dispatcher                     = new Dispatcher( $runs, new FakeQueue(), $workflows, function (): void {}, fn() => null, fn() => [] );
        $event                          = [
            'user_id' => 5,
            'tag'     => 'a',
        ];
        $GLOBALS['yaymatik_test_users'] = [ 5 => (object) [ 'user_email' => 'ann@x.test' ] ];

        // Workflow 1 adds B when A is added; workflow 2 removes and adds A back when B is added; and so on.
        $first   = $dispatcher->start_run( $workflows->workflows[1], $trigger, $event );
        $second  = $dispatcher->start_run( $workflows->workflows[2], $trigger, [ 'tag' => 'b' ] + $event, $runs->runs[ $first ] );
        $refusal = '';
        $again   = $dispatcher->start_run( $workflows->workflows[1], $trigger, $event, $runs->runs[ $second ], null, $refusal );

        $this->assertGreaterThan( 0, $first );
        $this->assertGreaterThan( 0, $second );
        $this->assertSame( 0, $again );
        $this->assertSame( 'The workflow is already running in this chain of runs.', $refusal );
        $this->assertCount( 2, $runs->runs );
    }

    public function test_a_flood_on_one_customer_from_separate_runs_stops_at_the_loop_limit(): void {
        $runs                           = new FakeRunRepository();
        $workflows                      = new FakeWorkflows();
        $workflows->workflows           = [
            1 => [
                'id'     => '1',
                'status' => 'active',
                'graph'  => [],
            ],
        ];
        $workflows->versions            = [ 1 => 11 ];
        $runs->recent[1]                = [ 'subjects' => [ 'user:5' => Dispatcher::LOOP_LIMIT ] ];
        $parent                         = $runs->runs[ $runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 19,
                'subject'     => 'user:5',
            ]
        ) ];
        $GLOBALS['yaymatik_test_users'] = [ 5 => (object) [ 'user_email' => 'ann@x.test' ] ];
        $dispatcher                     = new Dispatcher( $runs, new FakeQueue(), $workflows, function (): void {}, fn() => null, fn() => [] );

        $this->assertSame( 0, $dispatcher->start_run( $workflows->workflows[1], new CustomerTagAdded(), [ 'user_id' => 5 ], $parent ) );
        $this->assertSame( [ 1 ], $workflows->deactivated );
    }
}
