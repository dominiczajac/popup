<?php

use Tickloom\Popups\Config;
use Tickloom\Popups\Leads;
use Tickloom\Popups\Presets;
use Tickloom\Popups\Public_Events;
use Tickloom\Popups\Repository;
use Tickloom\Popups\Schedule;
use Tickloom\Popups\Shared_Campaign;
use Tickloom\Popups\Statistics;
use Tickloom\Popups\Targeting;

if ( PHP_SAPI !== 'cli' || ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || 'popups_lab' !== DB_NAME ) {
    exit( 1 );
}
require_once dirname( \Tickloom\Popups\FILE ) . '/includes/presets.php';

$checks = array();
$check = static function ( bool $ok, string $label ) use ( &$checks ): void {
    if ( ! $ok ) {
        WP_CLI::error( $label );
    }
    $checks[] = $label;
};
$ordinary_signup = Config::from_form( array( 'collect_email' => '1', 'lead_consent' => 'Send the newsletter.' ), array() );
$check( Leads::available( $ordinary_signup, time() )
    && ! Leads::available( array_replace( $ordinary_signup, array( 'shared_timer' => true, 'countdown_id' => 'unavailable' ) ), time() ),
    'Without a live companion deadline, only the ordinary signup remains available' );
$reject = static function ( callable $call, string $label ) use ( $check ): void {
    try {
        $call();
    } catch ( InvalidArgumentException | RuntimeException $error ) {
        $check( true, $label );
        return;
    }
    $check( false, $label );
};
$weekly = Schedule::from_form( array( 'schedule'=>'weekly', 'weekly_day_5'=>'1', 'weekly_from'=>'22:00', 'weekly_to'=>'02:00' ), 'Europe/Warsaw' );
$window = array( 'schedule' => $weekly, 'paused' => false );
$check( Schedule::valid( $weekly ) && 'active' === Schedule::state( $window, strtotime('2026-12-05T00:55:00Z') )
    && Schedule::active_end( $window, strtotime('2026-12-05T00:55:00Z') ) === strtotime('2026-12-05T01:00:00Z'), 'Weekly popup window continues past midnight and exposes its close boundary' );
$check( 'scheduled' === Schedule::state( $window, strtotime('2026-12-05T01:00:00Z') ), 'Weekly popup window closes at its exclusive boundary' );
$dst = Schedule::from_form( array( 'schedule'=>'weekly', 'weekly_day_7'=>'1', 'weekly_from'=>'02:30', 'weekly_to'=>'04:00' ), 'Europe/Warsaw' );
$check( 'active' === Schedule::state( array('schedule'=>$dst), strtotime('2026-03-29T01:00:00Z') ), 'Weekly DST gaps advance to the first valid clock time like Bars' );
$rules = Targeting::utm_input( array( 'utm_source'=>'Newsletter', 'utm_campaign'=>'Winter' ), array() );
$check( Targeting::matches_utm( $rules, array('utm_source'=>'newsletter','utm_campaign'=>'WINTER') )
    && ! Targeting::matches_utm( $rules, array('utm_source'=>'newsletter') ), 'All configured popup UTMs must match the current URL, irrespective of letter case' );
$utc = new DateTimeZone( 'UTC' );
$warsaw = new DateTimeZone( 'Europe/Warsaw' );
$check( array() === Schedule::occurrences( '2026-03-29T02:30', $warsaw ), 'Warsaw spring gap is rejected' );
$matches = Schedule::occurrences( '2026-10-25T02:30', $warsaw );
$check( 2 === count( $matches ) && $matches[1] - $matches[0] === 3600, 'Warsaw fall overlap has two explicit occurrences' );
$reject( static fn() => Schedule::from_form( array( 'schedule' => 'range', 'start' => '2026-10-25T02:30' ), 'Europe/Warsaw' ), 'Ambiguous dates require a choice' );
$reject( static fn() => Schedule::from_form( array( 'schedule' => 'range', 'start' => '2030-01-02T00:00', 'end' => '2030-01-01T00:00' ), 'UTC' ), 'An inverted range is rejected' );
$chosen = Schedule::from_form( array( 'schedule' => 'range', 'start' => '2026-10-25T02:30', 'start_fold' => 'second' ), 'Europe/Warsaw' );
$check( $chosen['start'] === $matches[1] && Schedule::form_boundary( $chosen['start'], 'Europe/Warsaw' )[1] === 'second', 'Chosen offset round-trips' );
$check( Schedule::occurrences( '2030-01-01T05:45', new DateTimeZone( 'Asia/Kathmandu' ) ) === Schedule::occurrences( '2030-01-01T00:00', $utc ), 'A fractional-zone offset is respected' );
$time_fixture = array( 'paused' => false, 'schedule' => array( 'start' => 1000, 'end' => 2000 ) );
$check( array_map( static fn( $now ) => Schedule::state( $time_fixture, $now ), array( 999, 1000, 1999, 2000 ) )
    === array( 'scheduled', 'active', 'active', 'ended' ), 'The start is inclusive and the end exclusive' );
