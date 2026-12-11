<?php
/**
 * Plugin Name: HKC San-Ju-Nen Gutschein
 * Description: Persönliche Mitglieder-Gutscheincodes für Fluent-Forms-Anmeldungen mit Bezahlung: Mitgliederrabatt je Formular zuschaltbar, Vorstand bei Veranstaltungen kostenfrei, jeder Code einmal pro Veranstaltung. Codes kommen aus EasyVerein oder HKCBase (umschaltbar; erzeugt vom HKC Portal), die Website liest nur.
 * Version: 2.5.0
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
 * Seit 2.3.0: Datenquelle umschaltbar (Einstellungen › HKC Gutscheine): EasyVerein (Standard) oder HKCBase.
 *  - HKCBase wird nur gelesen (/members, /member-groups, /custom-fields, /members/stats); Zugang über HKC_HKCBASE_URL
 *    und HKC_HKCBASE_TOKEN in wp-config.php, Token-Erneuerung automatisch (siehe Abschnitt 2b).
 *  - Gleiche Referenzen wie bisher (Mitgliedsnummer bzw. "ID<EasyVerein-ID>"), daher bleiben die Coupons beim Wechsel erhalten.
 *  - „Quellen vergleichen“ liest beide und zeigt Unterschiede, ohne etwas zu ändern. Gewechselt wird nur von Hand.
 *
 * Seit 2.4.0: Zugänge (EasyVerein-Token, HKCBase-Adresse und -Token) auf der Einstellungsseite eintragbar (Option
 * hkc_sjn_credentials, Tokens nie angezeigt), mit „Verbindung testen“ je Quelle. Konstanten in wp-config.php haben Vorrang.
 *
 * Seit 2.5.0: Einstellungsseite mit Reitern (Übersicht, Veranstaltungen, Abgleich & Protokoll, Datenquelle, Zugänge).
 *
 * Später nachrüstbar, Betrag pro Formular: Fluent Forms rechnet serverseitig in
 * PaymentAction::applyDiscountCodes() mit $coupon->amount aus CouponModel::getValidCoupons() (FF Pro), ohne Filter.
 * Ein eigener Betrag pro Formular bräuchte einen Eingriff dort und in der AJAX-Antwort von fluentform_apply_coupon (FF Pro).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SJN_PLUGIN_VERSION  = '2.5.0';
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

const SJN_CREDENTIALS = 'hkc_sjn_credentials'; // Zugänge aus der Einstellungsseite (seit 2.4.0)

/** True, wenn die Konstante in wp-config.php gesetzt ist (hat Vorrang vor der Einstellungsseite). */
function sjn_from_config( $const ) {
	return defined( $const ) && '' !== trim( (string) constant( $const ) );
}

/** Zugangswert: Konstante aus wp-config.php, sonst Eintrag der Einstellungsseite. */
function sjn_credential( $key, $const ) {
	if ( sjn_from_config( $const ) ) {
		return trim( (string) constant( $const ) );
	}
	$c = get_option( SJN_CREDENTIALS );
	return is_array( $c ) ? trim( (string) ( $c[ $key ] ?? '' ) ) : '';
}

/** Ausgangstoken (wp-config.php oder Einstellungsseite), Leerzeichen und ein vorangestelltes "Bearer" entfernt. */
function sjn_ev_config_token() {
	return trim( preg_replace( '/^\s*Bearer\s+/i', '', sjn_credential( 'ev_token', 'HKC_EASYVEREIN_TOKEN' ) ) );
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
		return 'Token erneuern nötig – bitte neuen EasyVerein-Token unter Zugänge eintragen';
	}
	return 'Token-Erneuerung fehlgeschlagen, bisheriger Token bleibt';
}

/* ---------- 2b) HKCBase-Zugriff (seit 2.3.0, nur lesend) ---------- */

/*
 * HKCBase (eigene Vereinsverwaltung, löst EasyVerein ab) als zweite Datenquelle.
 * wp-config.php:
 *   define( 'HKC_HKCBASE_URL', 'https://base.hkc-magdeburg.de' );   // Domain (-> ?rest_route=/hkcbase/v1) oder volle API-Adresse
 *   define( 'HKC_HKCBASE_TOKEN', 'hkc_xxxxxxxxxxxx_...' );            // API-Token eines Benutzers mit „Mitglieder: Lesen“, ohne Gruppen-Einschränkung
 *   optional: define( 'HKC_HKCBASE_CODE_FIELD', 'gutscheincode' );    // Feldschlüssel, sonst Feld mit Bezeichnung „Gutscheincode“
 * HKCBase-Tokens gelten 30 Tage; ab Tag 15 meldet jede Antwort X-HKC-Token-Refresh-Needed, dann holt der nächtliche
 * Abgleich mit GET /tokens/refresh einen neuen Token (der alte ist danach sofort ungültig) und speichert ihn als Option.
 */

const SJN_SOURCE_OPTION   = 'hkc_sjn_source';
const SJN_SOURCE_EV       = 'easyverein';
const SJN_SOURCE_HB       = 'hkcbase';
const SJN_HB_TOKEN_STORE  = 'hkc_sjn_hb_token_store';
const SJN_HB_CODE_LABEL   = 'Gutscheincode';
const SJN_HB_TOKEN_REGEX  = '/^hkc_[a-z0-9]{12}_[a-z0-9]{40}$/';
const SJN_COMPARE_RESULT  = 'hkc_sjn_compare_result';

/** Aktive Datenquelle (Standard EasyVerein). */
function sjn_source() {
	return SJN_SOURCE_HB === get_option( SJN_SOURCE_OPTION ) ? SJN_SOURCE_HB : SJN_SOURCE_EV;
}

