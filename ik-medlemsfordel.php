<?php
/**
 * Plugin Name:       IK Medlemsfordel
 * Description:       Gir medlemmer i businessmedlemskapet et fast beløp til gode i nettbutikken hver måned. Beløpet ligger i en personlig WooCommerce-kupong per medlem.
 * Version:           1.3.0
 * Author:            Ingvild Kolnes
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Text Domain:       ik-medlemsfordel
 * Update URI:        https://github.com/ingvildkolnes/ik-medlemsfordel
 */

defined( 'ABSPATH' ) || die( "Can't access directly" );

define( 'IK_MF_VERSION', '1.3.0' );
define( 'IK_MF_OPTION', 'ik_mf_settings' );

require_once plugin_dir_path( __FILE__ ) . 'modules/updater.php';

/* ---------------------------------------------------------------------------
 * Innstillinger
 * ------------------------------------------------------------------------- */

/** Innstillingene med standardverdier. */
function ik_mf_settings() {
	$s = get_option( IK_MF_OPTION, array() );
	return wp_parse_args(
		is_array( $s ) ? $s : array(),
		array(
			'amount' => 20,
			'tag'    => 'ACCESS: medlemskap',
		)
	);
}

/** Beløpet per måned. */
function ik_mf_amount() {
	return max( 0, (float) ik_mf_settings()['amount'] );
}

/** Måneden nå, som ÅÅÅÅ-MM i sidens tidssone. */
function ik_mf_this_month() {
	return wp_date( 'Y-m' );
}

/** Har brukeren taggen som gir medlemsfordel? Leses fra WP Fusion. Butikkens administratorer får ikke medlemsfordel. */
function ik_mf_user_has_tag( $user_id ) {
	if ( ! $user_id || ! function_exists( 'wpf_has_tag' ) || user_can( $user_id, 'manage_woocommerce' ) ) {
		return false;
	}
	return (bool) wpf_has_tag( ik_mf_settings()['tag'], $user_id );
}

/* ---------------------------------------------------------------------------
 * Kupongen per medlem
 * ------------------------------------------------------------------------- */

/** Finner kupong-ID for en bruker (via brukermeta) eller en e-post (via kupongmeta). */
function ik_mf_find_coupon_id( $user_id = 0, $email = '' ) {
	if ( $user_id ) {
		$id = (int) get_user_meta( $user_id, '_ik_mf_coupon_id', true );
		if ( $id && 'shop_coupon' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
			return $id;
		}
		if ( ! $email ) {
			$u     = get_userdata( $user_id );
			$email = $u ? $u->user_email : '';
		}
	}
	if ( $email ) {
		$found = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_ik_mf_email',
				'meta_value'     => strtolower( $email ),
			)
		);
		if ( $found ) {
			if ( $user_id ) {
				update_user_meta( $user_id, '_ik_mf_coupon_id', (int) $found[0] );
			}
			return (int) $found[0];
		}
	}
	return 0;
}

/** Lager kupongen hvis den ikke finnes. Returnerer WC_Coupon eller null. */
function ik_mf_get_or_create_coupon( $user_id = 0, $email = '' ) {
	if ( $user_id && ! $email ) {
		$u     = get_userdata( $user_id );
		$email = $u ? $u->user_email : '';
	}
	$email = strtolower( trim( (string) $email ) );
	if ( ! $email || ! is_email( $email ) ) {
		return null;
	}
	$id = ik_mf_find_coupon_id( $user_id, $email );
	if ( $id ) {
		return new WC_Coupon( $id );
	}
	$coupon = new WC_Coupon();
	$coupon->set_code( 'medlemsfordel-' . strtolower( wp_generate_password( 8, false ) ) );
	$coupon->set_description( 'Medlemsfordel for ' . $email . '. Lages og fylles på av pluginen IK Medlemsfordel. Saldoen er beløpet.' );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( 0 );
	$coupon->set_email_restrictions( array( $email ) );
	$coupon->set_individual_use( false );
	$coupon->set_free_shipping( false );
	$coupon->update_meta_data( '_ik_mf_email', $email );
	if ( $user_id ) {
		$coupon->update_meta_data( '_ik_mf_user_id', (int) $user_id );
	}
	$coupon->save();
	if ( $user_id ) {
		update_user_meta( $user_id, '_ik_mf_coupon_id', $coupon->get_id() );
	}
	ik_mf_sync_crm( $coupon, $user_id, $email );
	return $coupon;
}

