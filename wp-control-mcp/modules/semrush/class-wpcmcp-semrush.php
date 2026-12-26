<?php

defined( 'ABSPATH' ) || exit;

/*
 * Semrush API v3 reports. Every call costs API units, so each live call reserves its worst case against the daily
 * limit first. The key is sent in the URL, which is why no error or cache entry ever holds the URL or the key.
 */
final class WPCMCP_Semrush {
	const CAPABILITY          = 'wpcmcp_view_insights';
	const API_URL             = 'https://api.semrush.com/';
	const BALANCE_URL         = 'https://www.semrush.com/users/countapiunits.html';
	const HTTP_TIMEOUT        = 15;
	const UNITS_PER_LINE      = 10;
	const DEFAULT_LIMIT       = 10;
	const MAX_LIMIT           = 100;
	const DEFAULT_DATABASE    = 'us';
	const DEFAULT_DAILY_UNITS = 1000;
	const CACHE_TTL           = 86400;
	const CACHE_PREFIX        = 'wpcmcp_semrush_';
	const USAGE_OPTION        = 'wpcmcp_semrush_usage';
	const DOMAIN_PATTERN      = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/i';
	const DATABASE_PATTERN    = '/\A[a-z]{2}\z/i';
	const OVERVIEW_COLUMNS    = 'Db,Dn,Rk,Or,Ot,Oc,Ad,At,Ac,Sh,Sv';
	const KEYWORD_COLUMNS     = 'Ph,Po,Pp,Pd,Nq,Cp,Ur,Tr,Tc,Co,Nr';

	/* One output name per column code above, in the same order. */
	const OVERVIEW_FIELDS = array( 'database', 'domain', 'rank', 'organic_keywords', 'organic_traffic', 'organic_cost', 'adwords_keywords', 'adwords_traffic', 'adwords_cost', 'pla_keywords', 'pla_uniques' );
	const KEYWORD_FIELDS  = array( 'keyword', 'position', 'previous_position', 'position_difference', 'search_volume', 'cpc', 'url', 'traffic_percent', 'traffic_cost_percent', 'competition', 'number_of_results' );
	const TEXT_FIELDS     = array( 'database', 'domain', 'keyword', 'url' );

