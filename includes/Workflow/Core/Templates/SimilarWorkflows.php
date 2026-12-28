<?php
namespace YayMatik\Workflow\Core\Templates;

use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** Active workflows that do the same job as one about to be activated: made from the same template or another version of it. */
final class SimilarWorkflows {

    /**
     * `[ { id, name } ]` for the Activate dialog's notice.
     *
     * @param array $workflow As `WorkflowStore::find()` gives it.
     */
    public static function of( array $workflow ): array {
        if ( null === $workflow['settings']['template'] ) {
            return [];
        }
        $candidates = WorkflowStore::active_for_trigger( self::trigger( $workflow ) );
        return array_map(
            fn( array $other ) => [
                'id'   => $other['id'],
                'name' => $other['name'],
            ],
            self::among( $workflow, $candidates )
        );
    }

    /**
     * Active candidates on the same live trigger from the same template, or another version of it unless versions run together; by name.
     *
     * @param array   $workflow
     * @param array[] $candidates
     * @return array[]
     */
    public static function among( array $workflow, array $candidates ): array {
        $template = $workflow['settings']['template'];
        if ( null === $template ) {
            return [];
        }
        $group   = TemplateRegistry::group( $template );
        $trigger = self::trigger( $workflow );
        $similar = array_values(
            array_filter(
                $candidates,
                function ( array $other ) use ( $workflow, $template, $group, $trigger ): bool {
                    $theirs = $other['settings']['template'];
                    if ( $other['id'] === $workflow['id'] || 'active' !== $other['status'] || null === $theirs || self::trigger( $other ) !== $trigger ) {
                        return false;
                    }
                    if ( $theirs === $template ) {
                        return true;
                    }
                    if ( null === $group || $group['together'] ) {
                        return false;
                    }
                    $other_group = TemplateRegistry::group( $theirs );
                    return null !== $other_group && $other_group['workflow'] === $group['workflow'];
                }
            )
        );
        usort( $similar, fn( array $a, array $b ): int => [ strtolower( $a['name'] ), (int) $a['id'] ] <=> [ strtolower( $b['name'] ), (int) $b['id'] ] );
        return $similar;
    }

    /**
     * @param array $workflow
     */
    private static function trigger( array $workflow ): string {
        return (string) ( GraphSchema::trigger( $workflow['graph']['nodes'] )['data']['block'] ?? '' );
    }
}
