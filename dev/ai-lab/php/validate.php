<?php
/**
 * Checks a drafted workflow the way saving it would. Run with `wp eval-file validate.php <draft.json>`.
 * Prints `{ "errors": [ { code, message, nodeId? } ] }`.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file from the lab script.
$draft = json_decode( (string) file_get_contents( $args[0] ), true );
$graph = GraphSchema::prepare( $draft['graph'] ?? null );
if ( is_wp_error( $graph ) ) {
    echo wp_json_encode(
        [
            'errors' => [
                [
                    'code'    => 'invalid_graph',
                    'message' => $graph->get_error_message(),
                ],
            ],
        ]
    );
    return;
}
echo wp_json_encode(
    [
        'errors' => Validator::errors(
            [
                'name'  => (string) ( $draft['name'] ?? '' ),
                'graph' => $graph,
            ]
        ),
    ]
);
