<?php
defined( 'ABSPATH' ) || exit;

/** WooCommerce → PeppolKit: overview, connect, company details, plan and Peppol setup. */
class PeppolKit_Admin {
	const DASHBOARD_PAGES = array(
		'open'   => '',
		'export' => 'invoices',
		'sample' => 'settings',
		'peppol' => 'settings?tab=peppol',
	);

	/** Company detail fields: key => label. */
	public static function fields() {
		return array(
			'name'               => __( 'Company name', 'peppolkit' ),
			'street'             => __( 'Street and number', 'peppolkit' ),
			'postalCode'         => __( 'Postcode', 'peppolkit' ),
			'city'               => __( 'City', 'peppolkit' ),
			'country'            => __( 'Country', 'peppolkit' ),
			'vatNumber'          => __( 'VAT number', 'peppolkit' ),
			'registrationNumber' => __( 'KvK or enterprise number', 'peppolkit' ),
			'email'              => __( 'Invoice e-mail (reply-to)', 'peppolkit' ),
			'iban'               => __( 'IBAN', 'peppolkit' ),
			'invoicePrefix'      => __( 'Invoice number prefix (optional)', 'peppolkit' ),
		);
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_peppolkit_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_peppolkit_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_peppolkit_plan', array( __CLASS__, 'handle_plan' ) );
		add_action( 'admin_post_peppolkit_dashboard', array( __CLASS__, 'handle_dashboard' ) );
		add_action( 'admin_post_peppolkit_requeue', array( __CLASS__, 'handle_requeue' ) );
		add_action( 'admin_post_peppolkit_backfill', array( __CLASS__, 'handle_backfill' ) );
		add_action( 'admin_post_peppolkit_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PEPPOLKIT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_menu_page( 'PeppolKit', 'PeppolKit', 'manage_woocommerce', 'peppolkit', array( __CLASS__, 'overview' ), self::menu_icon(), 56 );
		add_submenu_page( 'peppolkit', __( 'PeppolKit overview', 'peppolkit' ), __( 'Overview', 'peppolkit' ), 'manage_woocommerce', 'peppolkit', array( __CLASS__, 'overview' ) );
		add_submenu_page( 'peppolkit', __( 'PeppolKit settings', 'peppolkit' ), __( 'Settings', 'peppolkit' ), 'manage_woocommerce', 'peppolkit-settings', array( __CLASS__, 'page' ) );
	}

	/** Monochrome PeppolKit mark for the admin menu (WordPress tints it). */
	private static function menu_icon() {
		return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA2NCA2NCI+PHBhdGggZmlsbD0iYmxhY2siIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTE1IDBoMzRhMTUgMTUgMCAwIDEgMTUgMTV2MzRhMTUgMTUgMCAwIDEtMTUgMTVIMTVBMTUgMTUgMCAwIDEgMCA0OVYxNUExNSAxNSAwIDAgMSAxNSAwek0xOSAxMmgxN2wxMSAxMXY4YTEyIDEyIDAgMCAxLTEyIDEyaC02djZhNCA0IDAgMCAxLTQgNGgtMmE0IDQgMCAwIDEtNC00VjE2YTQgNCAwIDAgMSA0LTR6TTI5IDIzdjEyaDVhNiA2IDAgMCAwIDAtMTJ6Ii8+PC9zdmc+';
	}

	/** Prints the page title with the PeppolKit mark. */
	private static function heading( $title ) {
		printf(
			'<h1 style="display:flex;align-items:center;gap:10px"><img src="%s" alt="" width="28" height="28">%s</h1>',
			esc_url( plugins_url( 'assets/logo.svg', PEPPOLKIT_FILE ) ),
			esc_html( $title )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=peppolkit-settings' ) ) . '">' . esc_html__( 'Settings', 'peppolkit' ) . '</a>' );
		return $links;
	}

	private static function back( $args, $page = 'peppolkit-settings' ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'peppolkit' ) );
		}
		check_admin_referer( $action );
	}

	/** One-shot admin notice for the current user, shown on the next page load. */
	public static function flash( $type, $message ) {
		set_transient( 'peppolkit_notice_' . get_current_user_id(), array( $type, $message ), 120 );
	}

	/** Small POST form with a single button. */
	/** Prints a small POST form with a single button. */
	private static function button( $action, $label, $class = 'button', $hidden = array() ) {
		printf(
			'<form method="post" action="%s" style="display:inline-block;margin:0 6px 6px 0">',
			esc_url( admin_url( 'admin-post.php' ) )
		);
		wp_nonce_field( $action );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( $action ) );
		foreach ( $hidden as $k => $v ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( $v ) );
		}
		printf( '<button class="%s">%s</button></form>', esc_attr( $class ), esc_html( $label ) );
	}

	public static function notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$key   = 'peppolkit_notice_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( is_array( $flash ) ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( 'error' === $flash[0] ? 'error' : 'success' ), esc_html( $flash[1] ) );
		}
		if ( ! PeppolKit_Api::connected() || ! self::own_screen() ) {
			return;
		}
		$pending = PeppolKit_Orders::pending_count();
		if ( $pending > 0 ) {
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of orders */
					_n( '%d order is waiting for a PeppolKit invoice (invoice limit reached or company details missing).', '%d orders are waiting for a PeppolKit invoice (invoice limit reached or company details missing).', $pending, 'peppolkit' ),
					$pending
				)
			) . '</p><p>';
			self::button( 'peppolkit_requeue', __( 'Create invoices now', 'peppolkit' ), 'button button-primary' );
			echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=peppolkit-settings' ) ) . '">' . esc_html__( 'Settings and plan', 'peppolkit' ) . '</a></p></div>';
		}
	}

	/** The waiting-orders notice only shows on the PeppolKit pages and the WooCommerce order screens. */
	private static function own_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		return false !== strpos( $screen->id, 'peppolkit' ) || in_array( $screen->id, array( 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders' ), true );
	}

	public static function handle_connect() {
		self::guard( 'peppolkit_connect' );
		$res = PeppolKit_Api::connect( sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		self::back( is_wp_error( $res ) ? array( 'pk_error' => rawurlencode( $res->get_error_message() ) ) : array( 'pk_ok' => 'connected' ) );
	}

	public static function handle_settings() {
		self::guard( 'peppolkit_settings' );
		$body = array();
		foreach ( array_keys( self::fields() ) as $k ) {
			$v = sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
			if ( '' !== $v ) {
				$body[ $k ] = $v;
			}
		}
		foreach ( array( 'ossRegistered', 'belowMicroThreshold', 'emailCustomers', 'peppolSend' ) as $k ) {
			$body[ $k ] = ! empty( $_POST[ $k ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		}
		$lang             = sanitize_key( wp_unslash( $_POST['language'] ?? 'auto' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$body['language'] = in_array( $lang, array( 'auto', 'nl', 'fr', 'en' ), true ) ? $lang : 'auto';
		update_option( 'peppolkit_settings_cache', $body, false );
		$res = PeppolKit_Api::request( 'PUT', '/settings', $body );
		if ( is_wp_error( $res ) ) {
			self::back( array( 'pk_error' => rawurlencode( $res->get_error_message() ) ) );
		}
		// Orders that waited for company details get their invoice now.
		PeppolKit_Orders::requeue_pending();
		self::back( array( 'pk_ok' => 'saved' ) );
	}

	/**
	 * Plan names come from the API in Dutch (they are also its keys); show them in the admin language.
	 *
	 * @param string $name Plan key: Gratis, Starter, Groei or Pro.
	 */
	private static function plan_label( $name ) {
		$labels = array(
			'Gratis' => __( 'Free', 'peppolkit' ),
			'Groei'  => __( 'Growth', 'peppolkit' ),
		);
		return $labels[ $name ] ?? $name;
	}


	public static function handle_plan() {
		self::guard( 'peppolkit_plan' );
		$plan = sanitize_text_field( wp_unslash( $_POST['plan'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$res  = PeppolKit_Api::request(
			'POST',
			'/billing',
			array(
				'plan'        => $plan,
				'redirectUrl' => admin_url( 'admin.php?page=peppolkit-settings&pk_ok=plan' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			self::back( array( 'pk_error' => rawurlencode( $res->get_error_message() ) ) );
		}
		if ( ! empty( $res['checkoutUrl'] ) ) {
			wp_redirect( $res['checkoutUrl'] ); // phpcs:ignore WordPress.Security.SafeRedirect -- Mollie checkout.
			exit;
		}
		// A plan change may lift the invoice limit.
		PeppolKit_Orders::requeue_pending();
		self::back( array( 'pk_ok' => 'plan' ) );
	}

	/** One-click login to the hosted PeppolKit dashboard. */
	public static function handle_dashboard() {
		self::guard( 'peppolkit_dashboard' );
		$target = sanitize_key( wp_unslash( $_POST['target'] ?? 'open' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$page   = self::DASHBOARD_PAGES[ $target ] ?? '';
		$res    = PeppolKit_Api::request( 'POST', '/dashboard-link?page=' . rawurlencode( $page ) );
		if ( is_wp_error( $res ) || empty( $res['url'] ) ) {
			self::back( array( 'pk_error' => rawurlencode( is_wp_error( $res ) ? $res->get_error_message() : __( 'The dashboard is not available right now.', 'peppolkit' ) ) ), 'peppolkit' );
		}
		wp_redirect( $res['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect -- hosted PeppolKit dashboard.
		exit;
	}

	public static function handle_requeue() {
		self::guard( 'peppolkit_requeue' );
		$n = PeppolKit_Orders::requeue_pending();
		/* translators: %d: number of orders */
		self::flash( 'success', sprintf( _n( '%d order queued for an invoice.', '%d orders queued for an invoice.', $n, 'peppolkit' ), $n ) );
		self::back( array(), 'peppolkit' );
	}

	public static function handle_backfill() {
		self::guard( 'peppolkit_backfill' );
		$n = PeppolKit_Orders::backfill( 60, 250 );
		/* translators: %d: number of orders */
		self::flash( 'success', sprintf( _n( '%d paid order queued for an invoice.', '%d paid orders queued for an invoice.', $n, 'peppolkit' ), $n ) );
		self::back( array(), 'peppolkit' );
	}

	public static function handle_disconnect() {
		self::guard( 'peppolkit_disconnect' );
		// Tell PeppolKit first: the account is removed 30 days later unless the store connects again.
		PeppolKit_Api::request( 'POST', '/disconnect' );
		delete_option( PeppolKit_Api::OPTION_KEY );
		delete_option( 'peppolkit_settings_cache' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'peppolkit' );
		}
		self::flash( 'success', __( 'PeppolKit is disconnected. Your invoices stay available in your PeppolKit dashboard for 30 days; download them before then. Connect again within 30 days to keep everything.', 'peppolkit' ) );
		self::back( array(), 'peppolkit' );
	}

	private static function messages() {
		if ( isset( $_GET['pk_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only.
			echo '<div class="notice notice-error"><p>' . esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['pk_error'] ) ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		$messages = array(
			'connected'          => __( 'Connected to PeppolKit. Now fill in your company details.', 'peppolkit' ),
			'saved'              => __( 'Saved. Paid orders now get an invoice automatically.', 'peppolkit' ),
			'plan'               => __( 'Plan updated. A paid plan becomes active as soon as Mollie confirms the payment.', 'peppolkit' ),
		);
		$ok       = sanitize_key( wp_unslash( $_GET['pk_ok'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $messages[ $ok ] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $messages[ $ok ] ) . '</p></div>';
		}
	}

	private static function connect_form() {
		echo '<p>' . esc_html__( 'PeppolKit turns every paid order into an EU-compliant invoice with a Peppol e-invoice. Connect your shop to start (free up to 20 invoices a month).', 'peppolkit' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'peppolkit_connect' );
		echo '<input type="hidden" name="action" value="peppolkit_connect">';
		echo '<p><label>' . esc_html__( 'Your e-mail', 'peppolkit' ) . ' <input type="email" name="email" class="regular-text" value="' . esc_attr( get_option( 'admin_email' ) ) . '"></label></p>';
		submit_button( __( 'Connect to PeppolKit', 'peppolkit' ) );
		echo '</form>';
	}

	/**
	 * True when the seller is established in Belgium (server copy first, then the local copy).
	 *
	 * @param array $remote Response of GET /settings.
	 */
	private static function seller_is_belgian( $remote ) {
		$seller  = (array) ( $remote['seller'] ?? array() );
		$address = (array) ( $seller['address'] ?? array() );
		$cache   = (array) get_option( 'peppolkit_settings_cache', array() );
		$country = $address['country'] ?? ( $cache['country'] ?? '' );
		return 'BE' === strtoupper( (string) $country );
	}

	/**
	 * How this shop sends over Peppol:
	 * - 'partner': Belgian sellers, through PeppolKit's Peppol partner SUPER PDP (connected or still to connect).
	 *   Every invoice to a business customer goes over Peppol, included in every plan, no cost per send.
	 * - 'peppyrus': the merchant's own free Peppyrus account (connected, or the advice for Dutch shops).
	 * - 'quota': PeppolKit's own access point, only for shops already set up there; a monthly number of sends.
	 *
	 * @param array $remote Response of GET /settings.
	 */
	private static function peppol_mode( $remote ) {
		$via  = (string) ( $remote['peppolVia'] ?? '' );
		$plan = (array) ( $remote['plan'] ?? array() );
		if ( 'superpdp' === $via || ! empty( $plan['peppolEveryInvoice'] ) ) {
			return 'partner';
		}
		if ( 'peppyrus' === $via ) {
			return 'peppyrus';
		}
		if ( 'recommand' === $via && ! empty( $remote['peppolActive'] ) && (int) ( $plan['peppolIncluded'] ?? 0 ) > 0 ) {
			return 'quota';
		}
		return self::seller_is_belgian( $remote ) ? 'partner' : 'peppyrus';
	}

	/**
	 * Below the invoice bar: the free plan stops at its limit, paid plans keep invoicing and get an upgrade nudge.
	 *
	 * @param array $plan Plan from GET /settings.
	 * @param int   $used Invoices this month.
	 */
	private static function limit_note( $plan, $used ) {
		$limit = $plan['invoicesPerMonth'] ?? null;
		if ( null === $limit || (int) $used < (int) $limit ) {
			return;
		}
		if ( 'Gratis' === ( $plan['name'] ?? '' ) ) {
			$text = sprintf(
				/* translators: %d: invoices a month on the free plan */
				__( 'The free plan stops at %d invoices a month. New orders wait until next month or until you choose a paid plan.', 'peppolkit' ),
				(int) $limit
			);
		} else {
			$text = __( 'You have passed the number of invoices in your plan this month. Invoices are still made; a bigger plan suits your volume better.', 'peppolkit' );
		}
		echo '<p>' . esc_html( $text ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=peppolkit-settings' ) ) . '">' . esc_html__( 'Settings and plan', 'peppolkit' ) . '</a></p>';
	}

	private static function usage_bar( $label, $used, $limit ) {
		$used = (int) $used;
		echo '<p style="margin:0 0 4px"><strong>' . esc_html( $label ) . '</strong> ';
		if ( null === $limit ) {
			/* translators: %d: count used */
			echo esc_html( sprintf( __( '%d (unlimited)', 'peppolkit' ), $used ) ) . '</p>';
			return;
		}
		$limit = max( 0, (int) $limit );
		/* translators: 1: count used, 2: limit */
		echo esc_html( sprintf( __( '%1$d of %2$d', 'peppolkit' ), $used, $limit ) ) . '</p>';
		$pct   = $limit > 0 ? min( 100, (int) round( 100 * $used / $limit ) ) : 100;
		$color = $pct >= 100 ? '#d63638' : ( $pct >= 80 ? '#dba617' : '#2271b1' );
		printf( '<div style="max-width:420px;height:10px;background:#dcdcde;border-radius:5px;margin-bottom:12px"><div style="width:%d%%;height:10px;background:%s;border-radius:5px"></div></div>', (int) $pct, esc_attr( $color ) );
	}

	/** Overview: setup checklist, usage, latest invoices, dashboard shortcuts. */
	public static function overview() {
		echo '<div class="wrap">';
		self::heading( __( 'PeppolKit overview', 'peppolkit' ) );
		self::messages();
		if ( ! PeppolKit_Api::connected() ) {
			self::connect_form();
			echo '</div>';
			return;
		}
		$remote   = PeppolKit_Api::request( 'GET', '/settings' );
		$remote   = is_wp_error( $remote ) ? array() : $remote;
		$list     = PeppolKit_Api::request( 'GET', '/invoices' );
		$invoices = is_wp_error( $list ) ? array() : array_slice( (array) ( $list['invoices'] ?? array() ), 0, 10 );
		$usage    = (array) ( $remote['usage'] ?? array() );

		echo '<p>';
		self::button( 'peppolkit_dashboard', __( 'Open dashboard', 'peppolkit' ), 'button button-primary', array( 'target' => 'open' ) );
		self::button( 'peppolkit_dashboard', __( 'Monthly export', 'peppolkit' ), 'button', array( 'target' => 'export' ) );
		self::button( 'peppolkit_dashboard', __( 'Sample invoice', 'peppolkit' ), 'button', array( 'target' => 'sample' ) );
		echo '</p>';

		echo '<h2>' . esc_html__( 'Setup', 'peppolkit' ) . '</h2><ul>';
		$steps = array(
			array( ! empty( $remote['configured'] ), __( 'Company details saved', 'peppolkit' ), 'peppolkit-settings' ),
			array( ! empty( $remote['emailCustomers'] ), __( 'Invoices are e-mailed to customers', 'peppolkit' ), 'peppolkit-settings' ),
			array( ! empty( $invoices ) || ! empty( $usage['invoicesThisMonth'] ), __( 'First invoice created', 'peppolkit' ), '' ),
			array( ! empty( $remote['peppolActive'] ), __( 'Peppol active', 'peppolkit' ), 'peppolkit-settings' ),
		);
		foreach ( $steps as $s ) {
			printf(
				'<li><span class="dashicons %s" style="color:%s"></span> ',
				esc_attr( $s[0] ? 'dashicons-yes-alt' : 'dashicons-marker' ),
				esc_attr( $s[0] ? '#00a32a' : '#8c8f94' )
			);
			if ( ! $s[0] && $s[2] ) {
				printf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . $s[2] ) ), esc_html( $s[1] ) );
			} else {
				echo esc_html( $s[1] );
			}
			echo '</li>';
		}
		echo '</ul>';

		if ( ! empty( $remote['plan'] ) ) {
			$plan = $remote['plan'];
			/* translators: %s: plan name */
			echo '<h2>' . esc_html( sprintf( __( 'Usage this month (plan %s)', 'peppolkit' ), self::plan_label( $plan['name'] ) ) ) . '</h2>';
			if ( $usage ) {
				self::usage_bar( __( 'Invoices', 'peppolkit' ), $usage['invoicesThisMonth'] ?? 0, array_key_exists( 'invoicesPerMonth', $plan ) ? $plan['invoicesPerMonth'] : null );
				self::limit_note( $plan, (int) ( $usage['invoicesThisMonth'] ?? 0 ) );
				$mode = self::peppol_mode( $remote );
				if ( 'partner' === $mode ) {
					echo '<p><strong>' . esc_html__( 'Peppol', 'peppolkit' ) . '</strong> ' . esc_html__( 'included for every invoice to a business, with no cost per send. Consumers get their invoice by e-mail.', 'peppolkit' );
					if ( ! ( 'superpdp' === ( $remote['peppolVia'] ?? '' ) && ! empty( $remote['peppolActive'] ) ) ) {
						echo ' <a href="' . esc_url( admin_url( 'admin.php?page=peppolkit-settings' ) ) . '">' . esc_html__( 'Connect Peppol once under Settings.', 'peppolkit' ) . '</a>';
					}
					echo '</p>';
				} elseif ( 'quota' === $mode ) {
					self::usage_bar( __( 'Peppol sends', 'peppolkit' ), $usage['peppolThisMonth'] ?? 0, (int) ( $plan['peppolIncluded'] ?? 0 ) );
				} else {
					echo '<p><strong>' . esc_html__( 'Peppol', 'peppolkit' ) . '</strong> ' . esc_html__( 'is sent through your own free Peppyrus account and is not counted here.', 'peppolkit' ) . '</p>';
				}
			} else {
				echo '<p>' . esc_html__( 'Usage figures are not available yet.', 'peppolkit' ) . '</p>';
			}
		}

		echo '<h2>' . esc_html__( 'Latest invoices', 'peppolkit' ) . '</h2>';
		if ( ! $invoices ) {
			echo '<p>' . esc_html__( 'No invoices yet. They are created as soon as an order is paid.', 'peppolkit' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:960px"><thead><tr><th>' . esc_html__( 'Number', 'peppolkit' ) . '</th><th>' . esc_html__( 'Order', 'peppolkit' ) . '</th><th>' . esc_html__( 'Date', 'peppolkit' ) . '</th><th>' . esc_html__( 'Total', 'peppolkit' ) . '</th><th>Peppol</th><th>' . esc_html__( 'E-mail', 'peppolkit' ) . '</th><th>PDF</th></tr></thead><tbody>';
			foreach ( $invoices as $inv ) {
				$order_id = (int) strtok( (string) ( $inv['orderId'] ?? '' ), '/' );
				$order    = $order_id ? wc_get_order( $order_id ) : false;
				echo '<tr><td>' . esc_html( ( 'credit_note' === ( $inv['type'] ?? '' ) ? __( 'Credit note', 'peppolkit' ) . ' ' : '' ) . $inv['number'] ) . '</td><td>';
				if ( $order ) {
					printf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) );
				} else {
					echo esc_html( (string) ( $inv['orderId'] ?? '' ) );
				}
				printf(
					'</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a href="%s" target="_blank" rel="noopener">PDF</a></td></tr>',
					esc_html( $inv['issueDate'] ?? '' ),
					wp_kses_post( wc_price( (float) $inv['total'], array( 'currency' => $inv['currency'] ?? '' ) ) ),
					esc_html( PeppolKit_Orders::peppol_label( $inv['peppolStatus'] ?? null ) ),
					esc_html( PeppolKit_Orders::email_label( $inv ) ),
					esc_url( $inv['pdfUrl'] )
				);
			}
			echo '</tbody></table>';
			echo '<p>';
			self::button( 'peppolkit_dashboard', __( 'All invoices in the dashboard', 'peppolkit' ), 'button-link', array( 'target' => 'export' ) );
			echo '</p>';
		}

		echo '<h2>' . esc_html__( 'Earlier orders', 'peppolkit' ) . '</h2><p>' . esc_html__( 'Paid orders from before you connected PeppolKit have no invoice yet. This queues up to 250 of them.', 'peppolkit' ) . '</p>';
		self::button( 'peppolkit_backfill', __( 'Create invoices for paid orders of the last 60 days', 'peppolkit' ) );
		echo '</div>';
	}

	/**
	 * The hosted dashboard can edit the same settings: when the server is configured its values win,
	 * and the local copy is updated to match. Keys the server does not return keep the local value.
	 */
	private static function sync_from_server( $remote ) {
		$cache = (array) get_option( 'peppolkit_settings_cache', array() );
		if ( is_wp_error( $remote ) || empty( $remote['configured'] ) ) {
			return $cache;
		}
		$seller = (array) ( $remote['seller'] ?? array() );
		$addr   = (array) ( $seller['address'] ?? array() );
		$server = array(
			'name'               => $seller['name'] ?? null,
			'street'             => $addr['street'] ?? null,
			'postalCode'         => $addr['postalCode'] ?? null,
			'city'               => $addr['city'] ?? null,
			'country'            => $addr['country'] ?? null,
			'vatNumber'          => $seller['vatNumber'] ?? null,
			'registrationNumber' => $seller['registrationNumber'] ?? null,
			'email'              => $seller['email'] ?? null,
			'iban'               => $remote['iban'] ?? ( $seller['iban'] ?? null ),
			'invoicePrefix'      => $remote['invoicePrefix'] ?? ( $seller['invoicePrefix'] ?? null ),
			'language'           => $remote['language'] ?? null,
		);
		foreach ( array( 'ossRegistered', 'belowMicroThreshold', 'emailCustomers', 'peppolSend' ) as $k ) {
			$server[ $k ] = isset( $remote[ $k ] ) ? (bool) $remote[ $k ] : null;
		}
		$merged = array_merge( $cache, array_filter( $server, function ( $v ) { return null !== $v; } ) );
		if ( $merged !== $cache ) {
			update_option( 'peppolkit_settings_cache', $merged, false );
		}
		return $merged;
	}

	/**
	 * Plans table with prices from GET /billing.
	 *
	 * @param string $mode Peppol mode of this shop, see peppol_mode().
	 */
	private static function plans_section( $mode ) {
		$b = PeppolKit_Api::request( 'GET', '/billing' );
		if ( is_wp_error( $b ) || empty( $b['available'] ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Plan', 'peppolkit' ) . '</h2><p>' . esc_html( sprintf( /* translators: %s: plan */ __( 'Current plan: %s', 'peppolkit' ), self::plan_label( $b['current'] ) ) ) . '</p><table class="widefat striped" style="max-width:720px"><tbody>';
		foreach ( $b['plans'] as $p ) {
			echo '<tr><td><strong>' . esc_html( self::plan_label( $p['name'] ) ) . '</strong></td><td>' . esc_html( null === $p['invoicesPerMonth'] ? __( 'Unlimited invoices', 'peppolkit' ) : sprintf( /* translators: %d: invoices */ __( '%d invoices / month', 'peppolkit' ), $p['invoicesPerMonth'] ) ) . '</td>';
			if ( ! empty( $p['peppolEveryInvoice'] ) || 'partner' === $mode ) {
				$peppol = __( 'Peppol included for every invoice to a business', 'peppolkit' );
			} elseif ( 'quota' === $mode && (int) ( $p['peppolIncluded'] ?? 0 ) > 0 ) {
				/* translators: %d: Peppol sends a month through PeppolKit's access point */
				$peppol = sprintf( __( '%d Peppol sends', 'peppolkit' ), (int) $p['peppolIncluded'] );
			} else {
				$peppol = __( 'Peppol via your own Peppyrus account', 'peppolkit' );
			}
			echo '<td>' . esc_html( $peppol ) . '</td><td>€ ' . esc_html( number_format_i18n( $p['gross'] / 100, 2 ) ) . ( $p['vat'] ? ' ' . esc_html__( 'incl. VAT', 'peppolkit' ) : '' ) . ' / ' . esc_html__( 'month', 'peppolkit' ) . '</td><td>';
			if ( $p['name'] !== $b['current'] ) {
				self::button( 'peppolkit_plan', __( 'Choose', 'peppolkit' ), 'button', array( 'plan' => $p['name'] ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( 'Gratis' !== $b['current'] ) {
			echo '<p>';
			self::button( 'peppolkit_plan', __( 'Back to the free plan', 'peppolkit' ), 'button-link', array( 'plan' => 'Gratis' ) );
			echo '</p>';
		}
	}

	public static function page() {
		echo '<div class="wrap">';
		self::heading( __( 'PeppolKit settings', 'peppolkit' ) );
		self::messages();

		if ( ! PeppolKit_Api::connected() ) {
			self::connect_form();
			echo '</div>';
			return;
		}

		$remote = PeppolKit_Api::request( 'GET', '/settings' );
		$cache  = self::sync_from_server( $remote );
		$val    = function ( $k ) use ( $cache ) {
			return (string) ( $cache[ $k ] ?? '' );
		};
		$flag   = function ( $k, $default ) use ( $cache ) {
			return isset( $cache[ $k ] ) ? (bool) $cache[ $k ] : $default;
		};

		$mode = self::peppol_mode( is_wp_error( $remote ) ? array() : $remote );
		if ( ! is_wp_error( $remote ) && ! empty( $remote['plan'] ) ) {
			if ( 'partner' === $mode ) {
				printf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: plan name */
							__( 'Plan: %s · Peppol included for every invoice to a business.', 'peppolkit' ),
							self::plan_label( $remote['plan']['name'] )
						)
					)
				);
			} elseif ( 'peppyrus' === $mode ) {
				printf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: plan name */
							__( 'Plan: %s · Peppol goes through your own free Peppyrus account.', 'peppolkit' ),
							self::plan_label( $remote['plan']['name'] )
						)
					)
				);
			} else {
				printf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: 1: plan name, 2: Peppol sends included */
							__( 'Plan: %1$s · %2$d Peppol sends a month included.', 'peppolkit' ),
							self::plan_label( $remote['plan']['name'] ),
							(int) $remote['plan']['peppolIncluded']
						)
					)
				);
			}
		}

		self::plans_section( $mode );
		echo '<h2>' . esc_html__( 'Company details', 'peppolkit' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'peppolkit_settings' );
		echo '<input type="hidden" name="action" value="peppolkit_settings"><table class="form-table">';
		foreach ( self::fields() as $k => $label ) {
			if ( 'country' === $k ) {
				$cur = strtoupper( (string) $val( $k ) );
				printf( '<tr><th><label for="pk-country">%s</label></th><td><select id="pk-country" name="country">', esc_html( $label ) );
				foreach ( array( 'NL' => __( 'Netherlands', 'peppolkit' ), 'BE' => __( 'Belgium', 'peppolkit' ) ) as $code => $name ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $cur ? $cur : 'NL', $code, false ), esc_html( $name ) );
				}
				echo '</select></td></tr>';
				continue;
			}
			printf( '<tr><th><label for="pk-%1$s">%2$s</label></th><td><input id="pk-%1$s" name="%1$s" class="regular-text" value="%3$s"></td></tr>', esc_attr( $k ), esc_html( $label ), esc_attr( $val( $k ) ) );
		}
		$check = function ( $name, $label, $on ) {
			printf( '<tr><th></th><td><label><input type="checkbox" name="%s" value="1" %s> %s</label></td></tr>', esc_attr( $name ), checked( $on, true, false ), esc_html( $label ) );
		};
		$check( 'emailCustomers', __( 'E-mail the invoice to the customer', 'peppolkit' ), $flag( 'emailCustomers', true ) );
		$check( 'peppolSend', __( 'Send invoices to business customers over Peppol', 'peppolkit' ), $flag( 'peppolSend', true ) );
		$check( 'ossRegistered', __( 'Registered for the EU One-Stop Shop (OSS)', 'peppolkit' ), $flag( 'ossRegistered', false ) );
		$check( 'belowMicroThreshold', __( 'Below €10,000 EU distance-sales threshold', 'peppolkit' ), $flag( 'belowMicroThreshold', false ) );
		echo '<tr><th>' . esc_html__( 'Invoice language', 'peppolkit' ) . '</th><td><select name="language">';
		$langs = array(
			'auto' => __( 'Automatic (customer language)', 'peppolkit' ),
			'nl'   => 'Nederlands',
			'fr'   => 'Français',
			'en'   => 'English',
		);
		foreach ( $langs as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $cache['language'] ?? 'auto', $k, false ), esc_html( $l ) );
		}
		echo '</select></td></tr></table>';
		submit_button( __( 'Save', 'peppolkit' ) );
		echo '</form>';
		echo '<h2>' . esc_html__( 'Invoice design', 'peppolkit' ) . '</h2><p>' . esc_html__( 'Choose one of six designs, add your logo and pick your brand colour in the PeppolKit dashboard. They apply to every invoice.', 'peppolkit' ) . '</p>';
		self::button( 'peppolkit_dashboard', __( 'Customise invoice design', 'peppolkit' ), 'button', array( 'target' => 'sample' ) );

		echo '<h2>Peppol</h2>';
		$ok      = ! is_wp_error( $remote );
		$via     = $ok ? (string) ( $remote['peppolVia'] ?? '' ) : '';
		$active  = $ok && ! empty( $remote['peppolActive'] );
		$belgian = 'superpdp' === $via || self::seller_is_belgian( $ok ? $remote : array() );
		if ( 'peppyrus' === $via && $active ) {
			echo '<p><strong>' . esc_html( sprintf( /* translators: %s: Peppol participant ID */ __( 'Connected: sending over Peppol through your Peppyrus account (%s).', 'peppolkit' ), $remote['peppyrusParticipant'] ?? '' ) ) . '</strong></p>';
		} elseif ( $belgian ) {
			if ( 'superpdp' === $via && $active ) {
				echo '<p><strong>' . esc_html__( 'Connected: every invoice to a business customer goes over Peppol through our Peppol partner SUPER PDP, included in your plan.', 'peppolkit' ) . '</strong></p>';
			} else {
				echo '<p>' . esc_html__( 'Belgian businesses must receive invoices over Peppol. Every invoice to a business customer goes over Peppol automatically through our Peppol partner SUPER PDP, included in every plan, with no cost per send. Consumers get their invoice by e-mail.', 'peppolkit' ) . '</p>';
				echo '<p>' . esc_html__( 'Connect Peppol once in the PeppolKit dashboard. You confirm your company\'s identity one time; it takes about 5 minutes.', 'peppolkit' ) . '</p><p>';
				self::button( 'peppolkit_dashboard', __( 'Connect Peppol in the dashboard', 'peppolkit' ), 'button button-primary', array( 'target' => 'peppol' ) );
				echo '</p>';
			}
		} elseif ( 'recommand' === $via && $active ) {
			echo '<p><strong>' . esc_html__( 'Connected: sending over Peppol through PeppolKit\'s access point.', 'peppolkit' ) . '</strong></p>';
		} else {
			echo '<p>' . esc_html__( 'Dutch shops have no Peppol obligation. To reach Belgian business customers, send over Peppol through your own free Peppyrus account: create the account at Peppyrus, then paste its API key in the PeppolKit dashboard. Invoices to consumers never go over Peppol.', 'peppolkit' ) . '</p><p>';
			self::button( 'peppolkit_dashboard', __( 'Connect Peppyrus in the dashboard', 'peppolkit' ), 'button button-primary', array( 'target' => 'peppol' ) );
			echo ' <a class="button" href="' . esc_url( 'https://peppolkit.com/peppyrus-account-maken/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Step-by-step guide', 'peppolkit' ) . '</a></p>';
		}

		echo '<h2>' . esc_html__( 'Disconnect', 'peppolkit' ) . '</h2><p>' . esc_html__( 'Removes the API key from this shop. New orders no longer get an invoice; existing invoices stay in your PeppolKit account.', 'peppolkit' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Disconnect this shop from PeppolKit?', 'peppolkit' ) ) ) . ');">';
		wp_nonce_field( 'peppolkit_disconnect' );
		echo '<input type="hidden" name="action" value="peppolkit_disconnect"><button class="button button-link-delete">' . esc_html__( 'Disconnect', 'peppolkit' ) . '</button></form></div>';
	}
}
