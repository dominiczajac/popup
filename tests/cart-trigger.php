<?php

/** Isolated WooCommerce session contract for successful add receipts. */
define( 'ABSPATH', __DIR__ . '/' );

class Cart_Session_Double {
    public array $data = array();
    public function get( string $key, $default = null ) { return $this->data[ $key ] ?? $default; }
    public function set( string $key, $value ): void { $this->data[ $key ] = $value; }
    public function get_customer_id(): string { return 'shopper-1'; }
}

$wc = (object) array( 'session' => new Cart_Session_Double() );
$woo_ready = true;
function WC() { return $GLOBALS['wc']; }
function did_action( $hook ) { return 'woocommerce_init' === $hook && $GLOBALS['woo_ready'] ? 1 : 0; }
function wc_load_cart() { $GLOBALS['wc']->session = new Cart_Session_Double(); }
function wp_salt( string $scheme ): string { return 'test-only-secret-' . $scheme; }

require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/cart-trigger.php';

use Tickloom\Popups\Cart_Trigger;

function check_cart( bool $okay, string $message ): void {
    if ( ! $okay ) throw new RuntimeException( $message );
}

$woo_ready = false;
Cart_Trigger::record( 'key', 12, 1, 0 );
check_cart( array() === Cart_Trigger::peek(), 'No WooCommerce session means no receipt.' );
$woo_ready = true;
Cart_Trigger::record( 'key', 12, 1, 45 );
$first = Cart_Trigger::peek();
check_cart( 1 === count( $first ) && 12 === $first[0]['product'] && 45 === $first[0]['variation'], 'A confirmed variation add records parent and variation.' );
check_cart( Cart_Trigger::matches( 12, $first[0]['token'] ) && Cart_Trigger::matches( 45, $first[0]['token'] )
    && ! Cart_Trigger::matches( 13, $first[0]['token'] ), 'Parent and exact variation match; another product does not.' );
check_cart( Cart_Trigger::consume( $first[0]['token'] ) && ! Cart_Trigger::consume( $first[0]['token'] )
    && array() === Cart_Trigger::peek(), 'A successful operation is consumed once.' );
$proof = Cart_Trigger::refresh_proof( 5, 12, $first[0]['token'] );
check_cart( Cart_Trigger::verifies_refresh( 5, 12, $first[0]['token'], $proof )
    && ! Cart_Trigger::verifies_refresh( 6, 12, $first[0]['token'], $proof )
    && ! Cart_Trigger::verifies_refresh( 5, 13, $first[0]['token'], $proof ),
    'Only the same popup and product can revalidate an opened cart popup.' );
Cart_Trigger::record( 'key2', 17, 1, 0 );
$second = Cart_Trigger::peek();
check_cart( 1 === count( $second ) && 0 === $second[0]['variation'] && ! Cart_Trigger::matches( 45, $second[0]['token'] ),
    'A simple product cannot match an unrelated variation.' );
$key = 'tickloom_popups_cart_receipts';
$wc->session->data[ $key ][0]['time'] = time() - 61;
check_cart( array() === Cart_Trigger::peek() && array() === $wc->session->data[ $key ],
    'An expired receipt is removed from WooCommerce session storage on the next access.' );
$wc->session = null;
check_cart( array() === Cart_Trigger::peek(), 'An empty session after a different visit has no add receipt.' );
echo "PASS WooCommerce add receipt contract\n";
