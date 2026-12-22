<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Apps\OtherApis;
use YayMatik\Workflow\Core\Apps\AppTypes;
use YayMatik\Workflow\Core\Definition\ProCatalog;

/** Other APIs: registered by YayMatik Pro, so not shown locked; its check reads only the header name. */
final class OtherApisTest extends TestCase {

    public function test_yaymatik_pro_registers_it(): void {
        $this->assertInstanceOf( OtherApis::class, AppTypes::get( OtherApis::ID ) );
        $this->assertSame( [], ProCatalog::apps() );
    }

    public function test_a_header_name_with_a_space_fails_the_check(): void {
        $this->assertFalse( ( new OtherApis() )->check( 'key', [ 'header' => 'X API Key' ] )['ok'] );
        $this->assertFalse( ( new OtherApis() )->check( 'key', [ 'header' => '' ] )['ok'] );
        $this->assertTrue( ( new OtherApis() )->check( 'key', [ 'header' => 'X-API-Key' ] )['ok'] );
    }
}
