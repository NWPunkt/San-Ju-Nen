<?php
/**
 * Plugin Name: HKC San-Ju-Nen Gutschein
 * Description: Macht die persönlichen San-Ju-Nen-Gutscheincodes in Fluent Form 30 nur einmal einlösbar (Prüfung beim Absenden, danach wird der Coupon deaktiviert) und stellt nachts die Codes der Gruppe Vorstand aus EasyVerein auf 100 %. Wirkt nur auf Formular 30.
 * Version: 1.4.3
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
 * Seit 1.4.0 Vorstands-Abgleich: Nachts (ca. 03:00), nach dem Aktivieren/Aktualisieren und per
 * Button in der Plugin-Liste liest das Plugin die EasyVerein-Gruppe "Vorstand" (nur lesend,
 * Token aus der Konstante HKC_EASYVEREIN_TOKEN in wp-config.php). Aktive Coupons "SJN <Nr>" von
 * Vorstandsmitgliedern werden 100 % (Titelzusatz " Vorstand"), Coupons mit Zusatz von ehemaligen
 * Vorstandsmitgliedern wieder 10 € fest. Eingelöste (inaktive) Coupons bleiben unverändert.
 * Bei Fehlern oder unplausibler Gruppengröße wird nichts geändert.
 * Seit 1.4.1: EasyVerein-Tokens laufen nach 30 Tagen ab. Das Plugin erneuert den Token beim
 * Abgleich (wenn EasyVerein es verlangt oder er seit dem Eintragen älter als 14 Tage ist), prüft
 * den neuen mit einer Testabfrage und merkt sich ihn erst dann in einer Option. Wird in
 * wp-config.php ein anderer Token eingetragen, gilt wieder dieser. Der Website-Token sollte nur
 * hier verwendet und beim Eintragen frisch erzeugt sein.
 * Seit 1.4.2: Bei kostenlosen Anmeldungen (Gutschein eingelöst, keine Zahlung, z. B. Vorstand)
 * füllt das Plugin die leeren Platzhalter {payment.summary}, {payment.payment_total} und
 * {payment.payment_method} in Bestätigung und Mail mit einem zweisprachigen Text.
 * Seit 1.4.3: Smartcode {sjn_vorstand_hinweis} für Bestätigung und Mail. Er zeigt den
 * Vorstandshinweis nur bei kostenlosen Anmeldungen und ist sonst leer.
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

/* ---------- Vorstands-Abgleich mit EasyVerein (seit 1.4.0) ---------- */

const SJN_EV_API         = 'https://easyverein.com/api/v2.0/';
const SJN_BOARD_GROUP    = 'Vorstand';
const SJN_BOARD_SUFFIX   = ' Vorstand';
const SJN_BOARD_MAX      = 20;
const SJN_DEFAULT_AMOUNT = 10;
const SJN_SYNC_HOOK      = 'hkc_sjn_vorstand_sync';
const SJN_SYNC_STATUS    = 'hkc_sjn_vorstand_sync_status';
const SJN_SYNC_VERSION   = 'hkc_sjn_vorstand_sync_version';
const SJN_TOKEN_STORE    = 'hkc_sjn_ev_token_store';
const SJN_TOKEN_MAX_AGE  = 14 * DAY_IN_SECONDS;

/** Token aus wp-config.php, Leerzeichen und ein vorangestelltes "Bearer" entfernt. */
function sjn_ev_config_token() {
	if ( ! defined( 'HKC_EASYVEREIN_TOKEN' ) || ! HKC_EASYVEREIN_TOKEN ) {
		return '';
	}
	return trim( preg_replace( '/^\s*Bearer\s+/i', '', (string) HKC_EASYVEREIN_TOKEN ) );
}

/** Gespeicherter (erneuerter) Token, solange in wp-config.php derselbe Ausgangstoken steht. */
function sjn_ev_store() {
	$base  = sjn_ev_config_token();
	$store = get_option( SJN_TOKEN_STORE );
	if ( '' === $base ) {
		return null;
	}
	if ( ! is_array( $store ) || ( $store['base'] ?? '' ) !== hash( 'sha256', $base ) ) {
		$store = array( 'base' => hash( 'sha256', $base ), 'token' => $base, 'since' => time() );
		update_option( SJN_TOKEN_STORE, $store, false );
	}
	return $store;
}

function sjn_ev_token() {
	$store = sjn_ev_store();
	return $store ? (string) $store['token'] : '';
}