/**
 * Skriver medlemsfordelen til egendefinerte felt på kontakten i FluentCRM (1.3.0, Ingvild 01.12.2026):
 * «Medlemsfordel kode» (medlemsfordel_kode), «Medlemsfordel saldo» (medlemsfordel_saldo) og
 * «Medlemsfordel gjelder til» (medlemsfordel_gjelder_til). Feltene må finnes i FluentCRM.
 * Saldo og dato hentes på samme måte som teksten på Min side, så de alltid stemmer med den.
 * Endrer bare disse tre feltene, aldri navn eller annen kontaktdata.
 */
function ik_mf_sync_crm( WC_Coupon $coupon, $user_id = 0, $email = '' ) {
	if ( ! class_exists( '\\FluentCrm\\App\\Models\\Subscriber' ) ) {
		return false;
	}
	$emails = array();
	if ( $user_id && ( $u = get_userdata( $user_id ) ) ) {
		$emails[] = $u->user_email;
	}
	if ( $email ) {
		$emails[] = $email;
	}
	$meta_email = $coupon->get_meta( '_ik_mf_email' );
	if ( $meta_email ) {
		$emails[] = $meta_email;
	}
	$emails = array_values( array_unique( array_filter( array_map( 'strtolower', $emails ) ) ) );
	if ( ! $user_id ) {
		foreach ( $emails as $e ) {
			$u = get_user_by( 'email', $e );
			if ( $u ) {
				$user_id = $u->ID;
				break;
			}
		}
	}
	if ( $user_id ) {
		list( $balance, $exp, $active ) = ik_mf_balance( $user_id );
		if ( $active ) {
			$coupon = $active;
		}
	} else {
		$exp     = $coupon->get_date_expires();
		$balance = ( $exp && $exp->getTimestamp() < time() ) ? 0 : (float) $coupon->get_amount();
	}
	$values = array(
		'medlemsfordel_kode'        => $coupon->get_code(),
		'medlemsfordel_saldo'       => (string) ( floor( $balance ) == $balance ? (int) $balance : round( $balance, 2 ) ),
		'medlemsfordel_gjelder_til' => $exp ? wp_date( 'j. F Y', $exp->getTimestamp() ) : '',
	);
	$done = false;
	foreach ( $emails as $e ) {
		$contact = \FluentCrm\App\Models\Subscriber::where( 'email', $e )->first();
		if ( $contact ) {
			$contact->syncCustomFieldValues( $values, false );
			$done = true;
		}
	}
	return $done;
}

/** Oppdaterer FluentCRM hver gang en medlemsfordel-kupong lagres (påfyll, kjøp, kansellering, endring i admin). */
function ik_mf_on_coupon_saved( $coupon_id, $coupon = null ) {
	$coupon = $coupon instanceof WC_Coupon ? $coupon : new WC_Coupon( $coupon_id );
	if ( 0 !== strpos( (string) $coupon->get_code(), 'medlemsfordel-' ) || 'publish' !== get_post_status( $coupon->get_id() ) ) {
		return;
	}
	ik_mf_sync_crm( $coupon, (int) $coupon->get_meta( '_ik_mf_user_id' ) );
}
add_action( 'woocommerce_new_coupon', 'ik_mf_on_coupon_saved', 20, 2 );
add_action( 'woocommerce_update_coupon', 'ik_mf_on_coupon_saved', 20, 2 );