function sjn_source_label( $source = null ) {
	return SJN_SOURCE_HB === ( $source ?? sjn_source() ) ? 'HKCBase' : 'EasyVerein';
}

/** Basisadresse der HKCBase-API ohne Schrägstrich am Ende, '' wenn nicht eingetragen. */
function sjn_hb_base() {
	$url = rtrim( sjn_credential( 'hb_url', 'HKC_HKCBASE_URL' ), '/' );
	if ( '' === $url ) {
		return '';
	}
	if ( ! preg_match( '#^https?://#i', $url ) ) {
		$url = 'https://' . $url;
	}
	// Nur die Domain angegeben: ?rest_route= funktioniert auch ohne „schöne“ Permalinks (so bei base.hkc-magdeburg.de).
	if ( false === strpos( $url, 'rest_route=' ) && ! preg_match( '#/wp-json/hkcbase/v1$#', $url ) ) {
		$url .= '/?rest_route=/hkcbase/v1';
	}
	return $url;
}

function sjn_hb_config_token() {
	return trim( preg_replace( '/^\s*Bearer\s+/i', '', sjn_credential( 'hb_token', 'HKC_HKCBASE_TOKEN' ) ) );
}

/** Gespeicherter (erneuerter) HKCBase-Token, solange in wp-config.php derselbe Ausgangstoken steht. */
function sjn_hb_store() {
	$base = sjn_hb_config_token();
	if ( '' === $base ) {
		return null;
	}
	$store = get_option( SJN_HB_TOKEN_STORE );
	if ( ! is_array( $store ) || ( $store['base'] ?? '' ) !== hash( 'sha256', $base ) ) {
		$store = array( 'base' => hash( 'sha256', $base ), 'token' => $base, 'since' => time() );
		update_option( SJN_HB_TOKEN_STORE, $store, false );
	}
	return $store;
}

function sjn_hb_token() {
	$store = sjn_hb_store();
	return $store ? (string) $store['token'] : '';
}

/**
 * Lesende Anfrage (GET) an HKCBase. $path z. B. '/members', $query als Array.
 * array( status, daten, kopfzeilen ) oder WP_Error.
 */
function sjn_hb_request( $path, $query = array(), $token = null ) {
	$base = sjn_hb_base();
	if ( '' === $base ) {
		return new WP_Error( 'sjn_hb', 'HKCBase-Adresse fehlt (Einstellungen › HKC Gutscheine › Zugänge)' );
	}
	$url      = $query ? add_query_arg( array_map( 'rawurlencode', $query ), $base . $path ) : $base . $path;
	$response = wp_remote_get( $url, array(
		'timeout' => 30,
		'headers' => array(
			'Authorization' => 'Bearer ' . ( null === $token ? sjn_hb_token() : $token ),
			'Accept'        => 'application/json',
		),
	) );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'sjn_hb', 'HKCBase nicht erreichbar: ' . $response->get_error_message() );
	}
	if ( 'true' === strtolower( (string) wp_remote_retrieve_header( $response, 'x-hkc-token-refresh-needed' ) ) ) {
		$GLOBALS['sjn_hb_refresh_needed'] = true;
	}
	return array(
		(int) wp_remote_retrieve_response_code( $response ),
		json_decode( wp_remote_retrieve_body( $response ), true ),
		wp_remote_retrieve_headers( $response ),
	);
}

/** Antwort prüfen: Daten bei HTTP 200, sonst WP_Error mit verständlicher Meldung. */
function sjn_hb_data( $res, $what ) {
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	list( $code, $data ) = $res;
	if ( 200 === $code && is_array( $data ) ) {
		return $data;
	}
	$hint = array(
		0   => 'keine gültige Antwort',
		401 => 'Token abgelehnt (ungültig oder abgelaufen) – bitte neuen Token unter Zugänge eintragen',
		403 => 'keine Berechtigung – der Token-Benutzer braucht „Mitglieder: Lesen“',
		404 => 'Adresse nicht gefunden – HKCBase-Adresse prüfen',
		429 => 'zu viele Anfragen (Rate-Limit), später erneut versuchen',
	);
	$msg = $hint[ $code ] ?? ( 'HTTP ' . $code );
	if ( 200 === $code ) {
		$msg = $hint[0];
	}
	return new WP_Error( 'sjn_hb', $what . ': ' . $msg );
}

