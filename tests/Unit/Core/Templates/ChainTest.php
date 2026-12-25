<?php
namespace YayMatik\Tests\Unit\Core\Templates;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Templates\Chain;

/** A template email's message: HTML from plain paragraphs, merge tags untouched. */
final class ChainTest extends TestCase {

    public function test_each_paragraph_is_a_p_and_line_breaks_stay(): void {
        $this->assertSame( "<p>Hi,</p>\n<p>See you,<br>\nShop</p>", Chain::email_message( [ 'Hi,', "See you,\nShop" ] ) );
    }

    public function test_text_is_escaped_but_quotes_and_merge_tags_stay(): void {
        $this->assertSame( '<p>Fish &amp; chips &lt;3 {{ site.name }}</p>', Chain::email_message( [ 'Fish & chips <3 {{ site.name }}' ] ) );
        $this->assertSame( '<p>Hi {{ customer.first_name | default: "there" }}, it’s &gt; &amp;lt;</p>', Chain::email_message( [ 'Hi {{ customer.first_name | default: "there" }}, it’s > &lt;' ] ) );
    }
}
