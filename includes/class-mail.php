<?php
defined( 'ABSPATH' ) || exit;

/**
 * The invoice as a PDF attachment to WooCommerce's own customer e-mails, when the merchant chose that in
 * PeppolKit (customerMailVia "shop"; PeppolKit then does not e-mail the customer itself).
 *
 * Timing: WooCommerce sends the "processing" e-mail in the same request as the status change that queues the
 * order for PeppolKit, so the invoice usually does not exist yet. The order is then sent to PeppolKit right
 * away with a short timeout (once per request), the queued job finds the invoice and does nothing. Any
 * failure is logged and the e-mail goes out without the attachment, with the download link as before.
 */
class PeppolKit_Mail {
	/** Cached choice from GET /settings: via ("peppolkit" or "shop"), emailCustomers, known, at. */
	const OPTION = 'peppolkit_mail_via';

	/** Order meta: which documents went out as an attachment, as "<group>:<number>". */
	const META_ATTACHED = '_peppolkit_attached';

	/** Permissions of the files we write (passed on, so WP_Filesystem_Direct needs no FS_CHMOD_FILE). */
	const FILE_MODE = 0644;

	/** Folder below the uploads folder for the PDFs while an e-mail is sent. */
	const TMP_DIR = 'peppolkit-tmp';

	/** Refresh the cached choice after this many seconds. */
	const MAX_AGE = 6 * HOUR_IN_SECONDS;

	/** Seconds for sending the order while the e-mail is built, and for the whole attachment. */
	const SEND_TIMEOUT = 8;
	const BUDGET       = 12;

	/** E-mail id => group. The automatic order e-mails share one group, so the invoice comes along once. */
	const EMAILS = array(
		'customer_processing_order'         => 'order',
		'customer_completed_order'          => 'order',
		'customer_invoice'                  => '',
		'customer_refunded_order'           => 'refund',
		// The same refund e-mail, under this id when part of the order is refunded.
		'customer_partially_refunded_order' => 'refund',
	);

	/** Order id => microtime by which this request stops waiting for PeppolKit for that order's e-mails. */
	private static $deadlines = array();

	/** Orders already sent to PeppolKit in this request (successfully or not). */
	private static $tried = array();

	/** Files attached in this request: list of [path, e-mail id, order id, key]. */
	private static $files = array();