/** Alle Mitglieder seitenweise (500 je Seite) lesen. */
function sjn_hb_all_members() {
	$items = array();
	for ( $page = 1; $page <= 50; $page++ ) {
		$res  = sjn_hb_request( '/members', array( 'per_page' => 500, 'page' => $page, 'sort' => 'member_number', 'order' => 'asc' ) );
		$data = sjn_hb_data( $res, 'Mitglieder' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$items = array_merge( $items, $data );
		$pages = (int) ( $res[2]['x-wp-totalpages'] ?? 1 );
		if ( $page >= $pages || count( $data ) < 500 ) {
			$total = (int) ( $res[2]['x-wp-total'] ?? count( $items ) );
			if ( count( $items ) !== $total ) {
				return new WP_Error( 'sjn_hb', 'HKCBase lieferte ' . count( $items ) . ' von ' . $total . ' Mitgliedern – nichts geändert' );
			}
			return $items;
		}
	}
	return new WP_Error( 'sjn_hb', 'Zu viele Seiten in der HKCBase-Antwort' );
}

/** Schlüssel des Felds „Gutscheincode“ in HKCBase (oder WP_Error). */
function sjn_hb_code_field() {
	$fields = sjn_hb_data( sjn_hb_request( '/custom-fields' ), 'individuelle Felder' );
	if ( is_wp_error( $fields ) ) {
		return $fields;
	}
	$want = defined( 'HKC_HKCBASE_CODE_FIELD' ) && HKC_HKCBASE_CODE_FIELD ? (string) HKC_HKCBASE_CODE_FIELD : '';
	foreach ( (array) ( $fields['items'] ?? array() ) as $f ) {
		$key = (string) ( $f['field_key'] ?? '' );
		if ( '' !== $want ? $key === $want : ( 0 === strcasecmp( trim( (string) ( $f['label'] ?? '' ) ), SJN_HB_CODE_LABEL ) || 'gutscheincode' === $key ) ) {
			return $key;
		}
	}
	return new WP_Error( 'sjn_hb', 'Feld "' . ( '' !== $want ? $want : SJN_HB_CODE_LABEL ) . '" in HKCBase nicht gefunden' );
}

/**
 * Mitglieder und Gutscheincodes aus HKCBase, gleicher Aufbau wie sjn_ev_members().
 * Referenz: Mitgliedsnummer, sonst "ID<EasyVerein-ID>" (wie bisher), sonst "HB<HKCBase-ID>".
 * Aktiv = Status aktiv oder zukünftig (wie bei EasyVerein); Anträge und Ausgetretene sind inaktiv.
 */
function sjn_hb_members() {
	if ( '' === sjn_hb_token() ) {
		return new WP_Error( 'sjn_hb', 'Kein HKCBase-Token eingetragen' );
	}
	// Eingeschränkte Rollen sehen nur einen Teil der Mitglieder; dann liefert /members/stats keinen Status.
	$stats = sjn_hb_data( sjn_hb_request( '/members/stats' ), 'Kennzahlen' );
	if ( is_wp_error( $stats ) ) {
		return $stats;
	}
	if ( ! is_array( $stats['status'] ?? null ) ) {
		return new WP_Error( 'sjn_hb', 'Der HKCBase-Token-Benutzer ist auf Gruppen eingeschränkt und sieht nicht alle Mitglieder' );
	}
	$groups = sjn_hb_data( sjn_hb_request( '/member-groups' ), 'Gruppen' );
	if ( is_wp_error( $groups ) ) {
		return $groups;
	}
	$group_id = null;
	foreach ( (array) ( $groups['items'] ?? array() ) as $g ) {
		if ( isset( $g['name'] ) && 0 === strcasecmp( trim( $g['name'] ), SJN_BOARD_GROUP ) ) {
			$group_id = (int) $g['id'];
		}
	}
	if ( null === $group_id ) {
		return new WP_Error( 'sjn_hb', 'Gruppe "' . SJN_BOARD_GROUP . '" in HKCBase nicht gefunden' );
	}
	$field = sjn_hb_code_field();
	if ( is_wp_error( $field ) ) {
		return $field;
	}
	$members = sjn_hb_all_members();
	if ( is_wp_error( $members ) ) {
		return $members;
	}
	$out = array( 'active' => array(), 'inactive' => array(), 'board' => array(), 'codes' => array() );
	foreach ( $members as $m ) {
		if ( empty( $m['id'] ) || ! empty( $m['deleted_at'] ) ) {
			continue;
		}
		$number = trim( (string) ( $m['member_number'] ?? '' ) );
		if ( '' !== $number ) {
			$ref = $number;
		} elseif ( ! empty( $m['easyverein_id'] ) ) {
			$ref = 'ID' . (int) $m['easyverein_id'];
		} else {
			$ref = 'HB' . (int) $m['id'];
		}
		$value = $m['custom'][ $field ] ?? '';
		$code  = is_scalar( $value ) ? sjn_normalize_code( $value ) : '';
		if ( '' !== $code ) {
			$out['codes'][ $ref ] = $code;
		}
		$status = (string) ( $m['status'] ?? '' );
		if ( 'active' !== $status && 'future' !== $status ) {
			$out['inactive'][ $ref ] = (int) $m['id'];
			continue;
		}
		$out['active'][ $ref ] = (int) $m['id'];
		if ( in_array( $group_id, array_map( 'intval', (array) ( $m['groups'] ?? array() ) ), true ) ) {
			$out['board'][ $ref ] = true;
		}
	}
	return $out;
}

/**
 * HKCBase-Token erneuern, wenn HKCBase es verlangt (ab Tag 15). Der alte Token ist danach sofort ungültig,
 * deshalb wird der neue in jedem Fall gespeichert und anschließend geprüft.
 */
function sjn_hb_maybe_refresh( $needed ) {
	$store = sjn_hb_store();
	if ( ! $store || ! $needed ) {
		return '';
	}
	$res = sjn_hb_request( '/tokens/refresh', array(), $store['token'] );
	if ( is_wp_error( $res ) || 200 !== $res[0] || ! is_array( $res[1] ) ) {
		return 'HKCBase-Token-Erneuerung fehlgeschlagen, bisheriger Token bleibt';
	}
	if ( empty( $res[1]['refreshed'] ) ) {
		return '';
	}
	$token = trim( (string) ( $res[1]['token'] ?? '' ) );
	if ( ! preg_match( SJN_HB_TOKEN_REGEX, $token ) ) {
		return 'HKCBase-Token-Erneuerung lieferte keinen gültigen Token';
	}
	$store['token'] = $token;
	$store['since'] = time();
	update_option( SJN_HB_TOKEN_STORE, $store, false );
	$probe = sjn_hb_request( '/me', array(), $token );
	return ( ! is_wp_error( $probe ) && 200 === $probe[0] ) ? 'HKCBase-Token erneuert' : 'HKCBase-Token erneuert, Prüfung fehlgeschlagen';
}

/* ---------- 2c) Datenquelle wählen (seit 2.3.0) ---------- */

/** Ist die Quelle eingerichtet (Token bzw. Adresse und Token)? */
function sjn_source_ready( $source = null ) {
	return SJN_SOURCE_HB === ( $source ?? sjn_source() )
		? '' !== sjn_hb_base() && '' !== sjn_hb_token()
		: '' !== sjn_ev_token();
}

/** Mitglieder und Codes aus der gewählten (oder angegebenen) Quelle. */
function sjn_source_members( $source = null ) {
	return SJN_SOURCE_HB === ( $source ?? sjn_source() ) ? sjn_hb_members() : sjn_ev_members();
}

/** Token der aktiven Quelle ggf. erneuern; Hinweistext für das Protokoll. */
function sjn_source_maybe_refresh() {
	return SJN_SOURCE_HB === sjn_source()
		? sjn_hb_maybe_refresh( ! empty( $GLOBALS['sjn_hb_refresh_needed'] ) )
		: sjn_ev_maybe_refresh( ! empty( $GLOBALS['sjn_ev_refresh_needed'] ) );
}

/** Beide Quellen lesen und vergleichen (nur lesend, ändert keine Coupons). */
function sjn_compare_sources() {
	$result = array( 'time' => current_time( 'mysql' ), 'sources' => array() );
	$data   = array();
	foreach ( array( SJN_SOURCE_EV, SJN_SOURCE_HB ) as $src ) {
		$t0  = microtime( true );
		$d   = sjn_source_ready( $src ) ? sjn_source_members( $src ) : new WP_Error( 'sjn', 'nicht eingerichtet' );
		$sec = round( microtime( true ) - $t0, 1 );
		if ( is_wp_error( $d ) ) {
			$result['sources'][ $src ] = array( 'error' => $d->get_error_message() );
			continue;
		}
		$data[ $src ]              = $d;
		$result['sources'][ $src ] = array(
			'active'   => count( $d['active'] ),
			'inactive' => count( $d['inactive'] ),
			'board'    => count( $d['board'] ),
			'codes'    => count( array_intersect_key( $d['codes'], $d['active'] ) ),
			'seconds'  => $sec,
		);
	}
	if ( count( $data ) === 2 ) {
		$ev   = $data[ SJN_SOURCE_EV ];
		$hb   = $data[ SJN_SOURCE_HB ];
		$diff = array(
			'nur_ev_aktiv'     => array_keys( array_diff_key( $ev['active'], $hb['active'] ) ),
			'nur_hb_aktiv'     => array_keys( array_diff_key( $hb['active'], $ev['active'] ) ),
			'vorstand_nur_ev'  => array_keys( array_diff_key( $ev['board'], $hb['board'] ) ),
			'vorstand_nur_hb'  => array_keys( array_diff_key( $hb['board'], $ev['board'] ) ),
			'code_abweichend'  => array(),
			'code_fehlt_in_hb' => array(),
		);
		foreach ( array_intersect_key( $ev['active'], $hb['active'] ) as $ref => $id ) {
			$a = $ev['codes'][ $ref ] ?? '';
			$b = $hb['codes'][ $ref ] ?? '';
			if ( '' !== $a && '' === $b ) {
				$diff['code_fehlt_in_hb'][] = $ref;
			} elseif ( $a !== $b ) {
				$diff['code_abweichend'][] = $ref;
			}
		}
		$result['diff'] = $diff;
		$result['same'] = ! array_filter( $diff );
	}
	update_option( SJN_COMPARE_RESULT, $result, false );
	return $result;
}

/* ---------- 3) Abgleich mit der Datenquelle (nur lesend) ---------- */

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

/** Daten der aktiven Quelle mit 5-Minuten-Cache; $fresh lädt neu (höchstens einmal je 5 Minuten). */
function sjn_ev_members_cached( $fresh = false ) {
	$data = get_transient( SJN_EV_CACHE );
	if ( is_array( $data ) && sjn_source() !== ( $data['source'] ?? SJN_SOURCE_EV ) ) {
		$data = null; // Cache stammt aus der anderen Quelle
	}
	if ( is_array( $data ) && ! $fresh ) {
		return $data;
	}
	if ( $fresh && get_transient( SJN_EV_FRESH_LOCK ) ) {
		return is_array( $data ) ? $data : null;
	}
	set_transient( SJN_EV_FRESH_LOCK, 1, 5 * MINUTE_IN_SECONDS );
	$ev = sjn_source_members();
	if ( is_wp_error( $ev ) ) {
		return is_array( $data ) ? $data : null;
	}
	$ev['source'] = sjn_source();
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

/** Beim Einlösen: unbekannten Code in der Datenquelle suchen (Cache, sonst einmal frisch) und für ein aktives Mitglied anlegen. */
function sjn_create_coupon_from_ev( $code ) {
	$table = sjn_coupon_table();
	if ( ! sjn_source_ready() || ! $table ) {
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
	$label = sjn_source_label();
	if ( ! sjn_source_ready() ) {
		sjn_log( false, SJN_SOURCE_HB === sjn_source()
			? 'HKCBase nicht eingerichtet (Adresse/Token unter Zugänge), Abgleich nicht aktiv'
			: 'Kein EasyVerein-Token eingetragen, Abgleich nicht aktiv' );
		return;
	}
	$table = sjn_coupon_table();
	if ( ! $table ) {
		sjn_log( false, 'Coupon-Tabelle von Fluent Forms nicht gefunden' );
		return;
	}
	$ev = sjn_source_members();
	if ( is_wp_error( $ev ) ) {
		sjn_log( false, $label . ': ' . $ev->get_error_message() . ' – nichts geändert' );
		return;
	}
	if ( count( $ev['board'] ) < 1 || count( $ev['board'] ) > SJN_BOARD_MAX || count( $ev['active'] ) < 10 ) {
		sjn_log( false, $label . ': unplausible Daten (' . count( $ev['board'] ) . ' Vorstand, ' . count( $ev['active'] ) . ' aktiv) – nichts geändert' );
		return;
	}
	$ev['source'] = sjn_source();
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
		$details[] = 'doppelter Code in ' . $label . ' übersprungen';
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
		$details[]     = $label . ' lieferte weniger als 90 % der bekannten Aktiven – keine Deaktivierungen';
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
	$note = sjn_source_maybe_refresh();
	sjn_log( true, $label . ': ' . count( $ev['board'] ) . ' Vorstand, ' . count( $ev['active'] ) . ' aktive Mitglieder, ' . $created . ' neue Coupons, '
		. ( $skip_deactivate ? 0 : count( $to_deactivate ) ) . ' deaktiviert, ' . $without . ' ohne Code in ' . $label . ( $note ? ', ' . $note : '' ), $details );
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
	delete_option( SJN_HB_TOKEN_STORE );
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
	wp_safe_redirect( sjn_admin_url( 'veranstaltungen', array( 'saved' => 1 ) ) );
	exit;
} );

add_action( 'admin_post_sjn_sync_board', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_sync_board' );
	sjn_sync_board( true );
	$back = isset( $_GET['back'] ) ? sanitize_key( $_GET['back'] ) : 'abgleich';
	wp_safe_redirect( sjn_admin_url( $back ) );
	exit;
} );

add_action( 'admin_post_sjn_save_source', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_save_source' );
	$want = isset( $_POST['source'] ) && SJN_SOURCE_HB === $_POST['source'] ? SJN_SOURCE_HB : SJN_SOURCE_EV;
	$old  = sjn_source();
	if ( $want === $old ) {
		wp_safe_redirect( sjn_admin_url( 'datenquelle' ) );
		exit;
	}
	if ( ! sjn_source_ready( $want ) ) {
		wp_safe_redirect( sjn_admin_url( 'datenquelle', array( 'source_error' => 1 ) ) );
		exit;
	}
	update_option( SJN_SOURCE_OPTION, $want, false );
	delete_transient( SJN_EV_CACHE );
	delete_transient( SJN_EV_FRESH_LOCK );
	$user = wp_get_current_user();
	sjn_log( true, 'Datenquelle gewechselt: ' . sjn_source_label( $old ) . ' → ' . sjn_source_label( $want ) . ' (von ' . $user->user_login . ')' );
	wp_safe_redirect( sjn_admin_url( 'datenquelle', array( 'source_saved' => 1 ) ) );
	exit;
} );