	/** @return array<int, array<string, mixed>> */
	public static function abilities() {
		return array(
			array(
				'name'          => 'semrush-domain-overview',
				'label'         => 'Semrush Domain Overview',
				'description'   => 'Semrush domain overview for one domain: rank and organic and paid search figures, one row per database, at most limit rows. Costs 10 API units per row returned. Set dry_run to see the estimate and whether today\'s unit limit allows the call. Answers are cached for 24 hours.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'domain_overview' ),
				'input_schema'  => self::object_schema(
					array(
						'domain'  => self::domain_schema(),
						'limit'   => self::limit_schema(),
						'dry_run' => self::dry_run_schema(),
					),
					array( 'domain' )
				),
				'output_schema' => self::report_schema( self::OVERVIEW_FIELDS, false ),
				'keywords'      => array( 'semrush', 'seo', 'domain overview', 'rank', 'traffic' ),
				'destructive'   => false,
				'idempotent'    => false,
			),
			array(
				'name'          => 'semrush-organic-keywords',
				'label'         => 'Semrush Organic Keywords',
				'description'   => 'Semrush organic search keywords for one domain in one database: position, search volume, CPC, URL and traffic share, at most limit rows. Costs 10 API units per row returned. Set dry_run to see the estimate and whether today\'s unit limit allows the call. Answers are cached for 24 hours.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'organic_keywords' ),
				'input_schema'  => self::object_schema(
					array(
						'domain'   => self::domain_schema(),
						'database' => self::database_schema(),
						'limit'    => self::limit_schema(),
						'dry_run'  => self::dry_run_schema(),
					),
					array( 'domain' )
				),
				'output_schema' => self::report_schema( self::KEYWORD_FIELDS, true ),
				'keywords'      => array( 'semrush', 'seo', 'organic keywords', 'keywords', 'rankings' ),
				'destructive'   => false,
				'idempotent'    => false,
			),
			array(
				'name'          => 'semrush-units',
				'label'         => 'Semrush API Units',
				'description'   => 'Semrush API units left on the account, with this plugin\'s daily use and limit (UTC day). Costs no API units.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'units' ),
				'input_schema'  => self::object_schema( array(), array() ),
				'output_schema' => self::object_schema(
					array(
						'balance'               => array( 'type' => 'integer' ),
						'daily_units_used'      => array( 'type' => 'integer' ),
						'daily_units_limit'     => array( 'type' => 'integer' ),
						'daily_units_remaining' => array( 'type' => 'integer' ),
						'day'                   => array( 'type' => 'string' ),
					),
					array( 'balance', 'daily_units_used', 'daily_units_limit', 'daily_units_remaining', 'day' )
				),
				'keywords'      => array( 'semrush', 'api units', 'balance', 'quota' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
		);
	}

	/** @param array<string, mixed> $input */
	public static function domain_overview( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$domain = self::clean_domain( isset( $input['domain'] ) ? $input['domain'] : null );
		if ( is_wp_error( $domain ) ) {
			return $domain;
		}
		$limit = self::clean_limit( $input );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		$params = array(
			'type'           => 'domain_ranks',
			'domain'         => $domain,
			'display_limit'  => $limit,
			'export_columns' => self::OVERVIEW_COLUMNS,
		);
		return self::run_report( 'domain_ranks', $params, self::OVERVIEW_FIELDS, $limit, self::flag( $input, 'dry_run' ), array( 'domain' => $domain, 'limit' => $limit ) );
	}

	/** @param array<string, mixed> $input */
	public static function organic_keywords( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$domain   = self::clean_domain( isset( $input['domain'] ) ? $input['domain'] : null );
		if ( is_wp_error( $domain ) ) {
			return $domain;
		}
		$database = self::clean_database( $input );
		if ( is_wp_error( $database ) ) {
			return $database;
		}
		$limit = self::clean_limit( $input );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		$params = array(
			'type'           => 'domain_organic',
			'domain'         => $domain,
			'database'       => $database,
			'display_limit'  => $limit,
			'export_columns' => self::KEYWORD_COLUMNS,
		);
		return self::run_report( 'domain_organic', $params, self::KEYWORD_FIELDS, $limit, self::flag( $input, 'dry_run' ), array( 'domain' => $domain, 'database' => $database, 'limit' => $limit ) );
	}

	/** @param array<string, mixed> $input */
	public static function units( $input = array() ) {
		$key = self::api_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$answer = self::fetch( self::BALANCE_URL . '?' . http_build_query( array( 'key' => $key ), '', '&', PHP_QUERY_RFC3986 ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( 1 === preg_match( '/\AERROR (\d+)/', $answer['body'], $match ) ) {
			return self::semrush_error( (int) $match[1] );
		}
		if ( 200 !== $answer['status'] ) {
			return self::http_error( $answer['status'] );
		}
		// Semrush writes the balance with thousands separators, such as 1,000.
		$digits = str_replace( ',', '', $answer['body'] );
		if ( 1 !== preg_match( '/\A\d+\z/', $digits ) ) {
			return self::bad_answer();
		}
		$usage = self::usage_today();
		$daily = self::daily_limit();
		return array(
			'balance'               => (int) $digits,
			'daily_units_used'      => $usage,
			'daily_units_limit'     => $daily,
			'daily_units_remaining' => max( 0, $daily - $usage ),
			'day'                   => gmdate( 'Y-m-d' ),
		);
	}

	/**
	 * Cache first, then the key, then the daily limit, then one request. A dry run stops after the estimate.
	 *
	 * @param array<string, mixed> $params Query values without the key.
	 * @param string[]             $fields One output name per column code, in order.
	 * @param array<string, mixed> $base   Fields that come before the report fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function run_report( $report, $params, $fields, $limit, $dry_run, $base ) {
		$cache_key = self::cache_key( $report, $params );
		$cached    = self::cache_get( $cache_key );
		$usage     = self::usage_today();
		$daily     = self::daily_limit();
		$worst     = self::UNITS_PER_LINE * $limit;
		$hit       = false !== $cached;
		$allowed   = $hit || $usage + $worst <= $daily;

		$result = array_merge(
			$base,
			array(
				'dry_run'           => $dry_run,
				'cached'            => $hit,
				'allowed'           => $allowed,
				'estimated_units'   => $hit ? 0 : $worst,
				'units_used'        => 0,
				'daily_units_used'  => $usage,
				'daily_units_limit' => $daily,
				'rows'              => array(),
			)
		);
		if ( $dry_run ) {
			return $result;
		}
		if ( $hit ) {
			$result['rows'] = $cached['rows'];
			return $result;
		}
		$key = self::api_key();
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		if ( ! $allowed ) {
			return new WP_Error(
				'wpcmcp_semrush_daily_limit',
				sprintf( 'The daily Semrush unit limit would be passed: %d units are used today, the limit is %d, and this call may use up to %d.', $usage, $daily, $worst ),
				array( 'status' => 429 )
			);
		}

		$query  = $params + array( 'key' => $key, 'export_escape' => 1 );
		// Reserved before sending. A timeout or an unreadable answer keeps the reservation, because Semrush may have charged it.
		$day = gmdate( 'Y-m-d' );
		self::add_usage( $worst );
		$answer = self::fetch( self::API_URL . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
		if ( is_wp_error( $answer ) ) {
			if ( true === $answer->get_error_data()['not_sent'] ) {
				self::release_usage( $day, $worst );
			}
			return $answer;
		}
		if ( 1 === preg_match( '/\AERROR (\d+)/', $answer['body'], $match ) ) {
			self::release_usage( $day, $worst );
			// ERROR 50 is NOTHING FOUND. It is an empty answer, and Semrush does not charge for it.
			if ( 50 !== (int) $match[1] ) {
				return self::semrush_error( (int) $match[1] );
			}
			$rows = array();
		} elseif ( 200 !== $answer['status'] ) {
			self::release_usage( $day, $worst );
			return self::http_error( $answer['status'] );
		} else {
			$rows = self::parse_rows( $answer['body'], $fields );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			self::release_usage( $day, $worst - self::UNITS_PER_LINE * count( $rows ) );
		}

		$units = self::UNITS_PER_LINE * count( $rows );
		self::cache_set( $cache_key, array( 'rows' => $rows ) );

		$result['cached']           = false;
		$result['estimated_units']  = $worst;
		$result['units_used']       = $units;
		$result['daily_units_used'] = $usage + $units;
		$result['rows']             = $rows;
		return $result;
	}

	/**
	 * Returns the status and body of one GET. The WP_Error message is never passed on, because it can contain the URL.
	 *
	 * @return array{status: int, body: string}|WP_Error
	 */
	private static function fetch( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => self::HTTP_TIMEOUT,
				'redirection' => 0,
				'sslverify'   => true,
				'user-agent'  => 'wp-control-mcp',
			)
		);
		if ( is_wp_error( $response ) ) {
			// Name lookup, connection and TLS failures (cURL 5, 6, 7, 35, 60) happen before the request is sent.
			$not_sent = 1 === preg_match( '/\AcURL error (?:5|6|7|35|60):/', $response->get_error_message() );
			return new WP_Error( 'wpcmcp_semrush_unreachable', 'Semrush could not be reached.', array( 'status' => 502, 'not_sent' => $not_sent ) );
		}
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => trim( (string) wp_remote_retrieve_body( $response ) ),
		);
	}

	/** @return array<int, array<string, mixed>>|WP_Error */
	private static function parse_rows( $body, $fields ) {
		if ( '' === $body ) {
			return self::bad_answer();
		}
		$lines  = preg_split( "/\r\n|\n|\r/", $body );
		// The escape character is off, so a backslash in a keyword stays text. Quoted fields (export_escape=1) are still read.
		$header = str_getcsv( (string) array_shift( $lines ), ';', '"', '' );
		if ( count( $header ) !== count( $fields ) ) {
			return self::bad_answer();
		}
		$rows = array();
		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cells = str_getcsv( $line, ';', '"', '' );
			if ( count( $cells ) !== count( $fields ) ) {
				return self::bad_answer();
			}
			$row = array();
			foreach ( $fields as $index => $field ) {
				$row[ $field ] = in_array( $field, self::TEXT_FIELDS, true ) ? self::text( $cells[ $index ] ) : self::number( $cells[ $index ] );
			}
			$rows[] = $row;
		}
		return $rows;
	}

