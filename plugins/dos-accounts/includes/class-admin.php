<?php
/**
 * Settings → DoS Accounts: the account page, email, bot check, and what the mail queue is doing.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const PAGE = 'dos-accounts';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_dos_accounts_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_dos_accounts_page', array( __CLASS__, 'create_page' ) );
		add_action( 'admin_post_dos_accounts_test', array( __CLASS__, 'test_mail' ) );
		add_action( 'admin_post_dos_accounts_report', array( __CLASS__, 'send_report' ) );
		add_action( 'admin_post_dos_accounts_bounced', array( __CLASS__, 'bounced' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( __CLASS__, 'link' ) );
	}

	public static function menu() {
		add_options_page( 'DoS Accounts', 'DoS Accounts', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function url( $msg = '' ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		return '' === $msg ? $url : add_query_arg( 'dos_msg', $msg, $url );
	}

	public static function link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Settings</a>' );
		return $links;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private static function done( $msg ) {
		wp_safe_redirect( self::url( $msg ) );
		exit;
	}

	public static function save() {
		self::guard( 'dos_accounts_save' );
		update_option( Settings::OPTION, Settings::sanitize( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- guard().
		foreach ( Settings::TURNSTILE as $k ) {
			$typed = isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- guard().
			if ( '' !== $typed && '' === Settings::cloudflare( $typed ) ) {
				self::done( 'bad-key' );
			}
		}
		self::done( 'saved' );
	}

	/** Makes the page as a draft, so nothing is public until someone publishes it. */
	public static function create_page() {
		self::guard( 'dos_accounts_page' );
		if ( Settings::get( 'page_id' ) && get_post( Settings::get( 'page_id' ) ) ) {
			self::done( 'page' );
		}
		$page = (array) apply_filters(
			'dos_accounts_page',
			array(
				'title' => __( 'My account', 'dos-accounts' ),
				'slug'  => 'my-account',
			)
		);
		$id   = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'draft',
				'post_title'     => $page['title'],
				'post_name'      => $page['slug'],
				'post_content'   => "<!-- wp:shortcode -->\n[" . Front::SHORTCODE . "]\n<!-- /wp:shortcode -->",
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			$all            = Settings::all();
			$all['page_id'] = $id;
			update_option( Settings::OPTION, $all );
		}
		self::done( 'page' );
	}

	public static function test_mail() {
		self::guard( 'dos_accounts_test' );
		$user = wp_get_current_user();
		$sent = Mailer::send_html( $user->user_email, 'Test from ' . Settings::site_name(), '<p>This is a test of the member email settings.</p>', 'This is a test of the member email settings.' );
		self::done( $sent ? 'test-ok' : 'test-bad' );
	}

	/** Last week's report with the real numbers, to whoever asks. The Monday one still goes out. */
	public static function send_report() {
		self::guard( 'dos_accounts_report' );
		self::done( Report::send( wp_get_current_user()->user_email ) ? 'report-ok' : 'test-bad' );
	}

	/** Paste addresses from bounce messages; list mail to them stops. */
	public static function bounced() {
		self::guard( 'dos_accounts_bounced' );
		$text = isset( $_POST['emails'] ) ? sanitize_textarea_field( wp_unslash( $_POST['emails'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- guard().
		foreach ( preg_split( '/[\s,;<>]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
			$user = is_email( $email ) ? Members::by_email( $email ) : false;
			if ( $user && Members::is_member( $user ) ) {
				Lists::pause( $user->ID );
			}
		}
		self::done( 'paused' );
	}

	public static function notices() {
		if ( current_user_can( 'manage_options' ) && get_option( Digests::STALLED ) ) {
			echo '<div class="notice notice-error"><p><strong>DoS Accounts:</strong> member email stopped because the mail server refused several messages in a row. It tries again every 30 minutes. <a href="' . esc_url( self::url() ) . '">Check the email settings</a></p></div>';
		}
	}

	private static function form( $action, $label, $extra = '', $primary = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:8px 0"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup from render().
		echo '<button class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	public static function render() {
		$o    = Settings::all();
		$msgs = array(
			'saved'    => 'Settings saved.',
			'bad-key'  => 'Settings saved, except the Turnstile keys: what was in those fields isn\'t a Cloudflare key, so it was not kept. Your browser may have filled them in.',
			'page'     => 'The account page is ready as a draft. Publish it when you want members to sign in.',
			'test-ok'  => 'The test email was accepted by the mail server. Check your inbox and the spam folder.',
			'test-bad' => 'The mail server refused the email.',
			'report-ok' => 'Last week\'s report was sent to the email on your WordPress account.',
			'paused'   => 'Email to those members is paused.',
		);
		$msg  = isset( $_GET['dos_msg'] ) ? sanitize_key( $_GET['dos_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$page = $o['page_id'] ? get_post( $o['page_id'] ) : null;
		$count = count_users();
		echo '<div class="wrap"><h1>DoS Accounts</h1>';
		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $msgs[ $msg ] ) . '</p></div>';
		}
		echo '<p>' . esc_html( number_format_i18n( isset( $count['avail_roles'][ Members::ROLE ] ) ? $count['avail_roles'][ Members::ROLE ] : 0 ) ) . ' members.</p>';

		echo '<h2>Account page</h2>';
		if ( $page ) {
			echo '<p><a href="' . esc_url( get_edit_post_link( $page->ID ) ) . '">' . esc_html( $page->post_title ) . '</a> (' . esc_html( $page->post_status ) . ')</p>';
		} else {
			self::form( 'dos_accounts_page', 'Create the page as a draft', '', true );
		}

		echo '<h2>Settings</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dos_accounts_save">';
		wp_nonce_field( 'dos_accounts_save' );
		echo '<table class="form-table" role="presentation">';
		// No password field here: browsers fill one, and the field above it, with a saved login.
		$text = static function ( $key, $label, $help = '', $type = 'text' ) use ( $o ) {
			$value = 'turnstile_secret' === $key ? '' : $o[ $key ];
			echo '<tr><th><label for="dos-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input class="regular-text" id="dos-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '" autocomplete="off" data-1p-ignore data-bwignore data-lpignore="true" data-form-type="other">' . ( $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</td></tr>';
		};
		$text( 'page_id', 'Account page ID', 'The page holding [dos_account].', 'number' );
		$text( 'from_email', 'From address', 'A mailbox on this site\'s domain. Empty uses WordPress\'s default.', 'email' );
		$text( 'reply_to', 'Reply-to address', '', 'email' );
		$text( 'postal', 'Mailing address', 'US law (CAN-SPAM) requires a postal address in every marketing email, so list email waits until this is filled in. A PO box is fine.' );
		$text( 'batch', 'Emails per half hour', 'Keep it under the host\'s hourly limit.', 'number' );
		$text( 'consent', 'Line under the email box', 'Empty uses the standard wording.' );
		echo '<tr><th><label for="dos-menu">Header menu</label></th><td><select id="dos-menu" name="menu_location"><option value="">No header item</option>';
		foreach ( get_registered_nav_menus() as $id => $label ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $o['menu_location'], $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">Adds "Sign in" and the sign-up button at the end of this menu. Members see their own menu there instead.</p></td></tr>';
		$text( 'menu_button', 'Sign-up button in the header', 'Empty uses the site\'s own wording, or no button when it has none.' );
		$text( 'menu_label', 'Header text when signed in', 'Empty uses the site\'s own wording, or My account.' );
		$text( 'turnstile_key', 'Turnstile site key', 'Optional: Cloudflare\'s free bot check. Starts with 0x. Empty turns it off.' );
		$text( 'turnstile_secret', 'Turnstile secret', '' !== Settings::turnstile_secret() ? 'Saved. Leave empty to keep it.' : '' );
		$text( 'report_to', 'Weekly member report to', 'Counts of sign-ups and visits, every Monday morning. Empty turns it off.', 'email' );
		echo '<tr><th><label for="dos-report_skip">Not real members</label></th><td><textarea class="regular-text" rows="3" id="dos-report_skip" name="report_skip">' . esc_textarea( $o['report_skip'] ) . '</textarea><p class="description">Your test addresses, one per line. The report leaves them out. Administrators are always left out.</p></td></tr>';
		echo '</table><p><button class="button button-primary">Save settings</button></p></form>';

		$smtp = Settings::smtp();
		echo '<h2>Email</h2><p>' . ( $smtp
			? 'Sending through ' . esc_html( $smtp['host'] ) . ' as ' . esc_html( $smtp['user'] ) . '.'
			: 'Sending through the site\'s normal mail path. For signed mail that stays out of spam, set <code>DOS_ACCOUNTS_SMTP_HOST</code>, <code>DOS_ACCOUNTS_SMTP_USER</code> and <code>DOS_ACCOUNTS_SMTP_PASS</code> in <code>wp-config.php</code> (port 465 with SSL unless <code>_PORT</code> and <code>_SECURE</code> say otherwise).' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		self::form( 'dos_accounts_test', 'Send me a test email' );
		self::form( 'dos_accounts_report', 'Send me last week\'s member report' );

		$stats = Digests::stats();
		if ( $stats ) {
			echo '<table class="widefat striped" style="max-width:600px"><thead><tr><th>List</th><th>Issue</th><th>Status</th><th>Members</th></tr></thead><tbody>';
			foreach ( $stats as $row ) {
				echo '<tr><td>' . esc_html( $row->list ) . '</td><td>' . esc_html( $row->issue ) . '</td><td>' . esc_html( $row->status ) . '</td><td>' . (int) $row->n . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<h3>Bounced addresses</h3><p>Paste addresses from bounce messages. Those members get no more list email until they turn it back on.</p>';
		self::form( 'dos_accounts_bounced', 'Pause these', '<textarea name="emails" rows="3" class="large-text" style="max-width:600px;display:block;margin-bottom:8px" aria-label="Bounced addresses"></textarea>' );
		echo '</div>';
	}
}
