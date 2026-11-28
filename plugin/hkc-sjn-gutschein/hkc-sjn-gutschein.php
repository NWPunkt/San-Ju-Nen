<?php
/**
 * Plugin Name: HKC San-Ju-Nen Gutschein
 * Description: Macht die persönlichen San-Ju-Nen-Gutscheincodes in Fluent Form 30 nur einmal einlösbar (Prüfung beim Absenden, danach wird der Coupon deaktiviert). Wirkt nur auf Formular 30.
 * Version: 1.0.0
 * Author: HKC Magdeburg-Barleben e.V.
 * Requires PHP: 7.0
 */
/**
 * San-Ju-Nen: Gutscheincodes in Fluent Form 30 nur einmal einlösbar.
 *
 * Für ein Snippet-Plugin (z. B. FluentSnippets, Typ "PHP", überall ausführen)
 * oder als kleines eigenes Plugin. Getestet gegen Fluent Forms (Pro) 6.2.16.
 *
 * Hintergrund: Das "Coupon Limit" von Fluent Forms gilt nur pro angemeldetem
 * WordPress-Nutzer. Gäste könnten einen Code daher mehrfach verwenden.
 *
 * Ablauf:
 *  1. Beim Absenden prüfen: ist ein eingelöster Code inaktiv oder schon in einer
 *     früheren Anmeldung von Formular 30 benutzt -> Fehlermeldung, kein Eintrag.
 *  2. Nach dem Speichern der Anmeldung: verwendete Codes in der Coupon-Tabelle
 *     auf "inactive" setzen. Ab dann lehnt Fluent Forms den Code schon beim
 *     Klick auf "Einlösen" ab.
 *
 * Eingelöste Codes schickt das Frontend (payment_handler_pro.js) als JSON-Array
 * im versteckten Feld "__ff_all_applied_coupons".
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

/** True, wenn der Code schon in einer gespeicherten Anmeldung von Formular 30 steckt. */
function sjn_code_already_used( $code ) {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( '"' . $code . '"' ) . '%';
	return (bool) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM {$wpdb->prefix}fluentform_submissions
		 WHERE form_id = %d AND status != 'trashed' AND response LIKE %s LIMIT 1",
		SJN_FORM_ID,
		$like
	) );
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