	private static function text( $cell ) {
		return '' === $cell ? null : (string) $cell;
	}

	private static function number( $cell ) {
		$cell = trim( (string) $cell );
		if ( '' === $cell || ! is_numeric( $cell ) ) {
			return null;
		}
		return 1 === preg_match( '/\A-?\d+\z/', $cell ) ? (int) $cell : (float) $cell;
	}

	private static function semrush_error( $code ) {
		if ( 132 === $code ) {
			return new WP_Error(
				'wpcmcp_semrush_units_exhausted',
				'Semrush has not enough API units for this request (ERROR 132). Check the balance with semrush-units.',
				array( 'status' => 402 )
			);
		}
		return new WP_Error( 'wpcmcp_semrush_error', sprintf( 'Semrush returned ERROR %d.', $code ), array( 'status' => 502, 'semrush_code' => $code ) );
	}

	private static function http_error( $status ) {
		return new WP_Error( 'wpcmcp_semrush_http_error', sprintf( 'Semrush returned HTTP %d.', (int) $status ), array( 'status' => 502, 'http_status' => (int) $status ) );
	}

	private static function bad_answer() {
		return new WP_Error( 'wpcmcp_semrush_bad_answer', 'Semrush returned an answer this plugin cannot read.', array( 'status' => 502 ) );
	}