/** Én gang etter oppdatering til 1.3.0: skriver dagens tall for alle medlemmer til FluentCRM. */
add_action(
	'admin_init',
	function () {
		if ( '1.3.0' === get_option( 'ik_mf_crm_sync' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_ik_mf_email',
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$c = new WC_Coupon( $id );
			if ( ik_mf_sync_crm( $c, (int) $c->get_meta( '_ik_mf_user_id' ) ) ) {
				$n++;
			}
		}
		update_option( 'ik_mf_crm_sync', '1.3.0', false );
		update_option( 'ik_mf_crm_sync_result', array( 'time' => time(), 'coupons' => count( $ids ), 'synced' => $n ), false );
	}
);

/** Legger et beløp til saldoen for en måned, setter utløp ett år frem. Gir aldri to ganger i samme måned. */
function ik_mf_topup( WC_Coupon $coupon, $amount, $month ) {
	if ( $coupon->get_meta( '_ik_mf_last_topup' ) >= $month ) {
		return false;
	}
	$coupon->set_amount( (float) $coupon->get_amount() + (float) $amount );
	$coupon->set_date_expires( ik_mf_expiry_for_month( $month ) );
	$coupon->update_meta_data( '_ik_mf_last_topup', $month );
	$coupon->save();
	return true;
}

/** Utløpsdato: ett år etter den 1. i påfyllingsmåneden. */
function ik_mf_expiry_for_month( $month ) {
	$d = date_create_immutable( $month . '-01 23:59:59', wp_timezone() );
	return $d ? $d->modify( '+1 year' )->getTimestamp() : null;
}

/** Saldo og utløpsdato for en bruker. */
function ik_mf_balance( $user_id ) {
	$id = ik_mf_find_coupon_id( $user_id );
	if ( ! $id ) {
		return array( 0, null, null );
	}
	$c   = new WC_Coupon( $id );
	$exp = $c->get_date_expires();
	if ( $exp && $exp->getTimestamp() < time() ) {
		return array( 0, $exp, $c );
	}
	return array( (float) $c->get_amount(), $exp, $c );
}

/* ---------------------------------------------------------------------------
 * Påfylling hver måned og for nye medlemmer
 * ------------------------------------------------------------------------- */

/** Alle brukere med taggen. Søker i WP Fusions tagger, kontrollerer med wpf_has_tag. */
function ik_mf_tagged_users() {
	if ( ! function_exists( 'wp_fusion' ) || ! defined( 'WPF_TAGS_META_KEY' ) ) {
		return array();
	}
	$tag    = ik_mf_settings()['tag'];
	$tag_id = wp_fusion()->user->get_tag_id( $tag );
	$ids    = get_users(
		array(
			'fields'       => 'ID',
			'meta_key'     => WPF_TAGS_META_KEY,
			'meta_value'   => '"' . $tag_id . '"',
			'meta_compare' => 'LIKE',
		)
	);
	return array_values( array_filter( array_map( 'intval', $ids ), 'ik_mf_user_has_tag' ) );
}

/** Kjøres daglig. Første kjøring i en ny måned fyller på for alle med taggen. */
function ik_mf_run_monthly() {
	$month  = ik_mf_this_month();
	$amount = ik_mf_amount();
	if ( $amount <= 0 ) {
		return 0;
	}
	$n = 0;
	foreach ( ik_mf_tagged_users() as $user_id ) {
		$coupon = ik_mf_get_or_create_coupon( $user_id );
		if ( $coupon && ik_mf_topup( $coupon, $amount, $month ) ) {
			$n++;
		}
	}
	update_option( 'ik_mf_last_run', array( 'month' => $month, 'time' => time(), 'count' => $n ), false );
	return $n;
}
add_action( 'ik_mf_daily', 'ik_mf_run_monthly' );

/** Nytt medlem: får beløpet med en gang når taggen legges på. */
add_action(
	'wpf_tags_applied',
	function ( $user_id, $tags ) {
		$tag_id = function_exists( 'wp_fusion' ) ? wp_fusion()->user->get_tag_id( ik_mf_settings()['tag'] ) : false;
		if ( ! $tag_id || ! in_array( (string) $tag_id, array_map( 'strval', (array) $tags ), true ) || ! ik_mf_user_has_tag( (int) $user_id ) ) {
			return;
		}
		$coupon = ik_mf_get_or_create_coupon( (int) $user_id );
		if ( $coupon ) {
			ik_mf_topup( $coupon, ik_mf_amount(), ik_mf_this_month() );
		}
	},
	10,
	2
);

register_activation_hook(
	__FILE__,
	function () {
		if ( ! wp_next_scheduled( 'ik_mf_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ik_mf_daily' );
		}
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'ik_mf_daily' );
	}
);
/* Sikrer at den daglige kjøringen finnes også hvis pluginen ble lagt inn uten aktivering (for eksempel ved flytting). */
add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( 'ik_mf_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ik_mf_daily' );
		}
	}
);

