<?php
/**
 * Double opt-in sign-up forms: the `[zinn_campaigns_form]` shortcode, the
 * `zinn-campaigns/form` block, and the handler that hands one sign-up to Zinn® Campaigns.
 *
 * The form is the account's own Zinn® Campaigns form (its words, its consent sentence, its list),
 * so what a visitor agrees to is exactly what Zinn® records. ⛔ Nothing is stored on this site: the
 * handler posts the address to the Zinn® API, which sends ONE confirmation e-mail, and nobody joins
 * the list until they click it (docs/1052 §10f, §11.9b).
 *
 * @package ZinnCampaigns
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sign-up forms.
 */
final class Zinn_Campaigns_Forms {

	/** The shortcode tag. */
	public const SHORTCODE = 'zinn_campaigns_form';

	/** The block name. */
	public const BLOCK = 'zinn-campaigns/form';

	/** The editor script handle. */
	public const HANDLE = 'zinn-campaigns-form-block';

	/** The admin-post action the form posts to. */
	public const ACTION = 'zinn_campaigns_signup';

	/** The nonce field a signed-in visitor's form carries (pages are not cached for them). */
	public const NONCE = 'zc_nonce';

	/** The block inserter category shared by every Zinn® plugin. */
	public const CATEGORY = 'zinn';

	/** Cached list of the account's forms (ten minutes). */
	public const CACHE = 'zinn_campaigns_forms';

	/** The last list Zinn® really answered: shown when Zinn® cannot be reached for a moment. */
	public const LAST = 'zinn_campaigns_forms_last';

	/** A real person takes at least this long to type an address (seconds). */
	public const MIN_AGE = 2;

	/**
	 * A drawn form stays valid this long (seconds). ⛔ Longer than page caches keep a page: Zinn® Cache
	 * keeps one for 7 days by default and 30 in its longest ready-made setting, and a CDN or browser
	 * adds its own time on top. It was one day, and every sign-up from an older cached page was lost.
	 * A page kept longer still (by hand, or by a cache that never ends) costs the visitor a second
	 * press, not the sign-up: the answer page is never cached, so its form is always fresh.
	 */
	public const MAX_AGE = 45 * DAY_IN_SECONDS;

	/** The address argument naming the form a visitor just sent. */
	public const ARG = 'zc_form';

