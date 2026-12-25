<?php
namespace YayMatik\Tests\Unit\Extension;

use YayMatik\Tests\Contract\YearlyDueListContract;
use YayMatik\Tests\Support\FakeDueItems;

/** The yearly contract other plugins copy, run over the fake list core's tests use: it passes a list that keeps the rules. */
final class YearlyDueListContractTest extends YearlyDueListContract {

    /** @var FakeDueItems */
    private $plugin;

    protected function setUp(): void {
        $this->plugin = new FakeDueItems();
    }

    protected function due(): array {
        return [
            'type' => 'yearly',
            'list' => [ $this->plugin, 'list' ],
            'find' => [ $this->plugin, 'find' ],
        ];
    }

    protected function make_items( array $dates ): array {
        $ids = [];
        foreach ( $dates as $n => list( $md, $year ) ) {
            $id                         = (string) ( 7 + $n * 3 );
            $this->plugin->items[ $id ] = [
                'due'  => $md,
                'year' => $year,
            ];
            $ids[]                      = $id;
        }
        return $ids;
    }

    protected function settle( string $id ): void {
        unset( $this->plugin->items[ $id ] );
        do_action( 'yaymatik_due_changed', 'acme_birthday', $id );
    }

    protected function move( string $id, string $md ): void {
        $this->plugin->items[ $id ]['due'] = $md;
        do_action( 'yaymatik_due_changed', 'acme_birthday', $id );
    }

    protected function reporting_trigger(): ?string {
        return 'acme_birthday';
    }
}
