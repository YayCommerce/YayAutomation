<?php
/**
 * Saves an order screen as a browser would (host PHP, not wp-cli): loads the edit page with the given cookies, keeps every
 * field of its form as the page filled it, sets the Tags box to the given values, and posts the form, as another user when a
 * second cookie header is given (someone who can't open the screen posting a form they got).
 *   php order-form-post.php <edit url> <cookie header> <values, comma-separated; "-" for none> [<cookie header to post with>]
 * Prints `status=<code>` and `form=<yes|no>`.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev script without WordPress.

list( , $url, $cookie, $values, $poster ) = array_pad( $argv, 5, '' );
$values                                   = '-' === $values || '' === $values ? [] : explode( ',', $values );

$fetch = function ( string $method, string $target, string $body = '', string $cookie = '' ) {
    $context = stream_context_create(
        [
            'http' => [
                'method'          => $method,
                'header'          => "Cookie: {$cookie}\r\n" . ( 'POST' === $method ? "Content-Type: application/x-www-form-urlencoded\r\n" : '' ),
                'content'         => $body,
                'follow_location' => 0,
                'ignore_errors'   => true,
            ],
        ]
    );
    $html    = (string) file_get_contents( $target, false, $context );
    $status  = 0;
    foreach ( $http_response_header ?? [] as $line ) {
        if ( preg_match( '#^HTTP/\S+ (\d+)#', $line, $m ) ) {
            $status = (int) $m[1];
        }
    }
    return [ $status, $html ];
};

list( , $html ) = $fetch( 'GET', $url, '', $cookie );
$dom            = new DOMDocument();
libxml_use_internal_errors( true );
if ( '' !== $html ) {
    $dom->loadHTML( $html );
}
$form = null;
foreach ( $dom->getElementsByTagName( 'form' ) as $candidate ) {
    if ( in_array( $candidate->getAttribute( 'id' ), [ 'post', 'order' ], true ) ) {
        $form = $candidate;
    }
}
if ( ! $form ) {
    echo "status=0\nform=no\n";
    exit( 0 );
}

$fields = [];
$xpath  = new DOMXPath( $dom );
foreach ( $xpath->query( './/input|.//select|.//textarea', $form ) as $control ) {
    $name = $control->getAttribute( 'name' );
    if ( '' === $name || $control->hasAttribute( 'disabled' ) || 'yaymatik_order_tags[]' === $name ) {
        continue;
    }
    $type = strtolower( $control->getAttribute( 'type' ) );
    if ( 'input' === $control->nodeName ) {
        if ( in_array( $type, [ 'checkbox', 'radio' ], true ) && ! $control->hasAttribute( 'checked' ) ) {
            continue;
        }
        // The "Update" / "Save" button the user clicks; other buttons don't post.
        if ( in_array( $type, [ 'submit', 'button', 'image', 'reset', 'file' ], true ) && 'save' !== $name ) {
            continue;
        }
        $fields[] = [ $name, $control->getAttribute( 'value' ) ];
    } elseif ( 'textarea' === $control->nodeName ) {
        $fields[] = [ $name, $control->textContent ];
    } else {
        $options  = $xpath->query( './/option', $control );
        $selected = [];
        foreach ( $options as $option ) {
            if ( $option->hasAttribute( 'selected' ) ) {
                $selected[] = $option->hasAttribute( 'value' ) ? $option->getAttribute( 'value' ) : $option->textContent;
            }
        }
        if ( ! $selected && ! $control->hasAttribute( 'multiple' ) && $options->length ) {
            $first      = $options->item( 0 );
            $selected[] = $first->hasAttribute( 'value' ) ? $first->getAttribute( 'value' ) : $first->textContent;
        }
        foreach ( $selected as $value ) {
            $fields[] = [ $name, $value ];
        }
    }
}
foreach ( $values as $value ) {
    $fields[] = [ 'yaymatik_order_tags[]', $value ];
}
$body   = implode( '&', array_map( fn( array $field ) => rawurlencode( $field[0] ) . '=' . rawurlencode( $field[1] ), $fields ) );
$action = $form->getAttribute( 'action' );
$parts  = parse_url( $url );
$base   = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
if ( '' === $action ) {
    $target = $url;
} elseif ( preg_match( '#^https?://#', $action ) ) {
    $target = $action;
} elseif ( 0 === strpos( $action, '/' ) ) {
    $target = $base . $action;
} elseif ( 0 === strpos( $action, '?' ) ) {
    $target = $base . $parts['path'] . $action;
} else {
    $target = $base . substr( $parts['path'], 0, (int) strrpos( $parts['path'], '/' ) + 1 ) . $action;
}
list( $status ) = $fetch( 'POST', html_entity_decode( $target ), $body, '' === $poster ? $cookie : $poster );
echo "status={$status}\nform=yes\n";
