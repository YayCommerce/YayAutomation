<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

/** A core template that counts how often its chain is built. */
final class SpyTemplate extends Template {

    public const ID = 'spy-template';

    /** @var int */
    public static $built = 0;

    public function workflow(): string {
        return 'spy';
    }

    public function category(): string {
        return 'alerts';
    }

    public function created(): string {
        return '2026-12-25';
    }

    public function name(): string {
        return 'Spy';
    }

    public function description(): string {
        return '';
    }

    public function steps(): array {
        ++self::$built;
        return Chain::line( 'order_created', [ Chain::wait( 'wait', 1, 'hours' ) ] );
    }
}