/** HTTP-Status einer kleinen Testabfrage mit diesem Token. */
function sjn_ev_probe( $token ) {
	$response = wp_remote_get( SJN_EV_API . 'member-group?limit=1&query=' . rawurlencode( '{id}' ), array(
		'timeout' => 15,
		'headers' => array( 'Authorization' => 'Bearer ' . $token ),
	) );
	return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
}

/**
 * Token bei EasyVerein erneuern, wenn verlangt oder seit dem Eintragen älter als 14 Tage.
 * Der neue Token wird erst nach erfolgreicher Testabfrage gespeichert; Fehler brechen den Abgleich nicht ab.
 */
function sjn_ev_maybe_refresh( $needed ) {
	$store = sjn_ev_store();
	if ( ! $store || ( ! $needed && time() - (int) $store['since'] < SJN_TOKEN_MAX_AGE ) ) {
		return '';
	}
	$response = wp_remote_get( SJN_EV_API . 'refresh-token', array(
		'timeout' => 15,
		'headers' => array( 'Authorization' => 'Bearer ' . $store['token'] ),
	) );
	$token = '';
	if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		foreach ( array( 'Bearer', 'token', 'key' ) as $k ) {
			if ( is_array( $data ) && ! empty( $data[ $k ] ) && is_string( $data[ $k ] ) ) {
				$token = trim( $data[ $k ] );
				break;
			}
		}
	}
	if ( preg_match( '/^[A-Za-z0-9]{20,}$/', $token ) && 200 === sjn_ev_probe( $token ) ) {
		$store['token'] = $token;
		$store['since'] = time();
		update_option( SJN_TOKEN_STORE, $store, false );
		return 'Token erneuert';
	}
	if ( 401 === sjn_ev_probe( $store['token'] ) ) {
		return 'Token erneuern nötig – bitte neuen Token in wp-config.php eintragen';
	}
	return 'Token-Erneuerung fehlgeschlagen, bisheriger Token bleibt';
}

/** Alle Seiten einer EasyVerein-Liste lesen; WP_Error bei jedem Fehler. */
function sjn_ev_get_all( $path ) {
	$url   = SJN_EV_API . $path;
	$items = array();
	for ( $page = 0; $url && $page < 50; $page++ ) {
		$response = wp_remote_get( $url, array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . sjn_ev_token() ),
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'sjn_ev', 'EasyVerein nicht erreichbar: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'sjn_ev', 'EasyVerein antwortet mit HTTP ' . $code );
		}
		if ( 'true' === strtolower( (string) wp_remote_retrieve_header( $response, 'tokenRefreshNeeded' ) ) ) {
			$GLOBALS['sjn_ev_refresh_needed'] = true;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return new WP_Error( 'sjn_ev', 'Unerwartete Antwort von EasyVerein' );
		}
		$items = array_merge( $items, $data['results'] );
		$url   = empty( $data['next'] ) ? '' : (string) $data['next'];
	}
	if ( $url ) {
		return new WP_Error( 'sjn_ev', 'Zu viele Seiten in der EasyVerein-Antwort' );
	}
	return $items;
}

/** Mitgliedsnummern (bzw. "ID<EasyVerein-ID>") der aktuellen Vorstandsmitglieder. */
function sjn_board_refs() {
	$groups = sjn_ev_get_all( 'member-group?limit=100&query=' . rawurlencode( '{id,name}' ) );
	if ( is_wp_error( $groups ) ) {
		return $groups;
	}
	$group_id = null;
	foreach ( $groups as $g ) {
		if ( isset( $g['name'] ) && 0 === strcasecmp( trim( $g['name'] ), SJN_BOARD_GROUP ) ) {
			$group_id = $g['id'];
		}
	}
	if ( null === $group_id ) {
		return new WP_Error( 'sjn_ev', 'Gruppe "' . SJN_BOARD_GROUP . '" in EasyVerein nicht gefunden' );
	}

	$query   = '{id,membershipNumber,resignationDate,_isApplication,memberGroups{memberGroup{id}}}';
	$members = sjn_ev_get_all( 'member?limit=100&query=' . rawurlencode( $query ) );
	if ( is_wp_error( $members ) ) {
		return $members;
	}
	$today = wp_date( 'Y-m-d' );
	$refs  = array();
	foreach ( $members as $m ) {
		if ( ! empty( $m['_isApplication'] ) ) {
			continue;
		}
		if ( ! empty( $m['resignationDate'] ) && substr( $m['resignationDate'], 0, 10 ) <= $today ) {
			continue;
		}
		$in_group = false;
		foreach ( (array) ( $m['memberGroups'] ?? array() ) as $mg ) {
			if ( isset( $mg['memberGroup']['id'] ) && $mg['memberGroup']['id'] == $group_id ) {
				$in_group = true;
			}
		}
		if ( $in_group ) {
			$refs[] = ! empty( $m['membershipNumber'] ) ? (string) $m['membershipNumber'] : 'ID' . $m['id'];
		}
	}
	return $refs;
}

