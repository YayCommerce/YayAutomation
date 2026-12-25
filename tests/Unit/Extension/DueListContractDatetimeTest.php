<?php
namespace YayMatik\Tests\Unit\Extension;

use YayMatik\Tests\Contract\DueListContract;
use YayMatik\Tests\Support\FakeDueItems;

/** The contract over a `datetime` list in a store zone ahead of UTC: items count on their store day, as core reads them. */
final class DueListContractDatetimeTest extends DueListContract {

    /** @var FakeDueItems */
    private $plugin;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'timezone_string' => 'Asia/Ho_Chi_Minh' ];
        $this->plugin                     = new FakeDueItems();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    protected function due(): array {
        return [
            'type' => 'datetime',
            'list' => [ $this->plugin, 'list' ],
            'find' => [ $this->plugin, 'find' ],
        ];
    }

    protected function make_items( array $days ): array {
        $ids = [];
        foreach ( $days as $n => $day ) {
            $id                         = (string) ( 7 + $n * 3 );
            $this->plugin->items[ $id ] = [ 'due' => $day ];
            $ids[]                      = $id;
        }
        return $ids;
    }

    protected function settle( string $id ): void {
        unset( $this->plugin->items[ $id ] );
        do_action( 'yaymatik_due_changed', 'acme_due', $id );
    }

    protected function move( string $id, string $due ): void {
        $this->plugin->items[ $id ]['due'] = $due;
        do_action( 'yaymatik_due_changed', 'acme_due', $id );
    }

    protected function reporting_trigger(): ?string {
        return 'acme_due';
    }
}