$time_fixture['schedule']['end'] = 0;
$check( 'active' === Schedule::state( $time_fixture, 2000 ), 'An open end stays active' );
$check( ! Config::id( '9007199254740992' ) && 7 === Config::id( '7' ), 'IDs stay exact within browser limits' );
$check( '' === Config::url( 'ftp://example.invalid/a' ) && '' === Config::url( '//example.invalid/a' ), 'Unsupported and ambiguous URL schemes are rejected' );
$check( Config::url( '/offer/#tickloom-popup-7' ) === home_url( '/offer/#tickloom-popup-7' ), 'A root-relative fragment is normalized without loss' );
$reject( static fn() => Config::from_form( array( 'message_html' => str_repeat( 'é', Config::MESSAGE_LIMIT + 1 ) ), array() ), 'Character limits are enforced without truncating saved text' );
$reject( static fn() => Config::from_form( array( 'close_after' => '-1' ), array() ), 'The closing delay rejects invalid values' );
$cart_opening = Config::from_form( array( 'cart_add_product' => '123456789' ), array() );
$check( 123456789 === $cart_opening['cart_add_product'] && Config::valid( $cart_opening ),
    'A selected WooCommerce product ID is stored as a separate automatic trigger' );
$reject( static fn() => Config::from_form( array( 'cart_add_product' => '-1' ), array() ),
    'An invalid WooCommerce add trigger is rejected' );
$reject( static fn() => Config::from_form( array( 'size_mode' => 'fixed', 'width' => '5000' ), array() ), 'Fixed dimensions are bounded' );
$reject( static fn() => Config::from_form( array( 'border' => 'red' ), array() ), 'Custom appearance accepts only hexadecimal colors' );
$lightbox = Config::from_form( array( 'background' => '222', 'padding' => '0', 'backdrop_opacity' => '0' ), array() );
$check( '#222' === $lightbox['background'] && '#ffffff' === Config::presentation( $lightbox )['foreground']
    && 0 === $lightbox['padding'] && 0 === $lightbox['backdrop_opacity'], 'Short HEX and zero padding or opacity round-trip' );
unset( $lightbox['close_background_opacity'], $lightbox['close_border_width'], $lightbox['close_border_color'] );
$previous_button = Config::presentation( Config::stored( $lightbox ) );
$check( 100 === $previous_button['closeBackgroundOpacity'] && 0 === $previous_button['closeBorderWidth'],
    'Older popups retain a solid button background and no visible border' );
$reject( static fn() => Config::from_form( array( 'close_background_opacity' => '101' ), array() ), 'Button background opacity is bounded' );
$reject( static fn() => Config::from_form( array( 'close_border_width' => '13' ), array() ), 'Close button border width is bounded' );
$styles = Config::from_form( array( 'custom_css' => "background-color: #123;\r\nborder-radius: 19px;\nborder-radius: 23px;" ), array() );
$check( Config::valid( $styles ) && array( 'background-color' => '#123', 'border-radius' => '23px', 'color' => '#ffffff' )
    === Config::presentation( $styles )['customCss'], 'The final supported declaration wins and a custom background keeps automatic contrast' );
$check( $styles['custom_css'] === Config::from_form( array(), $styles )['custom_css']
    && ! isset( Config::presentation( Config::from_form( array( 'custom_css' => '' ), $styles ) )['customCss'] ),
    'An older editor preserves custom CSS and an empty editor value removes its overrides' );