function sjn_sync_status( $ok, $message, $changed = array() ) {
	update_option( SJN_SYNC_STATUS, array(
		'time'    => current_time( 'mysql' ),
		'ok'      => $ok,
		'message' => $message,
		'changed' => $changed,
	), false );
}

/** Abgleich: Vorstands-Coupons auf 100 %, ehemalige zurück auf 10 €. */
function sjn_sync_board() {
	if ( '' === sjn_ev_token() ) {
		sjn_sync_status( false, 'Kein Token (HKC_EASYVEREIN_TOKEN) eingetragen, Abgleich nicht aktiv' );
		return;
	}
	$table = sjn_coupon_table();
	if ( ! $table ) {
		sjn_sync_status( false, 'Coupon-Tabelle von Fluent Forms nicht gefunden' );
		return;
	}
	$refs = sjn_board_refs();
	if ( is_wp_error( $refs ) ) {
		sjn_sync_status( false, $refs->get_error_message() . ' – nichts geändert' );
		return;
	}
	if ( count( $refs ) < 1 || count( $refs ) > SJN_BOARD_MAX ) {
		sjn_sync_status( false, 'Unplausible Gruppengröße (' . count( $refs ) . ') – nichts geändert' );
		return;
	}

	global $wpdb;
	$coupons = $wpdb->get_results( "SELECT id, title, coupon_type, amount, status FROM {$table} WHERE title LIKE 'SJN %'" );
	$board   = array_flip( $refs );
	$changed = array();
	foreach ( $coupons as $c ) {
		if ( 'active' !== $c->status || ! preg_match( '/^SJN (\S+)( Vorstand)?$/', trim( $c->title ), $t ) ) {
			continue;
		}
		$ref        = $t[1];
		$has_suffix = ! empty( $t[2] );
		$is_board   = isset( $board[ $ref ] );
		$is_free    = 'percent' === $c->coupon_type && 100 == $c->amount;
		$data       = null;
		if ( $is_board && ( ! $is_free || ! $has_suffix ) ) {
			$data = array( 'coupon_type' => 'percent', 'amount' => 100, 'title' => 'SJN ' . $ref . SJN_BOARD_SUFFIX );
		} elseif ( ! $is_board && $has_suffix ) {
			$data = array( 'coupon_type' => 'fixed', 'amount' => SJN_DEFAULT_AMOUNT, 'title' => 'SJN ' . $ref );
		}
		if ( $data ) {
			$data['updated_at'] = current_time( 'mysql' );
			$wpdb->update( $table, $data, array( 'id' => $c->id ) );
			$changed[] = (int) $c->id;
		}
	}
	$note = sjn_ev_maybe_refresh( ! empty( $GLOBALS['sjn_ev_refresh_needed'] ) );
	sjn_sync_status( true, count( $refs ) . ' Vorstandsmitglieder, ' . count( $changed ) . ' Coupons geändert' . ( $note ? ', ' . $note : '' ), $changed );
}

add_action( SJN_SYNC_HOOK, 'sjn_sync_board' );

function sjn_schedule_sync() {
	if ( ! wp_next_scheduled( SJN_SYNC_HOOK ) ) {
		$next = new DateTime( 'tomorrow 03:00', wp_timezone() );
		wp_schedule_event( $next->getTimestamp(), 'daily', SJN_SYNC_HOOK );
	}
}