add_action( 'admin_post_sjn_compare_sources', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_compare_sources' );
	sjn_compare_sources();
	wp_safe_redirect( sjn_admin_url( 'datenquelle' ) );
	exit;
} );

/** Token kurz anzeigen: nur die letzten 4 Zeichen. */
function sjn_mask( $token ) {
	return '' === $token ? '' : '••••' . substr( $token, -4 );
}

add_action( 'admin_post_sjn_save_credentials', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_save_credentials' );
	$c      = get_option( SJN_CREDENTIALS );
	$c      = is_array( $c ) ? $c : array();
	$errors = array();
	$clean  = function ( $field ) {
		return isset( $_POST[ $field ] ) ? trim( preg_replace( '/^\s*Bearer\s+/i', '', sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ) ) : '';
	};
	$ev = $clean( 'ev_token' );
	if ( '' !== $ev ) {
		if ( preg_match( '/^[A-Za-z0-9]{20,}$/', $ev ) ) {
			$c['ev_token'] = $ev;
		} else {
			$errors[] = 'EasyVerein-Token hat ein unerwartetes Format (nur Buchstaben und Ziffern) – nicht gespeichert';
		}
	}
	if ( ! empty( $_POST['ev_delete'] ) ) {
		unset( $c['ev_token'] );
	}
	if ( isset( $_POST['hb_url'] ) ) {
		$url = esc_url_raw( trim( wp_unslash( $_POST['hb_url'] ) ), array( 'https', 'http' ) );
		if ( '' !== trim( wp_unslash( $_POST['hb_url'] ) ) && '' === $url ) {
			$errors[] = 'HKCBase-Adresse ungültig – nicht gespeichert';
		} else {
			$c['hb_url'] = $url;
		}
	}
	$hb = $clean( 'hb_token' );
	if ( '' !== $hb ) {
		if ( preg_match( SJN_HB_TOKEN_REGEX, $hb ) ) {
			$c['hb_token'] = $hb;
		} else {
			$errors[] = 'HKCBase-Token hat ein unerwartetes Format (hkc_…) – nicht gespeichert';
		}
	}
	if ( ! empty( $_POST['hb_delete'] ) ) {
		unset( $c['hb_token'] );
	}
	update_option( SJN_CREDENTIALS, $c, false );
	delete_transient( SJN_EV_CACHE );
	set_transient( 'hkc_sjn_notice_' . get_current_user_id(), $errors ? array( 'error', implode( '. ', $errors ) ) : array( 'success', 'Zugänge gespeichert. Mit „Verbindung testen“ prüfen.' ), 300 );
	wp_safe_redirect( sjn_admin_url( 'zugaenge' ) );
	exit;
} );

