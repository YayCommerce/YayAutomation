<?php
/**
 * The real catalog in the shape the E2 knowledge base needs: steps, data fields, extension templates, plugins and Pro names.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Definition\Catalog;
use YayMatik\Workflow\Core\Definition\ProCatalog;

$yaymatik_catalog = Catalog::to_client();
$yaymatik_fields  = [];
foreach ( $yaymatik_catalog['data'] as $yaymatik_group ) {
    foreach ( $yaymatik_group['fields'] as $yaymatik_field ) {
        $yaymatik_fields[] = [
            'key'   => $yaymatik_field['key'],
            'label' => $yaymatik_field['label'],
            'group' => $yaymatik_group['label'],
        ];
    }
}

echo wp_json_encode(
    [
        'steps'      => array_map(
            fn( $id, $step ) => [
                'id'          => $id,
                'plugin'      => $step['plugin'],
                'kind'        => $step['kind'],
                'label'       => $step['label'],
                'description' => $step['description'] ?? '',
            ],
            array_keys( $yaymatik_catalog['steps'] ),
            $yaymatik_catalog['steps']
        ),
        'fields'     => $yaymatik_fields,
        'templates'  => array_map(
            fn( $template ) => [
                'id'          => $template['id'],
                'plugin'      => $template['plugin'] ?? '',
                'name'        => $template['name'],
                'description' => $template['description'],
            ],
            $yaymatik_catalog['templates']
        ),
        'plugins'    => array_map(
            fn( $plugin ) => [
                'id'          => $plugin['id'],
                'label'       => $plugin['label'],
                'description' => $plugin['description'],
            ],
            $yaymatik_catalog['plugins']
        ),
        'pro_steps'  => array_keys( ProCatalog::STEPS ),
        'pro_fields' => ProCatalog::FIELDS,
    ]
);
