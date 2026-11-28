<?php
/**
 * Plugin Name: HKC San-Ju-Nen Gutschein
 * Description: Macht die persönlichen San-Ju-Nen-Gutscheincodes in Fluent Form 30 nur einmal einlösbar und vermerkt eingelöste Codes beim Mitglied in EasyVerein. Wirkt nur auf Formular 30.
 * Version: 1.1.0
 * Author: HKC Magdeburg-Barleben e.V.
 * Requires PHP: 7.0
 */

/*
 * Teil 1 – Einmal-Sperre (seit 1.0.0)
 *  - Beim Absenden: ist ein eingelöster Code inaktiv oder schon in einer früheren
 *    Anmeldung von Formular 30 benutzt -> Fehlermeldung, kein Eintrag.
 *  - Nach dem Speichern: verwendete Codes in der Coupon-Tabelle auf "inactive".
 *  Eingelöste Codes schickt das Frontend als JSON-Array im Feld "__ff_all_applied_coupons".
 *
 * Teil 2 – EasyVerein-Vermerk (neu in 1.1.0)
 *  - Nach dem Speichern wird beim Mitglied im Feld "San-Ju-Nen Gutscheincode" der Wert
 *    "<CODE> – eingelöst am <TT.MM.JJJJ>, Bestell-Nr. <Nr>" eingetragen.
 *  - Mitglied finden: Coupon-Titel "SJN <Mitgliedsnummer>" (bzw. "SJN ID<EasyVerein-ID>")
 *    -> EasyVerein-Mitglied; der Feldwert muss mit dem Code beginnen, sonst wird nichts geändert.
 *  - Nicht blockierend: nichts davon kann die Anmeldung verhindern. Fehlgeschlagene Vermerke
 *    landen in einer Warteschlange (Option) und werden stündlich per WP-Cron nachgeholt.
 *  - Token kommt aus der Konstante HKC_EASYVEREIN_TOKEN (wp-config.php). Fehlt sie, passiert nichts.
 *    Erneuert EasyVerein den Token, wird der neue in der Option hkc_sjn_ev_token gespeichert.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SJN_FORM_ID      = 30;
const SJN_USED_MESSAGE = 'Dieser Gutscheincode wurde bereits eingelöst.';
const SJN_EV_API       = 'https://easyverein.com/api/v2.0/';
const SJN_EV_FIELD_ID  = 603666432; // EasyVerein-Feld "San-Ju-Nen Gutscheincode"
const SJN_QUEUE_OPTION = 'hkc_sjn_ev_queue';
const SJN_TOKEN_OPTION = 'hkc_sjn_ev_token';
const SJN_CRON_HOOK    = 'hkc_sjn_ev_retry';
const SJN_MAX_ATTEMPTS = 24;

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

function sjn_log( $message ) {
	error_log( '[HKC San-Ju-Nen Gutschein] ' . $message );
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

// 2) Nach dem Speichern: Code sperren und EasyVerein-Vermerk anstoßen.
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

	if ( ! sjn_ev_token() ) {
		return;
	}
	$serial = $wpdb->get_var( $wpdb->prepare(
		"SELECT serial_number FROM {$wpdb->prefix}fluentform_submissions WHERE id = %d",
		$insert_id
	) );
	$job_base = array(
		'serial'   => $serial ? $serial : $insert_id,
		'date'     => wp_date( 'd.m.Y' ),
		'attempts' => 0,
	);
	foreach ( $codes as $code ) {
		$job = $job_base + array( 'code' => $code );
		try {
			$result = sjn_ev_mark( $job );
		} catch ( \Throwable $e ) {
			$result = 'Ausnahme: ' . $e->getMessage();
		}
		if ( true !== $result ) {
			sjn_ev_enqueue( $job, $result );
		}
	}
}, 20, 3 );

/* ---------- EasyVerein ---------- */

function sjn_ev_token() {
	if ( ! defined( 'HKC_EASYVEREIN_TOKEN' ) || ! HKC_EASYVEREIN_TOKEN ) {
		return '';
	}
	$stored = get_option( SJN_TOKEN_OPTION );
	return $stored ? $stored : HKC_EASYVEREIN_TOKEN;
}

/** API-Aufruf; gibt array( status, body ) zurück oder WP_Error. Kurzer Timeout, damit die Anmeldung nicht hängt. */
function sjn_ev_request( $method, $path, $body = null ) {
	$args = array(
		'method'  => $method,
		'timeout' => 8,
		'headers' => array(
			'Authorization' => 'Bearer ' . sjn_ev_token(),
			'Content-Type'  => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}
	$response = wp_remote_request( SJN_EV_API . $path, $args );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	if ( 'true' === strtolower( (string) wp_remote_retrieve_header( $response, 'tokenRefreshNeeded' ) ) ) {
		sjn_ev_refresh_token();
	}
	return array( (int) wp_remote_retrieve_response_code( $response ), json_decode( wp_remote_retrieve_body( $response ), true ) );
}

/** Holt einen neuen Token, wenn EasyVerein dies signalisiert, und speichert ihn. */
function sjn_ev_refresh_token() {
	$response = wp_remote_get( SJN_EV_API . 'refresh-token', array(
		'timeout' => 8,
		'headers' => array( 'Authorization' => 'Bearer ' . sjn_ev_token() ),
	) );
	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		sjn_log( 'Token-Erneuerung fehlgeschlagen.' );
		return;
	}
	$data  = json_decode( wp_remote_retrieve_body( $response ), true );
	$token = is_array( $data ) ? ( $data['Bearer'] ?? $data['token'] ?? $data['key'] ?? '' ) : '';
	if ( $token ) {
		update_option( SJN_TOKEN_OPTION, $token, false );
	}
}