/** Verbindung zu einer Quelle prüfen (nur lesend). array( ok, text ). */
function sjn_test_source( $source ) {
	if ( ! sjn_source_ready( $source ) ) {
		return array( false, sjn_source_label( $source ) . ': nicht eingerichtet' );
	}
	$t0 = microtime( true );
	$d  = sjn_source_members( $source );
	if ( is_wp_error( $d ) ) {
		return array( false, sjn_source_label( $source ) . ': ' . $d->get_error_message() );
	}
	return array( true, sprintf( '%s: Verbindung OK – %d aktive Mitglieder, %d Vorstand, %d aktive mit Code (%.1f s)',
		sjn_source_label( $source ), count( $d['active'] ), count( $d['board'] ), count( array_intersect_key( $d['codes'], $d['active'] ) ), microtime( true ) - $t0 ) );
}

add_action( 'admin_post_sjn_test_source', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Keine Berechtigung' );
	}
	check_admin_referer( 'sjn_test_source' );
	$src = isset( $_GET['source'] ) && SJN_SOURCE_HB === $_GET['source'] ? SJN_SOURCE_HB : SJN_SOURCE_EV;
	list( $ok, $text ) = sjn_test_source( $src );
	set_transient( 'hkc_sjn_notice_' . get_current_user_id(), array( $ok ? 'success' : 'error', $text ), 300 );
	wp_safe_redirect( sjn_admin_url( 'zugaenge' ) );
	exit;
} );

