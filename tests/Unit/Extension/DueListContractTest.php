<?php
namespace YayMatik\Tests\Unit\Extension;

use YayMatik\Tests\Contract\DueListContract;
use YayMatik\Tests\Support\FakeDueItems;

/** The contract other plugins copy, run over the fake list core's tests use: it passes a list that keeps the rules. */
final class DueListContractTest extends DueListContract {

    /** @var FakeDueItems */
    private $plugin;

    protected function setUp(): void {
        $this->plugin = new FakeDueItems();
    }

    protected function due(): array {
        return [
            'type' => 'date',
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
