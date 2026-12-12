<?php
/** Isolated review-state tests. Real WordPress browser tests complement these doubles. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 404 ); exit; }
error_reporting( E_ALL );
set_error_handler( static function ( $code, $message, $file, $line ) {
    throw new ErrorException( $message, 0, $code, $file, $line );
} );
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'DB_NAME', 'review_contract' );
define( 'ARRAY_A', 'ARRAY_A' );
$sqlite = in_array( 'sqlite', $argv, true );
if ( $sqlite ) { define( 'DB_ENGINE', 'sqlite' ); }
$user = $site = 1;
$meta = array();
$writes = $checks = 0;
$clock = 'tickloom_review_prompt_clock_v2';
$a_key = 'tickloom_ect_review_prompt';
$b_key = 'tickloom_pb_review_prompt';
$c_key = 'tickloom_popups_review_prompt';

final class Review_Test_DB {
    public string $usermeta = 'wp_usermeta';
    public bool $busy = false;
    public bool $held = false;
    public string $fail_key = '';
    public function get_blog_prefix(): string { return 'wp_' . $GLOBALS['site'] . '_'; }
    public function suppress_errors( $setting ): bool { return (bool) $setting; }
    public function prepare( string $sql, ...$args ): array { return array( $sql, $args ); }
    public function get_row( array $query, $format ): ?array {
        expect( str_contains( $query[0], 'GET_LOCK' ) && ARRAY_A === $format, 'lock acquired on a session' );
        if ( $this->busy || $this->held ) { return array( 'acquired' => '0' ); }
        $this->held = true;
        return array( 'acquired' => '1', 'owner_id' => 42 );
    }
    public function get_var( array $query ): mixed {
        expect( $this->held || $GLOBALS['sqlite'], 'an authoritative read is locked unless no automatic card is possible' );
        if ( str_contains( $query[0], 'SELECT meta_value' ) ) {
            return get_user_meta( $query[1][0], $query[1][1], true );
        }
        if ( str_contains( $query[0], 'RELEASE_LOCK' ) ) { $this->held = false; }
        return '1';
    }
}
$wpdb = new Review_Test_DB();
function expect( bool $yes, string $reason ): void {
    ++$GLOBALS['checks'];
    if ( ! $yes ) { throw new RuntimeException( 'FAIL: ' . $reason ); }
}
function get_current_user_id(): int { return $GLOBALS['user']; }
function get_user_meta( $user, $key, $single ) { return $GLOBALS['meta'][$user][$key] ?? ''; }
function get_user_option( $key, $user ) { return get_user_meta( $user, $GLOBALS['wpdb']->get_blog_prefix() . $key, true ); }
function update_user_option( $user, $key, $value ): bool {
    if ( $key === $GLOBALS['wpdb']->fail_key ) { return false; }
    expect( $GLOBALS['wpdb']->held || $GLOBALS['sqlite'], 'automatic reservation and scheduling writes must be locked' );
    ++$GLOBALS['writes'];
    seed( $key, $value, $user );
    return true;
}
function maybe_unserialize( $raw ) { return $raw; }
function wp_cache_delete( ...$args ): bool { return true; }
function seed( $key, $value, $user = null ): void {
    $GLOBALS['meta'][$user ?? get_current_user_id()][$GLOBALS['wpdb']->get_blog_prefix() . $key] = $value;
}
function value( $key ) { return get_user_option( $key, get_current_user_id() ); }
function reset_review(): void { $GLOBALS['meta'] = array(); }
function ago( $days ): int { return time() - $days * DAY_IN_SECONDS; }

require __DIR__ . '/../includes/admin-review-state.php';
$a = new Tickloom\Popups\Review_State( $a_key );
$b = new Tickloom\Popups\Review_State( $b_key );
$c = new Tickloom\Popups\Review_State( $c_key );
$old_use = array( 'used_at' => ago( 8 ) );
if ( $sqlite ) {
    seed( $a_key . '_v2', $old_use );
    expect( 0 === $a->visit() && '' === value( $clock ), 'SQLite raises no automatic card' );
    expect( $a->respond( 'rate' ) && 'muted' === value( $a_key . '_v2' )['preference'], 'manual review can still save the opt-out' );
    expect( $a->respond( 'already' ) && true === value( $clock )['confirmed'], 'manual confirmation remains available on SQLite' );
    expect( 0 === $a->visit() && ! isset( value( $clock )['last_shown'] ), 'manual actions do not consume the shared display clock' );
    echo 'PASS ' . $checks . " SQLite review state assertions\n";
    exit;
}
foreach ( array( $a, $b, $c ) as $plugin ) {
    expect( 0 === $plugin->visit() && $plugin->needs_use(), 'no request after install' );
}
expect( 0 === $writes && '' === value( $clock ), 'eligibility reads do not write the clock' );
expect( $a->observe() && $a->observe() && ! $a->needs_use(), 'manual embed use starts the clock once' );
expect( 0 === $a->visit() && '' === value( $clock ), 'no request right after use' );
$start = value( $a_key . '_v2' );
expect( $a->observe() && $start === value( $a_key . '_v2' ), 'additional actions do not reset first use' );
expect( $b->observe( 99 ) && 0 === $b->visit( static fn () => false ) && $b->needs_use(), 'publication alone and inactive campaign do not qualify' );
expect( 0 === $b->visit( static fn ( $id ) => 99 === $id ) && ! $b->needs_use() && '' === value( $clock ), 'the next visit while live starts the clock, not a card' );

foreach ( array( false, true ) as $reverse ) {
    reset_review();
    list( $first, $second, $third ) = $reverse ? array( $c, $b, $a ) : array( $a, $b, $c );
    foreach ( array( $a_key, $b_key, $c_key ) as $key ) { seed( $key . '_v2', $old_use ); }
    expect( 1 === $first->visit(), 'the page visited first gets the first card' );
    $start = value( $clock )['last_shown'];
    expect( $first->respond( 'rate' ) && ! isset( value( $clock )['confirmed'] ) && value( $clock )['last_shown'] === $start, 'opening the review form does not confirm it or move the clock' );
    seed( $clock, array( 'last_shown' => ago( 29 ) ) );
    expect( 0 === $second->visit(), '30-day limit without confirmation' );
    expect( $first->respond( 'already' ) && true === value( $clock )['confirmed'], 'the footer lets the administrator confirm after muting' );
    seed( $clock, array( 'last_shown' => ago( 13 ), 'confirmed' => true ) );
    expect( 0 === $second->visit(), 'confirmed visit before day 14 does not show' );
    seed( $clock, array( 'last_shown' => ago( 14 ), 'confirmed' => true ) );
    expect( 1 === $second->visit() && 0 === $third->visit(), 'day 14 is eligible but reserves the slot immediately' );
    seed( $clock, array( 'last_shown' => ago( 14 ), 'confirmed' => true ) );
    expect( 1 === $third->visit(), 'third eligible after another 14 days' );
    seed( $clock, array( 'last_shown' => ago( 60 ), 'confirmed' => true ) );
    expect( 0 === $first->visit() && 0 === $second->visit() && 0 === $third->visit(), 'neither opened, confirmed nor ignored cards auto-repeat' );
}

reset_review();
seed( $a_key . '_v2', $old_use );
seed( $b_key . '_v2', $old_use );
expect( 1 === $a->visit() && $a->respond( 'later' ), 'a new card offers one reminder' );
$remind = value( $a_key . '_v2' )['remind_at'];
expect( $remind >= time() + 30 * DAY_IN_SECONDS - 2 && $a->respond( 'later' ) && $remind === value( $a_key . '_v2' )['remind_at'], 'repeat submission cannot extend a reminder' );
expect( $b->respond( 'already' ), 'confirmation on a companion is independent' );
seed( $clock, array( 'last_shown' => ago( 30 ), 'confirmed' => true ) );
expect( 0 === $a->visit(), 'confirmation does not cut short a chosen delay' );
seed( $a_key . '_v2', $old_use + array( 'shown' => 1, 'remind_at' => time() ) );
expect( 2 === $a->visit() && $a->respond( 'later' ) && 2 === value( $a_key . '_v2' )['shown'], 'a reminder is consumed and cannot be scheduled again' );
seed( $clock, array( 'last_shown' => ago( 60 ), 'confirmed' => true ) );
expect( 0 === $a->visit(), 'ignore reminder without further nagging' );

$active_legacy = 'dismissed:' . ( time() + 180 );
foreach ( array( 'dismissed', 'dismissed:' . ago( 1 ), $active_legacy, 'dismissed:invalid' ) as $legacy ) {
    reset_review();
    seed( $a_key, $legacy ); seed( $a_key . '_v2', $old_use ); seed( $b_key . '_v2', $old_use );
    expect( 0 === $a->visit() && $legacy === value( $a_key ), 'legacy permanent dismissals are preserved' );
    expect( ( $legacy === $active_legacy ? 0 : 1 ) === $b->visit(), 'only an active embedded timestamp also holds off companions' );
}
reset_review();
seed( $a_key, (string) ( time() + 180 ) );
seed( $a_key . '_v2', $old_use ); seed( $b_key . '_v2', $old_use );
expect( 0 === $a->visit() && 0 === $b->visit() && '' === value( $clock ), 'legacy numeric timestamp pauses the suite without confirming' );
seed( $a_key, ago( 1 ) );
expect( 1 === $a->visit() && empty( value( $clock )['confirmed'] ), 'expired legacy numbers allow normal eligibility' );
expect( $a->respond( 'dismiss' ), 'explicit opt-out' );
$user = 2;
seed( $a_key . '_v2', $old_use );
expect( 1 === $a->visit(), 'separate administrator has own state' );
$user = 1; $site = 2;
seed( $a_key . '_v2', $old_use );
expect( 1 === $a->visit(), 'same administrator on another site has own state' );
$site = 1;
seed( $clock, array( 'last_shown' => ago( 60 ) ) );
expect( 0 === $a->visit(), 'explicit opt-out is durable' );
$wpdb->busy = true;
expect( 0 === $b->visit() && empty( value( $b_key . '_v2' )['shown'] ), 'contended lock does not consume a card' );
$wpdb->busy = false; $wpdb->fail_key = $clock;
expect( 0 === $b->visit() && empty( value( $b_key . '_v2' )['shown'] ), 'clock write failure rolls back display and emits no card' );
$wpdb->fail_key = '';
expect( 1 === $b->visit() && ! $wpdb->held, 'a later visit can reserve and releases its lock' );
echo 'PASS ' . $checks . " review state assertions\n";