/** Bereich „Zugänge“: Tokens und Adresse, Werte aus wp-config.php haben Vorrang. */
function sjn_credentials_section() {
	echo '<h2>Zugänge</h2>';
	$notice = get_transient( 'hkc_sjn_notice_' . get_current_user_id() );
	if ( is_array( $notice ) ) {
		delete_transient( 'hkc_sjn_notice_' . get_current_user_id() );
		echo '<div class="notice notice-' . esc_attr( $notice[0] ) . ' inline"><p>' . esc_html( $notice[1] ) . '</p></div>';
	}
	echo '<p>Tokens werden nie angezeigt (nur die letzten 4 Zeichen). Leer lassen = unverändert. Beide Tokens werden automatisch erneuert.</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">';
	wp_nonce_field( 'sjn_save_credentials' );
	echo '<input type="hidden" name="action" value="sjn_save_credentials"><table class="form-table" role="presentation">';
	$test = function ( $src ) {
		return '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sjn_test_source&source=' . $src ), 'sjn_test_source' ) ) . '">Verbindung testen</a>';
	};
	$row = function ( $label, $name, $const, $current, $is_secret, $delete, $src = '' ) use ( $test ) {
		echo '<tr><th scope="row"><label for="sjn-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( sjn_from_config( $const ) ) {
			echo '<em>steht in wp-config.php (' . esc_html( $const ) . ') und hat Vorrang' . ( $is_secret ? ': ' . esc_html( sjn_mask( $current ) ) : ': ' . esc_html( $current ) ) . '</em>';
		} elseif ( $is_secret ) {
			echo '<input type="password" id="sjn-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="" class="regular-text" autocomplete="new-password" placeholder="' . esc_attr( '' === $current ? 'nicht eingetragen' : 'gespeichert ' . sjn_mask( $current ) ) . '">';
			if ( '' !== $current ) {
				echo ' <label><input type="checkbox" name="' . esc_attr( $delete ) . '" value="1"> entfernen</label>';
			}
		} else {
			echo '<input type="url" id="sjn-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $current ) . '" class="regular-text" placeholder="https://base.hkc-magdeburg.de">';
		}
		if ( '' !== $src ) {
			echo '<p>' . $test( $src ) . '</p>';
		}
		echo '</td></tr>';
	};
	$row( 'EasyVerein-Token (nur lesen)', 'ev_token', 'HKC_EASYVEREIN_TOKEN', sjn_ev_config_token(), true, 'ev_delete', SJN_SOURCE_EV );
	$row( 'HKCBase-Adresse', 'hb_url', 'HKC_HKCBASE_URL', sjn_credential( 'hb_url', 'HKC_HKCBASE_URL' ), false, '' );
	$row( 'HKCBase-Token', 'hb_token', 'HKC_HKCBASE_TOKEN', sjn_hb_config_token(), true, 'hb_delete', SJN_SOURCE_HB );
	echo '</table>';
	submit_button( 'Zugänge speichern', 'primary', 'submit', false );
	echo '<p class="description">HKCBase-Token: in HKCBase unter Integrationen › API-Zugänge, von einem Benutzer mit „Mitglieder: Lesen“ ohne Gruppen-Einschränkung.</p>';
	echo '</form>';
}

