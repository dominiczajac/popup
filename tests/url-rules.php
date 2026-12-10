<?php
/** Bounded rule parsing and canonical URL matches, independent of the WordPress runtime. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'ABSPATH', __DIR__ . '/' );
$home = 'https://shop.example.test/store/';
function home_url( $path ) { return $GLOBALS['home']; }
function wp_parse_url( $value, $part = -1 ) { return parse_url( $value, $part ); }
function wp_parse_str( $raw, &$query ) { parse_str( $raw, $query ); }
require __DIR__ . '/../includes/url-rules.php';
$tests = 0;
function expect( $condition, $why ) {
    ++$GLOBALS['tests'];
    if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $why ); }
}
$parse = static fn( $line ) => Tickloom\Popups\Url_Rules::line( $line, Tickloom\Popups\Url_Rules::path(...) );
expect( [ 'id', 123 ] === $parse( '123' ), 'native post ID' );
expect( [ 'exact', '/store/offers' ] === $parse( '/store/offers/' ), 'plain path and trailing slash' );
expect( [ 'prefix', '/store/offer' ] === $parse( 'prefix /store/offer' ), 'legacy prefix' );
expect( [ 'exact', '/store/żółty' ] === $parse( 'https://SHOP.example.test/store/%C5%BC%C3%B3%C5%82ty/?utm_campaign=winter#more' ), 'same-site URL normalizes its path' );
expect( [ 'exact', '/store/offers' ] === $parse( 'http://shop.example.test/store/offers/' ), 'traditional or HTTPS site link' );
expect( [ 'id', 24 ] === $parse( 'https://shop.example.test/store/?page_id=24&utm_medium=test' ), 'plain WordPress URL targets its own page' );
expect( null === $parse( 'https://else.example.test/store/offers' ) && null === $parse( 'https://shop.example.test:4040/store/offers' ), 'rule must refer to the current site' );
$home = 'http://shop.example.test:8089/store/';
expect( [ 'exact', '/store/offers' ] === $parse( 'http://shop.example.test:8089/store/offers' ), 'nonstandard port matches only that site' );
$rule = $parse( 'regex ^/store/(?:offers|sale)/[a-z-]+$' );
expect( [ 'regex', '^/store/(?:offers|sale)/[a-z-]+$' ] === $rule && Tickloom\Popups\Url_Rules::text( $rule ) === 'regex ^/store/(?:offers|sale)/[a-z-]+$', 'regex saves and reloads without losing its symbols' );
expect( Tickloom\Popups\Url_Rules::matches( [ $rule ], '/store/offers/winter', 12 ) && ! Tickloom\Popups\Url_Rules::matches( [ $rule ], '/store/other/winter', 12 ), 'regex matches normalized path' );
expect( 'regex ^/store/\\d+$' === Tickloom\Popups\Url_Rules::text( $parse( 'regex ^/store/\\d+$' ) ), 'preserve an escaped regex token on reload' );
expect( null === $parse( 'regex ^(/store/' ), 'invalid regex is rejected during save' );
expect( true === Tickloom\Popups\Url_Rules::matches( [ [ 'regex', '(' ] ], '/store', 1, true ), 'invalid stored exclusion fails closed' );
expect( ! Tickloom\Popups\Url_Rules::matches( [ [ 'regex', '(' ] ], '/store', 1 ), 'invalid stored include is not a match' );
expect( ! Tickloom\Popups\Url_Rules::matches( [ [ 'prefix', '/store/offer' ] ], '/store/offers', 1 ), 'prefix uses path segments' );
expect( [ 'exact /książki', 'regex ^/sale/[a-z]+$' ] === Tickloom\Popups\Url_Rules::lines( "exact /książki\nregex ^/sale/[a-z]+$" ), 'split Unicode lines without splitting UTF-8 continuation bytes' );
expect( Tickloom\Popups\Url_Rules::matches( [ [ 'exact', '/store/internal' ] ], null, 2, true ), 'unrecognized path cannot bypass an exact exclusion' );
expect( Tickloom\Popups\Url_Rules::matches( [ [ 'prefix', '/store/internal' ] ], '/Store/Internal/offers', 2, true ), 'prefix exclusion applies to case aliases' );
expect( ! Tickloom\Popups\Url_Rules::matches( [ [ 'exact', '/store/internal' ] ], '/Store/Internal', 2 ), 'existing includes do not widen to case variants' );
expect( Tickloom\Popups\Url_Rules::matches( [ [ 'exact', '/store/internal' ], [ 'id', 82 ] ], null, 82 ), 'an exact rule without a path does not prevent an explicit ID match' );
expect( null === $parse( 'regex ' . str_repeat( 'x', 241 ) ), 'reject an oversized pattern rather than matching it' );
echo 'PASS ' . $tests . " URL rule checks\n";
