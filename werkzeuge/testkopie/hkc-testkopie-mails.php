<?php
/**
 * Plugin Name: HKC Testkopie – Mails umleiten
 * Description: Nur für test.hkc-magdeburg.de: Alle Mails gehen an info@woehler24.de, Betreff mit [TEST], ohne CC/BCC.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Sicherheitsnetz: Auf einer anderen Domain (z. B. der Live-Seite) tut die Datei nichts.
if ( false === strpos( (string) parse_url( get_option( 'home' ), PHP_URL_HOST ), 'test.hkc-magdeburg.de' ) ) {
	return;
}

add_filter( 'wp_mail', function ( $args ) {
	$original        = is_array( $args['to'] ) ? implode( ', ', $args['to'] ) : (string) $args['to'];
	$args['to']      = 'info@woehler24.de';
	$args['subject'] = '[TEST an: ' . $original . '] ' . $args['subject'];
	$headers         = is_array( $args['headers'] ) ? $args['headers'] : explode( "\n", (string) $args['headers'] );
	$args['headers'] = array_values( array_filter( $headers, function ( $h ) {
		return ! preg_match( '/^\s*(cc|bcc)\s*:/i', (string) $h );
	} ) );
	return $args;
}, 999 );