/** Bereich „Datenquelle“ der Einstellungsseite. */
function sjn_source_section() {
	$current = sjn_source();
	echo '<h2>Datenquelle für Mitglieder und Codes</h2>';
	if ( isset( $_GET['source_saved'] ) ) {
		echo '<div class="notice notice-success inline"><p>Datenquelle gewechselt. Wirkt sofort beim Einlösen unbekannter Codes; die Coupons werden beim nächsten Abgleich angepasst („Jetzt abgleichen“).</p></div>';
	}
	if ( isset( $_GET['source_error'] ) ) {
		echo '<div class="notice notice-error inline"><p>Nicht gewechselt: Diese Quelle ist noch nicht eingerichtet (Zugänge unten eintragen).</p></div>';
	}
	echo '<p>Aktiv: <strong>' . esc_html( sjn_source_label() ) . '</strong>. Die Website liest nur; Codes vergibt das HKC Portal.</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Datenquelle wirklich wechseln?\');">';
	wp_nonce_field( 'sjn_save_source' );
	echo '<input type="hidden" name="action" value="sjn_save_source">';
	$rows = array(
		SJN_SOURCE_EV => 'EasyVerein' . ( sjn_source_ready( SJN_SOURCE_EV ) ? '' : ' – nicht eingerichtet (Token unter Zugänge eintragen)' ),
		SJN_SOURCE_HB => 'HKCBase' . ( sjn_source_ready( SJN_SOURCE_HB ) ? ' (' . sjn_hb_base() . ')' : ' – nicht eingerichtet (Adresse und Token unter Zugänge eintragen)' ),
	);
	foreach ( $rows as $key => $text ) {
		echo '<p><label><input type="radio" name="source" value="' . esc_attr( $key ) . '"' . checked( $current, $key, false ) . disabled( ! sjn_source_ready( $key ), true, false ) . '> ' . esc_html( $text ) . '</label></p>';
	}
	submit_button( 'Datenquelle speichern', 'secondary', 'submit', false );
	echo ' <a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sjn_compare_sources' ), 'sjn_compare_sources' ) ) . '">Quellen vergleichen (ändert nichts)</a>';
	echo '</form>';
	$cmp = get_option( SJN_COMPARE_RESULT );
	if ( is_array( $cmp ) ) {
		echo '<h3>Vergleich vom ' . esc_html( $cmp['time'] ) . '</h3><table class="widefat striped" style="max-width:900px"><thead><tr><th>Quelle</th><th>Aktive</th><th>Inaktive</th><th>Vorstand</th><th>Aktive mit Code</th><th>Dauer</th></tr></thead><tbody>';
		foreach ( (array) $cmp['sources'] as $src => $r ) {
			echo '<tr><td>' . esc_html( sjn_source_label( $src ) ) . '</td>';
			if ( isset( $r['error'] ) ) {
				echo '<td colspan="5">Fehler: ' . esc_html( $r['error'] ) . '</td></tr>';
				continue;
			}
			echo '<td>' . (int) $r['active'] . '</td><td>' . (int) $r['inactive'] . '</td><td>' . (int) $r['board'] . '</td><td>' . (int) $r['codes'] . '</td><td>' . esc_html( $r['seconds'] ) . ' s</td></tr>';
		}
		echo '</tbody></table>';
		if ( isset( $cmp['diff'] ) ) {
			if ( ! empty( $cmp['same'] ) ) {
				echo '<p><strong>✓ Beide Quellen liefern dieselben Mitglieder, denselben Vorstand und dieselben Codes.</strong> Ein Wechsel ändert keine Coupons.</p>';
			} else {
				$labels = array(
					'nur_ev_aktiv'     => 'Nur in EasyVerein aktiv',
					'nur_hb_aktiv'     => 'Nur in HKCBase aktiv',
					'vorstand_nur_ev'  => 'Vorstand nur in EasyVerein',
					'vorstand_nur_hb'  => 'Vorstand nur in HKCBase',
					'code_abweichend'  => 'Code unterschiedlich',
					'code_fehlt_in_hb' => 'Code fehlt in HKCBase',
				);
				echo '<ul style="list-style:disc;margin-left:20px">';
				foreach ( $labels as $k => $t ) {
					$refs = (array) ( $cmp['diff'][ $k ] ?? array() );
					if ( $refs ) {
						echo '<li>' . esc_html( $t . ': ' . count( $refs ) . ' (Nr. ' . implode( ', ', array_slice( $refs, 0, 30 ) ) . ( count( $refs ) > 30 ? ', …' : '' ) . ')' ) . '</li>';
					}
				}
				echo '</ul><p>Beim Wechsel würden diese Unterschiede im nächsten Abgleich wirksam (neue/inaktive Coupons, Vorstandsstatus).</p>';
			}
		}
	}
}

/** Adresse eines Reiters der Einstellungsseite. */
function sjn_admin_url( $tab = 'uebersicht', $args = array() ) {
	$tabs = sjn_admin_tabs();
	$tab  = isset( $tabs[ $tab ] ) ? $tab : 'uebersicht';
	return add_query_arg( array_merge( array( 'page' => 'hkc-gutscheine', 'tab' => $tab ), $args ), admin_url( 'options-general.php' ) );
}

function sjn_admin_tabs() {
	return array(
		'uebersicht'      => 'Übersicht',
		'veranstaltungen' => 'Veranstaltungen',
		'abgleich'        => 'Abgleich & Protokoll',
		'datenquelle'     => 'Datenquelle',
		'zugaenge'        => 'Zugänge',
	);
}

/** Link-Button „Jetzt abgleichen“; $back = Reiter, auf den danach zurückgesprungen wird. */
function sjn_sync_button( $back, $primary = false ) {
	$url = wp_nonce_url( admin_url( 'admin-post.php?action=sjn_sync_board&back=' . $back ), 'sjn_sync_board' );
	return '<a class="button' . ( $primary ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '">Jetzt abgleichen</a>';
}

function sjn_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tabs = sjn_admin_tabs();
	$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'uebersicht';
	$tab  = isset( $tabs[ $tab ] ) ? $tab : 'uebersicht';
	echo '<div class="wrap"><h1>HKC Gutscheine</h1><nav class="nav-tab-wrapper" style="margin-bottom:16px">';
	foreach ( $tabs as $key => $label ) {
		echo '<a href="' . esc_url( sjn_admin_url( $key ) ) . '" class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . '</a>';
	}
	echo '</nav>';
	switch ( $tab ) {
		case 'veranstaltungen':
			sjn_tab_events();
			break;
		case 'abgleich':
			sjn_tab_sync();
			break;
		case 'datenquelle':
			sjn_source_section();
			break;
		case 'zugaenge':
			sjn_credentials_section();
			break;
		default:
			sjn_tab_overview();
	}
	echo '</div>';
}