/** Mitgliedsnummer bzw. EasyVerein-ID aus dem Coupon-Titel "SJN <Nr>" / "SJN ID<id>". */
function sjn_member_ref_for_code( $code ) {
	global $wpdb;
	$table = sjn_coupon_table();
	if ( ! $table ) {
		return null;
	}
	$title = (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$table} WHERE code = %s", $code ) );
	if ( ! preg_match( '/^SJN\s+(ID)?(\S+)$/', trim( $title ), $m ) ) {
		return null;
	}
	return array( 'by_id' => '' !== $m[1], 'value' => $m[2] );
}

/** Trägt den Vermerk ein. true bei Erfolg (oder schon erledigt), sonst Fehlertext. */
function sjn_ev_mark( $job ) {
	$code = $job['code'];
	$ref  = sjn_member_ref_for_code( $code );
	if ( ! $ref ) {
		return 'kein Mitgliedsbezug im Coupon-Titel';
	}

	if ( $ref['by_id'] ) {
		$member_id = (int) $ref['value'];
	} else {
		$res = sjn_ev_request( 'GET', 'member?limit=2&query=' . rawurlencode( '{id}' ) . '&membershipNumber=' . rawurlencode( $ref['value'] ) );
		if ( is_wp_error( $res ) ) {
			return 'Mitgliedersuche: ' . $res->get_error_message();
		}
		list( $status, $data ) = $res;
		$results = $data['results'] ?? array();
		if ( 200 !== $status || 1 !== count( $results ) ) {
			return 'Mitgliedersuche: HTTP ' . $status . ', Treffer ' . count( $results );
		}
		$member_id = (int) $results[0]['id'];
	}

	$res = sjn_ev_request( 'GET', 'member/' . $member_id . '/custom-fields?customField=' . SJN_EV_FIELD_ID . '&query=' . rawurlencode( '{id,value,customField{id}}' ) );
	if ( is_wp_error( $res ) ) {
		return 'Feld lesen: ' . $res->get_error_message();
	}
	list( $status, $data ) = $res;
	$entry = null;
	foreach ( $data['results'] ?? array() as $row ) {
		if ( (int) ( $row['customField']['id'] ?? 0 ) === SJN_EV_FIELD_ID ) {
			$entry = $row;
		}
	}
	$current = trim( (string) ( $entry['value'] ?? '' ) );
	if ( 200 !== $status || ! $entry || 0 !== strpos( $current, $code ) ) {
		return 'Feldwert passt nicht zum Code (HTTP ' . $status . ')';
	}
	if ( $current !== $code ) {
		return true; // Vermerk steht schon drin.
	}

	$value = sprintf( '%s – eingelöst am %s, Bestell-Nr. %s', $code, $job['date'], $job['serial'] );
	$res   = sjn_ev_request( 'PATCH', 'member/' . $member_id . '/custom-fields/' . (int) $entry['id'], array( 'value' => $value ) );
	if ( is_wp_error( $res ) ) {
		return 'Schreiben: ' . $res->get_error_message();
	}
	return in_array( $res[0], array( 200, 201 ), true ) ? true : 'Schreiben: HTTP ' . $res[0];
}

/* ---------- Warteschlange + stündliches Nachholen ---------- */

function sjn_ev_enqueue( $job, $reason ) {
	$job['attempts']++;
	sjn_log( sprintf( 'Vermerk für %s fehlgeschlagen (Versuch %d): %s', $job['code'], $job['attempts'], $reason ) );
	if ( $job['attempts'] >= SJN_MAX_ATTEMPTS ) {
		sjn_log( sprintf( 'Vermerk für %s nach %d Versuchen aufgegeben – bitte in EasyVerein von Hand eintragen.', $job['code'], $job['attempts'] ) );
		return;
	}
	$queue                 = get_option( SJN_QUEUE_OPTION, array() );
	$queue[ $job['code'] ] = $job;
	update_option( SJN_QUEUE_OPTION, $queue, false );
}

add_action( SJN_CRON_HOOK, function () {
	$queue = get_option( SJN_QUEUE_OPTION, array() );
	if ( ! $queue || ! sjn_ev_token() ) {
		return;
	}
	update_option( SJN_QUEUE_OPTION, array(), false );
	foreach ( $queue as $job ) {
		try {
			$result = sjn_ev_mark( $job );
		} catch ( \Throwable $e ) {
			$result = 'Ausnahme: ' . $e->getMessage();
		}
		if ( true !== $result ) {
			sjn_ev_enqueue( $job, $result );
		}
	}
} );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( SJN_CRON_HOOK ) ) {
		wp_schedule_event( time() + 300, 'hourly', SJN_CRON_HOOK );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( SJN_CRON_HOOK );
} );