	/** The address argument saying that sign-up did not go through. */
	public const RETRY = 'zc_retry';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( 'block_categories_all', array( self::class, 'categories' ), 10, 1 );
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_signed_in' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_data' ) );
		self::register_block();
	}

	/**
	 * The account's enabled forms, as the Zinn® API lists them. Empty when not connected.
	 *
	 * @return array<int, array{id: string, title: string, intro: string, button_label: string, consent_text: string, list_name: string}>
	 */
	public static function forms(): array {
		if ( '' === Zinn_Campaigns_Api::token() ) {
			return array();
		}
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		list( $code, $body ) = Zinn_Campaigns_Api::call( 'GET', '/v1/store-connect/forms' );
		$forms               = array();
		if ( 200 === $code ) {
			foreach ( (array) ( $body['forms'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) || '' === (string) ( $row['id'] ?? '' ) ) {
					continue;
				}
				$forms[] = array(
					'id'           => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $row['id'] ),
					'title'        => sanitize_text_field( (string) ( $row['title'] ?? '' ) ),
					'intro'        => sanitize_text_field( (string) ( $row['intro'] ?? '' ) ),
					'button_label' => sanitize_text_field( (string) ( $row['button_label'] ?? '' ) ),
					'consent_text' => sanitize_text_field( (string) ( $row['consent_text'] ?? '' ) ),
					'list_name'    => sanitize_text_field( (string) ( $row['list_name'] ?? '' ) ),
				);
			}
		}
		if ( 200 === $code ) {
			update_option( self::LAST, $forms, false );
		} elseif ( 0 === $code || 429 === $code || $code >= 500 ) {
			// ⛔ Never an empty list for an outage: a page drawn in that minute would be cached
			// without its form for days.
			$last  = get_option( self::LAST, array() );
			$forms = is_array( $last ) ? $last : array();
		}
		set_transient( self::CACHE, $forms, 200 === $code ? 10 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
		return $forms;
	}

	/**
	 * Forget every copy of the list (the site was connected to, or disconnected from, an account:
	 * the old account's forms must not come back in an outage) and draw the pages again.
	 */
	public static function forget(): void {
		delete_option( self::LAST );
		self::redraw();
	}

	/**
	 * Ask for the list afresh and have the site's page cache draw its pages again (also after a
	 * changed popup): a cached page would go on without the form, or with one that no longer works.
	 * ⛔ The last known list stays, or an outage in that minute would draw every page without it.
	 */
	public static function redraw(): void {
		delete_transient( self::CACHE );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the caches' own public hooks; nothing happens without them.
		do_action( 'zinn_cache_purge_all' );
		do_action( 'litespeed_purge_all' );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * One form by its public id, or null.
	 *
	 * @param string $id The form's public id.
	 * @return array<string, string>|null
	 */
	public static function find( string $id ): ?array {
		foreach ( self::forms() as $form ) {
			if ( $form['id'] === $id ) {
				return $form;
			}
		}
		return null;
	}

	/**
	 * The "Zinn Digital®" inserter category, shared with every Zinn® plugin (added once).
	 *
	 * @param mixed $categories The block categories.
	 * @return mixed
	 */
	public static function categories( $categories ) {
		if ( ! is_array( $categories ) ) {
			return $categories;
		}
		if ( ! in_array( self::CATEGORY, array_column( $categories, 'slug' ), true ) ) {
			$categories[] = array(
				'slug'  => self::CATEGORY,
				'title' => __( 'Zinn Digital®', 'zinn-campaigns' ),
				'icon'  => null,
			);
		}
		return $categories;
	}

	/**
	 * The dynamic block (rendered on the server; the editor previews it the same way).
	 */
	private static function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/form-block.js', ZINN_CAMPAIGNS_FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ),
			ZINN_CAMPAIGNS_VERSION,
			true
		);
		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => 3,
				'title'           => __( 'Zinn® Campaigns sign-up form', 'zinn-campaigns' ),
				'category'        => self::CATEGORY,
				'editor_script'   => self::HANDLE,
				'attributes'      => array(
					'formId' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'supports'        => array( 'html' => false ),
				'render_callback' => array( self::class, 'render_block' ),
			)
		);
	}

	/**
	 * The editor's strings and the form picker, translated in PHP (so the catalogues carry them).
	 */
	public static function editor_data(): void {
		$options = array(
			array(
				'value' => '',
				'label' => __( 'Choose a form', 'zinn-campaigns' ),
			),
		);
		foreach ( self::forms() as $form ) {
			$options[] = array(
				'value' => $form['id'],
				'label' => $form['title'],
			);
		}
		$data = array(
			'title'       => __( 'Zinn® Campaigns sign-up form', 'zinn-campaigns' ),
			'description' => __( 'A double opt-in sign-up form from your Zinn® Campaigns account.', 'zinn-campaigns' ),
			'settings'    => __( 'Form', 'zinn-campaigns' ),
			'form'        => __( 'Sign-up form', 'zinn-campaigns' ),
			'forms'       => $options,
		);
		wp_add_inline_script( self::HANDLE, 'window.zinnCampaignsForm = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * The block's server render.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public static function render_block( array $attributes ): string {
		return self::form( (string) ( $attributes['formId'] ?? '' ) );
	}

	/**
	 * The shortcode: `[zinn_campaigns_form id="<form id>"]`.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => '' ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		return self::form( (string) $atts['id'] );
	}

	/**
	 * The signed form token: the form and the moment it was drawn.
	 *
	 * @param string $form_id The form's public id.
	 * @param int    $ts      Unix time the form was drawn.
	 */
	public static function token( string $form_id, int $ts ): string {
		return wp_hash( self::ACTION . '|' . $form_id . '|' . $ts, 'nonce' );
	}

	/**
	 * `ok`, `forged`, `early` (faster than a person) or `expired`.
	 *
	 * @param string $form_id The form's public id.
	 * @param int    $ts      The drawn time posted back.
	 * @param string $token   The token posted back.
	 * @param int    $now     Now.
	 */
	public static function token_state( string $form_id, int $ts, string $token, int $now ): string {
		if ( ! hash_equals( self::token( $form_id, $ts ), $token ) ) {
			return 'forged';
		}
		if ( $now - $ts < self::MIN_AGE ) {
			return 'early';
		}
		return $now - $ts > self::MAX_AGE ? 'expired' : 'ok';
	}

	/**
	 * This page answers one visitor: no page cache may keep it. Otherwise the next visitor would be
	 * thanked for nothing, or be given a form as old as the one that was just refused.
	 */
	private static function keep_out_of_caches(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name every page cache reads.
		}
		do_action( 'litespeed_control_set_nocache', 'zinn campaigns form answer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own public hook.
	}

	/**
	 * The form markup. Nothing for visitors until the site is connected and the form exists (an
	 * administrator sees why instead).
	 *
	 * @param string $form_id The form's public id.
	 */
	public static function form( string $form_id ): string {
		$form = '' === $form_id ? null : self::find( $form_id );
		if ( null === $form ) {
			if ( current_user_can( Zinn_Campaigns_Connect::CAPABILITY ) ) {
				return '<p class="zinn-campaigns-form__note">' . esc_html__( 'Zinn® Campaigns: connect this site and choose one of your forms to show a sign-up form here.', 'zinn-campaigns' ) . '</p>';
			}
			return '';
		}
		$ts = time();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only: which fixed sentence to show after the redirect.
		$sent  = isset( $_GET[ self::ARG ] ) && self::clean_id( sanitize_text_field( wp_unslash( (string) $_GET[ self::ARG ] ) ) ) === $form['id'];
		$retry = $sent && isset( $_GET[ self::RETRY ] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$done = $sent && ! $retry;
		if ( $sent ) {
			self::keep_out_of_caches();
		}
		$button = '' !== $form['button_label'] ? $form['button_label'] : __( 'Sign up', 'zinn-campaigns' );
		$html   = '<form class="zinn-campaigns-form" id="' . esc_attr( self::anchor( $form['id'] ) ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		if ( '' !== $form['title'] ) {
			$html .= '<p class="zinn-campaigns-form__title"><strong>' . esc_html( $form['title'] ) . '</strong></p>';
		}
		if ( $done ) {
			$html .= '<p class="zinn-campaigns-form__done" role="status">' . esc_html__( 'Thank you. Check your inbox and click the link in our e-mail to confirm.', 'zinn-campaigns' ) . '</p></form>';
			return $html;
		}
		if ( $retry ) {
			$html .= '<p class="zinn-campaigns-form__error" role="alert">' . esc_html__( 'Your sign-up did not go through. Please fill in the form once more.', 'zinn-campaigns' ) . '</p>';
		}
		if ( '' !== $form['intro'] ) {
			$html .= '<p>' . esc_html( $form['intro'] ) . '</p>';
		}
		$field = 'zc-email-' . $form['id'];
		$tick  = 'zc-consent-' . $form['id'];
		$html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		$html .= '<input type="hidden" name="zc_form" value="' . esc_attr( $form['id'] ) . '" />';
		$html .= '<input type="hidden" name="zc_ts" value="' . esc_attr( (string) $ts ) . '" />';
		$html .= '<input type="hidden" name="zc_token" value="' . esc_attr( self::token( $form['id'], $ts ) ) . '" />';
		$html .= '<input type="hidden" name="zc_page" value="' . esc_attr( self::page_url() ) . '" />';
		if ( is_user_logged_in() ) {
			$html .= wp_nonce_field( self::ACTION, self::NONCE, false, false );
		}
		// A field a person never sees; a bot that fills every field fills this one too.
		$html .= '<p class="zinn-campaigns-form__hp" aria-hidden="true" style="display:none"><label>' . esc_html__( 'Leave this empty', 'zinn-campaigns' ) . ' <input type="text" name="zc_website" tabindex="-1" autocomplete="off" /></label></p>';
		$html .= '<p><label for="' . esc_attr( $field ) . '">' . esc_html__( 'E-mail address', 'zinn-campaigns' ) . '</label><br /><input type="email" id="' . esc_attr( $field ) . '" name="zc_email" required autocomplete="email" /></p>';
		// ⛔ Unticked by default and required: the visitor's own tick is the consent Zinn® records.
		$html .= '<p><label for="' . esc_attr( $tick ) . '"><input type="checkbox" id="' . esc_attr( $tick ) . '" name="zc_consent" value="1" required /> ' . esc_html( $form['consent_text'] ) . '</label></p>';
		$html .= '<p><button type="submit">' . esc_html( $button ) . '</button></p>';
		$html .= '</form>';
		return $html;
	}

	/**
	 * `admin-post.php` for a signed-in visitor: their session could be forged into, so this one
	 * needs the `read` capability and a valid nonce before the same checks as everyone else.
	 */
	public static function handle_signed_in(): void {
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this IS the nonce, verified next.
		if ( ! current_user_can( 'read' ) || false === wp_verify_nonce( $nonce, self::ACTION ) ) {
			self::send_back( false );
		}
		self::handle();
	}

	/**
	 * A form id as posted or read from the address: its own mixed-case letters, nothing else.
	 *
	 * ⛔ Never `sanitize_key()`: it lowercases, and then no form ever recognises its own id.
	 *
	 * @param string $raw The value received.
	 */
	public static function clean_id( string $raw ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $raw );
	}

	/**
	 * The form's place on the page, so the visitor lands on the answer and not on the page's top.
	 *
	 * @param string $form_id The form's public id.
	 */
	public static function anchor( string $form_id ): string {
		return 'zinn-campaigns-form-' . $form_id;
	}

	/**
	 * The address of the page being drawn. ⛔ `get_permalink()` only on a single post or page:
	 * anywhere else (home page, shop, archive, search) it names one of the posts listed there.
	 */
	public static function page_url(): string {
		if ( is_singular() ) {
			return (string) get_permalink( get_queried_object_id() );
		}
		global $wp;
		$path = isset( $wp->request ) ? (string) $wp->request : '';
		if ( '' !== $path ) {
			return home_url( user_trailingslashit( '/' . $path ) );
		}
		$query = isset( $wp->query_string ) ? (string) $wp->query_string : '';
		return '' === $query ? home_url( '/' ) : home_url( '/?' . $query );
	}

	/**
	 * Send the visitor back to the page they were on, with the answer. The browser's own word for
	 * that page comes first (it knows the language and the exact address), then the form's.
	 *
	 * @param bool $sent Whether Zinn® took the sign-up.
	 */
	private static function send_back( bool $sent ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- where to go back to, validated against this site's own host.
		$form_id = isset( $_POST[ self::ARG ] ) ? self::clean_id( sanitize_text_field( wp_unslash( (string) $_POST[ self::ARG ] ) ) ) : '';
		$page    = isset( $_POST['zc_page'] ) ? esc_url_raw( wp_unslash( (string) $_POST['zc_page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		wp_safe_redirect( self::return_url( $form_id, $page, (string) wp_get_referer(), $sent ) );
		exit;
	}

	/**
	 * Where the visitor goes after sending the form.
	 *
	 * @param string $form_id The form's public id.
	 * @param string $page    The page the form says it was drawn on.
	 * @param string $from    The page the browser came from (this site only), '' when unknown.
	 * @param bool   $sent    Whether Zinn® took the sign-up.
	 */
	public static function return_url( string $form_id, string $page, string $from, bool $sent ): string {
		$back = '' !== $from ? $from : wp_validate_redirect( $page, home_url( '/' ) );
		$back = remove_query_arg( array( self::ARG, self::RETRY ), (string) preg_replace( '/#.*$/', '', $back ) );
		$args = array( self::ARG => $form_id );
		if ( ! $sent ) {
			$args[ self::RETRY ] = '1';
		}
		return add_query_arg( $args, $back ) . '#' . self::anchor( $form_id );
	}

	/**
	 * The posted sign-up. Validates the signed token, the honeypot and the ticked box, then hands
	 * the address to Zinn® and sends the visitor back to the page.
	 *
	 * ⛔ No nonce on purpose: the form is drawn into pages a cache serves to strangers, and a nonce
	 * would expire inside the cache. The signed, time-bound token above is this form's CSRF check,
	 * and the double opt-in e-mail is why a forged sign-up cannot add anybody to a list.
	 */
	public static function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- see the docblock: the signed zc_token is this handler's check.
		$form_id = isset( $_POST['zc_form'] ) ? self::clean_id( sanitize_text_field( wp_unslash( (string) $_POST['zc_form'] ) ) ) : '';
		$ts      = isset( $_POST['zc_ts'] ) ? absint( wp_unslash( $_POST['zc_ts'] ) ) : 0;
		$token   = isset( $_POST['zc_token'] ) ? sanitize_text_field( wp_unslash( $_POST['zc_token'] ) ) : '';
		$email   = isset( $_POST['zc_email'] ) ? sanitize_email( wp_unslash( $_POST['zc_email'] ) ) : '';
		$consent = ! empty( $_POST['zc_consent'] );
		$trap    = isset( $_POST['zc_website'] ) ? sanitize_text_field( wp_unslash( $_POST['zc_website'] ) ) : '';
		$page    = isset( $_POST['zc_page'] ) ? esc_url_raw( wp_unslash( $_POST['zc_page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$sent = false;
		if ( self::accept( $form_id, $ts, $token, $email, $consent, $trap ) ) {
			list( $status, $answer ) = Zinn_Campaigns_Api::call(
				'POST',
				'/v1/store-connect/forms',
				array(
					'form_id'     => $form_id,
					'email'       => $email,
					'source_page' => wp_validate_redirect( $page, home_url( '/' ) ),
					'client_ip'   => self::client_ip(),
					'user_agent'  => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 ) : '',
				)
			);
			$sent                    = self::taken( $status, $answer );
		}
		// ⛔ "Thank you" only when Zinn® took it. The other answer never says whether an address is
		// already on the list: Zinn® answers those exactly like a new one.
		self::send_back( $sent );
	}

	/**
	 * Whether Zinn®'s answer means the sign-up was taken (a form that is switched off answers
	 * `closed`, and an outage has no answer at all).
	 *
	 * @param int   $status The HTTP status, 0 when nothing answered.
	 * @param array $answer The decoded answer.
	 */
	public static function taken( int $status, array $answer ): bool {
		return $status >= 200 && $status < 300 && 'closed' !== ( $answer['result'] ?? '' );
	}

	/**
	 * Whether a posted sign-up may go to Zinn®: connected, a known form, a valid token, an empty
	 * honeypot, a valid address and the ticked box.
	 *
	 * @param string $form_id The form's public id.
	 * @param int    $ts      The drawn time.
	 * @param string $token   The signed token.
	 * @param string $email   The address.
	 * @param bool   $consent The box was ticked.
	 * @param string $trap    The honeypot field.
	 */
	public static function accept( string $form_id, int $ts, string $token, string $email, bool $consent, string $trap ): bool {
		if ( '' === Zinn_Campaigns_Api::token() || '' !== $trap || ! $consent || ! is_email( $email ) ) {
			return false;
		}
		if ( 'ok' !== self::token_state( $form_id, $ts, $token, time() ) ) {
			return false;
		}
		return null !== self::find( $form_id );
	}

	/**
	 * The visitor's address as this server saw it (REMOTE_ADDR only; a forwarded header is not
	 * trusted). Kept by Zinn® as consent evidence.
	 */
	private static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
