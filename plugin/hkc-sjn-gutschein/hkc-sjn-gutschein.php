<?php
/**
 * Plugin Name: HKC San-Ju-Nen Gutschein
 * Description: Persönliche Mitglieder-Gutscheincodes für Fluent-Forms-Anmeldungen mit Bezahlung: Mitgliederrabatt je Formular zuschaltbar, Vorstand bei Veranstaltungen kostenfrei, jeder Code einmal pro Veranstaltung. Codes kommen aus EasyVerein (erzeugt vom HKC Portal), die Website liest nur.
 * Version: 2.2.0
 * Author: HKC Magdeburg-Barleben e.V.
 * Requires PHP: 7.0
 */

/*
 * Überblick (2.0.0)
 *  - Jedes Mitglied hat einen persönlichen Dauer-Code (Coupon-Titel "SJN <Mitgliedsnummer>" bzw. "SJN ID<EasyVerein-ID>").
 *  - Einstellungsseite "HKC Gutscheine": je Formular mit Bezahlung die Haken "Veranstaltung (Vorstand frei)" und
 *    "Mitgliederrabatt"; Rabattbetrag global (Standard 10 €). Shop-Formulare (z. B. Bestellungen) bleiben ohne Haken.
 *  - Vorstands-Coupons (100 %) gelten in allen Veranstaltungs-Formularen, Mitglieder-Coupons nur in Formularen mit Rabatt-Haken.
 *  - Sperre pro Formular: Ein Code wird abgelehnt, wenn im selben Formular schon ein Eintrag (nicht im Papierkorb)
 *    mit diesem Code existiert, der bezahlt ist, per Rechnung läuft oder 0 € kostet. Abgebrochene PayPal-Versuche zählen nicht.
 *    Coupons werden nach dem Einlösen nicht mehr deaktiviert; "inaktiv" heißt jetzt: Mitglied gekündigt oder von Hand gesperrt.
 *  - Nächtlicher Abgleich (ca. 03:00) mit EasyVerein: Vorstand 100 %, übrige 10 € (bzw. eingestellter Betrag), Coupons
 *    gekündigter Mitglieder inaktiv. (Bis 2.1.0 vergab die Website auch neue Codes; seit 2.2.0 macht das das HKC Portal.)
 *  - Token aus HKC_EASYVEREIN_TOKEN (wp-config.php), wird automatisch erneuert (seit 1.4.1).
 *  - Kostenlose Anmeldungen: Zahlungs-Platzhalter werden gefüllt, Smartcode {sjn_vorstand_hinweis} (seit 1.4.2/1.4.3).
 *  - Seit 2.1.0: Das Gutscheinfeld schreibt groß und löst automatisch ein (auf jeder Seite, für alle Formulare mit
 *    Haken); die Einstellungsseite warnt bei Formularen ohne Gutscheinfeld oder ohne Bezahlung.
 *
 * Seit 2.2.0 (Übergabe an das HKC Portal): Die Website erzeugt keine Codes mehr und schreibt nichts nach EasyVerein.
 *  - Nachts (nur lesend) wird das EV-Feld "Gutscheincode" aller Mitglieder gelesen und als FF-Coupon gespiegelt
 *    (Code normalisiert: Großbuchstaben, nur A–Z/0–9; Titel neuer Coupons "HKC <Nr>"). Geänderter Code: alter Coupon
 *    inaktiv, neuer Coupon. Ausgetretene/Anträge: inaktiv. Grenzen: >50 neue nur per Klick; liefert EV <90 % der
 *    bekannten Aktiven, keine Deaktivierungen.
 *  - Beim Einlösen eines unbekannten Codes: Abfrage aus 5-Minuten-Cache bzw. (höchstens einmal je 5 Minuten) frisch
 *    aus EV; gültig -> Coupon sofort anlegen; sonst "Dieser Gutscheincode ist unbekannt."
 *  - Doppelklick-Schutz: Tabelle {prefix}hkc_sjn_redemptions mit UNIQUE(code, form_id) plus kurzer Mutex.
 *
 * Später nachrüstbar, Betrag pro Formular: Fluent Forms rechnet serverseitig in
 * PaymentAction::applyDiscountCodes() mit $coupon->amount aus CouponModel::getValidCoupons() (FF Pro), ohne Filter.
 * Ein eigener Betrag pro Formular bräuchte einen Eingriff dort und in der AJAX-Antwort von fluentform_apply_coupon (FF Pro).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SJN_PLUGIN_VERSION  = '2.2.0';
const SJN_LEGACY_FORM_ID  = 30;
const SJN_USED_MESSAGE    = 'Dieser Gutscheincode wurde bereits eingelöst.';
const SJN_SETTINGS_OPTION = 'hkc_sjn_settings';
const SJN_LOG_OPTION      = 'hkc_sjn_sync_log';
const SJN_MIGRATED_OPTION = 'hkc_sjn_migrated_200';
const SJN_MISSING_OPTION  = 'hkc_sjn_missing_codes';
const SJN_EV_FIELD_ID     = 603666432;
const SJN_MAX_NEW         = 50;
const SJN_NO_FORM         = '0'; // Platzhalter, damit die Liste erlaubter Formulare nie leer ist
const SJN_TEST_CODE       = 'SJNTEST01';
const SJN_SYNC_LOCK       = 'hkc_sjn_sync_lock';
const SJN_EV_CACHE        = 'hkc_sjn_ev_codes';      // Transient: Codes aus EV (5 Minuten)
const SJN_EV_FRESH_LOCK   = 'hkc_sjn_ev_fresh_lock'; // Transient: frisches Laden höchstens alle 5 Minuten
const SJN_UNKNOWN_MESSAGE = 'Dieser Gutscheincode ist unbekannt.';
const SJN_BUSY_MESSAGE    = 'Dieser Gutscheincode wird gerade verarbeitet. Bitte in einer Minute erneut versuchen.';

/* ---------- Einstellungen ---------- */

function sjn_settings() {
	$s = get_option( SJN_SETTINGS_OPTION );
	if ( ! is_array( $s ) ) {
		$s = array( 'event_forms' => array( SJN_LEGACY_FORM_ID ), 'member_forms' => array( SJN_LEGACY_FORM_ID ), 'amount' => 10 );
	}
	$s['event_forms']  = array_values( array_unique( array_map( 'intval', (array) ( $s['event_forms'] ?? array() ) ) ) );
	$s['member_forms'] = array_values( array_unique( array_map( 'intval', (array) ( $s['member_forms'] ?? array() ) ) ) );
	$s['amount']       = max( 0, (float) ( $s['amount'] ?? 10 ) );
	return $s;
}

