<?php
defined( 'ABSPATH' ) || exit;

/**
 * Working together with other WooCommerce plugins: VAT number plugins (their number, their field, their VAT
 * exemption), order statuses that mean "paid" (custom-status plugins) and other PDF invoice plugins.
 *
 * Meta keys and settings below were read in each plugin's own source (versions in readme.txt, "Works with").
 */
class PeppolKit_Compat {
	/** Local settings of this shop (never sent to PeppolKit): paid_statuses, own_vat_field ("auto" or "show"). */
	const OPTION = 'peppolkit_compat';

	/** User meta: the invoice plugins whose notice this user dismissed. */
	const DISMISSED = 'peppolkit_dismissed_pdf';

	/** Order meta: where the VAT number on the invoice came from (plugin key). */
	const META_VAT_SOURCE = '_peppolkit_vat_source';

	/** Statuses that can never mean "paid": not offered in the settings. */
	const NEVER_PAID = array( 'pending', 'failed', 'cancelled', 'refunded', 'checkout-draft' );

	public static function init() {
		add_action( 'admin_post_peppolkit_compat', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_peppolkit_dismiss_pdf', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/* ------------------------------------------------------------------ Settings */

	private static function settings() {
		$o = get_option( self::OPTION, array() );
		return is_array( $o ) ? $o : array();
	}

	/** Order statuses (without "wc-") that make PeppolKit create the invoice. Default processing and completed. */
	public static function paid_statuses() {
		$o    = self::settings();
		$list = isset( $o['paid_statuses'] ) && is_array( $o['paid_statuses'] ) ? $o['paid_statuses'] : array( 'processing', 'completed' );
		$list = array_values( array_diff( array_map( 'sanitize_key', $list ), self::NEVER_PAID ) );
		return $list ? $list : array( 'processing', 'completed' );
	}

	/** True when the order is in one of the statuses the merchant ticked as paid. */
	public static function is_paid( $order ) {
		return $order instanceof WC_Order && in_array( $order->get_status(), self::paid_statuses(), true );
	}

	/** Statuses offered in the settings: every registered one (custom-status plugins included), except unpaid ones. */
	public static function status_choices() {
		$out = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$slug = 0 === strpos( $key, 'wc-' ) ? substr( $key, 3 ) : $key;
			if ( ! in_array( $slug, self::NEVER_PAID, true ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	public static function handle_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'peppolkit' ) );
		}
		check_admin_referer( 'peppolkit_compat' );
		$choices = self::status_choices();
		$posted  = array_map( 'sanitize_key', (array) wp_unslash( $_POST['paid_statuses'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key on each item.
		$paid    = array_values( array_intersect( $posted, array_keys( $choices ) ) );
		$o       = self::settings();
		if ( $paid ) {
			$o['paid_statuses'] = $paid;
		}
		$o['own_vat_field'] = empty( $_POST['own_vat_field'] ) ? 'auto' : 'show';
		update_option( self::OPTION, $o, false );
		$args = array( 'pk_ok' => $paid ? 'compat' : 'compat_none' );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=peppolkit-settings' ) ) . '#peppolkit-plugins' );
		exit;
	}

	/* ------------------------------------------------------------------ VAT number plugins */

	/** True when a plugin folder is active on this site or network-wide (paid plugins whose code we cannot read). */
	private static function folder_active( $folder ) {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $file ) {
			if ( 0 === strpos( (string) $file, $folder . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Known VAT number plugins. Per plugin: name, active (callable), keys (order meta with the number, or a
	 * callable), classic / block (it adds its own VAT field to that checkout), exempts (it makes the order
	 * VAT-exempt itself: PeppolKit then leaves the exemption alone).
	 */
	private static function vat_plugins() {
		return array(
			// Official WooCommerce extension (paid). woocommerce.com/document/eu-vat-number-developer-snippets:
			// "_billing_vat_number", read with wc_eu_vat_get_vat_from_order() which also knows the legacy "_vat_number".
			'eu_vat_number' => array(
				'name'    => 'WooCommerce EU VAT Number',
				'active'  => function () {
					return defined( 'WC_EU_VAT_FILE' ) || class_exists( 'WC_EU_VAT_Number_Init' ) || function_exists( 'wc_eu_vat_get_vat_from_order' ) || self::folder_active( 'woocommerce-eu-vat-number' );
				},
				'keys'    => function ( $order ) {
					if ( function_exists( 'wc_eu_vat_get_vat_from_order' ) ) {
						return (string) wc_eu_vat_get_vat_from_order( $order );
					}
					$v = (string) $order->get_meta( '_billing_vat_number' );
					return '' !== $v ? $v : (string) $order->get_meta( '_vat_number' );
				},
				'classic' => true,
				'block'   => true,
				'exempts' => true,
			),
			// Germanized Pro (paid): "_billing_vat_id" when its VAT ID check (option woocommerce_gzdp_enable_vat_check) is on.
			'germanized_pro' => array(
				'name'    => 'Germanized Pro',
				'active'  => function () {
					return self::folder_active( 'woocommerce-germanized-pro' );
				},
				'field'   => function () {
					return 'yes' === get_option( 'woocommerce_gzdp_enable_vat_check' );
				},
				'keys'    => array( '_billing_vat_id', '_shipping_vat_id' ),
				'classic' => true,
				'block'   => true,
				'exempts' => true,
			),
			// Aelia EU VAT Assistant: src/plugin-main.php save_eu_vat_data() stores the full number in "vat_number".
			// Classic checkout only; its field can be set to hidden (settings key eu_vat_number_field_required).
			'aelia' => array(
				'name'    => 'EU VAT Assistant (Aelia)',
				'active'  => function () {
					return isset( $GLOBALS['wc-aelia-eu-vat-assistant'] ) || class_exists( 'Aelia\\WC\\EU_VAT_Assistant\\WC_Aelia_EU_VAT_Assistant' );
				},
				'field'   => function () {
					$s = get_option( 'wc_aelia_eu_vat_assistant', array() );
					return 'hidden' !== ( is_array( $s ) ? ( $s['eu_vat_number_field_required'] ?? '' ) : '' );
				},
				'keys'    => array( 'vat_number' ),
				'classic' => true,
				'block'   => false,
				'exempts' => true,
			),
			// WPFactory "EU/UK VAT Validation Manager": '_' . wpfactory_wc_eu_vat_get_field_id() = "_billing_eu_vat_number"
			// (includes/admin/class-wpfactory-wc-eu-vat-meta-boxes.php, blocks/class-wpfactory-wc-eu-vat-checkout-block.php).
			'wpfactory' => array(
				'name'    => 'EU/UK VAT Validation Manager (WPFactory)',
				'active'  => function () {
					return defined( 'WPFACTORY_WC_EU_VAT_VERSION' ) || defined( 'ALG_WC_EU_VAT_FILE' ) || function_exists( 'wpfactory_wc_eu_vat_get_field_id' );
				},
				'keys'    => function ( $order ) {
					$key = function_exists( 'wpfactory_wc_eu_vat_get_field_id' ) ? '_' . wpfactory_wc_eu_vat_get_field_id() : '_billing_eu_vat_number';
					$v   = (string) $order->get_meta( $key );
					return '' !== $v ? $v : (string) $order->get_meta( '_billing_eu_vat_number' );
				},
				'classic' => true,
				'block'   => true,
				'exempts' => true,
			),
			// Simba "EU/UK VAT Compliance": the order meta "VAT Number" (bootstrap.php, record-order-details.php).
			// Only the Premium version asks for a VAT number; the free version has no field.
			'simba' => array(
				'name'    => 'EU/UK VAT Compliance (Simba)',
				'active'  => function () {
					return class_exists( 'WC_EU_VAT_Compliance' );
				},
				'field'   => function () {
					return class_exists( 'WC_EU_VAT_Compliance_Premium' );
				},
				'keys'    => array( 'VAT Number' ),
				'classic' => true,
				'block'   => true,
				'exempts' => true,
			),
			// PDF Invoices & Packing Slips (WP Overnight) 6.x can ask for a VAT number itself (off by default);
			// includes/CheckoutField.php: ORDER_META_PREFIX . 'vat_number'. Read only, it does not remove VAT.
			'wpo_field' => array(
				'name'    => 'PDF Invoices & Packing Slips',
				'active'  => function () {
					return false;
				},
				'keys'    => array( '_wpo_ips_checkout_field_vat_number' ),
				'classic' => false,
				'block'   => false,
				'exempts' => false,
			),
		);
	}

	/** The active VAT plugins: key => entry, with 'has_field' telling whether its own field is switched on. */
	public static function active_vat_plugins() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$found = array();
		foreach ( self::vat_plugins() as $key => $p ) {
			try {
				if ( call_user_func( $p['active'] ) ) {
					$p['has_field'] = isset( $p['field'] ) ? (bool) call_user_func( $p['field'] ) : true;
					$found[ $key ]  = $p;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		// Some plugins set themselves up on plugins_loaded or init: only remember the answer once WordPress is up.
		if ( did_action( 'init' ) ) {
			$cache = $found;
		}
		return $found;
	}

	/** Display name of a VAT source key. */
	public static function vat_source_name( $key ) {
		if ( 'peppolkit' === $key ) {
			return 'PeppolKit';
		}
		$all = self::vat_plugins();
		return isset( $all[ $key ] ) ? $all[ $key ]['name'] : (string) $key;
	}

	/** The active plugins that put their own VAT field in this checkout ("classic" or "block"). */
	private static function fields_in( $checkout ) {
		return array_filter(
			self::active_vat_plugins(),
			function ( $p ) use ( $checkout ) {
				return $p['has_field'] && ! empty( $p[ $checkout ] );
			}
		);
	}

	/** True when the merchant asked to show PeppolKit's field next to another plugin's. */
	public static function force_own_field() {
		return 'show' === ( self::settings()['own_vat_field'] ?? 'auto' );
	}

	/** Show PeppolKit's own VAT number field in this checkout? Hidden by default when another plugin has one there. */
	public static function show_own_field( $checkout ) {
		// The official EU VAT Number extension's classic field has PeppolKit's own key (billing_vat_number): never replace it.
		if ( 'classic' === $checkout && isset( self::active_vat_plugins()['eu_vat_number'] ) ) {
			return false;
		}
		return self::force_own_field() || ! self::fields_in( $checkout );
	}

	/** May PeppolKit set the VAT exemption at checkout? Not when another plugin does that in this checkout. */
	public static function own_exemption( $checkout ) {
		foreach ( self::active_vat_plugins() as $p ) {
			if ( $p['exempts'] && $p['has_field'] && ! empty( $p[ $checkout ] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Uppercase, no spaces or dots, with the country prefix when the customer typed the number without it. */
	public static function normalise_vat( $vat, $country = '' ) {
		$vat = strtoupper( preg_replace( '/[\s.\-]/', '', (string) $vat ) );
		if ( '' === $vat || preg_match( '/^[A-Z]{2}/', $vat ) ) {
			return $vat;
		}
		$country = strtoupper( (string) $country );
		if ( function_exists( 'WC' ) && WC()->countries && in_array( $country, WC()->countries->get_european_union_countries(), true ) ) {
			return ( 'GR' === $country ? 'EL' : $country ) . $vat;
		}
		return $vat;
	}

	/**
	 * The customer's VAT number for the invoice: PeppolKit's own field first, then the VAT plugins' order meta.
	 *
	 * @param WC_Order $order Order.
	 * @return array [number, source key] or ['', ''].
	 */
	public static function vat_number( $order ) {
		$active = self::active_vat_plugins();
		$own    = (string) $order->get_meta( PeppolKit_Mapper::VAT_META );
		if ( '' !== trim( $own ) ) {
			// The official EU VAT Number extension uses the same meta key as PeppolKit's own field.
			$source = isset( $active['eu_vat_number'] ) && ! self::force_own_field() ? 'eu_vat_number' : 'peppolkit';
			return array( self::normalise_vat( $own, $order->get_billing_country() ), $source );
		}
		// Active plugins first, then the keys of plugins that may have been switched off since the order.
		$all  = self::vat_plugins();
		$keys = array_merge( array_keys( $active ), array_diff( array_keys( $all ), array_keys( $active ) ) );
		foreach ( $keys as $key ) {
			$p = $all[ $key ];
			try {
				$value = '';
				if ( is_callable( $p['keys'] ) ) {
					$value = (string) call_user_func( $p['keys'], $order );
				} else {
					foreach ( $p['keys'] as $meta ) {
						$value = (string) $order->get_meta( $meta );
						if ( '' !== trim( $value ) ) {
							break;
						}
					}
				}
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( '' !== trim( $value ) ) {
				return array( self::normalise_vat( $value, $order->get_billing_country() ), $key );
			}
		}
		return array( '', '' );
	}

	/* ------------------------------------------------------------------ Other PDF invoice plugins */

	/** Active invoice plugins: key => [name, steps]. */
	public static function pdf_plugins() {
		$out = array();
		// WP Overnight, includes/Documents/Invoice.php: settings "Enable" and "Attach to:" under WooCommerce > PDF Invoices > Documents.
		if ( function_exists( 'WPO_WCPDF' ) || class_exists( 'WPO_WCPDF' ) ) {
			$out['wpo'] = array(
				'name'  => class_exists( 'WooCommerce_PDF_IPS_Pro' ) || self::folder_active( 'woocommerce-pdf-ips-pro' ) ? 'PDF Invoices & Packing Slips for WooCommerce (Pro)' : 'PDF Invoices & Packing Slips for WooCommerce',
				'steps' => __( 'Go to WooCommerce > PDF Invoices > Documents > Invoice and untick "Enable" (or untick every e-mail under "Attach to:"). The packing slip can stay on.', 'peppolkit' ),
			);
		}
		// YITH, plugin-options/documents-options.php: "Invoice generation" (ywpi_invoice_generation) automatic or manual.
		if ( defined( 'YITH_YWPI_VERSION' ) ) {
			$out['yith'] = array(
				'name'  => 'YITH WooCommerce PDF Invoice',
				'steps' => __( 'In the YITH PDF Invoice settings (Documents), set "Invoice generation" to "Manual generation" and do not create invoices there by hand.', 'peppolkit' ),
			);
		}
		if ( self::folder_active( 'woocommerce-germanized-pro' ) ) {
			$out['germanized'] = array(
				'name'  => 'Germanized Pro',
				'steps' => __( 'Go to WooCommerce > Germanized > Invoices and turn off automatic invoices, so Germanized neither numbers nor e-mails its own invoices.', 'peppolkit' ),
			);
		}
		// woocommerce.com/document/woocommerce-pdf-invoice-setup-and-customization: per e-mail since 4.12.0.
		if ( self::folder_active( 'woocommerce-pdf-invoice' ) ) {
			$out['wc_pdf'] = array(
				'name'  => 'WooCommerce PDF Invoices',
				'steps' => __( 'Go to WooCommerce > Settings > Emails, open each order e-mail and untick "Attach a PDF Invoice to this email".', 'peppolkit' ),
			);
		}
		return $out;
	}

	/** The general explanation, with the name of the other plugin. */
	public static function pdf_warning( $name ) {
		return sprintf(
			/* translators: %s: name of the other invoice plugin */
			__( '%s also makes invoices. PeppolKit is the one that issues your invoices (its own gapless numbers, the PDF and the Peppol e-invoice), so with both on, your customer gets two different invoices for one order.', 'peppolkit' ),
			$name
		);
	}

	/** Alternative for a merchant who keeps the other plugin's PDF. */
	public static function pdf_alternative() {
		return __( 'Prefer to keep sending that PDF? Then switch off "E-mail the invoice to the customer" under PeppolKit > Settings. PeppolKit still issues the invoice that counts for your books and Peppol, with a different number than the other PDF, so turning off the other plugin\'s invoices is the better choice.', 'peppolkit' );
	}

	/** Admin notice on the PeppolKit pages, the order screens and the plugin list, until dismissed. */
	public static function notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! PeppolKit_Api::connected() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! ( false !== strpos( $screen->id, 'peppolkit' ) || in_array( $screen->id, array( 'plugins', 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders', 'dashboard' ), true ) ) ) {
			return;
		}
		// The settings page says the same in its "Other WooCommerce plugins" section.
		if ( false !== strpos( $screen->id, 'peppolkit-settings' ) ) {
			return;
		}
		$dismissed = (array) get_user_meta( get_current_user_id(), self::DISMISSED, true );
		foreach ( self::pdf_plugins() as $key => $p ) {
			if ( in_array( $key, $dismissed, true ) ) {
				continue;
			}
			$url = wp_nonce_url( add_query_arg( array( 'action' => 'peppolkit_dismiss_pdf', 'plugin' => $key ), admin_url( 'admin-post.php' ) ), 'peppolkit_dismiss_pdf' );
			printf(
				'<div class="notice notice-warning"><p><strong>PeppolKit:</strong> %s</p><p>%s</p><p>%s</p><p><a href="%s">%s</a> · <a href="%s">%s</a></p></div>',
				esc_html( self::pdf_warning( $p['name'] ) ),
				esc_html( $p['steps'] ),
				esc_html( self::pdf_alternative() ),
				esc_url( admin_url( 'admin.php?page=peppolkit-settings#peppolkit-plugins' ) ),
				esc_html__( 'PeppolKit settings', 'peppolkit' ),
				esc_url( $url ),
				esc_html__( 'I have done this, hide this notice', 'peppolkit' )
			);
		}
	}

	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'peppolkit' ) );
		}
		check_admin_referer( 'peppolkit_dismiss_pdf' );
		$key  = sanitize_key( wp_unslash( $_GET['plugin'] ?? '' ) );
		$list = (array) get_user_meta( get_current_user_id(), self::DISMISSED, true );
		if ( isset( self::pdf_plugins()[ $key ] ) && ! in_array( $key, $list, true ) ) {
			$list[] = $key;
			update_user_meta( get_current_user_id(), self::DISMISSED, array_values( array_filter( $list ) ) );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=peppolkit' ) );
		exit;
	}

	/* ------------------------------------------------------------------ Settings page section */

	/** "WooCommerce plugins" block on the settings page: paid statuses, VAT field, other invoice plugins. */
	public static function render_section() {
		echo '<h2 id="peppolkit-plugins">' . esc_html__( 'Other WooCommerce plugins', 'peppolkit' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'peppolkit_compat' );
		echo '<input type="hidden" name="action" value="peppolkit_compat"><table class="form-table">';

		echo '<tr><th>' . esc_html__( 'Order statuses that mean paid', 'peppolkit' ) . '</th><td><fieldset>';
		$paid = self::paid_statuses();
		foreach ( self::status_choices() as $slug => $label ) {
			printf( '<label style="display:block;margin-bottom:4px"><input type="checkbox" name="paid_statuses[]" value="%s" %s> %s</label>', esc_attr( $slug ), checked( in_array( $slug, $paid, true ), true, false ), esc_html( $label ) );
		}
		echo '<p class="description">' . esc_html__( 'The invoice is created as soon as an order reaches one of these statuses, once per order. Statuses from custom order status plugins are listed too.', 'peppolkit' ) . '</p></fieldset></td></tr>';

		$names = wp_list_pluck(
			array_filter(
				self::active_vat_plugins(),
				function ( $p ) {
					return $p['has_field'] && ( $p['classic'] || $p['block'] );
				}
			),
			'name'
		);
		if ( $names ) {
			echo '<tr><th>' . esc_html__( 'VAT number field', 'peppolkit' ) . '</th><td>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: plugin name(s) */
					__( '%s asks your customers for their VAT number. PeppolKit uses that number for the invoice and Peppol, and leaves removing the VAT at checkout to that plugin. PeppolKit\'s own VAT number field is hidden, so customers do not see two fields.', 'peppolkit' ),
					implode( ', ', $names )
				)
			) . '</p>';
			printf( '<label><input type="checkbox" name="own_vat_field" value="1" %s> %s</label>', checked( self::force_own_field(), true, false ), esc_html__( 'Show PeppolKit\'s VAT number field anyway', 'peppolkit' ) );
			echo '<p class="description">' . esc_html__( 'A number in PeppolKit\'s field then goes on the invoice, but only the other plugin removes VAT at checkout.', 'peppolkit' ) . '</p>';
			echo '</td></tr>';
		} elseif ( self::force_own_field() ) {
			echo '<input type="hidden" name="own_vat_field" value="1">';
		}
		echo '</table>';
		submit_button( __( 'Save', 'peppolkit' ), 'secondary' );
		echo '</form>';

		$pdf = self::pdf_plugins();
		foreach ( $pdf as $p ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( self::pdf_warning( $p['name'] ) ) . '</p><p>' . esc_html( $p['steps'] ) . '</p><p>' . esc_html( self::pdf_alternative() ) . '</p></div>';
		}
	}
}
