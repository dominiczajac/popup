<?php
/**
 * Device-sized, authenticated design previews for the editor.
 *
 * @package Tickloom
 */

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keep the preview workspace separate from the public embedding path. */
final class Design_Preview {
	private const HANDLE = 'tickloom-popups-design-preview';

	public static function assets(): void {
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin-preview.css', FILE ), array(), VERSION );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/admin-preview.js', FILE ), array(), VERSION, true );
	}

	/**
	 * A sandboxed editor is an opaque ancestor, so the public clock's embedding
	 * policy cannot be used here. Pass only local clock sprites to the preview.
	 */
	public static function clock( string $id, string $nonce ): array {
		if ( ! defined( 'EMAIL_COUNTDOWN_TIMER_FILE' ) || ! is_callable( array( '\Email_Countdown_Timer_Frame', 'payload' ) ) ) {
			return array();
		}
		$timers = get_option( 'easy_countdown_timers', array() );
		$timer  = $timers[ $id ] ?? null;
		if ( ! is_array( $timer ) || ! empty( $timer['archived'] ) ) {
			return array();
		}
		try {
			$now  = time();
			$data = \Email_Countdown_Timer_Frame::payload( $id, $timer, $now, true );
			$data['updateWithReducedMotion'] = true;
			$data['serverNow'] = $now;
			$data['nonce'] = $nonce;
			if ( 'sent' === ( $timer['schedule_mode'] ?? '' ) ) {
				$data['notBefore'] = $data['deadline'] - (int) $timer['duration_minutes'] * MINUTE_IN_SECONDS;
			}
			$data['script'] = add_query_arg( 'ver', EMAIL_COUNTDOWN_TIMER_VERSION, plugins_url( 'assets/frame.js', EMAIL_COUNTDOWN_TIMER_FILE ) );
			return $data;
		} catch ( \Throwable $error ) {
			return array();
		}
	}

	public static function panel( string $editor, array $post, array $options = array(), string $fields = '' ): void {
		?>
		<section class="tickloom-live-preview" data-tickloom-live-preview data-editor="<?php echo esc_attr( $editor ); ?>"
			data-preview-url="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			data-preview-post="<?php echo esc_attr( wp_json_encode( $post ) ); ?>" data-preview-fields="<?php echo esc_attr( $fields ); ?>"
			data-frame-title="<?php esc_attr_e( 'Unsaved design preview', 'tickloom-popups' ); ?>"
			data-loading="<?php esc_attr_e( 'Updating preview…', 'tickloom-popups' ); ?>"
			data-ready="<?php esc_attr_e( 'Preview updated. Changes are unsaved.', 'tickloom-popups' ); ?>"
			data-error="<?php esc_attr_e( 'Preview could not be updated. Check the editor fields and try again.', 'tickloom-popups' ); ?>">
			<dialog open aria-labelledby="tickloom-design-preview-title">
				<h2 id="tickloom-design-preview-title"><?php esc_html_e( 'Live preview', 'tickloom-popups' ); ?></h2>
				<div class="tickloom-preview-toolbar">
					<label><?php esc_html_e( 'Viewport', 'tickloom-popups' ); ?>
						<select data-preview-size>
							<option value="390"><?php esc_html_e( 'Mobile · 390 px', 'tickloom-popups' ); ?></option>
							<option value="768"><?php esc_html_e( 'Tablet · 768 px', 'tickloom-popups' ); ?></option>
							<option value="1280"><?php esc_html_e( 'Desktop · 1280 px', 'tickloom-popups' ); ?></option>
						</select>
					</label>
					<?php foreach ( $options as $name => list( $label, $choices ) ) : ?>
						<label><?php echo esc_html( $label ); ?>
							<select name="<?php echo esc_attr( $name ); ?>" data-preview-option>
								<?php foreach ( $choices as $value => $title ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $title ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
					<?php endforeach; ?>
					<button type="button" class="button" data-preview-expand><?php esc_html_e( 'Expand preview', 'tickloom-popups' ); ?></button>
					<button type="button" class="button" data-preview-close><?php esc_html_e( 'Close preview', 'tickloom-popups' ); ?></button>
					<button type="button" class="button" data-preview-refresh><?php esc_html_e( 'Refresh', 'tickloom-popups' ); ?></button>
				</div>
				<div class="tickloom-preview-stage" data-preview-stage></div>
				<p role="status" data-preview-status></p>
				<noscript><p><?php esc_html_e( 'Enable JavaScript to see the live preview.', 'tickloom-popups' ); ?></p></noscript>
			</dialog>
		</section>
		<?php
	}

	/** Print only the styles and scripts used by this isolated admin document. */
	public static function print_styles( array $handles = array() ): void {
		wp_print_styles( array_merge( array( self::HANDLE ), $handles ) );
	}

	public static function print_scripts( array $handles = array() ): void {
		// The isolated document uses only the explicitly selected script handles.
		wp_scripts()->do_items( array_merge( $handles, array( self::HANDLE ) ) );
	}

	public static function headers(): string {
		// WebKit cannot match 'self' in a nested, opaque srcdoc frame.
		$nonce = bin2hex( random_bytes( 18 ) );
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Referrer-Policy: no-referrer' );
		header( "Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-$nonce'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'; sandbox allow-scripts" );
		return $nonce;
	}

	public static function choice( string $name, array $allowed ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- These display-only fields are read after the editor's nonce and capability checks.
		$value = isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? sanitize_key( wp_unslash( $_POST[ $name ] ) ) : '';
		return in_array( $value, $allowed, true ) ? $value : $allowed[0];
	}
}
