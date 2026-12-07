<?php
defined( 'ABSPATH' ) || exit;

/** Sends paid orders and refunds to PeppolKit and shows the invoices in WooCommerce. */
class PeppolKit_Orders {
	const META_INVOICE = '_peppolkit_invoice';
	const META_CREDIT  = '_peppolkit_credit_notes';
	const META_PENDING = '_peppolkit_pending';
	const META_REFUND  = '_peppolkit_credit_note';
	/** Set by the "last 60 days" action: PeppolKit invoices such an order also when it is older than the connection. */
	const META_BACKFILL = '_peppolkit_backfill';

	/** True after the thank-you page printed the invoice block, so the order details don't repeat it. */
	private static $shown = false;

	public static function init() {
		// Paid = the statuses the merchant ticked (default processing and completed), custom statuses included.
		// woocommerce_order_status_{status} also fires for an order created straight in that status.
		// Queued so checkout is never slowed down.
		foreach ( PeppolKit_Compat::paid_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'queue_order' ) );
		}
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'queue_refund' ), 10, 2 );
		add_action( 'peppolkit_send_order', array( __CLASS__, 'send_order' ) );
		add_action( 'peppolkit_send_refund', array( __CLASS__, 'send_refund' ), 10, 2 );

		self::register_vat_field();
		// Classic checkout: no VAT for EU businesses abroad with a valid VAT number (reverse charge).
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'apply_vat_exemption_from_review' ) );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'apply_vat_exemption_from_post' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'store_vat_number' ), 10, 2 );

		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'customer_links' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'thankyou' ), 5 );
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email_links' ), 20, 4 );
		add_action( 'admin_post_peppolkit_resend_email', array( __CLASS__, 'handle_resend_email' ) );
		add_action( 'admin_post_peppolkit_send_peppol', array( __CLASS__, 'handle_send_peppol' ) );
	}

	/**
	 * Optional VAT number at checkout, for reverse charge and Peppol. Hidden in a checkout where a VAT number
	 * plugin already has its own field (PeppolKit_Compat), unless the merchant wants it shown anyway.
	 */
	private static function register_vat_field() {
		// Translated lazily: this runs on plugins_loaded, before translations may load.
		$label = function () {
			return __( 'VAT number (businesses)', 'peppolkit' );
		};
		// Block checkout (WooCommerce 8.9+).
		add_action(
			'woocommerce_init',
			function () use ( $label ) {
				if ( function_exists( 'woocommerce_register_additional_checkout_field' ) && PeppolKit_Compat::show_own_field( 'block' ) ) {
					woocommerce_register_additional_checkout_field(
						array(
							'id'       => 'peppolkit/vat-number',
							'label'    => $label(),
							'location' => 'address',
							'required' => false,
						)
					);
				}
			}
		);
		// Classic checkout.
		add_filter(
			'woocommerce_billing_fields',
			function ( $fields ) use ( $label ) {
				if ( ! PeppolKit_Compat::show_own_field( 'classic' ) ) {
					return $fields;
				}
				$fields['billing_vat_number'] = array(
					'label'    => $label(),
					'required' => false,
					'class'    => array( 'form-row-wide' ),
					'priority' => 35,
				);
				return $fields;
			}
		);
		// Block checkout: the Store API saves address fields on every change, so the cart totals update right away.
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'apply_vat_exemption_from_store_api' ) );
		// Block checkout stores the field under its own key; copy it to the meta the mapper reads.
		add_action(
			'woocommerce_store_api_checkout_order_processed',
			function ( $order ) {
				$vat = $order->get_meta( '_wc_billing/peppolkit/vat-number' );
				if ( $vat ) {
					$order->update_meta_data( PeppolKit_Mapper::VAT_META, strtoupper( preg_replace( '/[\s.\-]/', '', $vat ) ) );
					$order->save();
				}
			}
		);
	}

	/** True when the number is valid in VIES (cached for a day). Public endpoint, no API key needed. */
	public static function vies_valid( $vat ) {
		$vat = strtoupper( preg_replace( '/[\s.\-]/', '', (string) $vat ) );
		if ( strlen( $vat ) < 8 ) {
			return false;
		}
		$key    = 'peppolkit_vies_' . md5( $vat );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return 'valid' === $cached;
		}
		$res = wp_remote_get( 'https://app.peppolkit.com/api/vat-check?vat=' . rawurlencode( $vat ), array( 'timeout' => 15 ) );
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$data   = json_decode( wp_remote_retrieve_body( $res ), true );
		$status = is_array( $data ) ? (string) ( $data['status'] ?? '' ) : '';
		if ( in_array( $status, array( 'valid', 'invalid' ), true ) ) {
			set_transient( $key, $status, DAY_IN_SECONDS );
		}
		return 'valid' === $status;
	}

	/** Reverse charge applies to a valid VAT number from another EU country than the shop's. */
	private static function set_exemption( $vat, $country ) {
		if ( ! WC()->customer ) {
			return;
		}
		$base   = WC()->countries->get_base_country();
		$eu     = WC()->countries->get_european_union_countries();
		$prefix = strtoupper( substr( preg_replace( '/[\s.\-]/', '', (string) $vat ), 0, 2 ) );
		$prefix = 'EL' === $prefix ? 'GR' : $prefix;
		$exempt = $vat && $country && $country !== $base && in_array( $country, $eu, true ) && $prefix === $country && self::vies_valid( $vat );
		WC()->customer->set_is_vat_exempt( $exempt );
	}

	/**
	 * PeppolKit only sets the VAT exemption with its own field, and never where another plugin's VAT field
	 * already decides it: two plugins switching the exemption would undo each other.
	 *
	 * @param string $checkout "classic" or "block".
	 */
	private static function own_exemption( $checkout ) {
		return PeppolKit_Compat::show_own_field( $checkout ) && PeppolKit_Compat::own_exemption( $checkout );
	}

	public static function apply_vat_exemption_from_review( $posted ) {
		if ( ! self::own_exemption( 'classic' ) ) {
			return;
		}
		parse_str( (string) $posted, $data );
		self::set_exemption( $data['billing_vat_number'] ?? '', strtoupper( $data['billing_country'] ?? '' ) );
	}

	public static function apply_vat_exemption_from_store_api( $customer ) {
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Blocks\\Package' ) || ! self::own_exemption( 'block' ) ) {
			return;
		}
		$fields = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
		$vat    = (string) $fields->get_field_from_object( 'peppolkit/vat-number', $customer, 'billing' );
		self::set_exemption( $vat, strtoupper( $customer->get_billing_country() ) );
	}

	public static function apply_vat_exemption_from_post() {
		if ( ! self::own_exemption( 'classic' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies the checkout nonce.
		self::set_exemption( sanitize_text_field( wp_unslash( $_POST['billing_vat_number'] ?? '' ) ), strtoupper( sanitize_text_field( wp_unslash( $_POST['billing_country'] ?? '' ) ) ) );
	}

	public static function store_vat_number( $order, $data ) {
		if ( ! empty( $data['billing_vat_number'] ) && PeppolKit_Compat::show_own_field( 'classic' ) ) {
			$order->update_meta_data( PeppolKit_Mapper::VAT_META, strtoupper( preg_replace( '/[\s.\-]/', '', $data['billing_vat_number'] ) ) );
		}
	}

	public static function queue_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::META_INVOICE ) || ! PeppolKit_Api::connected() ) {
			return;
		}
		// One job per order, also when it passes through two paid statuses in one go (processing, then a custom one).
		if ( as_has_scheduled_action( 'peppolkit_send_order', array( (int) $order_id ), 'peppolkit' ) ) {
			return;
		}
		as_enqueue_async_action( 'peppolkit_send_order', array( (int) $order_id ), 'peppolkit' );
	}

	public static function queue_refund( $order_id, $refund_id ) {
		// The refund e-mail may have made the credit note already (PeppolKit_Mail); WooCommerce sends it first.
		$refund = wc_get_order( $refund_id );
		if ( $refund && $refund->get_meta( self::META_REFUND ) ) {
			return;
		}
		if ( PeppolKit_Api::connected() ) {
			as_enqueue_async_action( 'peppolkit_send_refund', array( (int) $order_id, (int) $refund_id ), 'peppolkit' );
		}
	}

	public static function send_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::META_INVOICE ) ) {
			return;
		}
		$payload = PeppolKit_Mapper::order( $order );
		// Orders from before the shop connected get no invoice from PeppolKit, unless the merchant asked for them.
		if ( $order->get_meta( self::META_BACKFILL ) ) {
			$payload['backfill'] = true;
		}
		$res = PeppolKit_Api::request( 'POST', '/orders', $payload );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message */
			$order->add_order_note( sprintf( __( 'PeppolKit: invoice not created – %s', 'peppolkit' ), $res->get_error_message() ) );
			self::handle_failure( $res, $order, 'peppolkit_send_order', array( (int) $order_id ) );
			return;
		}
		self::store_invoice( $order, $res );
	}

	/**
	 * Sends the order right away with a short timeout, for the shop's own e-mail that carries the invoice
	 * (see PeppolKit_Mail). On success the queued job finds the invoice and does nothing; on failure that
	 * job still runs and handles the error as usual (order note, waiting, retry).
	 *
	 * @param WC_Order $order   Order being e-mailed.
	 * @param int      $timeout Seconds.
	 * @return array|WP_Error The stored invoice.
	 */
	public static function send_order_now( $order, $timeout ) {
		$res = PeppolKit_Api::request( 'POST', '/orders', PeppolKit_Mapper::order( $order ), true, $timeout );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! self::store_invoice( $order, $res ) ) {
			return new WP_Error( 'peppolkit_no_invoice', 'PeppolKit returned no invoice.' );
		}
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( 'peppolkit_send_order', array( (int) $order->get_id() ), 'peppolkit' );
		}
		return $order->get_meta( self::META_INVOICE );
	}

	/** Stores the invoice of a POST /orders response on the order; false when there is none. */
	private static function store_invoice( $order, $res ) {
		if ( empty( $res['invoice'] ) || ! is_array( $res['invoice'] ) ) {
			return false;
		}
		$order->delete_meta_data( self::META_PENDING );
		$order->delete_meta_data( self::META_BACKFILL );
		$order->update_meta_data( self::META_INVOICE, $res['invoice'] );
		// The links in the response are freshly signed: the e-mail being built needs no extra API call for them.
		set_transient( 'peppolkit_docs_' . $order->get_id(), array_merge( array( $res['invoice'] ), array_filter( (array) $order->get_meta( self::META_CREDIT ), 'is_array' ) ), DAY_IN_SECONDS );
		/* translators: %s: invoice number */
		$order->add_order_note( sprintf( __( 'PeppolKit: invoice %s created.', 'peppolkit' ), $res['invoice']['number'] ) );
		list( $vat, $source ) = PeppolKit_Compat::vat_number( $order );
		if ( '' !== $vat ) {
			$order->update_meta_data( PeppolKit_Compat::META_VAT_SOURCE, $source );
			/* translators: 1: VAT number, 2: plugin name, for example "EU VAT Assistant (Aelia)" or "PeppolKit" */
			$order->add_order_note( sprintf( __( 'PeppolKit: customer VAT number %1$s, from %2$s.', 'peppolkit' ), $vat, PeppolKit_Compat::vat_source_name( $source ) ) );
		}
		foreach ( (array) ( $res['warnings'] ?? array() ) as $w ) {
			$order->add_order_note( 'PeppolKit: ' . $w );
		}
		$order->save();
		return true;
	}

	/** POST /refunds for one refund of the order. */
	private static function post_refund( $order, $refund, $timeout = 45 ) {
		return PeppolKit_Api::request(
			'POST',
			'/refunds',
			array(
				'refund'     => PeppolKit_Mapper::refund( $refund ),
				'orderTotal' => (float) $order->get_total(),
			),
			true,
			$timeout
		);
	}

	public static function send_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund || $refund->get_meta( self::META_REFUND ) ) {
			return;
		}
		$res = self::post_refund( $order, $refund );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message */
			$order->add_order_note( sprintf( __( 'PeppolKit: credit note not created – %s', 'peppolkit' ), $res->get_error_message() ) );
			self::handle_failure( $res, $refund, 'peppolkit_send_refund', array( (int) $order_id, (int) $refund_id ) );
			return;
		}
		self::store_credit_note( $order, $refund, $res );
	}

	/**
	 * Sends the refund right away with a short timeout, for the refund e-mail that carries the credit note.
	 *
	 * @param WC_Order        $order   Refunded order.
	 * @param WC_Order_Refund $refund  The refund.
	 * @param int             $timeout Seconds.
	 * @return string|WP_Error The credit note number.
	 */
	public static function send_refund_now( $order, $refund, $timeout ) {
		$res = self::post_refund( $order, $refund, $timeout );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! self::store_credit_note( $order, $refund, $res ) ) {
			return new WP_Error( 'peppolkit_no_credit_note', 'PeppolKit returned no credit note.' );
		}
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( 'peppolkit_send_refund', array( (int) $order->get_id(), (int) $refund->get_id() ), 'peppolkit' );
		}
		return (string) $refund->get_meta( self::META_REFUND );
	}

	/** Stores the credit note of a POST /refunds response; false when there is none. */
	private static function store_credit_note( $order, $refund, $res ) {
		if ( empty( $res['creditNote'] ) || ! is_array( $res['creditNote'] ) ) {
			return false;
		}
		$refund->delete_meta_data( self::META_PENDING );
		$refund->update_meta_data( self::META_REFUND, $res['creditNote']['number'] );
		$refund->save();
		delete_transient( 'peppolkit_docs_' . $order->get_id() );
		$notes   = array_filter( (array) $order->get_meta( self::META_CREDIT ), 'is_array' );
		$notes[] = $res['creditNote'];
		$order->update_meta_data( self::META_CREDIT, $notes );
		/* translators: %s: credit note number */
		$order->add_order_note( sprintf( __( 'PeppolKit: credit note %s created.', 'peppolkit' ), $res['creditNote']['number'] ) );
		$order->save();
		return true;
	}

	public static function meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'peppolkit-invoice', 'PeppolKit', array( __CLASS__, 'render_meta_box' ), $screen, 'side' );
	}

	/**
	 * 402 (invoice limit) and 409 (no company details) wait for the merchant: mark as pending.
	 * Network and server errors: let Action Scheduler retry later.
	 */
	private static function handle_failure( $error, $object, $hook, $args ) {
		$code = (string) $error->get_error_code();
		if ( in_array( $code, array( 'peppolkit_http_402', 'peppolkit_http_409' ), true ) ) {
			$object->update_meta_data( self::META_PENDING, time() );
			$object->save();
			delete_transient( 'peppolkit_pending_count' );
			return;
		}
		if ( 0 === strpos( $code, 'http_request' ) || preg_match( '/^peppolkit_http_5\d\d$/', $code ) ) {
			as_schedule_single_action( time() + 600, $hook, $args, 'peppolkit' );
		}
	}

	/** Orders and refunds waiting for an invoice. */
	private static function pending_ids() {
		return wc_get_orders(
			array(
				'type'       => array( 'shop_order', 'shop_order_refund' ),
				'limit'      => 250,
				'return'     => 'ids',
				'status'     => array_keys( wc_get_order_statuses() ),
				'meta_key'     => self::META_PENDING, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'EXISTS',
			)
		);
	}

	public static function pending_count() {
		$count = get_transient( 'peppolkit_pending_count' );
		if ( false === $count ) {
			$count = count( self::pending_ids() );
			set_transient( 'peppolkit_pending_count', $count, 5 * MINUTE_IN_SECONDS );
		}
		return (int) $count;
	}

	/** Queues every pending order and refund again; returns how many. */
	public static function requeue_pending() {
		$n = 0;
		foreach ( self::pending_ids() as $id ) {
			$o = wc_get_order( $id );
			if ( ! $o ) {
				continue;
			}
			$o->delete_meta_data( self::META_PENDING );
			$o->save();
			if ( $o instanceof WC_Order_Refund ) {
				as_enqueue_async_action( 'peppolkit_send_refund', array( (int) $o->get_parent_id(), (int) $id ), 'peppolkit' );
			} else {
				as_enqueue_async_action( 'peppolkit_send_order', array( (int) $id ), 'peppolkit' );
			}
			++$n;
		}
		delete_transient( 'peppolkit_pending_count' );
		return $n;
	}

	/** Queues paid orders of the last $days days that have no invoice yet. */
	public static function backfill( $days, $max ) {
		$ids = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_map(
					function ( $s ) {
						return 'wc-' . $s;
					},
					PeppolKit_Compat::paid_statuses()
				),
				'date_created' => '>' . ( time() - $days * DAY_IN_SECONDS ),
				'limit'        => $max,
				'return'       => 'ids',
				'meta_key'     => self::META_INVOICE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'NOT EXISTS',
			)
		);
		$n   = 0;
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->update_meta_data( self::META_BACKFILL, 1 );
				$order->save();
			}
			if ( ! as_has_scheduled_action( 'peppolkit_send_order', array( (int) $id ), 'peppolkit' ) ) {
				as_enqueue_async_action( 'peppolkit_send_order', array( (int) $id ), 'peppolkit' );
				++$n;
			}
		}
		return $n;
	}

	public static function peppol_label( $status ) {
		$labels = array(
			'pending'       => _x( 'Waiting to send', 'Peppol status', 'peppolkit' ),
			'sent'          => _x( 'Sent', 'Peppol status', 'peppolkit' ),
			'delivered'     => _x( 'Delivered', 'Peppol status', 'peppolkit' ),
			'failed'        => _x( 'Failed', 'Peppol status', 'peppolkit' ),
			'not_on_peppol' => _x( 'Customer not on Peppol (e-mailed)', 'Peppol status', 'peppolkit' ),
			'skipped'       => _x( 'Not needed (consumer)', 'Peppol status', 'peppolkit' ),
		);
		if ( ! $status ) {
			return '–';
		}
		return $labels[ $status ] ?? (string) $status;
	}

	public static function email_label( $doc ) {
		if ( ! empty( $doc['emailError'] ) ) {
			return _x( 'Failed', 'E-mail status', 'peppolkit' );
		}
		return empty( $doc['emailedAt'] ) ? _x( 'Not sent', 'E-mail status', 'peppolkit' ) : _x( 'Sent', 'E-mail status', 'peppolkit' );
	}

	private static function format_time( $iso ) {
		$ts = strtotime( (string) $iso );
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : (string) $iso;
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		$docs  = self::documents( $order );
		if ( ! $docs ) {
			if ( $order->get_meta( self::META_PENDING ) ) {
				echo '<p>' . esc_html__( 'Waiting for an invoice: invoice limit reached or company details missing.', 'peppolkit' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'No invoice yet. It is created when the order is paid.', 'peppolkit' ) . '</p>';
			}
			return;
		}
		echo '<ul>';
		foreach ( $docs as $d ) {
			$label = 'credit_note' === $d['type'] ? __( 'Credit note', 'peppolkit' ) : __( 'Invoice', 'peppolkit' );
			printf(
				'<li><strong>%s %s</strong><br><a href="%s" target="_blank" rel="noopener">PDF</a> · <a href="%s">UBL</a>%s',
				esc_html( $label ),
				esc_html( $d['number'] ),
				esc_url( $d['pdfUrl'] ),
				esc_url( $d['ublUrl'] ),
				! empty( $d['peppolStatus'] ) ? ' · Peppol: ' . esc_html( self::peppol_label( $d['peppolStatus'] ) ) : ''
			);
			if ( ! empty( $d['emailError'] ) ) {
				/* translators: %s: error message */
				echo '<br><span style="color:#d63638">' . esc_html( sprintf( __( 'E-mail failed: %s', 'peppolkit' ), $d['emailError'] ) ) . '</span>';
			} elseif ( ! empty( $d['emailedAt'] ) ) {
				/* translators: 1: e-mail address, 2: date and time */
				echo '<br>' . esc_html( sprintf( __( 'E-mailed to %1$s on %2$s', 'peppolkit' ), $d['emailTo'] ?? '', self::format_time( $d['emailedAt'] ) ) );
			}
			$hidden = array( 'order_id' => $order->get_id(), 'number' => $d['number'] );
			echo '<br>';
			$actions = array( 'peppolkit_resend_email' => __( 'Resend e-mail', 'peppolkit' ) );
			// Only business customers with a Peppol address get a Peppol status; consumers never go over Peppol.
			if ( in_array( $d['peppolStatus'] ?? '', array( 'pending', 'failed' ), true ) ) {
				$actions['peppolkit_send_peppol'] = __( 'Send via Peppol / retry', 'peppolkit' );
			}
			foreach ( $actions as $action => $btn ) {
				// The meta box sits inside the order form, so use links with a nonce instead of nested forms.
				$url = wp_nonce_url( add_query_arg( array_merge( array( 'action' => $action ), $hidden ), admin_url( 'admin-post.php' ) ), $action . '_' . $order->get_id() );
				printf( '<a class="button button-small" style="margin:4px 4px 0 0" href="%s">%s</a>', esc_url( $url ), esc_html( $btn ) );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/** Shared guard for the order actions; returns [order, invoice number]. */
	private static function order_action( $action ) {
		$order_id = absint( $_GET['order_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- checked below.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'peppolkit' ) );
		}
		check_admin_referer( $action . '_' . $order_id );
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'peppolkit' ) );
		}
		$number = sanitize_text_field( wp_unslash( $_GET['number'] ?? '' ) );
		return array( $order, $number );
	}

	private static function order_back( $order, $type, $message ) {
		$order->add_order_note( 'PeppolKit: ' . $message );
		delete_transient( 'peppolkit_docs_' . $order->get_id() );
		PeppolKit_Admin::flash( $type, $message );
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	public static function handle_resend_email() {
		list( $order, $number ) = self::order_action( 'peppolkit_resend_email' );
		$res                    = PeppolKit_Api::request( 'POST', '/invoices/' . rawurlencode( $number ) . '/email' );
		if ( is_wp_error( $res ) || empty( $res['ok'] ) ) {
			$err = is_wp_error( $res ) ? $res->get_error_message() : (string) ( $res['error'] ?? '' );
			/* translators: 1: invoice number, 2: error message */
			self::order_back( $order, 'error', sprintf( __( 'e-mail for %1$s not sent – %2$s', 'peppolkit' ), $number, $err ) );
		}
		/* translators: %s: invoice number */
		self::order_back( $order, 'success', sprintf( __( 'invoice %s e-mailed to the customer again.', 'peppolkit' ), $number ) );
	}

	public static function handle_send_peppol() {
		list( $order, $number ) = self::order_action( 'peppolkit_send_peppol' );
		$res                    = PeppolKit_Api::request( 'POST', '/invoices/' . rawurlencode( $number ) . '/peppol' );
		if ( is_wp_error( $res ) || empty( $res['ok'] ) ) {
			$err = is_wp_error( $res ) ? $res->get_error_message() : (string) ( $res['error'] ?? '' );
			/* translators: 1: invoice number, 2: error message */
			self::order_back( $order, 'error', sprintf( __( 'Peppol send of %1$s failed – %2$s', 'peppolkit' ), $number, $err ) );
		}
		$stored = $order->get_meta( self::META_INVOICE );
		if ( ! empty( $res['invoice'] ) && is_array( $stored ) && ( $stored['number'] ?? '' ) === $number ) {
			$order->update_meta_data( self::META_INVOICE, $res['invoice'] );
			$order->save();
		}
		/* translators: 1: invoice number, 2: Peppol status */
		self::order_back( $order, 'success', sprintf( __( 'invoice %1$s sent via Peppol (status: %2$s).', 'peppolkit' ), $number, self::peppol_label( $res['status'] ?? '' ) ) );
	}

	/** Thank-you page: invoice link, or a note that it follows shortly. */
	public static function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! PeppolKit_Api::connected() || ! PeppolKit_Compat::is_paid( $order ) ) {
			return;
		}
		if ( $order->get_meta( self::META_INVOICE ) ) {
			self::customer_links( $order );
			self::$shown = true;
			return;
		}
		echo '<p class="peppolkit-invoice-pending">' . esc_html(
			is_user_logged_in()
				? __( 'Your invoice is being prepared. It will be e-mailed to you and be available in My Account shortly.', 'peppolkit' )
				: __( 'Your invoice is being prepared and will be e-mailed to you shortly.', 'peppolkit' )
		) . '</p>';
	}

	/** Invoice link in the customer's processing / completed e-mails (and a custom paid status's e-mail). */
	public static function email_links( $order, $sent_to_admin, $plain_text, $email = null ) {
		if ( $sent_to_admin || ! $email || 'order' !== PeppolKit_Mail::group( $email ) ) {
			return;
		}
		$docs = array_filter(
			self::documents( $order ),
			function ( $d ) {
				return 'invoice' === ( $d['type'] ?? '' );
			}
		);
		foreach ( $docs as $d ) {
			/* translators: %s: invoice number */
			$text = sprintf( __( 'Download invoice %s (PDF)', 'peppolkit' ), $d['number'] );
			if ( $plain_text ) {
				echo "\n" . esc_html( $text ) . ': ' . esc_url( $d['pdfUrl'] ) . "\n";
			} else {
				printf( '<p><a href="%s">%s</a></p>', esc_url( $d['pdfUrl'] ), esc_html( $text ) );
			}
		}
	}

	/** Invoice download on the customer's order page in My Account. */
	public static function customer_links( $order ) {
		if ( self::$shown ) {
			return;
		}
		$docs = self::documents( $order );
		if ( ! $docs ) {
			return;
		}
		echo '<section class="peppolkit-invoices"><h2>' . esc_html__( 'Invoices', 'peppolkit' ) . '</h2><ul>';
		foreach ( $docs as $d ) {
			$label = 'credit_note' === $d['type'] ? __( 'Credit note', 'peppolkit' ) : __( 'Invoice', 'peppolkit' );
			printf( '<li><a href="%s" target="_blank" rel="noopener">%s %s (PDF)</a></li>', esc_url( $d['pdfUrl'] ), esc_html( $label ), esc_html( $d['number'] ) );
		}
		echo '</ul></section>';
	}

	/** Stored documents; links are signed for 30 days, so refresh them from the API when older. */
	private static function documents( $order ) {
		$invoice = $order->get_meta( self::META_INVOICE );
		if ( ! $invoice ) {
			return array();
		}
		$cache_key = 'peppolkit_docs_' . $order->get_id();
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}
		$res  = PeppolKit_Api::request( 'GET', '/invoices?orderId=' . rawurlencode( (string) $order->get_id() ) );
		$docs = is_wp_error( $res ) ? array_merge( array( $invoice ), array_filter( (array) $order->get_meta( self::META_CREDIT ), 'is_array' ) ) : (array) ( $res['invoices'] ?? array() );
		set_transient( $cache_key, $docs, DAY_IN_SECONDS );
		return $docs;
	}
}
