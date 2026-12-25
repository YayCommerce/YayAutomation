<?php
namespace YayMatik\Workflow\Core\Templates;

use YayMatik\Workflow\Extension\Health\StepIndex;
use YayMatik\Workflow\Extension\Register\ExtensionModule;
use YayMatik\Workflow\Extension\Register\TemplateBuilder;
use YayMatik\Workflow\ModuleRegistry;
use YayMatik\Workflow\Modules\Module;

defined( 'ABSPATH' ) || exit;

/** The template library: core templates, then other plugins'. */
final class TemplateRegistry {

    /** The catalog's `templates`; shape of `WorkflowTemplate` (packages/types/src/workflow.ts). */
    public static function to_client(): array {
        $modules = ModuleRegistry::modules();
        return array_merge( self::core( $modules ), self::extensions( $modules ) );
    }

    /**
     * Core templates of these modules, in list order; one whose chain doesn't build (a step of a plugin that is off) is left out.
     *
     * @param Module[] $modules
     */
    public static function core( array $modules ): array {
        $list = [];
        foreach ( self::templates( $modules ) as $template ) {
            $graph = TemplateBuilder::graph( $template->steps() );
            if ( ! is_array( $graph ) ) {
                continue;
            }
            $list[] = [
                'id'          => $template->id(),
                'name'        => $template->name(),
                'description' => $template->description(),
                'category'    => $template->category(),
                'workflow'    => $template->workflow(),
                'createdAt'   => $template->created(),
                'graph'       => self::with_object_configs( $graph ),
            ];
        }
        return $list;
    }

    /**
     * The workflow of a template id a module lists and doesn't hide, and whether its versions run together, without building it; else null.
     *
     * @param string $id
     * @return array{workflow: string, together: bool}|null
     */
    public static function group( string $id ): ?array {
        $modules = ModuleRegistry::modules();
        foreach ( self::templates( $modules ) as $template ) {
            if ( $template->id() === $id ) {
                return [
                    'workflow' => $template->workflow(),
                    'together' => $template->runs_with_versions(),
                ];
            }
        }
        foreach ( $modules as $module ) {
            if ( ! $module instanceof ExtensionModule || ! isset( $module->templates()[ $id ] ) ) {
                continue;
            }
            return isset( StepIndex::hidden_templates()[ $id ] ) ? null : [
                'workflow' => $module->templates()[ $id ]['workflow'],
                'together' => false,
            ];
        }
        return null;
    }

    /**
     * @param Module[] $modules
     * @return Template[]
     */
    private static function templates( array $modules ): array {
        $templates = [];
        foreach ( $modules as $module ) {
            foreach ( $module->template_classes() as $class ) {
                $templates[] = new $class();
            }
        }
        return $templates;
    }

    /**
     * Other plugins' templates minus the hidden ones.
     *
     * @param Module[] $modules
     */
    private static function extensions( array $modules ): array {
        $hidden = null;
        $list   = [];
        foreach ( $modules as $module ) {
            if ( ! $module instanceof ExtensionModule ) {
                continue;
            }
            $hidden = $hidden ?? StepIndex::hidden_templates();
            foreach ( $module->templates() as $id => $args ) {
                $graph = isset( $hidden[ $id ] ) ? null : TemplateBuilder::graph( $args['steps'] );
                if ( ! is_array( $graph ) ) {
                    continue;
                }
                $list[] = [
                    'id'          => $id,
                    'name'        => $args['label'],
                    'description' => $args['description'],
                    'category'    => $args['library_category'],
                    'workflow'    => $args['workflow'],
                    'createdAt'   => $args['created'],
                    'before'      => $args['before'],
                    'plugin'      => $module->id(),
                    'graph'       => self::with_object_configs( $graph ),
                ];
            }
        }
        return $list;
    }

    /**
     * Configs as JSON objects, also when empty.
     *
     * @param array $graph
     */
    private static function with_object_configs( array $graph ): array {
        foreach ( $graph['nodes'] as $i => $node ) {
            $graph['nodes'][ $i ]['data']['config'] = (object) $node['data']['config'];
        }
        return $graph;
    }
}