/** Reiter „Übersicht“: Stand auf einen Blick. */
function sjn_tab_overview() {
	global $wpdb;
	$status   = get_option( SJN_SYNC_STATUS );
	$settings = sjn_settings();
	$table    = sjn_coupon_table();
	$counts   = array( 'member' => 0, 'board' => 0, 'inactive' => 0 );
	if ( $table ) {
		foreach ( (array) $wpdb->get_results( "SELECT title, status FROM {$table} WHERE title LIKE 'SJN %' OR title LIKE 'HKC %'" ) as $c ) {
			if ( 'active' !== $c->status ) {
				$counts['inactive']++;
			} elseif ( false !== strpos( $c->title, SJN_BOARD_SUFFIX ) ) {
				$counts['board']++;
			} else {
				$counts['member']++;
			}
		}
	}
	$missing = get_option( SJN_MISSING_OPTION );
	$next    = wp_next_scheduled( SJN_SYNC_HOOK );
	$rows    = array(
		'Datenquelle'          => sjn_source_label() . ( sjn_source_ready() ? '' : ' – ⚠ nicht eingerichtet' ),
		'Letzter Abgleich'     => $status ? $status['time'] . ' – ' . ( $status['ok'] ? 'OK: ' : '⚠ Fehler: ' ) . $status['message'] : 'noch nicht gelaufen',
		'Nächster Abgleich'    => $next ? wp_date( 'd.m.Y H:i', $next ) : '–',
		'Aktive Coupons'       => $counts['member'] . ' Mitglieder (' . number_format( $settings['amount'], 2, ',', '' ) . ' €), ' . $counts['board'] . ' Vorstand (100 %)',
		'Inaktive Coupons'     => $counts['inactive'] . ' (ausgetreten, Code geändert oder gesperrt)',
		'Ohne Code'            => is_array( $missing ) ? count( $missing ) . ' aktive Mitglieder' : '–',
		'Veranstaltungen'      => count( $settings['event_forms'] ) . ' Formulare (Vorstand frei), davon ' . count( $settings['member_forms'] ) . ' mit Mitgliederrabatt',
	);
	echo '<table class="widefat striped" style="max-width:900px"><tbody>';
	foreach ( $rows as $k => $v ) {
		echo '<tr><th style="width:200px">' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
	}
	echo '</tbody></table><p>' . sjn_sync_button( 'uebersicht', true ) . '</p>';
	echo '<p class="description">Der Vorstand ist bei allen Veranstaltungen kostenfrei. Mitglieder bekommen den Rabatt nur bei Formularen mit Haken „Mitgliederrabatt“, jeweils einmal pro Formular. Codes vergibt das HKC Portal, die Website liest nur.</p>';
}

/** Reiter „Veranstaltungen“: Haken je Formular und Rabattbetrag. */
function sjn_tab_events() {
	global $wpdb;
	$settings = sjn_settings();
	$forms    = $wpdb->get_results( "SELECT id, title, has_payment, form_fields FROM {$wpdb->prefix}fluentform_forms WHERE has_payment = 1 OR id IN (" . implode( ',', array_map( 'intval', array_merge( array( 0 ), $settings['event_forms'], $settings['member_forms'] ) ) ) . ") ORDER BY id DESC" );
	if ( isset( $_GET['saved'] ) ) {
		echo '<div class="notice notice-success inline"><p>Gespeichert. Die Coupons werden beim nächsten Abgleich angepasst. ' . sjn_sync_button( 'veranstaltungen' ) . '</p></div>';
	}
	echo '<div class="notice notice-info inline"><p><strong>Neue Veranstaltung mit Gutscheinen:</strong> 1. Formular wie gewohnt kopieren (z. B. vom letzten Lehrgang). 2. Im Formular-Editor das Feld „Gutschein“ (Coupon) unter die Ticket-Auswahl ziehen und speichern. 3. Hier „Veranstaltung“ und ggf. „Mitgliederrabatt“ anhaken, speichern, „Jetzt abgleichen“. Optional: In der Teilnehmer-Mail unter Gesamtbetrag den Platzhalter {sjn_vorstand_hinweis} einfügen (Auswahl „HKC Gutscheine“). Großschreibung und automatisches Einlösen des Codes laufen automatisch.</p></div>';
	echo '<p>Shop-Formulare (z. B. Bestellungen) ohne Haken lassen.</p>';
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
}

/** Reiter „Abgleich & Protokoll“. */
function sjn_tab_sync() {
	$next = wp_next_scheduled( SJN_SYNC_HOOK );
	echo '<p>Der Abgleich mit ' . esc_html( sjn_source_label() ) . ' läuft jede Nacht gegen 03:00' . ( $next ? ' (nächster Lauf ' . esc_html( wp_date( 'd.m.Y H:i', $next ) ) . ')' : '' ) . '. Mehr als ' . (int) SJN_MAX_NEW . ' neue Codes auf einmal werden nur per Klick angelegt.</p>';
	echo '<p>' . sjn_sync_button( 'abgleich', true ) . '</p>';
	$missing = get_option( SJN_MISSING_OPTION );
	if ( is_array( $missing ) && $missing ) {
		echo '<p>' . count( $missing ) . ' aktive Mitglieder ohne Code in ' . esc_html( sjn_source_label() ) . ' (Stand letzter Abgleich; Codes vergibt das HKC Portal): Nr. ' . esc_html( implode( ', ', array_slice( $missing, 0, 50 ) ) ) . ( count( $missing ) > 50 ? ', …' : '' ) . '</p>';
	}
	$log = get_option( SJN_LOG_OPTION );
	echo '<h2>Letzte Abgleiche</h2><table class="widefat striped" style="max-width:1000px"><thead><tr><th style="width:150px">Zeit</th><th>Ergebnis</th><th>Einzelheiten</th></tr></thead><tbody>';
	foreach ( is_array( $log ) ? $log : array() as $e ) {
		echo '<tr><td>' . esc_html( $e['time'] ) . '</td><td>' . esc_html( ( $e['ok'] ? 'OK: ' : 'Fehler: ' ) . $e['message'] ) . '</td><td>' . esc_html( implode( ', ', array_slice( (array) $e['details'], 0, 30 ) ) ) . '</td></tr>';
	}
	echo '</tbody></table>';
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
	$meta[] = esc_html( 'Datenquelle: ' . sjn_source_label() );
	$meta[] = '<a href="' . esc_url( sjn_admin_url() ) . '">Einstellungen</a>';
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