$reject( static fn() => Config::from_form( array( 'custom_css' => 'body { color: #123; }' ), array() ), 'Custom CSS rejects selectors' );
$reject( static fn() => Config::from_form( array( 'custom_css' => 'background-color: url(/image)' ), array() ), 'Custom CSS rejects URL values' );
$reject( static fn() => Config::from_form( array( 'custom_css' => 'position: fixed' ), array() ), 'Custom CSS rejects positioning rules' );
$untrusted = Config::message( '<p><img src="https://example.invalid/photo.png" srcset="https://example.invalid/photo.png 2x" alt="Example"></p>' );
$check( ! str_contains( $untrusted, 'example.invalid' ) && str_contains( $untrusted, 'hidden' ), 'Images without public Media Library references are suppressed' );
$presets_before_test = get_option( Presets::OPTION, null );
try {
    delete_option( Presets::OPTION );
    $preset_id = Presets::save( array( 'preset_name' => '  Łódź   offer  ', 'background' => 'fedca0', 'border_radius' => '17',
        'custom_css' => 'border-radius: 21px;', 'message_html' => '<h2>Offer</h2><p><a href="/shop/">Shop</a> [tickloom_timer id="123"] [ecd_timer id="321"]</p><img src="https://example.invalid/private.png">',
        'name' => 'Must not copy', 'paused' => '1', 'open_after' => '123', 'timer_id' => '234', 'utm_source' => 'excluded', 'collect_email' => '1',
        'webhook_url' => 'https://example.invalid/lead', 'form_choice' => 'wpforms:234', 'measure_popup' => '1' ) );
    $fields = Presets::load( $preset_id );
    $check( 'Łódź offer' === Presets::names()[ $preset_id ] && '#fedca0' === $fields['background'] && '17' === $fields['border_radius']
        && str_contains( $fields['custom_css'], '21px' ) && str_contains( $fields['message_html'], '<h2>Offer</h2>' )
        && str_contains( $fields['message_html'], home_url( '/shop/' ) ) && ! str_contains( $fields['message_html'], 'tickloom_timer' )
        && ! str_contains( $fields['message_html'], 'ecd_timer' ) && ! str_contains( $fields['message_html'], 'private.png' )
        && ! array_diff_key( $fields, array_flip( Presets::fields() ) ) && ! isset( $fields['timer_id'], $fields['webhook_url'], $fields['form_choice'] ),
        'Named presets reuse sanitized content and visuals, excluding unapproved images, timers and campaign controls' );
    $reject( static fn() => Presets::save( array( 'preset_name' => 'LODZ offer', 'background' => '#000' ) ), 'Equivalent preset names do not overwrite saved designs' );
    $check( '#fedca0' === Presets::load( $preset_id )['background'], 'A rejected save leaves the original preset unchanged' );
    $german_id = Presets::save( array( 'preset_name' => 'Ähnliche Vorlage' ) );
    $german_locale = static fn(): string => 'de_DE';
    add_filter( 'locale', $german_locale );
    try {
        $check( 'Ae' === remove_accents( 'Ä' ) && 'Ähnliche Vorlage' === ( Presets::names()[ $german_id ] ?? null )
            && '#ffffff' === Presets::load( $german_id )['background'], 'Changing the locale does not hide a named preset containing German umlauts' );
        $reject( static fn() => Presets::save( array( 'preset_name' => 'ÄHNLICHE VORLAGE' ) ), 'An editor using another locale still cannot duplicate a preset name' );
    } finally {
        remove_filter( 'locale', $german_locale );
    }
    Presets::remove( $german_id );
    $reject( static fn() => Presets::save( array( 'preset_name' => str_repeat( 'é', 41 ) ) ), 'The 80-byte preset name limit is enforced on the server' );
    for ( $index = 1; $index < 30; ++$index ) {
        Presets::save( array( 'preset_name' => 'Fixture preset ' . $index ) );
    }
    $reject( static fn() => Presets::save( array( 'preset_name' => 'One preset too many' ) ), 'Site-local preset storage has a fixed limit' );
    Presets::remove( $preset_id );
    $reject( static fn() => Presets::load( $preset_id ), 'Removing a preset leaves it unavailable for application' );
    $check( 29 === count( Presets::names() ), 'Removing a preset does not remove another saved design' );
} finally {
    if ( null === $presets_before_test ) {
        delete_option( Presets::OPTION );
    } else {
        update_option( Presets::OPTION, $presets_before_test, false );
    }
}
$reject( static fn() => Config::from_form( array( 'open_after' => '-1' ), array() ), 'Timed opening rejects negative values' );
$reject( static fn() => Config::from_form( array( 'open_after' => '86401' ), array() ), 'Timed opening rejects values beyond the allowed range' );
$reject( static fn() => Config::from_form( array( 'scroll_after' => '-1' ), array() ), 'Scroll opening rejects negative distances' );
$reject( static fn() => Config::from_form( array( 'border_radius' => '101' ), array() ), 'Corner radius is bounded' );
$rounded = Config::from_form( array( 'border_radius' => '0' ), array() );
$check( 0 === Config::presentation( $rounded )['borderRadius'], 'Zero corner radius gives square corners' );
$opening = Config::from_form( array( 'open_after' => '12', 'exit_intent' => '1' ), array() );
$check( 12 === $opening['open_after'] && $opening['exit_intent'] && Config::valid( $opening ), 'Both opening triggers can be enabled individually per popup' );
$previous = Config::from_form( array(), $opening );
$cleared = Config::from_form( array( 'opening_controls' => '1', 'open_after' => '0' ), $opening );
$check( 12 === $previous['open_after'] && $previous['exit_intent'] && 0 === $cleared['open_after'] && ! $cleared['exit_intent'],
    'An older editor preserves trigger settings and the opening controls can disable both' );
$cap = Config::from_form( array( 'view_limit' => '5', 'view_period' => 'week' ), array() );
$check( Config::valid( $cap ) && array( 'limit' => 5, 'seconds' => 604800 ) === Config::presentation( $cap )['frequency'],
    'The opening frequency limit round-trips as a count and a rolling period' );
$without_cap = Config::from_form( array( 'view_limit' => '0' ), $cap );
$check( ! isset( Config::presentation( $without_cap )['frequency'] ) && 'week' === $without_cap['view_period'],
    'Zero removes the frequency limit and keeps a previously chosen period' );
$reject( static fn() => Config::from_form( array( 'view_limit' => '101' ), array() ), 'Frequency limits above 100 are rejected' );
$reject( static fn() => Config::from_form( array( 'view_period' => 'year' ), array() ), 'Unsupported limit periods are rejected' );
$reject( static fn() => Targeting::from_form( array( 'targeting_controls' => '1', 'include_rules' => 'prefix /a/../b' ), array() ), 'Display rules reject ambiguous paths' );
$rules = Targeting::from_form( array( 'targeting_controls' => '1', 'include_rules' => "12\nprefix /shop/\nexact /100%25" ), array() );
$check( "12\nprefix /shop\nexact /100%25" === Targeting::rules_text( $rules['include_rules'] )
    && Targeting::valid( $rules ), 'ID and path rules normalize and round-trip' );
