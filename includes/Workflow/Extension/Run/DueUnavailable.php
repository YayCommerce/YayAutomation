<?php
namespace YayMatik\Workflow\Extension\Run;

defined( 'ABSPATH' ) || exit;

/**
 * A due-date trigger's `find` that threw or gave what can't be read: never read as "gone". Its message is the reason.
 *
 * @internal
 */
final class DueUnavailable extends \RuntimeException {
}
