<?php
/**
 * Prints the editor's catalog as JSON. Run with `wp eval-file`.
 *
 * @package YayMatik
 */

echo wp_json_encode( \YayMatik\Workflow\Core\Definition\Catalog::to_client() );