	/** @return string|WP_Error */
	private static function api_key() {
		if ( defined( 'WPCMCP_SEMRUSH_KEY' ) && is_string( WPCMCP_SEMRUSH_KEY ) && '' !== trim( WPCMCP_SEMRUSH_KEY ) ) {
			return trim( WPCMCP_SEMRUSH_KEY );
		}
		return new WP_Error( 'wpcmcp_semrush_not_configured', 'Semrush is not configured on this site. The site owner must define WPCMCP_SEMRUSH_KEY.', array( 'status' => 503 ) );
	}

	/** @return int Units allowed per UTC day. A missing constant means the default. A bad value allows nothing. */
	private static function daily_limit() {
		if ( ! defined( 'WPCMCP_SEMRUSH_DAILY_UNITS' ) ) {
			return self::DEFAULT_DAILY_UNITS;
		}
		$value = WPCMCP_SEMRUSH_DAILY_UNITS;
		return is_numeric( $value ) && (int) $value >= 0 ? (int) $value : 0;
	}

	private static function usage_today() {
		$stored = get_option( self::USAGE_OPTION, array() );
		if ( is_array( $stored ) && isset( $stored['day'], $stored['units'] ) && gmdate( 'Y-m-d' ) === $stored['day'] ) {
			return max( 0, (int) $stored['units'] );
		}
		return 0;
	}

	private static function add_usage( $units ) {
		update_option( self::USAGE_OPTION, array( 'day' => gmdate( 'Y-m-d' ), 'units' => self::usage_today() + (int) $units ), false );
	}

	/* Gives units back to the day they were reserved on. After midnight UTC that day is over, so nothing changes. */
	private static function release_usage( $day, $units ) {
		if ( gmdate( 'Y-m-d' ) === $day ) {
			update_option( self::USAGE_OPTION, array( 'day' => $day, 'units' => max( 0, self::usage_today() - (int) $units ) ), false );
		}
	}

