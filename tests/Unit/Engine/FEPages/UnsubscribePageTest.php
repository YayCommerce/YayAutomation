<?php
namespace YayMatik\Tests\Unit\Engine\FEPages;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\FEPages\UnsubscribePage;
use YayMatik\Tests\Support\FakeWpdb;

/** What an unsubscribe request may do: the button needs its nonce, a mail app's one-click only the signed link. */
final class UnsubscribePageTest extends TestCase {

    private const EMAIL = 'ann@example.test';

    public function test_a_link_whose_token_fails_is_invalid_even_as_one_click(): void {
        $this->assertSame( 'invalid', UnsubscribePage::request( null, true, [ 'List-Unsubscribe' => 'One-Click' ] ) );
        $this->assertSame( 'invalid', UnsubscribePage::request( null, false, [] ) );
    }

    public function test_get_only_shows_the_button(): void {
        $this->assertSame( 'confirm', UnsubscribePage::request( self::EMAIL, false, [ '_wpnonce' => $this->nonce() ] ) );
    }

    public function test_the_button_unsubscribes_with_its_nonce(): void {
        $this->assertSame( UnsubscribePage::UNSUBSCRIBE, UnsubscribePage::request( self::EMAIL, true, [ '_wpnonce' => $this->nonce() ] ) );
    }

    /**
     * @dataProvider posts_without_a_valid_nonce
     * @param array $body
     */
    public function test_a_post_without_a_valid_nonce_shows_the_button_again( array $body ): void {
        $this->assertSame( 'confirm', UnsubscribePage::request( self::EMAIL, true, $body ) );
    }

    public function posts_without_a_valid_nonce(): array {
        return [
            'no nonce'                 => [ [] ],
            'empty nonce'              => [ [ '_wpnonce' => '' ] ],
            'wrong nonce'              => [ [ '_wpnonce' => 'nonce:something_else' ] ],
            'another address\'s nonce' => [ [ '_wpnonce' => 'nonce:yaymatik_unsubscribe_' . md5( 'bob@example.test' ) ] ],
            'one-click, other value'   => [ [ 'List-Unsubscribe' => 'yes' ] ],
        ];
    }

    public function test_a_mail_apps_one_click_needs_only_the_signed_link(): void {
        $this->assertSame( UnsubscribePage::UNSUBSCRIBE, UnsubscribePage::request( self::EMAIL, true, [ 'List-Unsubscribe' => 'One-Click' ] ) );
    }

    public function test_subscribe_again_needs_its_own_nonce_and_one_click_never_subscribes(): void {
        $subscribe = 'nonce:yaymatik_subscribe_' . md5( self::EMAIL );

        $this->assertSame(
            UnsubscribePage::SUBSCRIBE,
            UnsubscribePage::request(
                self::EMAIL,
                true,
                [
                    '_wpnonce'           => $subscribe,
                    'yaymatik_subscribe' => '1',
                ]
            )
        );
        $this->assertSame(
            'confirm',
            UnsubscribePage::request(
                self::EMAIL,
                true,
                [
                    '_wpnonce'           => $this->nonce(),
                    'yaymatik_subscribe' => '1',
                ]
            ),
            'the unsubscribe nonce doesn’t subscribe'
        );
        $this->assertSame(
            UnsubscribePage::UNSUBSCRIBE,
            UnsubscribePage::request(
                self::EMAIL,
                true,
                [
                    'List-Unsubscribe'   => 'One-Click',
                    'yaymatik_subscribe' => '1',
                ]
            )
        );
        $this->assertSame( 'confirm', UnsubscribePage::request( self::EMAIL, true, [ '_wpnonce' => $subscribe ] ), 'the subscribe nonce doesn’t unsubscribe' );
    }

    private function nonce(): string {
        return 'nonce:yaymatik_unsubscribe_' . md5( self::EMAIL );
    }

    public function test_a_get_shows_done_only_for_a_stored_unsubscribe_and_the_button_when_the_read_fails(): void {
        $db                               = new FakeWpdb();
        $GLOBALS['wpdb']                  = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '14' ];
        try {
            $db->results = [ [ [ 'status' => 'unsubscribed' ] ] ];
            $this->assertSame( 'done', UnsubscribePage::state( self::EMAIL ) );
            $db->results = [ [ [ 'status' => 'subscribed' ] ] ];
            $this->assertSame( 'confirm', UnsubscribePage::state( self::EMAIL ) );
            $db->results = [ false ];
            $this->assertSame( 'confirm', UnsubscribePage::state( self::EMAIL ), 'a failed read' );
            $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '13' ];
            $this->assertSame( 'confirm', UnsubscribePage::state( self::EMAIL ), 'another load installs' );
        } finally {
            $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
            unset( $GLOBALS['yaymatik_test_options'] );
        }
    }
}
