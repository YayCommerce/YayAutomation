<?php
namespace YayMatik\Mati;

use YayMatik\Engine\API\RestAPI;
use YayMatik\Workflow\Core\Definition\Catalog;
use YayMatik\Workflow\Core\Runtime\VersionGraphSource;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** Why a run failed, in plain words, from what the run detail sheet shows plus the workflow's steps. */
final class Explain {

    private const SYSTEM = 'You explain to a WooCommerce store owner why one run of a YayMatik automation workflow failed.
You get the workflow (its steps and their settings), what each step of the run did, and what each step type is for.
- Answer in plain words, two or three sentences, no jargon or code. Name the step that failed by its label.
- fix: up to three short things the owner can try in YayMatik or WooCommerce, most likely first.
- Use only the data given. If it doesn\'t show why, say so and set confidence to "low".
- <email> and <phone> stand for hidden customer details.';

    private const SCHEMA = [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => [ 'reason', 'fix', 'confidence' ],
        'properties'           => [
            'reason'     => [ 'type' => 'string' ],
            'fix'        => [
                'type'  => 'array',
                'items' => [ 'type' => 'string' ],
            ],
            'confidence' => [
                'type' => 'string',
                'enum' => [ 'low', 'medium', 'high' ],
            ],
        ],
    ];

    /**
     * `reason`, up to three `fix`es and `confidence`.
     *
     * @param Client $client
     * @param int    $run_id
     * @return array|\WP_Error
     */
    public static function run( Client $client, int $run_id ) {
        $run = RunStore::find( $run_id );
        // The detail the sheet shows, through its own route, so Mati reads the run exactly as the owner sees it.
        $detail = $run ? rest_do_request( new \WP_REST_Request( 'GET', '/' . RestAPI::REST_NAMESPACE . '/runs/' . $run_id ) ) : null;
        if ( ! $run || ! $detail || $detail->is_error() ) {
            return new \WP_Error( 'yaymatik_not_found', __( 'Run not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        $workflow = WorkflowStore::find( (int) $run['workflow_id'] );
        $graph    = ( new VersionGraphSource() )->graph( (int) $run['version_id'] ) ?? [ 'nodes' => [] ];
        $catalog  = Catalog::to_client()['steps'];
        $steps    = [];
        $types    = [];
        foreach ( $graph['nodes'] as $node ) {
            $block   = (string) ( $node['data']['block'] ?? '' );
            $steps[] = [
                'id'       => $node['id'],
                'step'     => $block,
                'settings' => $node['data']['config'] ?? [],
            ];
            if ( isset( $catalog[ $block ] ) ) {
                $types[ $block ] = $catalog[ $block ]['label'] . ': ' . ( $catalog[ $block ]['description'] ?? '' );
            }
        }
        $answer = $client->ask(
            self::SYSTEM,
            [
                [
                    'role'    => 'user',
                    'content' => (string) wp_json_encode(
                        [
                            'workflow'   => [
                                'name'  => $workflow['name'] ?? '',
                                'steps' => $steps,
                            ],
                            'run'        => $detail->get_data(),
                            'step_types' => $types,
                        ]
                    ),
                ],
            ],
            'explain',
            self::SCHEMA
        );
        if ( is_wp_error( $answer ) ) {
            return $answer;
        }
        $reply = $answer['reply'];
        return [
            'reason'     => (string) ( $reply['reason'] ?? '' ),
            'fix'        => array_slice( array_map( 'strval', (array) ( $reply['fix'] ?? [] ) ), 0, 3 ),
            'confidence' => in_array( $reply['confidence'] ?? '', [ 'low', 'medium', 'high' ], true ) ? $reply['confidence'] : 'low',
        ];
    }
}
