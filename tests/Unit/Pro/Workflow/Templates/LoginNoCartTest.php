<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Templates;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Templates\Login\LoginNoCart;
use YayMatik\Workflow\Core\Templates\TemplateRegistry;
use YayMatik\Workflow\ModuleRegistry;

require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';

/** The check-login script runs the graph in tests/Unit/Pro/fixtures/login-no-cart.json through the engine: it must be the template's. */
final class LoginNoCartTest extends TestCase {

    public function test_the_check_login_fixture_is_the_templates_graph(): void {
        $entry = array_values( array_filter( TemplateRegistry::core( ModuleRegistry::modules() ), fn( array $template ) => LoginNoCart::ID === $template['id'] ) )[0];

        $this->assertSame(
            wp_json_encode( json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/login-no-cart.json' ) ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
            wp_json_encode( $entry['graph'] )
        );
    }
}
