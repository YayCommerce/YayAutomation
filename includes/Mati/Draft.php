<?php
namespace YayMatik\Mati;

use YayMatik\Workflow\Core\Definition\Catalog;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;

defined( 'ABSPATH' ) || exit;

/** A workflow draft from the owner's words: the whole catalog in the prompt, checked as saving would check it, repaired once. */
final class Draft {

    // Long option lists (countries, currencies) cost thousands of tokens and never help a draft.
    private const MAX_OPTIONS = 12;

    /**
     * `possible: false` with `reason` when the catalog can't do it; else `name`, `graph`, `reason` and `issues` (empty when it saves cleanly).
     *
     * @param Client $client
     * @param string $request
     * @return array|\WP_Error
     */
    public static function run( Client $client, string $request ) {
        $catalog  = Catalog::to_client();
        $system   = self::system_prompt( $catalog );
        $schema   = self::schema( array_keys( $catalog['steps'] ) );
        $messages = [
            [
                'role'    => 'user',
                'content' => $request,
            ],
        ];
        $answer   = $client->ask( $system, $messages, 'draft', $schema );
        if ( is_wp_error( $answer ) ) {
            return $answer;
        }
        $draft = self::check( $answer['reply'] );
        if ( $draft['possible'] && $draft['issues'] ) {
            $messages[] = [
                'role'    => 'assistant',
                'content' => (string) wp_json_encode( $answer['reply'] ),
            ];
            $messages[] = [
                'role'    => 'user',
                'content' => self::repair_request( $draft['issues'] ),
            ];
            $again      = $client->ask( $system, $messages, 'draft', $schema );
            if ( is_wp_error( $again ) ) {
                return $again;
            }
            $repaired = self::check( $again['reply'] );
            // A repair that gives up, or makes things worse, must not hide the nearly done first draft.
            if ( $repaired['possible'] && count( $repaired['issues'] ) <= count( $draft['issues'] ) ) {
                $draft = $repaired;
            }
        }
        if ( ! $draft['possible'] ) {
            return [
                'possible' => false,
                'reason'   => $draft['reason'],
            ];
        }
        return $draft;
    }

    /**
     * The reply as a graph the editor can open, with what saving it would report.
     *
     * @param array $reply
     */
    private static function check( array $reply ): array {
        $possible = false !== ( $reply['possible'] ?? true );
        $name     = (string) ( $reply['name'] ?? '' );
        $nodes    = [];
        // Providers that don't enforce the schema may send any shape: skip what isn't an object, take config as a string or an object.
        foreach ( array_values( array_filter( (array) ( $reply['nodes'] ?? [] ), 'is_array' ) ) as $i => $node ) {
            $config  = $node['config'] ?? [];
            $config  = is_string( $config ) ? json_decode( $config, true ) : $config;
            $nodes[] = [
                'id'       => (string) ( $node['id'] ?? '' ),
                'kind'     => (string) ( $node['kind'] ?? '' ),
                'position' => [
                    'x' => 0,
                    'y' => $i * 170,
                ],
                'data'     => [
                    'block'  => (string) ( $node['block'] ?? '' ),
                    'config' => is_array( $config ) ? $config : [],
                ],
            ];
        }
        $edges = [];
        foreach ( array_filter( (array) ( $reply['edges'] ?? [] ), 'is_array' ) as $edge ) {
            $kept = [
                'id'     => (string) ( $edge['id'] ?? '' ),
                'source' => (string) ( $edge['source'] ?? '' ),
                'target' => (string) ( $edge['target'] ?? '' ),
            ];
            if ( ! empty( $edge['sourceHandle'] ) ) {
                $kept['sourceHandle'] = (string) $edge['sourceHandle'];
            }
            $edges[] = $kept;
        }
        $graph = [
            'nodes' => $nodes,
            'edges' => $edges,
        ];
        $draft = [
            'possible' => $possible,
            'reason'   => (string) ( $reply['reason'] ?? '' ),
            'name'     => $name,
            'graph'    => $graph,
            'issues'   => [],
        ];
        if ( ! $possible ) {
            return $draft;
        }
        $prepared = GraphSchema::prepare( $graph );
        if ( is_wp_error( $prepared ) ) {
            $draft['issues'] = [ $prepared->get_error_message() ];
            return $draft;
        }
        foreach ( Validator::errors(
            [
                'name'  => $name,
                'graph' => $prepared,
            ]
        ) as $error ) {
            $draft['issues'][] = ( isset( $error['nodeId'] ) ? 'node ' . $error['nodeId'] . ': ' : '' ) . $error['message'] . ( isset( $error['field'] ) ? ' (' . $error['field'] . ')' : '' );
        }
        return $draft;
    }

    /**
     * @param string[] $issues
     */
    private static function repair_request( array $issues ): string {
        return "Saving this workflow failed with these issues:\n- " . implode( "\n- ", $issues ) . "\nReturn the whole draft again, fixed.";
    }