/** IDs aller Fluent-Forms-Formulare mit Bezahlung. */
function sjn_paid_form_ids() {
	global $wpdb;
	$ids = $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}fluentform_forms WHERE has_payment = 1" );
	return array_map( 'intval', (array) $ids );
}

/* ---------- Gemeinsame Helfer ---------- */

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

/** Coupon-Einstellungen lesen; merkt sich, ob sie als JSON oder serialisiert gespeichert sind. */
function sjn_coupon_settings_decode( $raw ) {
	$json = json_decode( (string) $raw, true );
	if ( is_array( $json ) ) {
		return array( $json, 'json' );
	}
	$ser = maybe_unserialize( $raw );
	return array( is_array( $ser ) ? $ser : array(), 'serialize' );
}

function sjn_coupon_settings_encode( $settings, $format ) {
	return 'json' === $format ? wp_json_encode( $settings ) : maybe_serialize( $settings );
}

/** Referenz aus dem Coupon-Titel ("SJN <Nr>" oder "HKC <Nr>", optional " Vorstand"): Mitgliedsnummer bzw. "ID<EV-ID>", sonst null. */
function sjn_title_ref( $title ) {
	return preg_match( '/^(?:SJN|HKC) (\S+)( Vorstand)?$/', trim( (string) $title ), $t ) ? $t[1] : null;
}

/** Präfix des Coupon-Titels ("SJN" oder "HKC"), sonst ''. */
function sjn_title_prefix( $title ) {
	return preg_match( '/^(SJN|HKC) /', trim( (string) $title ), $t ) ? $t[1] : '';
}

/** Code normalisieren: Großbuchstaben, nur A–Z und 0–9. */
function sjn_normalize_code( $code ) {
	return preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $code ) );
}

/** True, wenn der Coupon zu diesem Plugin gehört (persönlicher Code oder Test-Code). */
function sjn_is_own_coupon( $title, $code ) {
	return null !== sjn_title_ref( $title ) || SJN_TEST_CODE === $code;
}

/* ---------- 1) Sperre pro Formular ---------- */

function sjn_redemptions_table() {
	global $wpdb;
	return $wpdb->prefix . 'hkc_sjn_redemptions';
}

/** Tabelle der Einlösungen anlegen (UNIQUE je Code und Formular). */
function sjn_install_redemptions() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = sjn_redemptions_table();
	dbDelta( "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		code varchar(64) NOT NULL,
		form_id bigint(20) unsigned NOT NULL,
		entry_id bigint(20) unsigned NOT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY code_form (code,form_id),
		KEY entry_id (entry_id)
	) {$wpdb->get_charset_collate()};" );
}

/** True, wenn der Code im selben Formular schon in einem zählenden Eintrag eingelöst wurde. */
function sjn_code_already_used( $code, $form_id ) {
	global $wpdb;
	$table = sjn_redemptions_table();
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table
		&& $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE code = %s AND form_id = %d", $code, (int) $form_id ) ) ) {
		return true;
	}
	// Hauptprüfung über die Einträge (wie seit 1.3.0).
	$like = '%' . $wpdb->esc_like( $code ) . '%';
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT payment_method, payment_status, response FROM {$wpdb->prefix}fluentform_submissions
		 WHERE form_id = %d AND status != 'trashed' AND response LIKE %s",
		(int) $form_id,
		$like
	) );
	foreach ( (array) $rows as $row ) {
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

add_filter( 'fluentform/validation_errors', function ( $errors, $form_data = array(), $form = null, $fields = array() ) {
	if ( ! is_object( $form ) || ! is_array( $form_data ) ) {
		return $errors;
	}
	$codes = sjn_applied_coupons( $form_data );
	$table = sjn_coupon_table();
	if ( ! $codes || ! $table ) {
		return $errors;
	}
	global $wpdb;
	foreach ( $codes as $code ) {
		// Nur unsere Coupons prüfen (persönliche Codes und der Test-Code); andere Rabattcodes bleiben unberührt.
		$coupon = $wpdb->get_row( $wpdb->prepare( "SELECT status, title FROM {$table} WHERE code = %s LIMIT 1", $code ) );
		if ( ! $coupon || ! sjn_is_own_coupon( $coupon->title, $code ) ) {
			continue;
		}
		if ( 'active' !== $coupon->status || sjn_code_already_used( $code, $form->id ) ) {
			$errors['payment-coupon'] = array( SJN_USED_MESSAGE );
			break;
		}
		// Kurzer Mutex gegen gleichzeitiges Absenden; nur setzen, wenn sonst alles gültig ist.
		$mutex = 'hkc_sjn_mx_' . md5( $code . '|' . (int) $form->id );
		if ( get_transient( $mutex ) ) {
			$errors['payment-coupon'] = array( SJN_BUSY_MESSAGE );
			break;
		}
		if ( empty( $errors ) ) {
			set_transient( $mutex, 1, 30 );
		}
	}
	return $errors;
}, 10, 4 );

/** Einlösung vermerken, wenn der Eintrag zählt (Rechnung bzw. ohne Zahlung sofort, PayPal erst bezahlt). */
function sjn_record_redemption( $entry_id ) {
	global $wpdb;
	$entry = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, form_id, status, payment_method, payment_status, response FROM {$wpdb->prefix}fluentform_submissions WHERE id = %d",
		(int) $entry_id
	) );
	if ( ! $entry || 'trashed' === $entry->status || ( 'paypal' === $entry->payment_method && 'paid' !== $entry->payment_status ) ) {
		return;
	}
	$response = json_decode( $entry->response, true );
	$table    = sjn_redemptions_table();
	foreach ( is_array( $response ) ? sjn_applied_coupons( $response ) : array() as $code ) {
		$wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$table} (code, form_id, entry_id, created_at) VALUES (%s, %d, %d, %s)",
			$code, (int) $entry->form_id, (int) $entry->id, current_time( 'mysql' )
		) );
		delete_transient( 'hkc_sjn_mx_' . md5( $code . '|' . (int) $entry->form_id ) );
	}
}

function sjn_forget_redemptions( $entry_ids ) {
	global $wpdb;
	foreach ( (array) $entry_ids as $id ) {
		$wpdb->delete( sjn_redemptions_table(), array( 'entry_id' => (int) $id ), array( '%d' ) );
	}
}

