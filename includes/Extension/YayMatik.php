<?php
namespace YayMatik\Extension;

use YayMatik\Workflow\Core\Storage\VersionStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Extension\Run\Handovers;

defined( 'ABSPATH' ) || exit;

/** The Extension API version, and which workflows use a plugin's steps. The version changes only when the API does, apart from the plugin's. */
final class YayMatik {

    public const API_VERSION = '1.1.0';

    private function __construct() {
    }

    /**
     * The values of one config field that steps of this id still use in any workflow version or draft, so the plugin keeps what they point to.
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
     * Whether an active workflow uses the trigger. It returns true when that can't be read, so the plugin keeps listening.
     *
     * @param string $trigger_id
     */
    public static function is_trigger_active( string $trigger_id ): bool {
        $active = WorkflowStore::active_trigger_ids();
        return null === $active || in_array( $trigger_id, $active, true );
    }

    /**
     * Whether a YayMatik workflow sends this feature in the plugin's place now. False on any doubt, so the plugin sends; ask right before sending, not when scheduling.
     *
     * @param string $feature_id
     */
    public static function is_replaced( string $feature_id ): bool {
        return Handovers::is_replaced( $feature_id );
    }

    /**
     * Where the plugin's "Use a YayMatik workflow" link goes: a new draft copied from the plugin's settings (the feature's `draft`). Empty when the feature has no `draft`.
     *
     * @param string $feature_id
     */
    public static function upgrade_url( string $feature_id ): string {
        return empty( Handovers::features()[ $feature_id ]['draft'] ) ? '' : admin_url( 'admin.php?page=yaymatik#/workflows/upgrade/' . rawurlencode( $feature_id ) );
    }

    /**
     * For the plugin's settings: `replaced` (bool) and `workflows` the owner handed the feature to (`id`, `name`, `active`, `url`).
     *
     * @param string $feature_id
     */
    public static function handover( string $feature_id ): array {
        return Handovers::state( $feature_id );
    }
}