// Täglich planen und nach dem Aktivieren bzw. Ersetzen der Plugin-Datei einmal abgleichen.
add_action( 'init', function () {
	sjn_schedule_sync();
	if ( get_option( SJN_SYNC_VERSION ) !== '1.4.1' ) {
		update_option( SJN_SYNC_VERSION, '1.4.1', false );
		wp_schedule_single_event( time() + 10, SJN_SYNC_HOOK );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( SJN_SYNC_HOOK );
	delete_option( SJN_SYNC_VERSION );
	delete_option( SJN_TOKEN_STORE );
} );

// Button "Jetzt abgleichen" und letzter Lauf in der Plugin-Liste.
add_filter( 'plugin_row_meta', function ( $meta, $file ) {
	if ( plugin_basename( __FILE__ ) !== $file || ! current_user_can( 'manage_options' ) ) {
		return $meta;
	}
	$status = get_option( SJN_SYNC_STATUS );
	$meta[] = $status
		? esc_html( 'Vorstands-Abgleich ' . $status['time'] . ': ' . ( $status['ok'] ? 'OK, ' : 'Fehler, ' ) . $status['message'] )
		: 'Vorstands-Abgleich: noch nicht gelaufen';
	$url    = wp_nonce_url( admin_url( 'admin-post.php?action=sjn_sync_board' ), 'sjn_sync_board' );
	$meta[] = '<a href="' . esc_url( $url ) . '">Jetzt abgleichen</a>';
	return $meta;
}, 10, 2 );

add_action( 'admin_post_sjn_sync_board', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_sync_board' );
	sjn_sync_board();
	wp_safe_redirect( admin_url( 'plugins.php' ) );
	exit;
} );

/* ---------- Kostenlose Anmeldungen: Zahlungs-Platzhalter füllen (seit 1.4.2) ---------- */

const SJN_FREE_TOTAL  = '0,00 € (kostenfrei / free of charge)';
const SJN_FREE_METHOD = 'keine Zahlung nötig / no payment required';

const SJN_BOARD_NOTE  = '<p><strong style="color:#7c1726">Vorstandsmitglieder: Bei einem Gesamtbetrag von 0,00 € ist nichts zu überweisen. / Board members: If the total is €0.00, no transfer is required.</strong></p>';

/** Antwortdaten des Eintrags, wenn es eine kostenlose Anmeldung in Formular 30 mit eingelöstem Gutschein ist, sonst null. */
function sjn_free_entry_response( $parser ) {
	if ( ! is_object( $parser ) && ! is_string( $parser ) ) {
		return null;
	}
	$form  = is_callable( array( $parser, 'getForm' ) ) ? $parser::getForm() : null;
	$entry = is_callable( array( $parser, 'getEntry' ) ) ? $parser::getEntry() : null;
	if ( ! is_object( $form ) || ! is_object( $entry ) || (int) $form->id !== SJN_FORM_ID || ! empty( $entry->payment_total ) ) {
		return null;
	}
	$response = is_string( $entry->response ) ? json_decode( $entry->response, true ) : (array) $entry->response;
	return ( is_array( $response ) && sjn_applied_coupons( $response ) ) ? $response : null;
}

add_filter( 'fluentform/payment_smartcode', function ( $value, $property = '', $parser = null ) {
	if ( '' !== trim( wp_strip_all_tags( (string) $value ) ) || ! in_array( $property, array( 'summary', 'payment_total', 'payment_method' ), true ) ) {
		return $value;
	}
	$response = sjn_free_entry_response( $parser );
	if ( null === $response ) {
		return $value;
	}
	if ( 'payment_method' === $property ) {
		return esc_html( SJN_FREE_METHOD );
	}
	if ( 'summary' === $property && ! empty( $response['payment_input'] ) && is_string( $response['payment_input'] ) ) {
		return esc_html( $response['payment_input'] ) . ': ' . esc_html( SJN_FREE_TOTAL );
	}
	return esc_html( SJN_FREE_TOTAL );
}, 20, 3 );

// {sjn_vorstand_hinweis}: Hinweis nur bei kostenlosen Anmeldungen, sonst leer.
add_filter( 'fluentform/shortcode_parser_callback_sjn_vorstand_hinweis', function ( $value = '', $parser = null ) {
	return null === sjn_free_entry_response( $parser ) ? '' : SJN_BOARD_NOTE;
}, 10, 2 );

// Smartcode in der Auswahl der Formular-Einstellungen anbieten.
add_filter( 'fluentform/form_settings_smartcodes', function ( $groups, $form = null ) {
	if ( is_array( $groups ) && is_object( $form ) && (int) $form->id === SJN_FORM_ID ) {
		$groups[] = array(
			'title'      => 'San-Ju-Nen',
			'shortcodes' => array( '{sjn_vorstand_hinweis}' => 'Vorstandshinweis (nur bei 0 €)' ),
		);
	}
	return $groups;
}, 10, 2 );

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