    /**
     * Step config travels as a JSON string: free providers reject open-ended objects in a schema.
     *
     * @param string[] $step_ids
     */
    private static function schema( array $step_ids ): array {
        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => [ 'possible', 'reason', 'name', 'nodes', 'edges' ],
            'properties'           => [
                'possible' => [ 'type' => 'boolean' ],
                'reason'   => [
                    'type'        => 'string',
                    'description' => 'Why the workflow does what was asked, or why it cannot be built.',
                ],
                'name'     => [ 'type' => 'string' ],
                'nodes'    => [
                    'type'  => 'array',
                    'items' => [
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'required'             => [ 'id', 'kind', 'block', 'config' ],
                        'properties'           => [
                            'id'     => [ 'type' => 'string' ],
                            'kind'   => [
                                'type' => 'string',
                                'enum' => [ 'trigger', 'condition', 'action' ],
                            ],
                            'block'  => [
                                'type' => 'string',
                                'enum' => array_values( array_map( 'strval', $step_ids ) ),
                            ],
                            'config' => [
                                'type'        => 'string',
                                'description' => 'The step config as a JSON object string.',
                            ],
                        ],
                    ],
                ],
                'edges'    => [
                    'type'  => 'array',
                    'items' => [
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'required'             => [ 'id', 'source', 'target', 'sourceHandle' ],
                        'properties'           => [
                            'id'           => [ 'type' => 'string' ],
                            'source'       => [ 'type' => 'string' ],
                            'target'       => [ 'type' => 'string' ],
                            'sourceHandle' => [
                                'type'        => 'string',
                                'enum'        => [ 'then', 'otherwise', '' ],
                                'description' => '"" unless the source is a condition.',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Rules, then every step, data field and template. The same bytes every call, so providers can cache it.
     *
     * @param array $catalog
     */
    private static function system_prompt( array $catalog ): string {
        $steps = [];
        foreach ( $catalog['steps'] as $id => $step ) {
            $line   = '- ' . $id . ' [' . $step['kind'] . ', ' . $step['plugin'] . ']: ' . $step['label'] . '. ' . ( $step['description'] ?? '' );
            $fields = [];
            foreach ( $step['fields'] ?? [] as $field ) {
                $fields[] = '    - ' . self::field( $field );
            }
            if ( $fields ) {
                $line .= "\n  config:\n" . implode( "\n", $fields );
            }
            if ( ! empty( $step['outputs'] ) ) {
                $line .= "\n  outputs: " . implode( ', ', array_column( $step['outputs'], 'key' ) );
            }
            $steps[] = $line;
        }
        $data = [];
        foreach ( $catalog['data'] as $item ) {
            $fields = [];
            foreach ( $item['fields'] ?? [] as $field ) {
                $fields[] = $field['key'] . ' (' . $field['type'] . ')' . self::options( $field['options'] ?? [] );
            }
            $data[] = '- ' . $item['id'] . ': ' . ( $item['description'] ?? '' ) . "\n  " . implode( '; ', $fields );
        }
        $templates = [];
        foreach ( $catalog['templates'] as $template ) {
            $graph       = [
                'nodes' => array_map(
                    static function ( array $node ): array {
                        unset( $node['position'] );
                        return $node;
                    },
                    $template['graph']['nodes'] ?? []
                ),
                'edges' => $template['graph']['edges'] ?? [],
            ];
            $templates[] = '### ' . $template['name'] . ' (' . ( $template['plugin'] ?? 'yaymatik' ) . ")\n" . ( $template['description'] ?? '' ) . "\n" . wp_json_encode( $graph );
        }

        return 'You draft automation workflows for YayMatik, a WooCommerce automation plugin.
The merchant describes what they want. You return one workflow draft as JSON. The merchant reviews it before turning it on.

## Rules
- Use only the steps listed under "Steps". Never invent a step id, a config key or a plugin.
- A workflow has exactly one trigger node. Every other node is reached from it through edges.
- Node: { id, kind: "trigger" | "condition" | "action", block: <step id>, config: <JSON object string> }. Ids: letters, digits, _ and -.
- Edge: { id, source, target, sourceHandle }. sourceHandle is "then" (rules match) or "otherwise" on an edge leaving a condition, "" otherwise.
- Condition config: { match: "all" | "any", rules: [ { field: <data field key>, operator, value } ] }.
- Text can insert data with {{ key }}, e.g. {{ customer.first_name | default: "there" }}. Email messages are HTML.
- A later step can insert an earlier step\'s output with {{ steps.<node id>.<output> }}, and the trigger\'s with {{ trigger.<output> }}.
- Use a step from another plugin only when the request needs what it does.
- If no listed step can do what the merchant asks, set possible to false, explain why in reason, and return no nodes or edges.

## Operators
' . wp_json_encode( $catalog['operators'] ) . '

## Steps
' . implode( "\n", $steps ) . '

## Data fields
' . implode( "\n", $data ) . '

## Templates (examples of good workflows)
' . implode( "\n\n", $templates );
    }

    /**
     * @param array $field
     */
    private static function field( array $field ): string {
        $default = ! isset( $field['default'] ) || '' === $field['default'] ? '' : ' default ' . wp_json_encode( $field['default'] );
        return $field['key'] . ': ' . $field['type'] . ( empty( $field['required'] ) ? '' : ', required' ) . self::options( $field['options'] ?? [] ) . $default;
    }

    /**
     * @param array[] $options
     */
    private static function options( array $options ): string {
        if ( ! $options ) {
            return '';
        }
        $values = array_column( $options, 'value' );
        if ( count( $values ) > self::MAX_OPTIONS ) {
            return ' (' . count( $values ) . ' options, e.g. ' . implode( ', ', array_slice( $values, 0, 3 ) ) . ')';
        }
        return ' (' . implode( ' | ', $values ) . ')';
    }
}
