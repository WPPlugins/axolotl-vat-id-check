<?php
/**
 * Abfrage beim MIAS/VIES-Dienst der Europäischen Kommission.
 *
 * Zuerst die REST-Schnittstelle, bei einem Fehler die SOAP-Schnittstelle als
 * zweiter Weg. Beides über wp_remote_* – die PHP-Erweiterung „soap" wird nicht
 * gebraucht. Ergebnisse liegen in einem Transient.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_VIES {

	/**
	 * REST-Endpunkt.
	 */
	const REST_URL = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

	/**
	 * SOAP-Endpunkt.
	 */
	const SOAP_URL = 'https://ec.europa.eu/taxation_customs/vies/services/checkVatService';

	/**
	 * Eine Nummer prüfen.
	 *
	 * @param string $prefix Präfix, z. B. DE.
	 * @param string $digits Nummer ohne Präfix.
	 * @param bool   $refresh Zwischenspeicher übergehen.
	 * @return array {
	 *     @type bool|null $valid   true, false oder null (nicht prüfbar).
	 *     @type string    $name    Firmenname, soweit vom Mitgliedsstaat geliefert.
	 *     @type string    $address Anschrift, soweit geliefert.
	 *     @type string    $source  rest | soap | cache.
	 *     @type string    $error   Fehlerschlüssel, wenn nicht prüfbar.
	 *     @type string    $identifier Abfragenummer von VIES, wenn die eigene
	 *                                 USt-ID mitgeschickt wurde.
	 * }
	 */
	public static function check( $prefix, $digits, $refresh = false ) {
		$prefix = strtoupper( (string) $prefix );
		$digits = strtoupper( (string) $digits );

		if ( '' === $prefix || '' === $digits ) {
			return self::result( null, '', '', 'none', 'empty' );
		}

		$key = 'axvat_v1_' . md5( $prefix . $digits );

		if ( ! $refresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) && array_key_exists( 'valid', $cached ) ) {
				$cached['source'] = 'cache';
				return $cached;
			}
		}

		/**
		 * Erlaubt es, die Abfrage komplett zu ersetzen (z. B. für Tests oder
		 * für das Pro-Add-on mit der Abfrage beim Bundeszentralamt für Steuern).
		 *
		 * @param array|null $result Fertiges Ergebnis oder null für den Normalweg.
		 * @param string     $prefix Präfix.
		 * @param string     $digits Nummer ohne Präfix.
		 */
		$result = apply_filters( 'axvat_pre_check', null, $prefix, $digits );

		if ( ! is_array( $result ) ) {
			$result = self::request_rest( $prefix, $digits );

			// Der zweite Weg lohnt nur, wenn der erste schnell gescheitert ist.
			// Lief die Zeitgrenze ab, hängt der Mitgliedsstaat – dann antwortet
			// auch SOAP nicht, und der Kunde wartete doppelt so lange umsonst.
			$zweiter_weg = null === $result['valid']
				&& ! in_array( $result['error'], array( 'invalid_input', 'timeout' ), true );

			if ( $zweiter_weg ) {
				$soap = self::request_soap( $prefix, $digits );
				if ( null !== $soap['valid'] ) {
					$result = $soap;
				}
			}
		}

		if ( null !== $result['valid'] ) {
			$days = max( 1, (int) axvat_get_option( 'cache_days' ) );
			$ttl  = $result['valid'] ? $days * DAY_IN_SECONDS : HOUR_IN_SECONDS;
			set_transient( $key, $result, $ttl );
		}

		/**
		 * Filtert das Ergebnis einer Prüfung.
		 *
		 * @param array  $result Ergebnis.
		 * @param string $prefix Präfix.
		 * @param string $digits Nummer ohne Präfix.
		 */
		return apply_filters( 'axvat_check_result', $result, $prefix, $digits );
	}

	/**
	 * Abfrage über die REST-Schnittstelle.
	 *
	 * @param string $prefix Präfix.
	 * @param string $digits Nummer ohne Präfix.
	 * @return array
	 */
	private static function request_rest( $prefix, $digits ) {
		$payload = array(
			'countryCode' => $prefix,
			'vatNumber'   => $digits,
		);

		/**
		 * Eigene USt-ID des Shops, um von VIES eine Abfragenummer
		 * (requestIdentifier) als Nachweis zu bekommen.
		 *
		 * @param array $requester Mit den Schlüsseln country und number.
		 */
		$requester = apply_filters( 'axvat_requester', array() );

		if ( ! empty( $requester['country'] ) && ! empty( $requester['number'] ) ) {
			$payload['requesterMemberStateCode'] = strtoupper( (string) $requester['country'] );
			$payload['requesterNumber']          = strtoupper( (string) $requester['number'] );
		}

		$response = wp_remote_post(
			self::REST_URL,
			array(
				'timeout'    => self::timeout(),
				'headers'    => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'       => wp_json_encode( $payload ),
				'user-agent' => 'AxolotlVatIdCheck/' . AXVAT_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::result( null, '', '', 'rest', self::error_key( $response ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return self::result( null, '', '', 'rest', 200 === $code ? 'bad_response' : 'http_' . $code );
		}

		if ( ! empty( $body['errorWrappers'] ) && is_array( $body['errorWrappers'] ) ) {
			$first = reset( $body['errorWrappers'] );
			$error = isset( $first['error'] ) ? (string) $first['error'] : 'unknown';

			// INVALID_INPUT ist eine Aussage über die Nummer selbst, alles
			// andere eine Störung auf dem Weg dorthin.
			if ( 'INVALID_INPUT' === $error ) {
				return self::result( false, '', '', 'rest', 'invalid_input' );
			}

			return self::result( null, '', '', 'rest', strtolower( $error ) );
		}

		// Der Dienst antwortet je Endpunkt mit „valid" oder „isValid".
		$valid = null;
		if ( array_key_exists( 'valid', $body ) && is_bool( $body['valid'] ) ) {
			$valid = $body['valid'];
		} elseif ( array_key_exists( 'isValid', $body ) && is_bool( $body['isValid'] ) ) {
			$valid = $body['isValid'];
		}

		if ( null === $valid ) {
			return self::result( null, '', '', 'rest', 'bad_response' );
		}

		// „userError" trägt bei einer Störung den Grund; nur VALID und INVALID
		// sind eine Antwort über die Nummer.
		$user_error = isset( $body['userError'] ) ? strtoupper( (string) $body['userError'] ) : '';

		if ( '' !== $user_error && ! in_array( $user_error, array( 'VALID', 'INVALID' ), true ) ) {
			return self::result( null, '', '', 'rest', strtolower( $user_error ) );
		}

		// Bei einer ungültigen Nummer liefert VIES „---" als Platzhalter.
		$name    = isset( $body['name'] ) ? (string) $body['name'] : '';
		$address = isset( $body['address'] ) ? (string) $body['address'] : '';

		return self::result(
			$valid,
			'---' === $name ? '' : $name,
			'---' === $address ? '' : $address,
			'rest',
			'',
			isset( $body['requestIdentifier'] ) ? (string) $body['requestIdentifier'] : ''
		);
	}

	/**
	 * Abfrage über die SOAP-Schnittstelle, als zweiter Weg.
	 *
	 * @param string $prefix Präfix.
	 * @param string $digits Nummer ohne Präfix.
	 * @return array
	 */
	private static function request_soap( $prefix, $digits ) {
		$envelope  = '<?xml version="1.0" encoding="UTF-8"?>';
		$envelope .= '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"';
		$envelope .= ' xmlns:urn="urn:ec.europa.eu:taxud:vies:services:checkVat:types">';
		$envelope .= '<soapenv:Body><urn:checkVat>';
		$envelope .= '<urn:countryCode>' . esc_html( $prefix ) . '</urn:countryCode>';
		$envelope .= '<urn:vatNumber>' . esc_html( $digits ) . '</urn:vatNumber>';
		$envelope .= '</urn:checkVat></soapenv:Body></soapenv:Envelope>';

		$response = wp_remote_post(
			self::SOAP_URL,
			array(
				'timeout'    => self::timeout(),
				'headers'    => array(
					'Content-Type' => 'text/xml; charset=utf-8',
					'SOAPAction'   => '',
				),
				'body'       => $envelope,
				'user-agent' => 'AxolotlVatIdCheck/' . AXVAT_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::result( null, '', '', 'soap', self::error_key( $response ) );
		}

		$body = (string) wp_remote_retrieve_body( $response );

		if ( preg_match( '#<(?:[a-z0-9]+:)?faultstring[^>]*>(.*?)</#is', $body, $fault ) ) {
			$error = trim( wp_strip_all_tags( $fault[1] ) );
			if ( 'INVALID_INPUT' === strtoupper( $error ) ) {
				return self::result( false, '', '', 'soap', 'invalid_input' );
			}
			return self::result( null, '', '', 'soap', strtolower( $error ) );
		}

		if ( ! preg_match( '#<(?:[a-z0-9]+:)?valid[^>]*>(true|false)</#is', $body, $match ) ) {
			return self::result( null, '', '', 'soap', 'bad_response' );
		}

		$name    = preg_match( '#<(?:[a-z0-9]+:)?name[^>]*>(.*?)</#is', $body, $n ) ? trim( $n[1] ) : '';
		$address = preg_match( '#<(?:[a-z0-9]+:)?address[^>]*>(.*?)</#is', $body, $a ) ? trim( $a[1] ) : '';

		$name    = '---' === $name ? '' : html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
		$address = '---' === $address ? '' : html_entity_decode( $address, ENT_QUOTES, 'UTF-8' );

		return self::result( 'true' === strtolower( $match[1] ), $name, $address, 'soap', '' );
	}

	/**
	 * Zeitgrenze der Abfrage in Sekunden.
	 *
	 * VIES antwortet je Mitgliedsstaat sehr unterschiedlich schnell; auf einem
	 * deutschen Server gemessene Werte reichen von 0,1 bis über 8 Sekunden.
	 * Darum sind 15 Sekunden der Standard: knapp genug für die Kasse, weit
	 * genug für die langsamen Register.
	 *
	 * @return int
	 */
	private static function timeout() {
		/**
		 * Filtert die Zeitgrenze der VIES-Abfrage.
		 *
		 * @param int $timeout Sekunden.
		 */
		return (int) apply_filters( 'axvat_request_timeout', 15 );
	}

	/**
	 * Unterscheidet eine abgelaufene Zeitgrenze von anderen Netzfehlern.
	 *
	 * @param WP_Error $error Fehler der HTTP-Schicht.
	 * @return string
	 */
	private static function error_key( $error ) {
		$text = strtolower( $error->get_error_message() );

		if ( false !== strpos( $text, 'timed out' ) || false !== strpos( $text, 'timeout' ) ) {
			return 'timeout';
		}

		return 'http_error';
	}

	/**
	 * Ergebnis in einheitlicher Form.
	 *
	 * @param bool|null $valid   Gültig, ungültig oder unbekannt.
	 * @param string    $name    Firmenname.
	 * @param string    $address Anschrift.
	 * @param string    $source     Quelle.
	 * @param string    $error      Fehlerschlüssel.
	 * @param string    $identifier Abfragenummer von VIES, wenn vorhanden.
	 * @return array
	 */
	private static function result( $valid, $name, $address, $source, $error, $identifier = '' ) {
		return array(
			'valid'      => $valid,
			'name'       => $name,
			'address'    => $address,
			'source'     => $source,
			'error'      => $error,
			'identifier' => $identifier,
		);
	}
}