add_action( 'fluentform/submission_inserted', function ( $insert_id, $form_data = array(), $form = null ) {
	sjn_record_redemption( $insert_id );
}, 20, 3 );

add_action( 'fluentform/after_payment_status_change', function ( $status, $submission = null ) {
	if ( 'paid' === $status && is_object( $submission ) && ! empty( $submission->id ) ) {
		sjn_record_redemption( $submission->id );
	}
}, 10, 2 );

// Papierkorb bzw. Löschen gibt den Code für dieses Formular wieder frei; Wiederherstellen sperrt ihn erneut.
add_action( 'fluentform/after_submission_status_update', function ( $entry_id, $status = '' ) {
	if ( 'trashed' === $status ) {
		sjn_forget_redemptions( array( $entry_id ) );
	} else {
		sjn_record_redemption( $entry_id );
	}
}, 10, 2 );
add_action( 'fluentform/before_deleting_entries', function ( $entry_ids, $form_id = 0 ) {
	sjn_forget_redemptions( $entry_ids );
}, 10, 2 );
add_action( 'fluentform/submission_deleted', function ( $entry_id ) {
	sjn_forget_redemptions( array( $entry_id ) );
}, 10, 1 );

// Unbekannte Codes: deutsche Meldung statt der englischen Standardmeldung von FF Pro.
add_filter( 'fluentform/coupon_general_failure_message', function ( $message, $form_id = 0 ) {
	return SJN_UNKNOWN_MESSAGE;
}, 10, 2 );

/** Einfache Bremse je IP: höchstens $max Ereignisse pro Minute. */
function sjn_ip_throttled( $bucket, $max ) {
	$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	$key = 'hkc_sjn_rl_' . $bucket . '_' . md5( $ip );
	$n   = (int) get_transient( $key );
	if ( $n >= $max ) {
		return true;
	}
	set_transient( $key, $n + 1, MINUTE_IN_SECONDS );
	return false;
}

/**
 * Vorprüfung beim Einlösen: läuft vor dem AJAX-Handler von FF Pro (CouponController::validateCoupon, Priorität 10).
 * - normalisiert den Code und reicht ihn so an FF weiter,
 * - legt für ein gültiges EV-Mitglied mit noch unbekanntem Code den Coupon sofort an,
 * - lehnt im selben Formular schon eingelöste eigene Codes ab (HTTP 423, {"message": …}, wie FF).
 */
function sjn_precheck_apply_coupon() {
	$raw     = isset( $_REQUEST['coupon'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['coupon'] ) ) : '';
	$code    = sjn_normalize_code( $raw );
	$form_id = isset( $_REQUEST['form_id'] ) ? intval( $_REQUEST['form_id'] ) : 0;
	$table   = sjn_coupon_table();
	if ( '' === $code || ! $form_id || ! $table ) {
		return;
	}
	$_REQUEST['coupon'] = $code;
	$_POST['coupon']    = $code;
	global $wpdb;
	$coupon = $wpdb->get_row( $wpdb->prepare( "SELECT status, title FROM {$table} WHERE code = %s LIMIT 1", $code ) );
	if ( ! $coupon ) {
		if ( sjn_ip_throttled( 'unknown', 5 ) ) {
			wp_send_json( array( 'message' => 'Zu viele Versuche. Bitte in einer Minute erneut versuchen.' ), 429 );
		}
		if ( ! sjn_create_coupon_from_ev( $code ) ) {
			wp_send_json( array( 'message' => SJN_UNKNOWN_MESSAGE ), 423 );
		}
		return; // Coupon angelegt, FF prüft und löst ein.
	}
	if ( sjn_is_own_coupon( $coupon->title, $code ) && sjn_code_already_used( $code, $form_id ) ) {
		wp_send_json( array( 'message' => SJN_USED_MESSAGE ), 423 );
	}
}

add_action( 'wp_ajax_fluentform_apply_coupon', 'sjn_precheck_apply_coupon', 1 );
add_action( 'wp_ajax_nopriv_fluentform_apply_coupon', 'sjn_precheck_apply_coupon', 1 );

/* ---------- 2) EasyVerein-Zugriff (Token seit 1.4.0, Erneuerung seit 1.4.1) ---------- */

const SJN_EV_API         = 'https://easyverein.com/api/v2.0/';
const SJN_BOARD_GROUP    = 'Vorstand';
const SJN_BOARD_SUFFIX   = ' Vorstand';
const SJN_BOARD_MAX      = 20;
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

/** Lesende HTTP-Anfrage (GET) an EasyVerein; array( status, daten ) oder WP_Error. Seit 2.2.0 schreibt das Plugin nichts nach EasyVerein. */
function sjn_ev_request( $path, $token = null ) {
	$args = array(
		'method'  => 'GET',
		'timeout' => 15,
		'headers' => array(
			'Authorization' => 'Bearer ' . ( null === $token ? sjn_ev_token() : $token ),
			'Content-Type'  => 'application/json',
		),
	);
	$response = wp_remote_request( SJN_EV_API . $path, $args );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'sjn_ev', 'EasyVerein nicht erreichbar: ' . $response->get_error_message() );
	}
	if ( 'true' === strtolower( (string) wp_remote_retrieve_header( $response, 'tokenRefreshNeeded' ) ) ) {
		$GLOBALS['sjn_ev_refresh_needed'] = true;
	}
	return array( (int) wp_remote_retrieve_response_code( $response ), json_decode( wp_remote_retrieve_body( $response ), true ) );
}