$large_product = Targeting::from_form( array( 'targeting_controls' => '1', 'cart_product' => '123456789' ), array() );
$check( 123456789 === $large_product['cart_product'] && Targeting::valid( $large_product ), 'Cart targeting accepts product IDs above five digits' );
$legacy = Config::stored( array(
    'schema_version' => 1, 'config_revision' => 7, 'paused' => false,
    'schedule' => Schedule::from_form( array(), 'UTC' ), 'public_heading' => 'Legacy offer',
    'message_html' => '<p>Keep this text.</p>', 'size' => 'wide', 'accent' => '#123456',
    'coupon_code' => 'LEGACY-CODE', 'cta_label' => 'Legacy CTA',
) );
$check( $legacy && 7 === $legacy['config_revision'] && 768 === $legacy['width'] && '#123456' === $legacy['border']
    && Targeting::allows( $legacy, '', '' ) && ! Config::presentation( $legacy )['hideClose']
    && '<h2>Legacy offer</h2><p>Keep this text.</p>' === $legacy['message_html']
    && ! isset( $legacy['coupon_code'] ) && ! isset( $legacy['cta_label'] ), 'Version-one data keeps its title, text, dimensions and revision without legacy CTA or coupon fields' );

$input = array( 'message_html' => '<h2>Łódź &amp; oferta</h2><p>Oferta <strong>ważna</strong> <a href="/offer/">Dalej</a> [tickloom_test]</p>' );
$ids = array();
add_shortcode( 'tickloom_test', static fn() => 'FIXTURE EXECUTED' );
$call = static function ( int $id, bool $old_client = false, array $params = array() ): array {
    $request = new WP_REST_Request( 'GET', '/tickloom-popups/v1/popups/' . $id . '/resolve' );
    $request->set_query_params( array( 'request_token' => str_repeat( 'a', 32 ) ) + ( $old_client ? array() : array( 'view' => 'lightbox' ) ) + $params );
    return rest_do_request( $request )->get_data();
};
try {
    $ids[] = $id = Repository::save( 0, 0, 'PRIVATE-POPUP-NAME', 'draft', $input );
    $check( ! isset( $call( $id )['presentation'] ), 'A draft has no public presentation' );
    $check( ! Shared_Campaign::offer_on_page( $id, 'fixture-deadline', 'fixture-context', array() ),
        'The companion cannot offer an unpublished popup' );
    $check( ! isset( $call( $id + 900000 )['presentation'] ), 'A missing record has no public presentation' );
    $check( ! isset( $call( 1 )['presentation'] ), 'An unrelated post has no public presentation' );
    $reject( static fn() => Repository::save( $id, 1, 'PRIVATE-POPUP-NAME', 'publish', array( 'size_mode' => 'invalid' ) ), 'Invalid publication fails before changes' );
    $check( 'draft' === Repository::get( $id )->post_status && 1 === Repository::config( $id )['config_revision'], 'Invalid publication retains the draft and revision' );
    $observed = false;
    $observe = static function ( $meta_id, $post_id, $key ) use ( $id, &$observed, $call ): void {
        if ( $id === $post_id && Repository::META === $key ) {
            $observed = ! isset( $call( $id )['presentation'] );
        }
    };
    add_action( 'updated_post_meta', $observe, 10, 3 );
    Repository::save( $id, 1, 'PRIVATE-POPUP-NAME', 'publish', $input );
    remove_action( 'updated_post_meta', $observe, 10 );
    $published = $call( $id );
    $check( $observed && 'active' === $published['state'], 'A reader during publication sees a draft until the complete document is saved' );
    $check( ! Shared_Campaign::offer_on_page( $id, 'fixture-deadline', 'fixture-context', array() ),
        'An ordinary published popup is not a shared offer for a different timer' );
    $check( ! str_contains( wp_json_encode( $published ), 'PRIVATE-POPUP-NAME' ) && str_contains( $published['presentation']['message'], '<h2>Łódź &amp; oferta</h2>' ) && ! isset( $published['presentation']['coupon'] ), 'Only public fields enter the resolver' );
    $check( str_contains( $published['presentation']['message'], '[tickloom_test]' ) && ! str_contains( $published['presentation']['message'], 'FIXTURE EXECUTED' ), 'Message remains a narrow HTML fragment without shortcode execution' );
    $reject( static fn() => Repository::save( $id, 1, 'Another editor', 'draft', $input ), 'A stale editor cannot overwrite the published record' );
    $ids[] = $duplicate = Repository::manage( $id, 2, 'duplicate' );
    $check( $duplicate !== $id && 'draft' === Repository::get( $duplicate )->post_status && 1 === Repository::config( $duplicate )['config_revision'], 'Duplication produces a new draft' );
    Repository::manage( $duplicate, 1, 'trash' );
    $check( 'trash' === Repository::get( $duplicate )->post_status && ! isset( $call( $duplicate )['presentation'] ), 'Trash never exposes presentation' );
    Repository::manage( $duplicate, 2, 'restore' );
    $check( 'draft' === Repository::get( $duplicate )->post_status, 'Restore keeps publication explicit' );
    $long_message = '<p>' . str_repeat( '🙂', 6000 ) . '</p>';
    $ids[] = $long_popup = Repository::save( 0, 0, 'Long message fixture', 'publish', array( 'message_html' => $long_message ) );
    $check( $long_message === $call( $long_popup )['presentation']['message']
        && str_contains( $call( $long_popup, true )['presentation']['message'], 'older popup script' ),
        'Long Unicode content is complete in the lightbox and the old client receives a short refresh message' );
    wp_delete_post( $long_popup, true );
    array_pop( $ids );

    $ids[] = $signup = Repository::save( 0, 0, 'Signup and measurement fixture', 'publish', array(
        'message_html' => '<p>Variant A</p>', 'message_variant' => '<p>Variant B</p>', 'measure_popup' => '1',
        'collect_email' => '1', 'lead_consent' => 'Send me the test newsletter.' ) );
    $offer = $call( $signup, false, array( 'measure' => '1', 'variant' => 'b' ) );
    $check( '<p>Variant B</p>' === $offer['presentation']['message'] && 'b' === $offer['statistics']['variant']
        && ! isset( $call( $signup, true )['lead'] ), 'Modern readers get their assigned variant and the consent form; cached legacy clients get no form' );
    $post_event = static function ( int $id, string $action, array $data, string $origin ): WP_REST_Response {
        $request = new WP_REST_Request( 'POST', '/tickloom-popups/v1/popups/' . $id . '/' . $action );
        $request->set_header( 'Origin', $origin );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( wp_json_encode( $data ) );
        return rest_do_request( $request );
    };
    $origin = rtrim( home_url( '/' ), '/' );
    $email = 'popup-fixture@example.invalid';
    $payload = array( 'email' => $email, 'token' => $offer['lead']['token'], 'consent' => true, 'statistics' => $offer['statistics'] );
    try {
        $check( 400 === $post_event( $signup, 'subscribe', array_replace( $payload, array( 'consent' => false ) ), $origin )->get_status()
            && 400 === $post_event( $signup, 'subscribe', $payload, 'https://other.invalid' )->get_status(),
            'Signup rejects missing consent and cross-origin requests' );
        $check( 400 === $post_event( $signup, 'subscribe', array_replace( $payload, array( 'token' => '0' . $offer['lead']['token'] ) ), $origin )->get_status()
            && 409 === $post_event( $signup, 'measure', array( 'event' => 'view', 'variant' => 'b',
                'token' => '00' . $offer['statistics']['token'] ), $origin )->get_status(),
            'Public tickets reject leading-zero slot aliases before replay tracking' );
        $fail_lead = static fn( bool $empty, array $post ): bool => Leads::TYPE === ( $post['post_type'] ?? '' ) ? true : $empty;
        add_filter( 'wp_insert_post_empty_content', $fail_lead, 10, 2 );
        try {
            $failed_lead = $post_event( $signup, 'subscribe', $payload, $origin );
        } finally {
            remove_filter( 'wp_insert_post_empty_content', $fail_lead, 10 );
        }
        $retried_lead = $post_event( $signup, 'subscribe', $payload, $origin );
        $check( 503 === $failed_lead->get_status() && 200 === $retried_lead->get_status()
            && true === $retried_lead->get_data()['accepted'] && 1 === count( Leads::export_personal( $email )['data'] ),
            'A failed lead insert leaves its ticket retryable and the retry stores the subscription' );
        $check( 204 === $post_event( $signup, 'measure', array( 'event' => 'view', 'variant' => 'b',
            'token' => $offer['statistics']['token'] ), $origin )->get_status(), 'An opted-in display increments its variant count' );
        $check( 409 === $post_event( $signup, 'measure', array( 'event' => 'view', 'variant' => 'b',
            'token' => $offer['statistics']['token'] ), $origin )->get_status(), 'A statistics ticket counts each event at most once' );
        $check( true === $post_event( $signup, 'subscribe', $payload, $origin )->get_data()['accepted']
            && true === $post_event( $signup, 'subscribe', $payload, $origin )->get_data()['accepted'],
            'Submitting the same address twice returns success without exposing whether it was already saved' );
        $total = Statistics::totals( $signup, Repository::config( $signup ) );
        $check( array( 'view' => 1, 'click' => 0, 'signup' => 1 ) === $total['b']
            && 1 === count( Leads::export_personal( $email )['data'] ),
            'WordPress privacy export reads one record and aggregate counts contain no duplicate subscriptions' );
    } finally {
        Leads::erase_personal( $email );
        delete_transient( 'tickloom_popups_leads_' . $signup );
    }
    $check( array() === Leads::export_personal( $email )['data'], 'WordPress privacy erasure removes the saved subscription' );
    $erasure_email = 'popup-erasure-batch@example.invalid';
    try {
        for ( $index = 0; $index < 105; ++$index ) {
            wp_insert_post( array( 'post_type' => Leads::TYPE, 'post_status' => 'private', 'post_parent' => $signup,
                'post_name' => wp_generate_uuid4(), 'post_title' => $erasure_email, 'post_content' => 'Batch consent' ) );
        }
        $first_erasure = Leads::erase_personal( $erasure_email, 1 );
        $second_erasure = Leads::erase_personal( $erasure_email, 2 );
        $last_erasure = Leads::erase_personal( $erasure_email, 3 );
        $check( ! $first_erasure['done'] && ! $second_erasure['done'] && $last_erasure['done']
            && array() === Leads::export_personal( $erasure_email )['data'],
            'Privacy erasure repeatedly removes the first remaining batch without skipping more than 100 records' );
    } finally {
        do {
            $remaining = get_posts( array( 'post_type' => Leads::TYPE, 'post_status' => 'private', 'title' => $erasure_email,
                'numberposts' => 50, 'fields' => 'ids' ) );
            foreach ( $remaining as $record ) wp_delete_post( $record, true );
        } while ( $remaining );
    }
    $rate_popup = Repository::save( 0, 0, 'Public event rate fixture', 'publish', array(
        'message_html' => '<p>Rate fixture</p>', 'measure_popup' => '1', 'collect_email' => '1', 'lead_consent' => 'Rate consent' ) );
    $ids[] = $rate_popup;
    $remote_before = $_SERVER['REMOTE_ADDR'] ?? null;
    $forwarded_before = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = '192.0.2.44';
    $limits = static function ( array $current, string $purpose, int $id ) use ( $rate_popup ): array {
        if ( $id !== $rate_popup ) return $current;
        return 'statistics' === $purpose ? array( 'global' => 2, 'source' => 2 ) : array( 'global' => 10, 'source' => 2 );
    };
    add_filter( 'tickloom_popups_public_event_limits', $limits, 10, 3 );
    try {
        $lead_statuses = array();
        $stat_statuses = array();
        $tickets = array();
        for ( $index = 0; $index < 3; ++$index ) {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.' . ( $index + 1 );
            $rate_offer = $call( $rate_popup, false, array( 'measure' => '1' ) );
            $tickets[] = $rate_offer['lead']['token'];
            $lead_statuses[] = $post_event( $rate_popup, 'subscribe', array( 'email' => "rate-$index@example.invalid",
                'token' => $rate_offer['lead']['token'], 'consent' => true ), $origin )->get_status();
            $stat_statuses[] = $post_event( $rate_popup, 'measure', array( 'event' => 'view',
                'variant' => $rate_offer['statistics']['variant'], 'token' => $rate_offer['statistics']['token'] ), $origin )->get_status();
        }
        $compatible = 3 === count( array_filter( $tickets, static fn( string $ticket ): bool => 1 === preg_match( '/^\d{1,10}\.[0-9a-f]{64}$/D', $ticket ) ) );
        $check( $compatible && 3 === count( array_unique( $tickets ) ) && array( 200, 200, 429 ) === $lead_statuses
            && array( 204, 204, 429 ) === $stat_statuses,
            'Cached clients accept unique tickets while source and popup-wide event quotas bound their use' );
    } finally {
        remove_filter( 'tickloom_popups_public_event_limits', $limits, 10 );
        if ( null === $remote_before ) unset( $_SERVER['REMOTE_ADDR'] ); else $_SERVER['REMOTE_ADDR'] = $remote_before;
        if ( null === $forwarded_before ) unset( $_SERVER['HTTP_X_FORWARDED_FOR'] ); else $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded_before;
        $rate_leads = get_posts( array( 'post_type' => Leads::TYPE, 'post_status' => 'private', 'post_parent' => $rate_popup,
            'numberposts' => -1, 'fields' => 'ids' ) );
        foreach ( $rate_leads as $record ) wp_delete_post( $record, true );
    }
    wp_delete_post( $rate_popup, true );
    array_pop( $ids );
    if ( ! wp_using_ext_object_cache() ) {
        $cache_key = 'tickloom_popups_rate_' . hash( 'sha256', 'statistics|' . $signup . '|global' );
        $cache_minute = intdiv( time(), 60 );
        $cache_limits = static function ( array $current, string $purpose, int $id ) use ( $signup ): array {
            return 'statistics' === $purpose && $signup === $id ? array( 'global' => 3, 'source' => 3 ) : $current;
        };
        add_filter( 'tickloom_popups_public_event_limits', $cache_limits, 10, 3 );
        try {
            delete_transient( $cache_key );
            set_transient( $cache_key, array( 'minute' => $cache_minute, 'count' => 1 ), 120 );
            $primed = get_transient( $cache_key );
            global $wpdb;
            $external = $wpdb->update( $wpdb->options,
                array( 'option_value' => maybe_serialize( array( 'minute' => $cache_minute, 'count' => 2 ) ) ),
                array( 'option_name' => '_transient_' . $cache_key ) );
            $consumed = Repository::locked( $signup,
                static fn(): int => (int) Public_Events::consume( 'statistics', $signup, time() ) );
            $fresh = get_transient( $cache_key );
            $check( is_array( $primed ) && 1 === $primed['count'] && 1 === $external && 1 === $consumed
                && is_array( $fresh ) && 3 === $fresh['count'] && ! Public_Events::allowed( 'statistics', $signup, time() ),
                'The authoritative rate update refreshes a request-local transient cached before the popup lock' );
        } finally {
            remove_filter( 'tickloom_popups_public_event_limits', $cache_limits, 10 );
            delete_transient( $cache_key );
        }
    } else {
        $check( true, 'Persistent object caches bypass request-local transient option state' );
    }
    $retention_settings = get_option( \Tickloom\Popups\SETTINGS, array() );
    $retention_ids = array();
    try {
        $old_date = gmdate( 'Y-m-d H:i:s', time() - 45 * DAY_IN_SECONDS );
        for ( $index = 0; $index < 201; ++$index ) {
            $retention_ids[] = (int) wp_insert_post( array( 'post_type' => Leads::TYPE, 'post_status' => 'private',
                'post_date' => get_date_from_gmt( $old_date ), 'post_date_gmt' => $old_date,
                'post_title' => "retention-old-$index@example.invalid" ) );
        }
        $recent = (int) wp_insert_post( array( 'post_type' => Leads::TYPE, 'post_status' => 'private',
            'post_title' => 'retention-recent@example.invalid' ) );
        $unrelated = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'private',
            'post_date' => get_date_from_gmt( $old_date ), 'post_date_gmt' => $old_date, 'post_title' => 'Retention unrelated' ) );
        $retention_ids[] = $recent;
        $retention_ids[] = $unrelated;
        update_option( \Tickloom\Popups\SETTINGS, array_replace( $retention_settings, array( 'lead_retention_days' => 30 ) ), false );
        $check( Leads::schedule_retention() && Leads::schedule_retention() && 'hourly' === wp_get_schedule( Leads::RETENTION_HOOK ),
            'Scheduled retention setup is idempotent' );
        do_action( Leads::RETENTION_HOOK );
        $deleted = count( array_filter( array_slice( $retention_ids, 0, 201 ), static fn( int $record ): bool => null === get_post( $record ) ) );
        $check( 200 === $deleted && false !== wp_next_scheduled( Leads::RETENTION_CONTINUE_HOOK )
            && null !== get_post( $recent ) && null !== get_post( $unrelated ),
            'Retention deletes one bounded batch and schedules a continuation without touching recent or unrelated records' );
        do_action( Leads::RETENTION_CONTINUE_HOOK );
        $check( array_filter( array_slice( $retention_ids, 0, 201 ), static fn( int $record ): bool => null !== get_post( $record ) ) === array()
            && false === wp_next_scheduled( Leads::RETENTION_CONTINUE_HOOK ),
            'The bounded continuation drains the expired backlog and then unschedules itself' );
    } finally {
        Leads::clear_retention();
        foreach ( array_filter( $retention_ids ) as $record ) wp_delete_post( $record, true );
        update_option( \Tickloom\Popups\SETTINGS, $retention_settings, false );
    }
    $hook_url = 'https://example.invalid/tickloom-fixture';
    $original_settings = get_option( \Tickloom\Popups\SETTINGS, array() );
    $delivered = array();
    $http = static function ( $preempt, array $arguments, string $url ) use ( $hook_url, &$delivered ) {
        if ( $url === $hook_url ) {
            $delivered[] = array( 'data' => json_decode( $arguments['body'], true ), 'redirection' => $arguments['redirection'] );
        }
        return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 204, 'message' => 'No Content' ),
            'cookies' => array(), 'filename' => null );
    };
    add_filter( 'pre_http_request', $http, 10, 3 );
    try {
        update_option( \Tickloom\Popups\SETTINGS, array_replace( $original_settings, array( 'lead_webhook' => $hook_url ) ), false );
        $check( 409 === $post_event( $signup, 'subscribe', $payload, $origin )->get_status(),
            'A previously displayed form cannot submit to a newly configured webhook' );
        $signed = $call( $signup )['lead'];
        $payload['token'] = $signed['token'];
        $check( true === $post_event( $signup, 'subscribe', $payload, $origin )->get_data()['accepted']
            && 1 === count( $delivered ) && $email === $delivered[0]['data']['email']
            && 0 === $delivered[0]['redirection'], 'The configured webhook receives the consent and email once with redirects disabled' );
    } finally {
        remove_filter( 'pre_http_request', $http, 10 );
        update_option( \Tickloom\Popups\SETTINGS, $original_settings, false );
        Leads::erase_personal( $email );
        delete_transient( 'tickloom_popups_leads_' . $signup );
    }
    wp_delete_post( $signup, true );
    array_pop( $ids );

    $ids[] = $advanced = Repository::save( 0, 0, 'Advanced targeting fixture', 'publish', array(
        'targeting_controls' => '1', 'viewer_role' => 'guest', 'mobile_exit' => '1' ) );
    $mobile_params = array( 'device' => 'mobile', 'trigger' => 'mobile_exit', 'viewer_support' => '1' );
    $check( true === $call( $advanced, false, $mobile_params )['viewerRequired']
        && true === $call( $advanced, false, array_replace( $mobile_params, array( 'device' => 'desktop' ) ) )['dismiss'],
        'Mobile exit hints apply only to touch-sized devices and role checks require a fresh viewer context' );
    $check( true === $call( $advanced, false, $mobile_params + array( 'viewer' => '1' ) )['dismiss'],
        'A viewer flag alone cannot bypass the WordPress session check' );
    wp_delete_post( $advanced, true );
    array_pop( $ids );


    $automatic = array( 'open_after' => '12', 'exit_intent' => '1', 'message_html' => '<p>Automatic popup</p>' );
    $ids[] = $automatic_id = Repository::save( 0, 0, 'Automatic fixture', 'draft', $automatic );
    $check( ! in_array( $automatic_id, array_column( Repository::automatic( '' ), 'id' ), true ), 'Drafts are absent from automatic discovery' );
    Repository::save( $automatic_id, 1, 'Automatic fixture', 'publish', $automatic );
    $check( array( 'id' => $automatic_id, 'after' => 12, 'exit' => true, 'scroll' => 0, 'cartAdd' => 0,
        'devices' => Targeting::DEVICES ) === Repository::automatic( '' )[0],
        'Only the public ID and trigger settings enter automatic discovery' );
    $check( true === $call( $automatic_id, false, array( 'trigger' => 'delay', 'elapsed' => 11 ) )['dismiss']
        && 'active' === $call( $automatic_id, false, array( 'trigger' => 'delay', 'elapsed' => 12 ) )['state']
        && 'active' === $call( $automatic_id, false, array( 'trigger' => 'exit' ) )['state'],
        'The resolver enforces the saved delay and accepts the configured exit trigger' );
    Repository::save( $automatic_id, 2, 'Automatic fixture', 'publish', array(
        'opening_controls' => '1', 'open_after' => '0', 'message_html' => '<p>Still manual</p>',
    ) );
    $check( ! Repository::automatic( '' ) && 'active' === $call( $automatic_id )['state']
        && true === $call( $automatic_id, false, array( 'trigger' => 'exit' ) )['dismiss'],
        'Disabling automatic opening removes the hint and rejects a cached trigger while keeping manual opening' );
    wp_delete_post( $automatic_id, true );
    array_pop( $ids );

    $ids[] = $scroll_id = Repository::save( 0, 0, 'Scroll fixture', 'publish', array( 'scroll_after' => '600' ) );
    $check( 600 === Repository::automatic( '' )[0]['scroll']
        && true === $call( $scroll_id, false, array( 'trigger' => 'scroll', 'distance' => 599 ) )['dismiss']
        && 'active' === $call( $scroll_id, false, array( 'trigger' => 'scroll', 'distance' => 600 ) )['state'],
        'The resolver enforces the saved threshold for a scroll-only popup' );
    Repository::save( $scroll_id, 1, 'Scroll fixture', 'publish', array( 'scroll_after' => '0' ) );
    $check( ! Repository::automatic( '' ) && 'active' === $call( $scroll_id )['state']
        && true === $call( $scroll_id, false, array( 'trigger' => 'scroll', 'distance' => 600 ) )['dismiss'],
        'Turning off scroll removes its automatic hint and rejects requests from stale pages' );
    wp_delete_post( $scroll_id, true );
    array_pop( $ids );

    $bench = array();
    foreach ( array( 1, 100 ) as $total ) {
        while ( count( $ids ) < $total + 1 ) {
            $ids[] = Repository::save( 0, 0, 'Synthetic scale fixture', 'publish', array( 'message_html' => '<p>Synthetic</p>' ) );
        }
        $call( $id );
        $times = $queries = array();
        for ( $i = 0; $i < 25; ++$i ) {
            $before = $GLOBALS['wpdb']->num_queries;
            $started = hrtime( true );
            $result = $call( $id );
            $times[] = ( hrtime( true ) - $started ) / 1000000;
            $queries[] = $GLOBALS['wpdb']->num_queries - $before;
        }
        sort( $times, SORT_NUMERIC );
        $bench[ $total ] = array( 'published_popups' => $total, 'samples' => count( $times ), 'p50_ms' => round( $times[12], 3 ),
            'p95_ms' => round( $times[23], 3 ), 'max_db_queries' => max( $queries ), 'response_gzip_bytes' => strlen( gzencode( wp_json_encode( $result ), 9 ) ) );
    }
    $check( $bench[1]['max_db_queries'] === $bench[100]['max_db_queries'], 'The resolver query budget stays constant with 100 published popups' );
    Repository::save( $id, 2, 'PRIVATE-POPUP-NAME', 'publish', $input + array( 'paused' => '1' ) );
    $check( ! isset( $call( $id )['presentation'] ), 'A paused popup does not expose public presentation' );
} finally {
    remove_shortcode( 'tickloom_test' );
    foreach ( $ids as $remove ) {
        wp_delete_post( $remove, true );
    }
}
echo wp_json_encode( array( 'checks' => $checks, 'resolver_in_process' => array_values( $bench ) ) );
