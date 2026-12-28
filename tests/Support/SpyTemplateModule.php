<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Modules\Module;

/** A module that lists `SpyTemplate`. */
final class SpyTemplateModule extends Module {

    public function id(): string {
        return 'spy';
    }

    public function label(): string {
        return 'Spy';
    }

    public function description(): string {
        return '';
    }

    public function logo(): string {
        return 'https://example.test/spy/logo.svg';
    }

    public function template_classes(): array {
        return [ SpyTemplate::class ];
    }
}