/** Alle Seiten einer EasyVerein-Liste lesen; WP_Error bei jedem Fehler. */
function sjn_ev_get_all( $path ) {
	$url   = $path;
	$items = array();
	for ( $page = 0; $url && $page < 50; $page++ ) {
		$res = sjn_ev_request( $url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		list( $code, $data ) = $res;
		if ( 200 !== $code ) {
			return new WP_Error( 'sjn_ev', 'EasyVerein antwortet mit HTTP ' . $code );
		}
		if ( ! is_array( $data ) || ! isset( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return new WP_Error( 'sjn_ev', 'Unerwartete Antwort von EasyVerein' );
		}
		$items = array_merge( $items, $data['results'] );
		$next  = empty( $data['next'] ) ? '' : (string) $data['next'];
		$url   = ( '' !== $next && 0 === strpos( $next, SJN_EV_API ) ) ? substr( $next, strlen( SJN_EV_API ) ) : '';
		if ( '' !== $next && '' === $url ) {
			return new WP_Error( 'sjn_ev', 'Unerwartete Folgeseite von EasyVerein' );
		}
	}
	if ( $url ) {
		return new WP_Error( 'sjn_ev', 'Zu viele Seiten in der EasyVerein-Antwort' );
	}
	return $items;
}

/** HTTP-Status einer kleinen Testabfrage mit diesem Token. */
function sjn_ev_probe( $token ) {
	$res = sjn_ev_request( 'member-group?limit=1&query=' . rawurlencode( '{id}' ), $token );
	return is_wp_error( $res ) ? 0 : $res[0];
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
	$res   = sjn_ev_request( 'refresh-token', $store['token'] );
	$token = '';
	if ( ! is_wp_error( $res ) && 200 === $res[0] && is_array( $res[1] ) ) {
		foreach ( array( 'Bearer', 'token', 'key' ) as $k ) {
			if ( ! empty( $res[1][ $k ] ) && is_string( $res[1][ $k ] ) ) {
				$token = trim( $res[1][ $k ] );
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

/* ---------- 3) Abgleich mit EasyVerein (nur lesend) ---------- */

/**
 * Mitglieder und Gutscheincodes aus EasyVerein.
 * array( 'active' => [ref => ev-id], 'inactive' => [ref => ev-id], 'board' => [ref => true], 'codes' => [ref => code] )
 * "inactive" sind Ausgetretene und Anträge; Codes sind normalisiert.
 */
function sjn_ev_members() {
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
	$query   = '{id,membershipNumber,resignationDate,_isApplication,memberGroups{memberGroup{id}},customFields{value,customField{id}}}';
	$members = sjn_ev_get_all( 'member?limit=100&query=' . rawurlencode( $query ) );
	if ( is_wp_error( $members ) ) {
		return $members;
	}
	$today = wp_date( 'Y-m-d' );
	$out   = array( 'active' => array(), 'inactive' => array(), 'board' => array(), 'codes' => array() );
	foreach ( $members as $m ) {
		if ( empty( $m['id'] ) ) {
			continue;
		}
		$ref = ! empty( $m['membershipNumber'] ) ? (string) $m['membershipNumber'] : 'ID' . $m['id'];
		foreach ( (array) ( $m['customFields'] ?? array() ) as $cf ) {
			if ( isset( $cf['customField']['id'] ) && (int) $cf['customField']['id'] === SJN_EV_FIELD_ID ) {
				$code = sjn_normalize_code( $cf['value'] ?? '' );
				if ( '' !== $code ) {
					$out['codes'][ $ref ] = $code;
				}
			}
		}
		if ( ! empty( $m['_isApplication'] ) || ( ! empty( $m['resignationDate'] ) && substr( $m['resignationDate'], 0, 10 ) <= $today ) ) {
			$out['inactive'][ $ref ] = (int) $m['id'];
			continue;
		}
		$out['active'][ $ref ] = (int) $m['id'];
		foreach ( (array) ( $m['memberGroups'] ?? array() ) as $mg ) {
			if ( isset( $mg['memberGroup']['id'] ) && $mg['memberGroup']['id'] == $group_id ) {
				$out['board'][ $ref ] = true;
			}
		}
	}
	return $out;
}

/** EV-Daten mit 5-Minuten-Cache; $fresh lädt neu (höchstens einmal je 5 Minuten). */
function sjn_ev_members_cached( $fresh = false ) {
	$data = get_transient( SJN_EV_CACHE );
	if ( is_array( $data ) && ! $fresh ) {
		return $data;
	}
	if ( $fresh && get_transient( SJN_EV_FRESH_LOCK ) ) {
		return is_array( $data ) ? $data : null;
	}
	set_transient( SJN_EV_FRESH_LOCK, 1, 5 * MINUTE_IN_SECONDS );
	$ev = sjn_ev_members();
	if ( is_wp_error( $ev ) ) {
		return is_array( $data ) ? $data : null;
	}
	set_transient( SJN_EV_CACHE, $ev, 5 * MINUTE_IN_SECONDS );
	return $ev;
}

/** Erlaubte Formulare: Vorstand bzw. Mitglieder; nie leer. */
function sjn_allowed_forms() {
	$settings   = sjn_settings();
	$paid_forms = sjn_paid_form_ids();
	$board_ids  = array_values( array_intersect( $settings['event_forms'], $paid_forms ) );
	$member_ids = array_values( array_intersect( $settings['member_forms'], $paid_forms ) );
	return array(
		'board'  => $board_ids ? array_map( 'strval', $board_ids ) : array( SJN_NO_FORM ),
		'member' => $member_ids ? array_map( 'strval', $member_ids ) : array( SJN_NO_FORM ),
		'amount' => $settings['amount'],
	);
}

/** Coupon für ein Mitglied anlegen (Einstellungen eines bestehenden eigenen Coupons als Vorlage). */
function sjn_insert_coupon( $table, $ref, $code, $is_board, $allowed ) {
	global $wpdb;
	$template = $wpdb->get_row( "SELECT * FROM {$table} WHERE (title LIKE 'SJN %' OR title LIKE 'HKC %') AND coupon_type = 'fixed' ORDER BY id ASC LIMIT 1", ARRAY_A );
	if ( ! $template || $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE code = %s", $code ) ) ) {
		return false;
	}
	list( $cs, $format ) = sjn_coupon_settings_decode( $template['settings'] );
	$cs['allowed_form_ids'] = $is_board ? $allowed['board'] : $allowed['member'];
	$now = current_time( 'mysql' );
	$row = $template;
	unset( $row['id'] );
	$row['title']       = 'HKC ' . $ref . ( $is_board ? SJN_BOARD_SUFFIX : '' );
	$row['code']        = $code;
	$row['coupon_type'] = $is_board ? 'percent' : 'fixed';
	$row['amount']      = $is_board ? 100 : $allowed['amount'];
	$row['status']      = 'active';
	$row['settings']    = sjn_coupon_settings_encode( $cs, $format );
	$row['created_at']  = $now;
	$row['updated_at']  = $now;
	return false !== $wpdb->insert( $table, $row );
}

/** Beim Einlösen: unbekannten Code in EV suchen (Cache, sonst einmal frisch) und für ein aktives Mitglied anlegen. */
function sjn_create_coupon_from_ev( $code ) {
	$table = sjn_coupon_table();
	if ( '' === sjn_ev_token() || ! $table ) {
		return false;
	}
	foreach ( array( false, true ) as $fresh ) {
		$ev = sjn_ev_members_cached( $fresh );
		if ( ! is_array( $ev ) ) {
			continue;
		}
		$refs = array_keys( $ev['codes'], $code, true );
		if ( 1 !== count( $refs ) ) {
			continue; // nicht gefunden oder bei mehreren Mitgliedern -> nicht anlegen
		}
		$ref = $refs[0];
		if ( ! isset( $ev['active'][ $ref ] ) ) {
			return false;
		}
		// Hat das Mitglied schon einen aktiven Coupon mit anderem Code, wird dieser beim nächsten Abgleich deaktiviert.
		return sjn_insert_coupon( $table, $ref, $code, isset( $ev['board'][ $ref ] ), sjn_allowed_forms() );
	}
	return false;
}

function sjn_log( $ok, $message, $details = array() ) {
	$entry = array(
		'time'    => current_time( 'mysql' ),
		'ok'      => $ok,
		'message' => $message,
		'details' => $details,
	);
	update_option( SJN_SYNC_STATUS, $entry, false );
	$log = get_option( SJN_LOG_OPTION );
	$log = is_array( $log ) ? $log : array();
	array_unshift( $log, $entry );
	update_option( SJN_LOG_OPTION, array_slice( $log, 0, 20 ), false );
}

/** Abgleich (nachts automatisch, $manual = Klick „Jetzt abgleichen“). */
function sjn_sync_board( $manual = false ) {
	// Sperre gegen parallele Läufe (Cron und Klick), höchstens 10 Minuten.
	if ( get_transient( SJN_SYNC_LOCK ) ) {
		sjn_log( false, 'Abgleich läuft bereits – übersprungen' );
		return;
	}
	set_transient( SJN_SYNC_LOCK, 1, 10 * MINUTE_IN_SECONDS );
	try {
		sjn_sync_board_run( true === $manual );
	} finally {
		delete_transient( SJN_SYNC_LOCK );
	}
}

function sjn_sync_board_run( $manual ) {
	if ( '' === sjn_ev_token() ) {
		sjn_log( false, 'Kein Token (HKC_EASYVEREIN_TOKEN) eingetragen, Abgleich nicht aktiv' );
		return;
	}
	$table = sjn_coupon_table();
	if ( ! $table ) {
		sjn_log( false, 'Coupon-Tabelle von Fluent Forms nicht gefunden' );
		return;
	}
	$ev = sjn_ev_members();
	if ( is_wp_error( $ev ) ) {
		sjn_log( false, $ev->get_error_message() . ' – nichts geändert' );
		return;
	}
	if ( count( $ev['board'] ) < 1 || count( $ev['board'] ) > SJN_BOARD_MAX || count( $ev['active'] ) < 10 ) {
		sjn_log( false, 'Unplausible Daten (' . count( $ev['board'] ) . ' Vorstand, ' . count( $ev['active'] ) . ' aktiv) – nichts geändert' );
		return;
	}
	set_transient( SJN_EV_CACHE, $ev, 5 * MINUTE_IN_SECONDS );

	global $wpdb;
	$allowed = sjn_allowed_forms();
	$coupons = $wpdb->get_results( "SELECT id, title, code, coupon_type, amount, status, settings FROM {$table} WHERE title LIKE 'SJN %' OR title LIKE 'HKC %'" );
	$by_ref  = array();   // ref => [Coupons]
	$by_code = array();   // code => Coupon
	foreach ( (array) $coupons as $c ) {
		$ref = sjn_title_ref( $c->title );
		if ( null !== $ref ) {
			$by_ref[ $ref ][] = $c;
			$by_code[ $c->code ] = $c;
		}
	}
	$known_active = count( array_filter( (array) $coupons, function ( $c ) {
		return 'active' === $c->status;
	} ) );

	// Doppelte Codes in EV (gleicher Code bei mehreren Mitgliedern) überspringen.
	$counts = array_count_values( $ev['codes'] );
	$dupes  = array_keys( array_filter( $counts, function ( $n ) {
		return $n > 1;
	} ) );

	$to_create     = array(); // ref => code
	$to_deactivate = array(); // Coupon-Objekte (Ausgetretene/Anträge)
	$replaced      = array(); // ref => [alte Coupons], nur deaktivieren, wenn der neue Coupon da ist
	$details       = array();
	foreach ( $dupes as $d ) {
		$details[] = 'doppelter Code in EasyVerein übersprungen';
	}
	foreach ( $ev['active'] as $ref => $id ) {
		$code = $ev['codes'][ $ref ] ?? '';
		if ( '' === $code || in_array( $code, $dupes, true ) ) {
			continue;
		}
		$has_current = false;
		$old         = array();
		foreach ( $by_ref[ $ref ] ?? array() as $c ) {
			if ( $c->code === $code ) {
				$has_current = true;
			} elseif ( 'active' === $c->status ) {
				$old[] = $c; // Code geändert: alter Coupon wird inaktiv, nie umgeschrieben
			}
		}
		if ( $old ) {
			$replaced[ $ref ] = $old;
		}
		if ( $has_current ) {
			$to_deactivate = array_merge( $to_deactivate, $old );
			unset( $replaced[ $ref ] );
		} else {
			if ( isset( $by_code[ $code ] ) ) {
				$details[] = 'Code gehört bereits zu einem anderen Coupon: ' . $ref;
			} else {
				$to_create[ $ref ] = $code;
			}
		}
	}
	foreach ( $ev['inactive'] as $ref => $id ) {
		if ( isset( $ev['active'][ $ref ] ) ) {
			continue;
		}
		foreach ( $by_ref[ $ref ] ?? array() as $c ) {
			if ( 'active' === $c->status ) {
				$to_deactivate[] = $c;
			}
		}
	}

	// Sicherheitsgrenzen.
	if ( count( $to_create ) > SJN_MAX_NEW && ! $manual ) {
		sjn_log( false, count( $to_create ) . ' neue Codes – mehr als ' . SJN_MAX_NEW . ', bitte „Jetzt abgleichen“ klicken; nichts geändert' );
		return;
	}
	$skip_deactivate = count( $ev['active'] ) < 0.9 * $known_active;
	if ( $skip_deactivate ) {
		$details[]     = 'EasyVerein lieferte weniger als 90 % der bekannten Aktiven – keine Deaktivierungen';
		$to_deactivate = array();
	}

	$now     = current_time( 'mysql' );
	$created = 0;
	foreach ( $to_create as $ref => $code ) {
		if ( sjn_insert_coupon( $table, $ref, $code, isset( $ev['board'][ $ref ] ), $allowed ) ) {
			$created++;
			$details[] = 'neu: ' . $ref;
			if ( ! $skip_deactivate && isset( $replaced[ $ref ] ) ) {
				$to_deactivate = array_merge( $to_deactivate, $replaced[ $ref ] );
			}
		} else {
			$details[] = 'nicht angelegt: ' . $ref;
		}
	}
	foreach ( $to_deactivate as $c ) {
		$wpdb->update( $table, array( 'status' => 'inactive', 'updated_at' => $now ), array( 'id' => $c->id ) );
		$details[] = 'inaktiv: ' . $c->id;
	}

	// Typ, Betrag, Titel und erlaubte Formulare der aktuellen Coupons aktiver Mitglieder angleichen.
	$coupons = $wpdb->get_results( "SELECT id, title, code, coupon_type, amount, status, settings FROM {$table} WHERE (title LIKE 'SJN %' OR title LIKE 'HKC %') AND status = 'active'" );
	foreach ( (array) $coupons as $c ) {
		$ref = sjn_title_ref( $c->title );
		if ( null === $ref || ! isset( $ev['active'][ $ref ] ) || ( $ev['codes'][ $ref ] ?? '' ) !== $c->code ) {
			continue;
		}
		$is_board = isset( $ev['board'][ $ref ] );
		$prefix   = sjn_title_prefix( $c->title );
		list( $cs, $format ) = sjn_coupon_settings_decode( $c->settings );
		$want = $is_board
			? array( 'coupon_type' => 'percent', 'amount' => 100, 'title' => $prefix . ' ' . $ref . SJN_BOARD_SUFFIX, 'allow' => $allowed['board'] )
			: array( 'coupon_type' => 'fixed', 'amount' => $allowed['amount'], 'title' => $prefix . ' ' . $ref, 'allow' => $allowed['member'] );
		$have_allow = array_map( 'strval', (array) ( $cs['allowed_form_ids'] ?? array() ) );
		sort( $have_allow );
		$want_allow = $want['allow'];
		sort( $want_allow );
		if ( $c->coupon_type === $want['coupon_type'] && (float) $c->amount === (float) $want['amount'] && trim( $c->title ) === $want['title'] && $have_allow === $want_allow ) {
			continue;
		}
		$cs['allowed_form_ids'] = $want['allow'];
		$wpdb->update( $table, array(
			'coupon_type' => $want['coupon_type'],
			'amount'      => $want['amount'],
			'title'       => $want['title'],
			'settings'    => sjn_coupon_settings_encode( $cs, $format ),
			'updated_at'  => $now,
		), array( 'id' => $c->id ) );
		$details[] = 'angepasst: ' . $c->id;
	}

	$without = count( array_diff_key( $ev['active'], $ev['codes'] ) );
	update_option( SJN_MISSING_OPTION, array_keys( array_diff_key( $ev['active'], $ev['codes'] ) ), false );
	$note = sjn_ev_maybe_refresh( ! empty( $GLOBALS['sjn_ev_refresh_needed'] ) );
	sjn_log( true, count( $ev['board'] ) . ' Vorstand, ' . count( $ev['active'] ) . ' aktive Mitglieder, ' . $created . ' neue Coupons, '
		. ( $skip_deactivate ? 0 : count( $to_deactivate ) ) . ' deaktiviert, ' . $without . ' ohne Code in EasyVerein' . ( $note ? ', ' . $note : '' ), $details );
}

add_action( SJN_SYNC_HOOK, 'sjn_sync_board' );

function sjn_schedule_sync() {
	if ( ! wp_next_scheduled( SJN_SYNC_HOOK ) ) {
		$next = new DateTime( 'tomorrow 03:00', wp_timezone() );
		wp_schedule_event( $next->getTimestamp(), 'daily', SJN_SYNC_HOOK );
	}
}

/* ---------- 4) Migration auf 2.0.0 ---------- */

/** Coupons, die wegen Einlösung in Formular 30 inaktiv sind, wieder aktivieren (Sperre läuft jetzt über die Einträge). */
function sjn_migrate_200() {
	$table = sjn_coupon_table();
	if ( ! $table || get_option( SJN_MIGRATED_OPTION ) ) {
		return;
	}
	global $wpdb;
	$inactive = $wpdb->get_results( "SELECT id, code FROM {$table} WHERE title LIKE 'SJN %' AND status != 'active'" );
	$done     = array();
	foreach ( (array) $inactive as $c ) {
		if ( sjn_code_already_used( strtoupper( $c->code ), SJN_LEGACY_FORM_ID ) ) {
			$wpdb->update( $table, array( 'status' => 'active', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $c->id ) );
			$done[] = (int) $c->id;
		}
	}
	if ( ! get_option( SJN_SETTINGS_OPTION ) ) {
		update_option( SJN_SETTINGS_OPTION, sjn_settings(), false );
	}
	update_option( SJN_MIGRATED_OPTION, array( 'time' => current_time( 'mysql' ), 'reactivated' => $done ), false );
	sjn_log( true, 'Migration 2.0.0: ' . count( $done ) . ' eingelöste Coupons reaktiviert (Sperre jetzt über die Einträge)', array_map( function ( $id ) {
		return 'reaktiviert: ' . $id;
	}, $done ) );
}

// Täglich planen; nach dem Aktivieren bzw. Ersetzen der Plugin-Datei migrieren und einmal abgleichen.
add_action( 'init', function () {
	sjn_schedule_sync();
	if ( get_option( SJN_SYNC_VERSION ) !== SJN_PLUGIN_VERSION ) {
		update_option( SJN_SYNC_VERSION, SJN_PLUGIN_VERSION, false );
		sjn_migrate_200();
		sjn_install_redemptions();
		wp_schedule_single_event( time() + 10, SJN_SYNC_HOOK );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( SJN_SYNC_HOOK );
	delete_option( SJN_SYNC_VERSION );
	delete_option( SJN_TOKEN_STORE );
	delete_transient( SJN_EV_CACHE );
} );

/* ---------- 5) Einstellungsseite "HKC Gutscheine" ---------- */

add_action( 'admin_menu', function () {
	add_options_page( 'HKC Gutscheine', 'HKC Gutscheine', 'manage_options', 'hkc-gutscheine', 'sjn_settings_page' );
} );

add_action( 'admin_post_sjn_save_settings', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_save_settings' );
	$paid   = sjn_paid_form_ids();
	$events = array_values( array_intersect( array_map( 'intval', (array) ( $_POST['event_forms'] ?? array() ) ), $paid ) );
	$forms  = array_values( array_intersect( array_map( 'intval', (array) ( $_POST['member_forms'] ?? array() ) ), $paid ) );
	$amount = isset( $_POST['amount'] ) ? (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : 10;
	update_option( SJN_SETTINGS_OPTION, array( 'event_forms' => $events, 'member_forms' => $forms, 'amount' => max( 0, $amount ) ), false );
	wp_safe_redirect( admin_url( 'options-general.php?page=hkc-gutscheine&saved=1' ) );
	exit;
} );

add_action( 'admin_post_sjn_sync_board', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_sync_board' );
	sjn_sync_board( true );
	wp_safe_redirect( admin_url( 'options-general.php?page=hkc-gutscheine' ) );
	exit;
} );

function sjn_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;
	$settings = sjn_settings();
	$forms    = $wpdb->get_results( "SELECT id, title, has_payment, form_fields FROM {$wpdb->prefix}fluentform_forms WHERE has_payment = 1 OR id IN (" . implode( ',', array_map( 'intval', array_merge( array( 0 ), $settings['event_forms'], $settings['member_forms'] ) ) ) . ") ORDER BY id DESC" );
	$log      = get_option( SJN_LOG_OPTION );
	echo '<div class="wrap"><h1>HKC Gutscheine</h1>';
	if ( isset( $_GET['saved'] ) ) {
		echo '<div class="notice notice-success"><p>Gespeichert. Die Coupons werden beim nächsten Abgleich angepasst.</p></div>';
	}
	echo '<div class="notice notice-info inline"><p><strong>Neue Veranstaltung mit Gutscheinen:</strong> 1. Formular wie gewohnt kopieren (z. B. vom letzten Lehrgang). 2. Im Formular-Editor das Feld „Gutschein“ (Coupon) unter die Ticket-Auswahl ziehen und speichern. 3. Hier „Veranstaltung“ und ggf. „Mitgliederrabatt“ anhaken, speichern, „Jetzt abgleichen“. Optional: In der Teilnehmer-Mail unter Gesamtbetrag den Platzhalter {sjn_vorstand_hinweis} einfügen (Auswahl „HKC Gutscheine“). Großschreibung und automatisches Einlösen des Codes laufen automatisch.</p></div>';
	echo '<p>Der Vorstand ist bei allen Veranstaltungen kostenfrei. Mitglieder bekommen den Rabatt nur bei Formularen mit Haken „Mitgliederrabatt“, jeweils einmal pro Formular. Shop-Formulare ohne Haken lassen.</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'sjn_save_settings' );
	echo '<input type="hidden" name="action" value="sjn_save_settings">';
	echo '<table class="widefat striped" style="max-width:1000px"><thead><tr><th>Veranstaltung (Vorstand frei)</th><th>Mitgliederrabatt</th><th>Formular</th><th>Hinweis</th></tr></thead><tbody>';
	foreach ( (array) $forms as $f ) {
		$ev    = in_array( (int) $f->id, $settings['event_forms'], true ) ? ' checked' : '';
		$mb    = in_array( (int) $f->id, $settings['member_forms'], true ) ? ' checked' : '';
		$notes = array();
		if ( $ev || $mb ) {
			if ( empty( $f->has_payment ) ) {
				$notes[] = '⚠ keine Bezahlung – Gutscheine wirken nicht';
			}
			if ( false === strpos( (string) $f->form_fields, '"payment_coupon"' ) ) {
				$notes[] = '⚠ kein Gutscheinfeld – im Formular-Editor das Feld „Gutschein“ (Coupon) einfügen';
			}
		}
		echo '<tr><td><input type="checkbox" name="event_forms[]" value="' . (int) $f->id . '"' . $ev . '></td><td><input type="checkbox" name="member_forms[]" value="' . (int) $f->id . '"' . $mb . '></td><td>' . esc_html( $f->title ) . ' (ID ' . (int) $f->id . ')</td><td>' . esc_html( implode( ' · ', $notes ) ) . '</td></tr>';
	}
	echo '</tbody></table>';
	echo '<p><label>Rabatt für Mitglieder in €: <input type="text" name="amount" value="' . esc_attr( number_format( $settings['amount'], 2, ',', '' ) ) . '" size="6"></label></p>';
	submit_button( 'Speichern' );
	echo '</form>';
	$missing = get_option( SJN_MISSING_OPTION );
	if ( is_array( $missing ) && $missing ) {
		echo '<p>' . count( $missing ) . ' aktive Mitglieder ohne Code in EasyVerein (Stand letzter Abgleich; Codes vergibt das HKC Portal): Nr. ' . esc_html( implode( ', ', array_slice( $missing, 0, 50 ) ) ) . '</p>';
	}
	$url = wp_nonce_url( admin_url( 'admin-post.php?action=sjn_sync_board' ), 'sjn_sync_board' );
	echo '<p><a class="button" href="' . esc_url( $url ) . '">Jetzt abgleichen</a></p>';
	echo '<h2>Letzte Abgleiche</h2><table class="widefat striped" style="max-width:900px"><thead><tr><th>Zeit</th><th>Ergebnis</th><th>Einzelheiten</th></tr></thead><tbody>';
	foreach ( is_array( $log ) ? $log : array() as $e ) {
		echo '<tr><td>' . esc_html( $e['time'] ) . '</td><td>' . esc_html( ( $e['ok'] ? 'OK: ' : 'Fehler: ' ) . $e['message'] ) . '</td><td>' . esc_html( implode( ', ', array_slice( (array) $e['details'], 0, 30 ) ) ) . '</td></tr>';
	}
	echo '</tbody></table></div>';
}

// Letzter Lauf und Links in der Plugin-Liste.
add_filter( 'plugin_row_meta', function ( $meta, $file ) {
	if ( plugin_basename( __FILE__ ) !== $file || ! current_user_can( 'manage_options' ) ) {
		return $meta;
	}
	$status = get_option( SJN_SYNC_STATUS );
	$meta[] = $status
		? esc_html( 'Abgleich ' . $status['time'] . ': ' . ( $status['ok'] ? 'OK, ' : 'Fehler, ' ) . $status['message'] )
		: 'Abgleich: noch nicht gelaufen';
	$meta[] = '<a href="' . esc_url( admin_url( 'options-general.php?page=hkc-gutscheine' ) ) . '">Einstellungen</a>';
	$meta[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sjn_sync_board' ), 'sjn_sync_board' ) ) . '">Jetzt abgleichen</a>';
	return $meta;
}, 10, 2 );

/* ---------- 5b) Gutscheinfeld im Browser: großschreiben, automatisch einlösen (seit 2.1.0) ---------- */

add_action( 'wp_footer', function () {
	if ( is_admin() ) {
		return;
	}
	$settings = sjn_settings();
	$ids      = array_values( array_unique( array_map( 'strval', array_merge( $settings['event_forms'], $settings['member_forms'] ) ) ) );
	if ( ! $ids ) {
		return;
	}
	?>
<script>
/* HKC Gutscheine: Gutscheinfeld großschreiben, beim Verlassen automatisch einlösen, nie mit uneingelöstem Code absenden */
(function () {
	if (window.hkcSjnCouponAuto) { return; }
	window.hkcSjnCouponAuto = true;
	var ids = <?php echo wp_json_encode( $ids ); ?>;

	function setup(form) {
		var id = String(form.getAttribute('data-form_id'));
		var field = form.querySelector('input.ff_coupon_item, input[data-name="payment-coupon"]');
		if (ids.indexOf(id) === -1 || !field || field.getAttribute('data-hkc-coupon')) { return; }
		field.setAttribute('data-hkc-coupon', '1');
		var redeem = field.parentNode.querySelector('.ff_input-group-text');
		var submit = form.querySelector('button[type="submit"]');
		var busy = false, submitAfter = false, skipBlur = false;
		if (!redeem || !submit) { return; }

		function code() { return field.value.toUpperCase().replace(/[^A-Z0-9]/g, ''); }
		function isApplied(c) {
			var hidden = form.querySelector('input[name="__ff_all_applied_coupons"]');
			return !!hidden && hidden.value.indexOf('"' + c + '"') !== -1;
		}
		function pending() { var c = code(); return c !== '' && !isApplied(c); }
		function apply() {
			if (busy || !pending()) { return; }
			field.value = code();
			redeem.click();
		}

		field.addEventListener('input', function () {
			var pos = field.selectionStart;
			field.value = code();
			field.setSelectionRange(pos, pos);
		});
		redeem.addEventListener('mousedown', function () { skipBlur = true; });
		redeem.addEventListener('click', function () {
			skipBlur = false;
			busy = pending();
			if (busy) { setTimeout(function () { busy = false; }, 10000); }
		});
		field.addEventListener('blur', function () {
			if (skipBlur) { skipBlur = false; return; }
			apply();
		});
		field.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); apply(); }
		});
		submit.addEventListener('click', function (e) {
			if (!busy && !pending()) { return; }
			e.preventDefault();
			e.stopImmediatePropagation();
			submitAfter = true;
			apply();
		}, true);
		jQuery(document).ajaxComplete(function (e, xhr, settings) {
			var data = String(settings.data || '');
			if (data.indexOf('fluentform_apply_coupon') === -1 || !new RegExp('(^|&)form_id=' + id + '(&|$)').test(data)) { return; }
			busy = false;
			var go = submitAfter && xhr.status === 200;
			submitAfter = false;
			if (go) { setTimeout(function () { submit.click(); }, 300); }
		});
	}

	function init() {
		if (!window.jQuery) { return; }
		// Seiten mit eigenem Gutschein-Skript (San-Ju-Nen bis zur Umstellung) nicht doppelt ausstatten.
		var scripts = document.getElementsByTagName('script');
		for (var i = 0; i < scripts.length; i++) {
			if (scripts[i].textContent.indexOf('Gutscheinfeld' + ': großschreiben') !== -1) { return; }
		}
		var forms = document.querySelectorAll('form.frm-fluent-form');
		for (var j = 0; j < forms.length; j++) { setup(forms[j]); }
		// Button "Weitere Person anmelden" (Link "?weitere=1"): leeres Formular, direkt zum Formular springen.
		var url = new URL(window.location.href);
		if (url.searchParams.has('weitere')) {
			url.searchParams.delete('weitere');
			history.replaceState(null, '', url.pathname + url.search);
			window.addEventListener('load', function () {
				setTimeout(function () {
					for (var k = 0; k < forms.length; k++) {
						if (ids.indexOf(String(forms[k].getAttribute('data-form_id'))) !== -1) { forms[k].scrollIntoView({ block: 'start' }); break; }
					}
				}, 300);
			});
		}
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
</script>
	<?php
}, 99 );

/* ---------- 6) Kostenlose Anmeldungen: Platzhalter (seit 1.4.2/1.4.3) ---------- */

const SJN_FREE_TOTAL  = '0,00 € (kostenfrei / free of charge)';
const SJN_FREE_METHOD = 'keine Zahlung nötig / no payment required';
const SJN_BOARD_NOTE  = '<p><strong style="color:#7c1726">Vorstandsmitglieder: Bei einem Gesamtbetrag von 0,00 € ist nichts zu überweisen. / Board members: If the total is €0.00, no transfer is required.</strong></p>';

/** Antwortdaten des Eintrags, wenn es eine kostenlose Anmeldung mit eingelöstem Gutschein in einem Formular mit Bezahlung ist, sonst null. */
function sjn_free_entry_response( $parser ) {
	if ( ! is_object( $parser ) && ! is_string( $parser ) ) {
		return null;
	}
	$form  = is_callable( array( $parser, 'getForm' ) ) ? $parser::getForm() : null;
	$entry = is_callable( array( $parser, 'getEntry' ) ) ? $parser::getEntry() : null;
	if ( ! is_object( $form ) || ! is_object( $entry ) || ! in_array( (int) $form->id, sjn_settings()['event_forms'], true ) || ! empty( $entry->payment_total ) ) {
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
	if ( is_array( $groups ) && is_object( $form ) && ! empty( $form->has_payment ) ) { // im Editor aller Formulare mit Bezahlung anbieten
		$groups[] = array(
			'title'      => 'HKC Gutscheine',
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

register_activation_hook( __FILE__, function () {
	sjn_cleanup_easyverein();
	sjn_install_redemptions();
} );

// Auch beim Ersetzen über "Plugin hochladen" (ohne erneute Aktivierung) einmalig aufräumen.
add_action( 'init', function () {
	if ( wp_next_scheduled( 'hkc_sjn_ev_retry' ) || false !== get_option( 'hkc_sjn_ev_queue', false ) ) {
		sjn_cleanup_easyverein();
	}
} );
