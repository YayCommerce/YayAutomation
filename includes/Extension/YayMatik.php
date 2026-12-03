<?php
namespace YayMatik\Extension;

use YayMatik\Workflow\Core\Storage\VersionStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** The Extension API version, independent of the plugin's (docs/extension-api.md). */
final class YayMatik {

    public const API_VERSION = '1.1.0';

    private function __construct() {
    }

    /**
     * Values of one config field still used by a step of this id in any version or draft (docs/extension-api.md §5.6).
     *
     * @param string $step_id
     * @param string $field
     * @return array
     */
    public static function references( string $step_id, string $field ): array {
        $values = [];
        foreach ( VersionStore::graphs_with_step( $step_id ) as $graph ) {
            foreach ( is_array( $graph['nodes'] ?? null ) ? $graph['nodes'] : [] as $node ) {
                $value = $node['data']['config'][ $field ] ?? null;
                if ( ( $node['data']['block'] ?? null ) === $step_id && is_scalar( $value ) && '' !== $value ) {
                    $values[] = $value;
                }
            }
        }
        return array_values( array_unique( $values, SORT_REGULAR ) );
    }

    /**
     * Whether an active workflow uses the trigger; true when that can't be read (docs/extension-api.md §5.3).
     *
     * @param string $trigger_id
     */
    public static function is_trigger_active( string $trigger_id ): bool {
        $active = WorkflowStore::active_trigger_ids();
        return null === $active || in_array( $trigger_id, $active, true );
    }
}
