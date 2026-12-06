<?php
/**
 * HttpClient implementation on the WordPress HTTP API.
 *
 * @package Silkrix
 */

namespace Silkrix\Http;

/**
 * Sends each request with wp_safe_remote_request().
 *
 * Every request goes through the WordPress HTTP API, so the site's proxy,
 * WP_HTTP_BLOCK_EXTERNAL and the http_* filters all apply.
 *
 * SSRF protection has two parts. First, the host is resolved once and refused
 * when it has no public address. Second, that same address is pinned to the
 * connection with CURLOPT_RESOLVE, so a second DNS answer cannot send the
 * request somewhere else (DNS rebinding). wp_safe_remote_request() then runs
 * its own check on top. Without cURL the address cannot be pinned, and
 * external host names are not requested.
 */
class WpHttpClient implements HttpClient {

	/**
	 * Request timeout in seconds.
	 */
	const TIMEOUT = 10;

	/**
	 * Maximum body bytes read from a GET response.
	 */
	const MAX_BYTES = 65536;

	/**
	 * IPv4 ranges never requested, besides PHP's private and reserved ranges.
	 *
	 * Listed explicitly because PHP's filter flags differ between versions.
	 */
	const BLOCKED_IPV4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',   // Shared address space (CGNAT); some clouds serve metadata here.
		'127.0.0.0/8',
		'169.254.0.0/16',  // Link-local, including cloud metadata at 169.254.169.254.
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'224.0.0.0/3',     // Multicast and reserved.
	);

	/**
	 * Target of the request in flight: host, port and pinned IP.
	 *
	 * @var array<string, mixed>|null
	 */
	private $target;

	/**
	 * Sends the requests one after another.
	 *
	 * @param array<int|string, array<string, mixed>> $requests Requests, keyed by any ID.
	 * @return array<int|string, array<string, mixed>> Responses with the same keys.
	 */
	public function send( array $requests ) {
		$responses = array();

		foreach ( $requests as $key => $request ) {
			$responses[ $key ] = $this->request( $request );
		}

		return $responses;
	}

	/**
	 * Sends one request.
	 *
	 * @param array<string, mixed> $request Request (see HttpClient).
	 * @return array<string, mixed> Response.
	 */
	private function request( array $request ) {
		$target = self::target( $request['url'] );

		if ( null !== $target['error'] ) {
			return self::error_response( $target['error'] );
		}

		if ( null !== $target['ip'] && ! self::can_pin() ) {
			return self::error_response( 'no_curl' );
		}

		$this->target = $target;

		add_filter( 'http_allowed_safe_ports', array( $this, 'allow_port' ) );
		add_filter( 'http_request_host_is_external', array( $this, 'allow_internal_host' ) );
		add_action( 'http_api_curl', array( $this, 'pin_address' ) );

		$result = wp_safe_remote_request(
			$request['url'],
			array(
				'method'              => 'GET' === $request['method'] ? 'GET' : 'HEAD',
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'user-agent'          => $request['user_agent'],
				'sslverify'           => ! empty( $request['verify_ssl'] ),
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array(
					'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'en-US,en;q=0.9',
				),
			)
		);

		remove_filter( 'http_allowed_safe_ports', array( $this, 'allow_port' ) );
		remove_filter( 'http_request_host_is_external', array( $this, 'allow_internal_host' ) );
		remove_action( 'http_api_curl', array( $this, 'pin_address' ) );

		$this->target = null;

		return self::to_response( $result );
	}

	/**
	 * Adds the URL's own port to the ports wp_safe_remote_request() accepts.
	 *
	 * WordPress refuses every port except 80, 443 and 8080; public sites on
	 * other ports are legitimate links. Private and local addresses stay
	 * refused on any port.
	 *
	 * @param int[] $ports Allowed ports.
	 * @return int[]
	 */
	public function allow_port( $ports ) {
		$ports[] = $this->target['port'];

		return $ports;
	}

	/**
	 * Lets a private or local host through when the silkrix_allow_internal_hosts filter says so.
	 *
	 * @param bool $external Whether WordPress treats the host as external.
	 * @return bool
	 */
	public function allow_internal_host( $external ) {
		return $this->target['internal'] ? true : $external;
	}

	/**
	 * Pins the validated IP address to the cURL connection.
	 *
	 * The certificate is still verified against the host name.
	 *
	 * @param resource|\CurlHandle $handle cURL handle, passed by the HTTP API.
	 */
	public function pin_address( $handle ) {
		if ( null === $this->target || null === $this->target['ip'] ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Option on the handle of the WordPress HTTP API, set from its http_api_curl action.
		curl_setopt( $handle, CURLOPT_RESOLVE, array( $this->target['host'] . ':' . $this->target['port'] . ':' . $this->target['ip'] ) );
	}

	/**
	 * Whether the HTTP API will use cURL, the only transport that can pin an address.
	 *
	 * @return bool
	 */
	private static function can_pin() {
		return function_exists( 'curl_init' ) && function_exists( 'curl_exec' ) && defined( 'CURLOPT_RESOLVE' );
	}

	/**
	 * Checks a URL before sending it: SSRF protection and DNS.
	 *
	 * @param string $url URL.
	 * @return string|null Error code ("dns" or "private_host"), or null when the URL may be requested.
	 */
	public static function validation_error( $url ) {
		$target = self::target( $url );

		return $target['error'];
	}

	/**
	 * Resolves a URL to the address its request will connect to.
	 *
	 * The site's own host is allowed even when it resolves to a local address,
	 * as it does on development machines; WordPress makes the same exception.
	 *
	 * @param string $url URL.
	 * @return array<string, mixed> `error` (null, "dns" or "private_host"), `host`, `port`,
	 *                              `ip` (address to pin, or null) and `internal` (allowed by filter).
	 */
	private static function target( $url ) {
		$parts  = wp_parse_url( $url );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$target = array(
			'error'    => null,
			'host'     => $host,
			'port'     => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 ),
			'ip'       => null,
			'internal' => false,
		);

		if ( '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			$target['error'] = 'private_host';
			return $target;
		}

		/**
		 * Filters whether URLs on private or local networks may be checked.
		 *
		 * @param bool $allow Default false.
		 */
		if ( apply_filters( 'silkrix_allow_internal_hosts', false ) ) {
			$target['internal'] = true;
			return $target;
		}

		if ( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === $host ) {
			return $target;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			// An IP address needs no DNS, so there is nothing to pin.
			$target['error'] = self::is_public_ipv4( $host ) ? null : 'private_host';
			return $target;
		}

		if ( false !== strpos( $host, ':' ) ) {
			// IPv6 literal: the WordPress HTTP API does not accept them as safe URLs.
			$target['error'] = 'private_host';
			return $target;
		}

		$ips = gethostbynamel( $host );

		if ( empty( $ips ) ) {
			$target['error'] = 'dns';
			return $target;
		}

		foreach ( $ips as $ip ) {
			if ( self::is_public_ipv4( $ip ) ) {
				$target['ip'] = $ip;
				return $target;
			}
		}

		$target['error'] = 'private_host';

		return $target;
	}

	/**
	 * Whether an IPv4 address is public.
	 *
	 * @param string $ip IPv4 address.
	 * @return bool
	 */
	private static function is_public_ipv4( $ip ) {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$long = ip2long( $ip );

		foreach ( self::BLOCKED_IPV4 as $range ) {
			list( $subnet, $bits ) = explode( '/', $range );
			$mask                  = -1 << ( 32 - (int) $bits );

			if ( ( $long & $mask ) === ( ip2long( $subnet ) & $mask ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Converts an HTTP API result into a response array.
	 *
	 * @param array|\WP_Error $result Result of wp_safe_remote_request().
	 * @return array<string, mixed>
	 */
	private static function to_response( $result ) {
		if ( is_wp_error( $result ) ) {
			return self::error_response( self::error_code( $result->get_error_message(), $result->get_error_code() ) );
		}

		$raw     = wp_remote_retrieve_headers( $result );
		$raw     = is_object( $raw ) && method_exists( $raw, 'getAll' ) ? $raw->getAll() : (array) $raw;
		$headers = array();

		foreach ( $raw as $name => $values ) {
			$headers[ strtolower( $name ) ] = implode( ', ', (array) $values );
		}

		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $result ),
			'headers' => $headers,
			'body'    => (string) wp_remote_retrieve_body( $result ),
			'error'   => null,
		);
	}

	/**
	 * Maps an HTTP API error to an error code.
	 *
	 * @param string $message Error message from the transport.
	 * @param string $code    WP_Error code.
	 * @return string
	 */
	public static function error_code( $message, $code = 'http_request_failed' ) {
		$message = strtolower( $message );

		// Refused before sending: an unsafe URL, or requests blocked by the site's configuration.
		if ( 'http_request_not_executed' === $code || false !== strpos( $message, 'valid url' ) ) {
			return 'private_host';
		}

		if ( preg_match( '/curl error (6|7):|could not resolve|name or service not known|getaddrinfo|no such host/', $message ) ) {
			return false !== strpos( $message, 'curl error 7:' ) ? 'connection' : 'dns';
		}

		if ( preg_match( '/curl error 28:|timed out|timeout/', $message ) ) {
			return 'timeout';
		}

		if ( preg_match( '/curl error (35|51|58|60|77):|ssl|certificate|tls/', $message ) ) {
			return 'ssl';
		}

		return 'connection';
	}

	/**
	 * A response that carries only an error.
	 *
	 * @param string $error Error code.
	 * @return array<string, mixed>
	 */
	private static function error_response( $error ) {
		return array(
			'code'    => 0,
			'headers' => array(),
			'body'    => '',
			'error'   => $error,
		);
	}
}
