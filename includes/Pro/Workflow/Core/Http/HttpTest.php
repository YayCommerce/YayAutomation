<?php
namespace YayMatik\Pro\Workflow\Core\Http;

use YayMatik\Pro\Workflow\Actions\SendHttpRequest;
use YayMatik\Pro\Workflow\Actions\SendTwilioSms;
use YayMatik\Workflow\Core\Data\LearnedFields;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Email\EmailPreview;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Extension\Health\StepIndex;

defined( 'ABSPATH' ) || exit;

/** Send test of an HTTP request step, from its unsaved config: one real request with sample data. */
final class HttpTest {

    /**
     * @param mixed  $graph
     * @param string $node_id
     * @param mixed  $config
     * @return array|\WP_Error `ok`, `status`, `reason`, `ms`, `body` (cut at 10 KB), `fields` (learned from a JSON object), `message`, `sample` (made-up data).
     */
    public static function send( $graph, string $node_id, $config ) {
        if ( is_array( $graph ) ) {
            foreach ( is_array( $graph['nodes'] ?? null ) ? $graph['nodes'] : [] as $i => $node ) {
                if ( is_array( $node ) && ( $node['id'] ?? null ) === $node_id ) {
                    $graph['nodes'][ $i ]['data']['config'] = is_array( $config ) ? $config : [];
                }
            }
        }
        $graph = GraphSchema::prepare( $graph, is_array( $graph['nodes'] ?? null ) ? array_filter( $graph['nodes'], fn( $node ) => is_array( $node ) && null !== StepIndex::inactive( (string) ( $node['data']['block'] ?? '' ) ) ) : [] );
        if ( is_wp_error( $graph ) ) {
            return $graph;
        }
        $nodes = GraphSchema::by_id( $graph['nodes'] );
        $node  = $nodes[ $node_id ] ?? null;
        $step  = $node && $node['data']['block'] ? StepRegistry::get( $node['data']['block'] ) : null;
        if ( ! $step instanceof SendHttpRequest ) {
            return new \WP_Error( 'yaymatik_not_http', __( 'Only an HTTP request step can send a test.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $issues = array_values(
            array_filter(
                Validator::errors(
                    [
                        'name'  => 'Send test',
                        'graph' => $graph,
                    ]
                ),
                fn( array $issue ) => ( $issue['nodeId'] ?? null ) === $node_id
            )
        );
        if ( $issues ) {
            return new \WP_Error(
                'yaymatik_invalid_step',
                $issues[0]['message'],
                [
                    'status' => 400,
                    'errors' => $issues,
                ]
            );
        }

        $trigger_node            = GraphSchema::trigger( $graph['nodes'] );
        $trigger                 = $trigger_node && $trigger_node['data']['block'] ? StepRegistry::get( $trigger_node['data']['block'] ) : null;
        $trigger                 = $trigger instanceof Trigger ? $trigger->configured( (array) $trigger_node['data']['config'] ) : null;
        list( $values, $sample ) = EmailPreview::sample_values( $graph, $node_id );
        $config                  = $step->sanitize( $node['data']['config'] );
        // A test text goes to a number the owner typed, never to a customer picked as sample data; with its + it can't take the sample customer's calling code either.
        if ( $step instanceof SendTwilioSms && 0 !== strpos( (string) $config['to'], '+' ) ) {
            return new \WP_Error( 'yaymatik_http_request', __( 'Type the test number in international format, starting with +.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $request = $step->request( $values, $trigger, $config );
        if ( is_string( $request ) ) {
            return new \WP_Error( 'yaymatik_http_request', $request, [ 'status' => 400 ] );
        }
        $sent = $step->answered( OutgoingRequest::send( ...$request ), $config );
        return [
            'ok'      => $sent['ok'],
            'status'  => $sent['status'],
            'reason'  => $sent['reason'],
            'ms'      => $sent['ms'],
            'body'    => OutgoingRequest::cap( $sent['body'] ),
            'fields'  => $sent['ok'] ? LearnedFields::of( SendHttpRequest::top_level( $sent['body'] ) ) : [],
            'message' => $sent['message'],
            'sample'  => $sample,
        ];
    }
}
