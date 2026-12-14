<?php
/**
 * Apple Pay's domain check. Before Apple Pay can show on this website, the domain is
 * registered in Datacap's PSCS (the e-commerce deployment's "Apple Pay Partner Merchant
 * Domain"), and Apple then fetches Datacap's verification file from
 * https://<this site>/.well-known/apple-developer-merchantid-domain-association.
 *
 * This plugin answers that address with Datacap's file, so nothing is uploaded by hand.
 * The file is fetched from Datacap and kept, and fetched again weekly so a file Datacap
 * reissues is picked up. A real file at that address is served by the web server before
 * WordPress runs, so one uploaded by hand still wins.
 *
 * Served while this website is connected to Streamline: the domain is verified before
 * Datacap issues the Apple Pay merchant ID, so the file can't wait for Apple Pay to be on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Streamline_Apple_Pay_Domain {

	/** {url, body, fetched_at}: kept as an option, not a transient, so a cache flush can't drop it. */
	const OPTION = 'streamline_apple_pay_domain_file';
	const REFRESH_AFTER = WEEK_IN_SECONDS;

	public static function register(): void {
		// Early, before WordPress looks the address up and answers "page not found".
		add_action( 'parse_request', array( self::class, 'maybe_serve' ), 0 );
	}

	public static function maybe_serve(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! Streamline_Order_Payload::is_apple_pay_domain_request( $uri ) || Streamline_Order_Push::secret() === '' ) {
			return;
		}
		$body = self::file();
		if ( $body === '' ) {
			return;
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Length: ' . strlen( $body ) );
		header( 'X-Robots-Tag: noindex' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Datacap's file, byte for byte.
		exit;
	}

	/** Datacap's file for this website, or '' when it has never been fetched and can't be now. */
	public static function file(): string {
		$url  = self::source_url();
		$kept = get_option( self::OPTION );
		$kept = is_array( $kept ) ? $kept : array();
		$same = ( $kept['url'] ?? '' ) === $url && is_string( $kept['body'] ?? null ) && $kept['body'] !== '';
		if ( $same && time() - (int) ( $kept['fetched_at'] ?? 0 ) < self::REFRESH_AFTER ) {
			return $kept['body'];
		}
		$fetched = self::fetch( $url );
		if ( $fetched !== '' ) {
			update_option( self::OPTION, array( 'url' => $url, 'body' => $fetched, 'fetched_at' => time() ), false );
			return $fetched;
		}
		// Datacap could not be reached: the copy kept for this file still answers.
		return $same ? $kept['body'] : '';
	}

	/** Datacap's file as GET /account names it (its test file for a certification account), else the live one. */
	public static function source_url(): string {
		$state = Streamline_Card_Charge::readiness();
		$url   = (string) ( $state['domain_file_url'] ?? '' );
		return $url !== '' ? $url : Streamline_Order_Payload::APPLE_PAY_DOMAIN_FILE;
	}

	/** The address shoppers' browsers and Apple use, for the settings screen. */
	public static function public_url(): string {
		$parts = wp_parse_url( home_url() );
		return 'https://' . ( $parts['host'] ?? '' ) . Streamline_Order_Payload::APPLE_PAY_DOMAIN_PATH;
	}

	/** Whether the domain can serve the file from this plugin: WordPress must answer at the domain's root. */
	public static function served_at_root(): bool {
		$path = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		return trim( $path, '/' ) === '';
	}

	private static function fetch( string $url ): string {
		$response = wp_remote_get( $url, array( 'timeout' => 10, 'redirection' => 0 ) );
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return '';
		}
		$body = (string) wp_remote_retrieve_body( $response );
		return Streamline_Order_Payload::is_apple_pay_domain_file( $body ) ? $body : '';
	}
}
