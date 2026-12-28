<?php
/**
 * Template ids on a real site (wp-cli). `main`: create from a catalog id and a junk one, every PUT and action keeps the
 * id, Activate's similar list for versions (by name), versions that run together and copies; prints `INFO acme=<id>`, a workflow
 * from the acme template. `acme-off <id>`: with acme-rewards off, that workflow opens and its similar list is `[]`.
 * `cleanup`: removes the workflows. check-templates.sh runs them. Prints PASS / FAIL lines.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Core\Templates\TemplateRegistry;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_TEMPLATES = 'Check templates:';

wp_set_current_user( 1 );
$mode  = (string) ( $args[0] ?? 'main' );
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
$rest  = function ( string $method, string $path, array $body = [] ) {
    $request = new WP_REST_Request( $method, '/yaymatik/v1' . $path );
    if ( $body ) {
        $request->set_header( 'content-type', 'application/json' );
        $request->set_body( wp_json_encode( $body ) );
    }
    return rest_do_request( $request );
};
$entry = function ( string $id ): ?array {
    foreach ( TemplateRegistry::to_client() as $template ) {
        if ( $template['id'] === $id ) {
            return $template;
        }
    }
    return null;
};
// Use template: the catalog graph under its id, as the editor's Create sends it.
$use      = function ( string $template, string $label, ?array $graph = null ) use ( $rest, $entry ): int {
    $created = $rest(
        'POST',
        '/workflows',
        [
            'name'     => CHECK_TEMPLATES . " {$label} (temporary)",
            'graph'    => $graph ?? ( $entry( $template )['graph'] ?? [] ),
            'template' => $template,
        ]
    );
    return 201 === $created->get_status() ? (int) $created->get_data()['id'] : 0;
};
$template = fn( int $id ) => $rest( 'GET', "/workflows/{$id}" )->get_data()['settings']['template'];
$similar  = fn( int $id ) => array_map( 'intval', array_column( (array) $rest( 'GET', "/workflows/{$id}/similar" )->get_data(), 'id' ) );
$activate = fn( int $id ) => 200 === $rest( 'POST', "/workflows/{$id}/activate" )->get_status() && 'active' === WorkflowStore::find( $id )['status'];

try {
    switch ( $mode ) {
        case 'main':
            echo "--- create\n";
            $first = $use( 'first-order-thank-you-discount', 'first-order discount' );
            $ok( $first > 0 && 'first-order-thank-you-discount' === $template( $first ), 'a workflow from a catalog id reads it back' );
            $junk = $use( 'no-such-template', 'junk id', $entry( 'first-order-thank-you-discount' )['graph'] );
            $ok( $junk > 0 && null === $template( $junk ), 'a junk id is dropped: settings.template is null' );
            $ok( [] === $similar( $junk ), 'a workflow with no id has no similar workflows' );

            echo "--- PUT and actions keep the id\n";
            $steps = [
                'run limit'     => fn() => $rest(
                    'PATCH',
                    "/workflows/{$first}",
                    [
                        'settings' => [
                            'runLimit' => [
                                'perHour' => 5,
                                'perDay'  => null,
                            ],
                        ],
                    ]
                ),
                'transactional' => fn() => $rest( 'PATCH', "/workflows/{$first}", [ 'settings' => [ 'transactional' => true ] ] ),
                'rename'        => fn() => $rest( 'PATCH', "/workflows/{$first}", [ 'name' => CHECK_TEMPLATES . ' first-order discount renamed (temporary)' ] ),
                'activate'      => fn() => $rest( 'POST', "/workflows/{$first}/activate" ),
                'deactivate'    => fn() => $rest( 'POST', "/workflows/{$first}/deactivate" ),
            ];
            foreach ( $steps as $what => $step ) {
                $status = $step()->get_status();
                $ok( 200 === $status && 'first-order-thank-you-discount' === $template( $first ), "{$what} ({$status}), then GET: the id is kept" );
            }
            $refused = $rest( 'PATCH', "/workflows/{$first}", [ 'settings' => [ 'template' => 'cart-reminder' ] ] );
            $ok( 400 === $refused->get_status() && 'first-order-thank-you-discount' === $template( $first ), 'PUT settings.template is refused (400), the id is unchanged' );

            // A graph that overlaps acme's points email, under a catalog id, so it can be handed over.
            $upgrade = $rest( 'POST', '/workflows/upgrade', [ 'feature' => 'acme_rewards_points_email' ] )->get_data();
            $points  = $use( 'welcome-email', 'points email', $upgrade['graph'] ?? [] );
            WorkflowStore::delete( (int) ( $upgrade['id'] ?? 0 ) );
            $handed = $rest(
                'POST',
                "/workflows/{$points}/handover",
                [
                    'feature'  => 'acme_rewards_points_email',
                    'handOver' => true,
                ]
            );
            $ok( 200 === $handed->get_status() && [ 'acme_rewards_points_email' ] === WorkflowStore::find( $points )['settings']['replaces'] && 'welcome-email' === $template( $points ), 'hand over (' . $handed->get_status() . '), then GET: the id is kept' );

            echo "--- similar\n";
            $ok( $activate( $first ), 'first-order discount is active again' );
            $shipping = $use( 'first-order-thank-you-free-shipping', 'first-order free shipping' );
            $ok( [ $first ] === $similar( $shipping ), 'two first-order versions: the active one is named' );
            $ok( [] === $similar( $first ), 'the inactive free-shipping version is not named' );
            // Activated last, free shipping comes first in update order; by name, "discount" goes first.
            $ok( $activate( $shipping ), 'first-order free shipping is active' );
            $third = $use( 'first-order-thank-you-discount', 'first-order discount copy' );
            $ok( [ $first, $shipping ] === $similar( $third ), 'two active first-order versions: named by name, not by last update' );

            $cross = $use( 'cross-sell-first-time-buyers', 'cross-sell first-time' );
            $ok( $activate( $cross ), 'cross-sell first-time buyers is active' );
            $repeat = $use( 'cross-sell-repeat-buyers', 'cross-sell repeat' );
            $ok( [] === $similar( $repeat ), 'two cross-sell versions: not named (their versions run together)' );
            $copy = $use( 'cross-sell-first-time-buyers', 'cross-sell first-time copy' );
            $ok( [ $cross ] === $similar( $copy ), 'the same cross-sell template twice: named' );

            $acme = $use( 'acme_rewards_welcome_bonus', 'acme welcome bonus' );
            $ok( $acme > 0 && 'acme_rewards_welcome_bonus' === $template( $acme ), 'an acme template id is kept while acme is on' );
            echo "INFO acme={$acme}\n";
            break;

        case 'acme-off':
            $acme   = (int) ( $args[1] ?? 0 );
            $opened = $rest( 'GET', "/workflows/{$acme}" );
            $ok( 200 === $opened->get_status() && 'acme_rewards_welcome_bonus' === $opened->get_data()['settings']['template'], 'acme off: its workflow opens, the id is still stored' );
            $asked = $rest( 'GET', "/workflows/{$acme}/similar" );
            $ok( 200 === $asked->get_status() && [] === $asked->get_data(), 'acme off: similar answers 200 with []' );
            break;

        case 'cleanup':
            $left = yaymatik_check_remove_workflows( CHECK_TEMPLATES );
            $ok( [] === $left, 'the check workflows are removed' );
            break;
    }
} catch ( Throwable $e ) {
    $ok( false, get_class( $e ) . ': ' . $e->getMessage() );
}

echo $fails ? "FAIL {$fails} check(s) failed\n" : "PASS done\n";
