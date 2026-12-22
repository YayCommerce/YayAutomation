<?php
namespace YayMatik\Workflow\Core\Tags;

defined( 'ABSPATH' ) || exit;

/** The tag tables aren't installed yet (another request is installing them); worth a retry. */
final class TagsNotReady extends \RuntimeException {

    public function __construct() {
        parent::__construct( 'Tags are being set up. Try again in a minute.' );
    }
}