	/* The key is not part of the cache key, so a cache entry cannot hold it. */
	private static function cache_key( $report, $params ) {
		return self::CACHE_PREFIX . md5( $report . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/** @return array<string, mixed>|false */
	private static function cache_get( $key ) {
		$value = get_transient( $key );
		return is_array( $value ) && isset( $value['rows'] ) && is_array( $value['rows'] ) ? $value : false;
	}

	private static function cache_set( $key, $value ) {
		set_transient( $key, $value, self::CACHE_TTL );
	}

	/** @return string|WP_Error */
	private static function clean_domain( $domain ) {
		if ( ! is_string( $domain ) || strlen( $domain ) > 253 || 1 !== preg_match( self::DOMAIN_PATTERN, $domain ) ) {
			return new WP_Error( 'wpcmcp_semrush_domain_invalid', 'Enter a domain name only, such as example.com. No scheme, path, port or spaces.', array( 'status' => 400 ) );
		}
		return strtolower( $domain );
	}

	/** @param array<string, mixed> $input @return string|WP_Error */
	private static function clean_database( $input ) {
		$database = isset( $input['database'] ) ? $input['database'] : self::DEFAULT_DATABASE;
		if ( ! is_string( $database ) || 1 !== preg_match( self::DATABASE_PATTERN, $database ) ) {
			return new WP_Error( 'wpcmcp_semrush_database_invalid', 'Enter a two-letter Semrush database code, such as us or uk.', array( 'status' => 400 ) );
		}
		return strtolower( $database );
	}

	/** @param array<string, mixed> $input @return int|WP_Error */
	private static function clean_limit( $input ) {
		$limit = isset( $input['limit'] ) ? $input['limit'] : self::DEFAULT_LIMIT;
		if ( ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_LIMIT ) {
			return new WP_Error( 'wpcmcp_semrush_limit_invalid', 'limit must be a whole number from 1 to 100.', array( 'status' => 400 ) );
		}
		return $limit;
	}

	private static function flag( $input, $name ) {
		return isset( $input[ $name ] ) && true === $input[ $name ];
	}

	private static function object_schema( $properties, $required ) {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}

	private static function domain_schema() {
		return array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 253,
			'description' => 'A domain name only, such as example.com. No scheme, path, port or spaces.',
		);
	}

	private static function database_schema() {
		return array(
			'type'        => 'string',
			'minLength'   => 2,
			'maxLength'   => 2,
			'default'     => self::DEFAULT_DATABASE,
			'description' => 'Two-letter Semrush database code, such as us or uk.',
		);
	}

	private static function limit_schema() {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => self::MAX_LIMIT,
			'default'     => self::DEFAULT_LIMIT,
			'description' => 'Rows to return, at most 100. Each row returned costs 10 API units.',
		);
	}

	private static function dry_run_schema() {
		return array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Return the unit estimate and whether today\'s limit allows the call, without calling Semrush.',
		);
	}

	private static function report_schema( $fields, $with_database ) {
		$row = array();
		foreach ( $fields as $field ) {
			$row[ $field ] = array( 'type' => in_array( $field, self::TEXT_FIELDS, true ) ? array( 'string', 'null' ) : array( 'number', 'null' ) );
		}
		$properties = array(
			'domain'            => array( 'type' => 'string' ),
			'limit'             => array( 'type' => 'integer' ),
			'dry_run'           => array( 'type' => 'boolean' ),
			'cached'            => array( 'type' => 'boolean' ),
			'allowed'           => array( 'type' => 'boolean' ),
			'estimated_units'   => array( 'type' => 'integer' ),
			'units_used'        => array( 'type' => 'integer' ),
			'daily_units_used'  => array( 'type' => 'integer' ),
			'daily_units_limit' => array( 'type' => 'integer' ),
			'rows'              => array(
				'type'  => 'array',
				'items' => self::object_schema( $row, $fields ),
			),
		);
		if ( $with_database ) {
			$properties = array( 'database' => array( 'type' => 'string' ) ) + $properties;
		}
		return self::object_schema( $properties, array_keys( $properties ) );
	}
}
