<?php
/**
 * Plugin Name: HKC San-Ju-Nen Gutschein
 * Description: Macht die persönlichen San-Ju-Nen-Gutscheincodes in Fluent Form 30 nur einmal einlösbar (Prüfung beim Absenden, danach wird der Coupon deaktiviert). Wirkt nur auf Formular 30.
 * Version: 1.3.0
 * Author: HKC Magdeburg-Barleben e.V.
 * Requires PHP: 7.0
 */

/*
 * Einmal-Sperre
 *  - Beim Absenden: ist ein eingelöster Code inaktiv oder schon in einer bezahlten oder
 *    per Rechnung gestellten Anmeldung von Formular 30 eingelöst -> Fehlermeldung, kein Eintrag.
 *  - Nach dem Speichern: verwendete Codes in der Coupon-Tabelle auf "inactive".
 *  Eingelöste Codes schickt das Frontend als JSON-Array im Feld "__ff_all_applied_coupons".
 *
 * Seit 1.3.0 sperrt ein Eintrag den Code nur, wenn der Code darin wirklich eingelöst wurde
 * und der Eintrag zählt: bezahlt oder per Rechnung. Abgebrochene PayPal-Versuche und nur
 * eingetippte Codes geben den Code frei. Fluent Forms löst das Speichern-Ereignis bei PayPal
 * erst nach der Zahlung aus, der Coupon wird dort also erst dann deaktiviert.
 *
 * Seit 1.2.0 schreibt das Plugin nichts mehr nach EasyVerein; Reste von 1.1.0
 * (Warteschlange, gespeicherter Token, stündlicher Cron) werden entfernt.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SJN_FORM_ID      = 30;
const SJN_USED_MESSAGE = 'Dieser Gutscheincode wurde bereits eingelöst.';

/** Eingelöste Codes aus den Formulardaten lesen (Großschreibung, ohne Leerzeichen). */
function sjn_applied_coupons( $form_data ) {
	if ( empty( $form_data['__ff_all_applied_coupons'] ) ) {
		return array();
	}
	$codes = json_decode( wp_unslash( $form_data['__ff_all_applied_coupons'] ), true );
	if ( ! is_array( $codes ) ) {
		return array();
	}
	return array_values( array_filter( array_map( function ( $c ) {
		return strtoupper( trim( (string) $c ) );
	}, $codes ) ) );
}

/** Name der Coupon-Tabelle von Fluent Forms Pro, null falls nicht vorhanden. */
function sjn_coupon_table() {
	global $wpdb;
	$table = $wpdb->prefix . 'fluentform_coupons';
	return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ? $table : null;
}

/** True, wenn der Code in einer zählenden Anmeldung von Formular 30 eingelöst wurde. */
function sjn_code_already_used( $code ) {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( $code ) . '%';
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT payment_method, payment_status, response FROM {$wpdb->prefix}fluentform_submissions
		 WHERE form_id = %d AND status != 'trashed' AND response LIKE %s",
		SJN_FORM_ID,
		$like
	) );
	foreach ( $rows as $row ) {
		if ( 'paypal' === $row->payment_method && 'paid' !== $row->payment_status ) {
			continue;
		}
		$response = json_decode( $row->response, true );
		if ( is_array( $response ) && in_array( $code, sjn_applied_coupons( $response ), true ) ) {
			return true;
		}
	}
	return false;
}

// 1) Prüfung beim Absenden.
add_filter( 'fluentform/validation_errors', function ( $errors, $form_data, $form, $fields ) {
	if ( (int) $form->id !== SJN_FORM_ID ) {
		return $errors;
	}
	$codes = sjn_applied_coupons( $form_data );
	if ( ! $codes ) {
		return $errors;
	}

	global $wpdb;
	$table = sjn_coupon_table();
	foreach ( $codes as $code ) {
		$inactive = false;
		if ( $table ) {
			$status   = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE code = %s", $code ) );
			$inactive = ( null === $status || 'active' !== $status );
		}
		if ( $inactive || sjn_code_already_used( $code ) ) {
			$errors['payment-coupon'] = array( SJN_USED_MESSAGE );
			break;
		}
	}
	return $errors;
}, 10, 4 );

// 2) Nach dem Speichern: Code sperren.
add_action( 'fluentform/submission_inserted', function ( $insert_id, $form_data, $form ) {
	if ( (int) $form->id !== SJN_FORM_ID ) {
		return;
	}
	$codes = sjn_applied_coupons( $form_data );
	$table = sjn_coupon_table();
	if ( ! $codes || ! $table ) {
		return;
	}

	global $wpdb;
	foreach ( $codes as $code ) {
		$wpdb->update(
			$table,
			array( 'status' => 'inactive', 'updated_at' => current_time( 'mysql' ) ),
			array( 'code' => $code ),
			array( '%s', '%s' ),
			array( '%s' )
		);
	}
}, 10, 3 );

/* ---------- Aufräumen der EasyVerein-Anbindung aus 1.1.0 ---------- */

function sjn_cleanup_easyverein() {
	wp_clear_scheduled_hook( 'hkc_sjn_ev_retry' );
	delete_option( 'hkc_sjn_ev_queue' );
	delete_option( 'hkc_sjn_ev_token' );
}

register_activation_hook( __FILE__, 'sjn_cleanup_easyverein' );

// Auch beim Ersetzen über "Plugin hochladen" (ohne erneute Aktivierung) einmalig aufräumen.
add_action( 'init', function () {
	if ( wp_next_scheduled( 'hkc_sjn_ev_retry' ) || false !== get_option( 'hkc_sjn_ev_queue', false ) ) {
		sjn_cleanup_easyverein();
	}
} );