/* ---------------------------------------------------------------------------
 * Handlekurv og kasse
 * ------------------------------------------------------------------------- */

/** Legger medlemsfordelen på automatisk, med mindre medlemmet har tatt den bort i denne handelen. */
add_action(
	'woocommerce_before_calculate_totals',
	function ( $cart ) {
		static $running = false;
		if ( $running || ! is_user_logged_in() || is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( ! WC()->session || WC()->session->get( 'ik_mf_removed' ) ) {
			return;
		}
		list( $balance, , $coupon ) = ik_mf_balance( get_current_user_id() );
		if ( ! $coupon || $balance <= 0 || $cart->is_empty() || $cart->has_discount( $coupon->get_code() ) ) {
			return;
		}
		$running = true;
		$cart->apply_coupon( $coupon->get_code() );
		$running = false;
	},
	5
);

/** Husk at medlemmet tok bort medlemsfordelen. */
add_action(
	'woocommerce_removed_coupon',
	function ( $code ) {
		if ( 0 === strpos( (string) $code, 'medlemsfordel-' ) && WC()->session ) {
			WC()->session->set( 'ik_mf_removed', true );
		}
	}
);

/** Legger medlemmet den på igjen selv, gjelder den igjen. */
add_action(
	'woocommerce_applied_coupon',
	function ( $code ) {
		if ( 0 === strpos( (string) $code, 'medlemsfordel-' ) && WC()->session ) {
			WC()->session->set( 'ik_mf_removed', false );
		}
	}
);

/** Navnet i handlekurven: «Medlemsfordel», ikke kupongkoden. */
add_filter(
	'woocommerce_cart_totals_coupon_label',
	function ( $label, $coupon ) {
		return 0 === strpos( $coupon->get_code(), 'medlemsfordel-' ) ? 'Medlemsfordel' : $label;
	},
	10,
	2
);

/** Meldingen når den legges på. */
add_filter(
	'woocommerce_coupon_message',
	function ( $msg, $msg_code, $coupon ) {
		if ( $coupon instanceof WC_Coupon && 0 === strpos( $coupon->get_code(), 'medlemsfordel-' ) ) {
			if ( WC_Coupon::WC_COUPON_SUCCESS === $msg_code ) {
				return 'Medlemsfordelen din er trukket fra. Vil du spare den, kan du fjerne den i handlekurven.';
			}
			if ( WC_Coupon::WC_COUPON_REMOVED === $msg_code ) {
				return 'Medlemsfordelen er spart til senere. ' . ik_mf_reapply_link();
			}
		}
		return $msg;
	},
	10,
	3
);

/* Knappen «Bruk medlemsfordelen» (Ingvild 01.12.2026): legger medlemsfordelen på igjen etter at den er fjernet. */

/** Lenka som legger medlemsfordelen på igjen. */
function ik_mf_reapply_url() {
	return wp_nonce_url( add_query_arg( 'ik_mf_bruk', '1', wc_get_cart_url() ), 'ik_mf_bruk' );
}

/** Knappen som lenke. */
function ik_mf_reapply_link() {
	return '<a class="button ik-medlemsfordel-bruk" href="' . esc_url( ik_mf_reapply_url() ) . '">Bruk medlemsfordelen</a>';
}

/** Knappen vises bare når medlemmet har fjernet medlemsfordelen, har noe til gode og har noe i handlekurven. */
function ik_mf_reapply_button() {
	if ( ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart ) {
		return '';
	}
	if ( ! WC()->session->get( 'ik_mf_removed' ) || WC()->cart->is_empty() ) {
		return '';
	}
	list( $balance, , $coupon ) = ik_mf_balance( get_current_user_id() );
	if ( ! $coupon || $balance <= 0 ) {
		return '';
	}
	return '<p class="ik-medlemsfordel-knapp">' . ik_mf_reapply_link() . '</p>';
}

/** Når knappen trykkes: legg medlemsfordelen på igjen og gå tilbake til handlekurven. */
add_action(
	'wp_loaded',
	function () {
		if ( empty( $_GET['ik_mf_bruk'] ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ik_mf_bruk' ) || ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart ) {
			return;
		}
		WC()->session->set( 'ik_mf_removed', false );
		list( $balance, , $coupon ) = ik_mf_balance( get_current_user_id() );
		if ( $coupon && $balance > 0 && ! WC()->cart->is_empty() && ! WC()->cart->has_discount( $coupon->get_code() ) ) {
			WC()->cart->apply_coupon( $coupon->get_code() );
		}
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	},
	30
);

/* ---------------------------------------------------------------------------
 * Etter kjøp: trekk brukt beløp fra saldoen
 * ------------------------------------------------------------------------- */

/** Beløpet som er brukt i en ordre, i samme enhet som kupongens beløp. */
function ik_mf_used_in_order( WC_Order $order ) {
	foreach ( $order->get_items( 'coupon' ) as $item ) {
		if ( 0 === strpos( strtolower( $item->get_code() ), 'medlemsfordel-' ) ) {
			$used = (float) $item->get_discount();
			if ( wc_prices_include_tax() ) {
				$used += (float) $item->get_discount_tax();
			}
			return array( wc_get_coupon_id_by_code( $item->get_code() ), $used );
		}
	}
	return array( 0, 0 );
}

function ik_mf_deduct( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || $order->get_meta( '_ik_mf_deducted' ) ) {
		return;
	}
	list( $coupon_id, $used ) = ik_mf_used_in_order( $order );
	if ( ! $coupon_id || $used <= 0 ) {
		return;
	}
	$c = new WC_Coupon( $coupon_id );
	$c->set_amount( max( 0, round( (float) $c->get_amount() - $used, 2 ) ) );
	$c->save();
	$order->update_meta_data( '_ik_mf_deducted', $used );
	$order->add_order_note( sprintf( 'Medlemsfordel: %s kr trukket fra saldoen.', wc_format_localized_price( $used ) ) );
	$order->save();
	if ( WC()->session ) {
		WC()->session->set( 'ik_mf_removed', false );
	}
}
add_action( 'woocommerce_order_status_processing', 'ik_mf_deduct' );
add_action( 'woocommerce_order_status_completed', 'ik_mf_deduct' );
add_action( 'woocommerce_order_status_on-hold', 'ik_mf_deduct' );

/** Kansellert eller refundert ordre: beløpet settes tilbake. */
function ik_mf_restore( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	$used = (float) $order->get_meta( '_ik_mf_deducted' );
	if ( $used <= 0 ) {
		return;
	}
	list( $coupon_id ) = ik_mf_used_in_order( $order );
	if ( $coupon_id ) {
		$c = new WC_Coupon( $coupon_id );
		$c->set_amount( (float) $c->get_amount() + $used );
		$c->save();
	}
	$order->delete_meta_data( '_ik_mf_deducted' );
	$order->add_order_note( sprintf( 'Medlemsfordel: %s kr satt tilbake på saldoen.', wc_format_localized_price( $used ) ) );
	$order->save();
}
add_action( 'woocommerce_order_status_cancelled', 'ik_mf_restore' );
add_action( 'woocommerce_order_status_refunded', 'ik_mf_restore' );

/* ---------------------------------------------------------------------------
 * Min konto
 * ------------------------------------------------------------------------- */

/** Teksten medlemmet ser (Ingvild 22.11.2026). Tom hvis saldoen er 0. */
function ik_mf_account_text( $user_id = 0 ) {
	$user_id = $user_id ? $user_id : get_current_user_id();
	if ( ! $user_id ) {
		return '';
	}
	list( $balance, $exp ) = ik_mf_balance( $user_id );
	if ( $balance <= 0 ) {
		return '';
	}
	$belop = number_format_i18n( $balance, floor( $balance ) == $balance ? 0 : 2 );
	$dato  = $exp ? wp_date( 'j. F Y', $exp->getTimestamp() ) : '';
	$tekst = 'Medlemsfordel: Du har ' . $belop . ' kr til gode i butikken, som takk for at du er med.';
	if ( $dato ) {
		$tekst .= ' Gjelder til ' . $dato . '.';
	}
	return '<p class="ik-medlemsfordel">' . esc_html( $tekst ) . '</p>';
}

add_shortcode( 'ik_medlemsfordel', function () {
	return ik_mf_account_text() . ik_mf_reapply_button();
} );
add_action( 'woocommerce_account_dashboard', function () {
	echo ik_mf_account_text(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped i funksjonen.
} );
add_action( 'lifterlms_before_student_dashboard', function () {
	echo ik_mf_account_text(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped i funksjonen.
} );

/* ---------------------------------------------------------------------------
 * Innstillingsside: WooCommerce > Medlemsfordel
 * ------------------------------------------------------------------------- */

add_action(
	'admin_menu',
	function () {
		add_submenu_page( 'woocommerce', 'Medlemsfordel', 'Medlemsfordel', 'manage_woocommerce', 'ik-medlemsfordel', 'ik_mf_admin_page' );
	},
	99
);

add_action(
	'admin_init',
	function () {
		register_setting(
			'ik_mf',
			IK_MF_OPTION,
			array(
				'sanitize_callback' => function ( $in ) {
					return array(
						'amount' => isset( $in['amount'] ) ? max( 0, (float) $in['amount'] ) : 20,
						'tag'    => isset( $in['tag'] ) ? sanitize_text_field( $in['tag'] ) : 'ACCESS: medlemskap',
					);
				},
			)
		);
	}
);

function ik_mf_admin_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$s   = ik_mf_settings();
	$run = get_option( 'ik_mf_last_run' );
	$coupons = get_posts(
		array(
			'post_type'      => 'shop_coupon',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'meta_key'       => '_ik_mf_email',
			'orderby'        => 'meta_value',
			'order'          => 'ASC',
		)
	);
	?>
	<div class="wrap">
		<h1>Medlemsfordel</h1>
		<p>Medlemmer med taggen under får beløpet til gode i butikken hver måned. Ubrukt beløp blir med videre, og gjelder ett år etter siste påfylling. Saldoen ligger i en personlig kupong per medlem, under Markedsføring &gt; Kuponger, og kan rettes der.</p>
		<form method="post" action="options.php">
			<?php settings_fields( 'ik_mf' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ik_mf_amount">Beløp per måned (kr)</label></th>
					<td><input name="<?php echo esc_attr( IK_MF_OPTION ); ?>[amount]" id="ik_mf_amount" type="number" min="0" step="1" value="<?php echo esc_attr( $s['amount'] ); ?>" class="small-text"></td>
				</tr>
				<tr>
					<th scope="row"><label for="ik_mf_tag">Tagg som gir medlemsfordel</label></th>
					<td><input name="<?php echo esc_attr( IK_MF_OPTION ); ?>[tag]" id="ik_mf_tag" type="text" value="<?php echo esc_attr( $s['tag'] ); ?>" class="regular-text"><p class="description">Taggen fra WP Fusion, skrevet akkurat som den heter.</p></td>
				</tr>
			</table>
			<?php submit_button( 'Lagre' ); ?>
		</form>
		<p>
			<?php
			if ( is_array( $run ) ) {
				printf( 'Sist påfylling: %s (%d medlemmer fikk påfyll).', esc_html( wp_date( 'j. F Y H:i', $run['time'] ) ), (int) $run['count'] );
			} else {
				echo 'Påfyllingen har ikke kjørt ennå.';
			}
			?>
		</p>
		<h2>Oversikt</h2>
		<table class="widefat striped">
			<thead><tr><th>Medlem</th><th>E-post</th><th>Saldo</th><th>Gjelder til</th><th>Sist påfylt</th><th>Kupong</th></tr></thead>
			<tbody>
			<?php if ( ! $coupons ) : ?>
				<tr><td colspan="6">Ingen medlemmer har medlemsfordel ennå.</td></tr>
			<?php endif; ?>
			<?php
			foreach ( $coupons as $p ) :
				$c     = new WC_Coupon( $p->ID );
				$email = $c->get_meta( '_ik_mf_email' );
				$user  = get_user_by( 'email', $email );
				$exp   = $c->get_date_expires();
				?>
				<tr>
					<td><?php echo $user ? esc_html( $user->display_name ) : '<em>ingen bruker med denne e-posten</em>'; // phpcs:ignore ?></td>
					<td><?php echo esc_html( $email ); ?></td>
					<td><?php echo esc_html( wc_format_localized_price( $c->get_amount() ) ); ?> kr</td>
					<td><?php echo $exp ? esc_html( wp_date( 'j. F Y', $exp->getTimestamp() ) ) : ''; ?></td>
					<td><?php echo esc_html( $c->get_meta( '_ik_mf_last_topup' ) ); ?></td>
					<td><a href="<?php echo esc_url( get_edit_post_link( $p->ID ) ); ?>"><?php echo esc_html( $c->get_code() ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}

/* ---------------------------------------------------------------------------
 * Kreditt bakover (brukes én gang, kalles fra kode, ikke fra admin)
 * ------------------------------------------------------------------------- */

/**
 * Gir medlemmer beløpet for alle månedene de har vært med.
 * $rows: array av array( 'email' => ..., 'start' => 'ÅÅÅÅ-MM', 'end' => 'ÅÅÅÅ-MM' eller '' ).
 * Startmåneden teller som en hel måned. Uten sluttmåned regnes det til og med denne måneden.
 * Kjøres bare for medlemmer som ikke har fått påfyll før, så den kan ikke gi dobbelt.
 */
function ik_mf_backfill( array $rows ) {
	$out    = array();
	$now    = ik_mf_this_month();
	$amount = ik_mf_amount();
	foreach ( $rows as $r ) {
		$email = strtolower( trim( $r['email'] ) );
		$start = $r['start'];
		$end   = ! empty( $r['end'] ) ? $r['end'] : $now;
		if ( $end > $now ) {
			$end = $now;
		}
		$user   = get_user_by( 'email', $email );
		$coupon = ik_mf_get_or_create_coupon( $user ? $user->ID : 0, $email );
		if ( ! $coupon ) {
			$out[] = array( $email, 'ugyldig e-post' );
			continue;
		}
		if ( $coupon->get_meta( '_ik_mf_last_topup' ) ) {
			$out[] = array( $email, 'har allerede medlemsfordel, ikke endret' );
			continue;
		}
		$months = 0;
		for ( $m = $start; $m <= $end; $m = wp_date( 'Y-m', strtotime( $m . '-01 +1 month' ) ) ) {
			$months++;
			if ( $months > 240 ) {
				break;
			}
		}
		$coupon->set_amount( $months * $amount );
		$coupon->set_date_expires( ik_mf_expiry_for_month( $end ) );
		$coupon->update_meta_data( '_ik_mf_last_topup', $end );
		$coupon->save();
		$out[] = array( $email, $months * $amount, $user ? 'bruker ' . $user->ID : 'ingen bruker med e-posten', $coupon->get_code() );
	}
	return $out;
}
