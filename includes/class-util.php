<?php
/**
 * Stateless helpers: time, durations, IP addresses.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Utility functions.
 */
final class Util {

	/**
	 * Duration units accepted for custom durations, in seconds.
	 *
	 * @return array<string,int>
	 */
	public static function duration_units() {
		return array(
			'minutes' => MINUTE_IN_SECONDS,
			'hours'   => HOUR_IN_SECONDS,
			'days'    => DAY_IN_SECONDS,
			'weeks'   => WEEK_IN_SECONDS,
			'months'  => MONTH_IN_SECONDS,
			'years'   => YEAR_IN_SECONDS,
		);
	}

	/**
	 * Expiry presets offered in the UI.
	 *
	 * @return array<string,array{label:string,seconds:int}>
	 */
	public static function expiry_presets() {
		$presets = array(
			'1h'  => array(
				'label'   => __( '1 hour', 'tempogrant-temporary-login' ),
				'seconds' => HOUR_IN_SECONDS,
			),
			'3h'  => array(
				'label'   => __( '3 hours', 'tempogrant-temporary-login' ),
				'seconds' => 3 * HOUR_IN_SECONDS,
			),
			'1d'  => array(
				'label'   => __( '1 day', 'tempogrant-temporary-login' ),
				'seconds' => DAY_IN_SECONDS,
			),
			'3d'  => array(
				'label'   => __( '3 days', 'tempogrant-temporary-login' ),
				'seconds' => 3 * DAY_IN_SECONDS,
			),
			'1w'  => array(
				'label'   => __( '1 week', 'tempogrant-temporary-login' ),
				'seconds' => WEEK_IN_SECONDS,
			),
			'2w'  => array(
				'label'   => __( '2 weeks', 'tempogrant-temporary-login' ),
				'seconds' => 2 * WEEK_IN_SECONDS,
			),
			'1mo' => array(
				'label'   => __( '1 month', 'tempogrant-temporary-login' ),
				'seconds' => MONTH_IN_SECONDS,
			),
		);

		/**
		 * Filters the expiry presets shown when creating access.
		 *
		 * @param array $presets Map of key => [label, seconds].
		 */
		return (array) apply_filters( 'tempogrant_expiry_presets', $presets );
	}

	/**
	 * Parses a compact duration such as "90m", "12h", "7d", "2w", "3mo", "1y".
	 *
	 * @param string $value Duration string.
	 * @return int Seconds, or 0 when invalid.
	 */
	public static function parse_duration( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( ! preg_match( '/^(\d+)\s*(m|min|mins|minutes?|h|hrs?|hours?|d|days?|w|weeks?|mo|months?|y|years?)$/', $value, $m ) ) {
			return 0;
		}
		$amount = (int) $m[1];
		$unit   = $m[2];
		$map    = array(
			'm'  => MINUTE_IN_SECONDS,
			'mi' => MINUTE_IN_SECONDS,
			'h'  => HOUR_IN_SECONDS,
			'd'  => DAY_IN_SECONDS,
			'w'  => WEEK_IN_SECONDS,
			'mo' => MONTH_IN_SECONDS,
			'y'  => YEAR_IN_SECONDS,
		);
		$key    = 0 === strpos( $unit, 'mo' ) ? 'mo' : ( 0 === strpos( $unit, 'mi' ) ? 'mi' : $unit[0] );

		return self::multiply_seconds( $amount, $map[ $key ] );
	}

	/**
	 * Multiplies amount x unit with overflow protection.
	 *
	 * @param int $amount Amount (>= 1).
	 * @param int $unit   Unit in seconds.
	 * @return int Seconds, or 0 when invalid / out of range.
	 */
	public static function multiply_seconds( $amount, $unit ) {
		$amount = (int) $amount;
		$unit   = (int) $unit;
		if ( $amount < 1 || $unit < 1 ) {
			return 0;
		}
		// Cap at ~1000 years: far beyond any real need, but keeps timestamps sane.
		$max = 1000 * YEAR_IN_SECONDS;
		if ( $amount > intdiv( $max, $unit ) ) {
			return 0;
		}
		return $amount * $unit;
	}

