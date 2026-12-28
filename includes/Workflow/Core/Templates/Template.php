<?php
namespace YayMatik\Workflow\Core\Templates;

defined( 'ABSPATH' ) || exit;

/** A core template in the library, listed by its module's `template_classes()`. */
abstract class Template {

    /** Template id; a subclass sets it. */
    public const ID = '';

    public function id(): string {
        return static::ID;
    }

    /** Groups the versions of one workflow ("Other versions") and sets its "Most popular" rank. */
    abstract public function workflow(): string;

    /** One of `Declaration::TEMPLATE_CATEGORIES`. */
    abstract public function category(): string;

    /** ISO date: the "Newest" sort key. */
    abstract public function created(): string;

    abstract public function name(): string;

    abstract public function description(): string;

    /** The chain in `TemplateBuilder`'s format, the trigger first. */
    abstract public function steps(): array;

    /** Its versions may all be active together without a warning. */
    public function runs_with_versions(): bool {
        return false;
    }
}