	public static function init() {
		// Before the invoice link (priority 20), so a freshly made invoice also shows its link.
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'before_links' ), 5, 4 );
		add_filter( 'woocommerce_email_attachments', array( __CLASS__, 'attachments' ), 10, 4 );
		add_action( 'woocommerce_email_sent', array( __CLASS__, 'email_sent' ), 10, 3 );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'mail_done' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'mail_done' ) );
		add_action( 'peppolkit_refresh_mail_via', array( __CLASS__, 'refresh' ) );
		add_action( 'peppolkit_cleanup_tmp', array( __CLASS__, 'cleanup' ) );
		add_action( 'admin_init', array( __CLASS__, 'refresh_when_stale' ) );
	}

	/* ------------------------------------------------------------------ The merchant's choice */

	/**
	 * Keeps the choice from a GET /settings response (settings page, overview, refresh).
	 *
	 * @param array|WP_Error $remote Response of GET /settings.
	 */
	public static function remember( $remote ) {
		if ( is_wp_error( $remote ) || ! is_array( $remote ) || ! $remote ) {
			return;
		}
		update_option(
			self::OPTION,
			array(
				'via'            => 'shop' === ( $remote['customerMailVia'] ?? '' ) ? 'shop' : 'peppolkit',
				'emailCustomers' => isset( $remote['emailCustomers'] ) ? (bool) $remote['emailCustomers'] : true,
				// False while PeppolKit does not offer the choice yet: the settings page then says nothing about it.
				'known'          => array_key_exists( 'customerMailVia', $remote ),
				'at'             => time(),
			),
			false
		);
	}

	/** The cached choice, with defaults. */
	public static function state() {
		$o = get_option( self::OPTION, array() );
		$o = is_array( $o ) ? $o : array();
		return array(
			'via'            => 'shop' === ( $o['via'] ?? '' ) ? 'shop' : 'peppolkit',
			'emailCustomers' => isset( $o['emailCustomers'] ) ? (bool) $o['emailCustomers'] : true,
			'known'          => ! empty( $o['known'] ),
			'at'             => (int) ( $o['at'] ?? 0 ),
		);
	}

	private static function stale() {
		return time() - self::state()['at'] > self::MAX_AGE;
	}

	/** Action Scheduler job: GET /settings and keep the choice. */
	public static function refresh() {
		if ( PeppolKit_Api::connected() ) {
			self::remember( PeppolKit_Api::request( 'GET', '/settings', null, true, 10 ) );
		}
	}

	/** In the admin, refresh in the background every few hours. */
	public static function refresh_when_stale() {
		if ( ! PeppolKit_Api::connected() || ! self::stale() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'peppolkit_refresh_mail_via', array(), 'peppolkit' ) ) {
			as_enqueue_async_action( 'peppolkit_refresh_mail_via', array(), 'peppolkit' );
		}
	}

	/** True when the shop's own e-mails carry the invoice. A stale cache is refreshed first, briefly. */
	public static function attach_enabled() {
		if ( ! PeppolKit_Api::connected() ) {
			return false;
		}
		if ( self::stale() ) {
			$remote = PeppolKit_Api::request( 'GET', '/settings', null, true, 3 );
			if ( is_wp_error( $remote ) ) {
				// Try again later, not on every e-mail of this request.
				$o       = self::state();
				$o['at'] = time() - self::MAX_AGE + 15 * MINUTE_IN_SECONDS;
				update_option( self::OPTION, $o, false );
			} else {
				self::remember( $remote );
			}
		}
		$s = self::state();
		return 'shop' === $s['via'] && $s['emailCustomers'];
	}

	/* ------------------------------------------------------------------ Building the e-mail */

	/** Prefix of the e-mails of "Custom Order Status Manager for WooCommerce" (Bright Plugins): bvos_custom_<status>. */
	const CUSTOM_STATUS_EMAIL = 'bvos_custom_';

	/**
	 * Group of an e-mail that carries a PeppolKit document ("order", "" or "refund", see EMAILS), or null.
	 * A custom status plugin's customer e-mail for a status the merchant ticked as paid counts as an order e-mail.
	 *
	 * @param object|string $email WC_Email or its id.
	 */
	public static function group( $email ) {
		$id = is_object( $email ) ? ( isset( $email->id ) ? (string) $email->id : '' ) : (string) $email;
		if ( isset( self::EMAILS[ $id ] ) ) {
			return self::EMAILS[ $id ];
		}
		if ( 0 === strpos( $id, self::CUSTOM_STATUS_EMAIL ) && in_array( substr( $id, strlen( self::CUSTOM_STATUS_EMAIL ) ), PeppolKit_Compat::paid_statuses(), true ) ) {
			// Only when it goes to the customer (the plugin can also send these to the shop).
			return is_object( $email ) && method_exists( $email, 'is_customer_email' ) && $email->is_customer_email() ? 'order' : null;
		}
		return null;
	}

	/** Makes the invoice before the e-mail prints its link. */
	public static function before_links( $order, $sent_to_admin, $plain_text, $email = null ) {
		try {
			$group = self::group( $email );
			if ( $sent_to_admin || null === $group || 'refund' === $group || ! $order instanceof WC_Order || ! self::attach_enabled() ) {
				return;
			}
			self::ensure_invoice( $order, self::deadline( $order ) );
		} catch ( \Throwable $e ) {
			self::log( $order, $e->getMessage() );
		}
	}

	/**
	 * Filter woocommerce_email_attachments. Never throws: on any error the e-mail goes without the PDF.
	 *
	 * @param array  $attachments Paths.
	 * @param string $email_id    WooCommerce e-mail id.
	 * @param mixed  $object      Usually the WC_Order.
	 * @param object $email       WC_Email.
	 */
	public static function attachments( $attachments, $email_id = '', $object = null, $email = null ) {
		$attachments = is_array( $attachments ) ? $attachments : array();
		try {
			$group = self::group( is_object( $email ) ? $email : (string) $email_id );
			if ( null === $group || ! $object instanceof WC_Order || ! $object->get_id() || ! self::attach_enabled() ) {
				return $attachments;
			}
			$deadline = self::deadline( $object );
			$docs     = 'refund' === $group ? self::credit_notes( $object, $email, $deadline ) : self::invoice( $object, $group, $deadline );
			foreach ( $docs as $doc ) {
				// The invoice mail the merchant sends from the order on purpose takes the PDF even after PeppolKit mailed it.
				$path = self::file( $object, $doc, $deadline, '' === $group ? 'again' : '1' );
				if ( $path && ! in_array( $path, $attachments, true ) ) {
					$attachments[]  = $path;
					self::$files[] = array( $path, $email_id, (int) $object->get_id(), $doc['key'] );
				}
			}
		} catch ( \Throwable $e ) {
			self::log( $object, $e->getMessage() );
		}
		return $attachments;
	}

	/** Sends the paid order to PeppolKit now when it has no invoice yet; the invoice or null. */
	private static function ensure_invoice( $order, $deadline ) {
		$invoice = $order->get_meta( PeppolKit_Orders::META_INVOICE );
		if ( is_array( $invoice ) && ! empty( $invoice['number'] ) ) {
			return $invoice;
		}
		$id = (int) $order->get_id();
		// Unpaid orders get no invoice (paid = the statuses ticked in the settings); waiting orders (plan limit,
		// company details) would fail again.
		if ( isset( self::$tried[ $id ] ) || ! PeppolKit_Compat::is_paid( $order ) || $order->get_meta( PeppolKit_Orders::META_PENDING ) ) {
			return null;
		}
		self::$tried[ $id ] = true;
		$res                = PeppolKit_Orders::send_order_now( $order, self::timeout( $deadline, self::SEND_TIMEOUT ) );
		if ( is_wp_error( $res ) ) {
			self::log( $order, $res->get_error_message() );
			return null;
		}
		return $res;
	}

	/** The invoice to attach to an order e-mail, unless it went with this e-mail's group before. */
	private static function invoice( $order, $group, $deadline ) {
		$invoice = self::ensure_invoice( $order, $deadline );
		if ( ! $invoice ) {
			return array();
		}
		$key = $group ? $group . ':' . $invoice['number'] : '';
		if ( $key && in_array( $key, self::attached( $order ), true ) ) {
			return array();
		}
		return array(
			array(
				'type'   => 'invoice',
				'number' => (string) $invoice['number'],
				'key'    => $key,
			),
		);
	}

	/** The credit note of the refund this e-mail is about, made now when it does not exist yet. */
	private static function credit_notes( $order, $email, $deadline ) {
		$refund = is_object( $email ) && isset( $email->refund ) && $email->refund instanceof WC_Order_Refund ? $email->refund : null;
		if ( ! $refund ) {
			$refunds = $order->get_refunds();
			$refund  = $refunds ? $refunds[0] : null;
		}
		if ( ! $refund || ! $order->get_meta( PeppolKit_Orders::META_INVOICE ) ) {
			return array();
		}
		$number = (string) $refund->get_meta( PeppolKit_Orders::META_REFUND );
		$key    = 'refund:' . (int) $refund->get_id();
		if ( '' === $number && ! isset( self::$tried[ $key ] ) && ! $refund->get_meta( PeppolKit_Orders::META_PENDING ) ) {
			self::$tried[ $key ] = true;
			$res                 = PeppolKit_Orders::send_refund_now( $order, $refund, self::timeout( $deadline, self::SEND_TIMEOUT ) );
			if ( is_wp_error( $res ) ) {
				self::log( $order, $res->get_error_message() );
				return array();
			}
			$number = $res;
		}
		if ( '' === $number || in_array( 'refund:' . $number, self::attached( $order ), true ) ) {
			return array();
		}
		return array(
			array(
				'type'   => 'credit_note',
				'number' => $number,
				'key'    => 'refund:' . $number,
			),
		);
	}

	/** One time budget per order and request, shared by making the invoice and fetching the PDF. */
	private static function deadline( $order ) {
		$id = (int) $order->get_id();
		if ( ! isset( self::$deadlines[ $id ] ) ) {
			self::$deadlines[ $id ] = microtime( true ) + self::BUDGET;
		}
		return self::$deadlines[ $id ];
	}

	/** Seconds left before the deadline, between 2 and $max. */
	private static function timeout( $deadline, $max ) {
		return (int) max( 2, min( $max, ceil( $deadline - microtime( true ) ) ) );
	}

	private static function attached( $order ) {
		$list = $order->get_meta( self::META_ATTACHED );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	/* ------------------------------------------------------------------ The temporary file */

	/** Fetches the PDF and writes it as "<Factuur>-<number>.pdf" in its own folder; the path or ''. */
	private static function file( $order, $doc, $deadline, $mail = '1' ) {
		// ?mail=1 tells PeppolKit this mail carries the PDF, so it does not mail the customer as well; it answers 409
		// when it already did (the mail then goes without the PDF). ?mail=again: a deliberate resend, never refused.
		$pdf = PeppolKit_Api::pdf( '/invoices/' . rawurlencode( $doc['number'] ) . '/pdf?mail=' . $mail, self::timeout( $deadline, 8 ) );
		if ( is_wp_error( $pdf ) ) {
			self::log( $order, $doc['number'] . ': ' . $pdf->get_error_message() );
			return '';
		}
		$base = self::tmp_base();
		$fs   = self::fs();
		if ( ! $base || ! $fs ) {
			self::log( $order, 'The uploads folder is not writable.' );
			return '';
		}
		// A folder of its own per file, so the file keeps its plain name and nobody can guess the path.
		$dir = $base . '/' . strtolower( wp_generate_password( 24, false, false ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			self::log( $order, 'Could not create ' . $dir );
			return '';
		}
		$fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", self::FILE_MODE );
		$path = $dir . '/' . self::file_name( $order, $doc );
		if ( ! $fs->put_contents( $path, $pdf, self::FILE_MODE ) ) {
			self::log( $order, 'Could not write ' . $path );
			$fs->rmdir( $dir, true );
			return '';
		}
		self::schedule_cleanup();
		return $path;
	}

	/** "Factuur-2026-00012.pdf", in the language of the order. */
	public static function file_name( $order, $doc ) {
		$words = array(
			'nl' => array( 'Factuur', 'Creditnota' ),
			'fr' => array( 'Facture', 'Note-de-credit' ),
			'de' => array( 'Rechnung', 'Rechnungskorrektur' ),
			'en' => array( 'Invoice', 'Credit-note' ),
		);
		$word = $words[ self::language( $order ) ][ 'credit_note' === $doc['type'] ? 1 : 0 ];
		$name = sanitize_file_name( $word . '-' . preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $doc['number'] ) . '.pdf' );
		return $name ? $name : 'invoice.pdf';
	}

	/**
	 * The language the customer shopped in, as WPML or Polylang stored it with the order ("nl", "fr", ...), or ''.
	 * Sent along as customer_locale; PeppolKit uses it for an "auto" invoice in Belgium, Luxembourg and Switzerland.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function shop_language( $order ) {
		$lang = (string) $order->get_meta( 'wpml_language' );
		if ( '' === $lang && function_exists( 'pll_get_post_language' ) ) {
			// Polylang for WooCommerce links orders to a language; Polylang alone does not.
			$lang = (string) pll_get_post_language( $order->get_id() );
		}
		return strtolower( substr( $lang, 0, 2 ) );
	}

	/**
	 * Language of the invoice, so the file name matches what is inside: the invoice language from the settings,
	 * else PeppolKit's automatic rule, as the app does (app/lib/invoice/language.ts): in Belgium, Luxembourg and
	 * Switzerland the language the customer shopped in (WPML / Polylang) when it is Dutch, French or German;
	 * otherwise the customer's country, Belgium by postcode.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function language( $order ) {
		$known = array( 'nl', 'fr', 'de', 'en' );
		$cache = (array) get_option( 'peppolkit_settings_cache', array() );
		$lang  = (string) ( $cache['language'] ?? 'auto' );
		if ( in_array( $lang, $known, true ) ) {
			return $lang;
		}
		$country = strtoupper( (string) $order->get_billing_country() );
		$shopped = self::shop_language( $order );
		if ( in_array( $country, array( 'BE', 'LU', 'CH' ), true ) && in_array( $shopped, array( 'nl', 'fr', 'de' ), true ) ) {
			return $shopped;
		}
		if ( 'NL' === $country ) {
			return 'nl';
		}
		if ( in_array( $country, array( 'FR', 'LU', 'MC' ), true ) ) {
			return 'fr';
		}
		if ( in_array( $country, array( 'DE', 'AT', 'LI' ), true ) ) {
			return 'de';
		}
		if ( 'BE' === $country ) {
			$pc = (int) substr( preg_replace( '/\D/', '', (string) $order->get_billing_postcode() ), 0, 4 );
			return ( $pc >= 1000 && $pc <= 1499 ) || ( $pc >= 4000 && $pc <= 7999 ) ? 'fr' : 'nl';
		}
		return 'en';
	}

	/** Path of wp-content/uploads/peppolkit-tmp, without making it; '' when uploads are not set up. */
	private static function base_path() {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
			return '';
		}
		return untrailingslashit( wp_normalize_path( $up['basedir'] ) ) . '/' . self::TMP_DIR;
	}

	/** wp-content/uploads/peppolkit-tmp, closed to visitors; '' when it cannot be made. */
	private static function tmp_base() {
		$base = self::base_path();
		if ( ! $base || ! wp_mkdir_p( $base ) ) {
			return '';
		}
		$fs = self::fs();
		if ( $fs && ! file_exists( $base . '/.htaccess' ) ) {
			$fs->put_contents( $base . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n", self::FILE_MODE );
			$fs->put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n", self::FILE_MODE );
		}
		return $base;
	}

	/** Direct file access: the files live in the uploads folder, which WordPress itself writes to. */
	private static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	/** Deletes one of our files and its folder. */
	private static function delete( $path ) {
		$base = self::base_path();
		$dir  = dirname( wp_normalize_path( (string) $path ) );
		// Only folders directly inside peppolkit-tmp.
		if ( ! $base || dirname( $dir ) !== $base || basename( $dir ) === self::TMP_DIR ) {
			return;
		}
		self::fs()->rmdir( $dir, true );
	}

	/** After WooCommerce sent the e-mail: remember which documents went along. */
	public static function email_sent( $sent, $email_id, $email = null ) {
		foreach ( self::$files as $i => $f ) {
			if ( $f[1] !== (string) $email_id ) {
				continue;
			}
			if ( $sent && $f[3] ) {
				// The e-mail's own order object, so a second e-mail in this request sees the mark too.
				$order = is_object( $email ) && isset( $email->object ) && $email->object instanceof WC_Order && (int) $email->object->get_id() === $f[2] ? $email->object : wc_get_order( $f[2] );
				if ( $order ) {
					$done   = self::attached( $order );
					$done[] = $f[3];
					$order->update_meta_data( self::META_ATTACHED, array_values( array_unique( $done ) ) );
					$order->save();
				}
			}
			unset( self::$files[ $i ] );
		}
	}

	/**
	 * After wp_mail: delete our files that went with it (sent or failed).
	 *
	 * @param array|WP_Error $data Mail data, or the error with the mail data.
	 */
	public static function mail_done( $data ) {
		$data = is_wp_error( $data ) ? $data->get_error_data() : $data;
		$list = is_array( $data ) ? (array) ( $data['attachments'] ?? array() ) : array();
		$base = $list ? self::base_path() : '';
		foreach ( $list as $path ) {
			if ( $base && is_string( $path ) && 0 === strpos( wp_normalize_path( $path ), $base . '/' ) ) {
				self::delete( $path );
			}
		}
	}

	private static function schedule_cleanup() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'peppolkit_cleanup_tmp', array(), 'peppolkit' ) ) {
			as_schedule_single_action( time() + self::MAX_AGE, 'peppolkit_cleanup_tmp', array(), 'peppolkit' );
		}
	}

	/** Removes folders older than a few hours (e-mails that a mail plugin queued have gone by then). */
	public static function cleanup() {
		$base = self::base_path();
		if ( ! $base || ! is_dir( $base ) ) {
			return;
		}
		$left = false;
		$dirs = glob( $base . '/*', GLOB_ONLYDIR );
		foreach ( $dirs ? $dirs : array() as $dir ) {
			if ( filemtime( $dir ) < time() - self::MAX_AGE ) {
				self::fs()->rmdir( $dir, true );
			} else {
				$left = true;
			}
		}
		if ( $left ) {
			self::schedule_cleanup();
		}
	}

	/** Removes the whole temporary folder (uninstall). */
	public static function remove_all() {
		$base = self::base_path();
		if ( $base && is_dir( $base ) ) {
			self::fs()->rmdir( $base, true );
		}
	}

	/** WooCommerce log (source peppolkit) and an order note; the e-mail goes without the PDF. */
	private static function log( $order, $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( 'Invoice not attached to the e-mail: ' . $message, array( 'source' => 'peppolkit' ) );
		}
		if ( $order instanceof WC_Order && $order->get_id() ) {
			/* translators: %s: error message */
			$order->add_order_note( sprintf( __( 'PeppolKit: PDF not attached to the e-mail – %s', 'peppolkit' ), $message ) );
		}
	}
}