	/**
	 * Converts a local "Y-m-d\TH:i" (datetime-local) or any strtotime-able string
	 * in the site timezone to a UTC timestamp.
	 *
	 * @param string $value Date string.
	 * @return int Timestamp, or 0 when invalid.
	 */
	public static function parse_local_datetime( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return 0;
		}
		try {
			$date = new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception $e ) {
			return 0;
		}
		return $date->getTimestamp();
	}

	/**
	 * Formats a timestamp for an <input type="datetime-local">.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string
	 */
	public static function to_local_input( $timestamp ) {
		return $timestamp ? wp_date( 'Y-m-d\TH:i', (int) $timestamp ) : '';
	}

	/**
	 * Formats a timestamp using the site's date and time formats.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string
	 */
	public static function format_datetime( $timestamp ) {
		if ( ! $timestamp ) {
			return '';
		}
		$date = (string) get_option( 'date_format' );
		$time = (string) get_option( 'time_format' );
		/* translators: 1: date, 2: time. */
		return sprintf( _x( '%1$s at %2$s', 'date and time', 'tempogrant-temporary-login' ), wp_date( '' !== $date ? $date : 'Y-m-d', (int) $timestamp ), wp_date( '' !== $time ? $time : 'H:i', (int) $timestamp ) );
	}

	/**
	 * Human readable length of a duration, e.g. "3 days".
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function format_duration( $seconds ) {
		$seconds = max( 1, (int) $seconds );
		return human_time_diff( 0, $seconds );
	}

	/**
	 * Relative time ("in 3 hours" / "3 hours ago").
	 *
	 * @param int $timestamp Timestamp.
	 * @return string
	 */
	public static function relative_time( $timestamp ) {
		$now = time();
		if ( $timestamp >= $now ) {
			/* translators: %s: human readable duration, e.g. "3 hours". */
			return sprintf( __( 'in %s', 'tempogrant-temporary-login' ), human_time_diff( $now, $timestamp ) );
		}
		/* translators: %s: human readable duration, e.g. "3 hours". */
		return sprintf( __( '%s ago', 'tempogrant-temporary-login' ), human_time_diff( $timestamp, $now ) );
	}

	/**
	 * The client IP address. Uses REMOTE_ADDR only; sites behind a trusted proxy
	 * can supply the real address through the `tempogrant_client_ip` filter.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the detected client IP address.
		 *
		 * Only trust forwarded headers when your proxy is configured to overwrite them.
		 *
		 * @param string $ip IP address from REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'tempogrant_client_ip', $ip );

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Truncated, sanitized user agent.
	 *
	 * @return string
	 */
	public static function user_agent() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return substr( $ua, 0, 255 );
	}

	/**
	 * Parses a list of IPs / CIDR ranges separated by commas, spaces or new lines.
	 *
	 * @param string|array $input Raw list.
	 * @return array{valid:string[],invalid:string[]}
	 */
	public static function parse_ip_list( $input ) {
		$items   = is_array( $input ) ? $input : preg_split( '/[\s,;]+/', (string) $input );
		$valid   = array();
		$invalid = array();
		foreach ( (array) $items as $item ) {
			$item = trim( (string) $item );
			if ( '' === $item ) {
				continue;
			}
			if ( self::is_valid_ip_or_cidr( $item ) ) {
				$valid[] = strtolower( $item );
			} else {
				$invalid[] = $item;
			}
		}
		return array(
			'valid'   => array_values( array_unique( $valid ) ),
			'invalid' => $invalid,
		);
	}

	/**
	 * Whether the value is an IPv4/IPv6 address or CIDR range.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_valid_ip_or_cidr( $value ) {
		if ( filter_var( $value, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		if ( ! preg_match( '#^([0-9a-fA-F:.]+)/(\d{1,3})$#', $value, $m ) ) {
			return false;
		}
		$ip   = $m[1];
		$bits = (int) $m[2];
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $bits <= 32;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $bits <= 128;
		}
		return false;
	}

	/**
	 * Whether an IP matches any address or CIDR range in the list.
	 *
	 * @param string   $ip   IP address.
	 * @param string[] $ranges Allowed IPs / ranges.
	 * @return bool
	 */
	public static function ip_in_list( $ip, array $ranges ) {
		$ip_bin = self::ip_to_binary( (string) $ip );
		if ( false === $ip_bin ) {
			return false;
		}
		foreach ( $ranges as $entry ) {
			if ( false === strpos( $entry, '/' ) ) {
				if ( self::ip_to_binary( $entry ) === $ip_bin ) {
					return true;
				}
				continue;
			}
			list( $subnet, $bits ) = explode( '/', $entry, 2 );
			$subnet_bin            = self::ip_to_binary( $subnet );
			$bits                  = (int) $bits;
			if ( false === $subnet_bin || strlen( $subnet_bin ) !== strlen( $ip_bin ) || $bits < 0 || $bits > 8 * strlen( $ip_bin ) ) {
				continue;
			}
			$bytes = intdiv( $bits, 8 );
			$rem   = $bits % 8;
			if ( substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
				continue;
			}
			if ( 0 === $rem ) {
				return true;
			}
			$mask = ( 0xff << ( 8 - $rem ) ) & 0xff;
			if ( ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $subnet_bin[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Packed binary form of a valid IP address.
	 *
	 * @param string $ip IP address.
	 * @return string|false
	 */
	private static function ip_to_binary( $ip ) {
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
	}

	/**
	 * Parses a list of e-mail addresses.
	 *
	 * @param string $input Comma / newline separated list.
	 * @return string[]
	 */
	public static function parse_email_list( $input ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $input ) as $email ) {
			$email = sanitize_email( $email );
			if ( $email && is_email( $email ) ) {
				$out[] = $email;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Is the current request a REST API request?
	 *
	 * @return bool
	 */
	public static function is_rest_request() {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return false !== strpos( $uri, '/' . rest_get_url_prefix() . '/' ) || false !== strpos( $uri, 'rest_route=' );
	}
}
