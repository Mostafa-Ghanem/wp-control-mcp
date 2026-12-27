<?php

defined( 'ABSPATH' ) || exit;

/** Read-only link scans, processed in bounded WordPress cron steps. */
final class WPCMCP_Link_Check {
	const OPTION      = 'wpcmcp_link_scans';      // The ids of the kept scans, oldest first.
	const SCAN_OPTION = 'wpcmcp_link_scan_';      // One option per scan, so a running step cannot overwrite another scan.
	const KEEP_SCANS  = 3;
	const CRON_HOOK   = 'wpcmcp_link_check_step';
	const MAX_URLS    = 2000;
	const STEP_URLS   = 20;
	const STEP_POSTS  = 100;
	const REQUEST_TIMEOUT = 5;
	const MAX_REDIRECTS = 5;
	const RESULTS_PAGE = 100;
	const HOST_URLS    = 2;    // URLs per host in one step.
	const MAX_SOURCES  = 100;  // Posts named per URL. source_count gives the full number.
	const STEP_SECONDS = 60;   // No new URL is started after this.
	const RETRY_AFTER  = 300;  // When a step dies, the next one starts after this many seconds.
	const MAX_ATTEMPTS = 3;

	/** DNS lookup, with the arguments of dns_get_record(). Replaced only by the tests. */
	public static $lookup = 'dns_get_record';

	/** cURL options for the request in flight, or null. */
	private static $curl_options = null;

	public static function abilities() {
		return array(
			array(
				'name'          => 'link-scan-start',
				'label'         => 'Start Link Scan',
				'description'   => 'Starts a read-only scan of published public content for broken links and images. The scan checks at most 2,000 unique URLs and runs in cron steps of at most 20 URLs. Use link-scan-status to follow progress and link-scan-results to read findings.',
				'mode'          => 'read',
				'capability'    => 'wpcmcp_view_insights',
				'callback'      => array( __CLASS__, 'start_scan' ),
				'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'scan_id' => array( 'type' => 'string' ),
						'status'  => array( 'type' => 'string', 'enum' => array( 'queued', 'complete' ) ),
						'total'   => array( 'type' => 'integer' ),
					),
					'required'             => array( 'scan_id', 'status', 'total' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'broken links', 'link scan', 'images', 'URLs', '404' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'link-scan-status',
				'label'         => 'Get Link Scan Status',
				'description'   => 'Returns progress and finding counts for a link scan.',
				'mode'          => 'read',
				'capability'    => 'wpcmcp_view_insights',
				'callback'      => array( __CLASS__, 'scan_status' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array( 'scan_id' => array( 'type' => 'string', 'minLength' => 1 ) ),
					'required'             => array( 'scan_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => self::status_schema(),
				'keywords'      => array( 'link scan', 'progress', 'status' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'link-scan-results',
				'label'         => 'Get Link Scan Results',
				'description'   => 'Returns a page of link scan results, including the final URL and the content sources for each unique URL.',
				'mode'          => 'read',
				'capability'    => 'wpcmcp_view_insights',
				'callback'      => array( __CLASS__, 'scan_results' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'scan_id' => array( 'type' => 'string', 'minLength' => 1 ),
						'offset'  => array( 'type' => 'integer', 'minimum' => 0 ),
						'limit'   => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::RESULTS_PAGE ),
					),
					'required'             => array( 'scan_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => self::results_schema(),
				'keywords'      => array( 'link scan', 'broken links', 'redirected links', 'sources' ),
				'idempotent'    => true,
			),
		);
	}

	public static function boot() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_step' ), 10, 1 );
		add_action( 'http_api_curl', array( __CLASS__, 'pin_connection' ), PHP_INT_MAX, 1 );
	}

	public static function start_scan( $input = array() ) {
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		$post_types = is_array( $post_types ) ? array_values( $post_types ) : array();
		$posts      = array();
		if ( $post_types ) {
			$posts = get_posts(
				array(
					'post_type'        => $post_types,
					'post_status'      => 'publish',
					'posts_per_page'   => -1,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'fields'           => 'ids',
					'suppress_filters' => true,
				)
			);
		}

		$post_ids = array();
		foreach ( is_array( $posts ) ? $posts : array() as $post_id ) {
			$post_id = absint( $post_id );
			if ( $post_id ) {
				$post_ids[] = $post_id;
			}
		}

		$scan_id = wp_generate_uuid4();
		$now     = gmdate( 'Y-m-d H:i:s' );
		$scan    = array(
			'scan_id'     => $scan_id,
			'status'      => $post_ids ? 'queued' : 'complete',
			'created_at'  => $now,
			'finished_at' => $post_ids ? '' : $now,
			'post_ids'    => $post_ids,
			'post_offset' => 0,
			'queue'       => array(),
			'url_index'   => array(),
			'next_index'  => 0,
			'results'     => array(),
			'truncated'   => false,
			'attempts'    => 0,
		);
		self::add_scan( $scan );
		if ( $post_ids ) {
			self::schedule( $scan_id );
		}
		return array( 'scan_id' => $scan_id, 'status' => $scan['status'], 'total' => 0 );
	}

	public static function scan_status( $input ) {
		$scan = self::load_scan_from_input( $input );
		if ( is_wp_error( $scan ) ) {
			return $scan;
		}
		$counts    = self::counts( $scan );
		$processed = count( $scan['results'] );
		return array(
			'scan_id'     => $scan['scan_id'],
			'status'      => $scan['status'],
			'total'       => count( $scan['queue'] ),
			'processed'   => $processed,
			'broken'      => $counts['broken'],
			'redirected'  => $counts['redirected'],
			'unknown'     => $counts['unknown'],
			'pending'     => max( 0, count( $scan['queue'] ) - $processed ),
			'discovery_pending' => max( 0, count( $scan['post_ids'] ) - $scan['post_offset'] ),
			'truncated'   => $scan['truncated'],
			'created_at'  => $scan['created_at'],
			'finished_at' => $scan['finished_at'],
		);
	}

	public static function scan_results( $input ) {
		$scan = self::load_scan_from_input( $input );
		if ( is_wp_error( $scan ) ) {
			return $scan;
		}
		$offset = isset( $input['offset'] ) ? max( 0, absint( $input['offset'] ) ) : 0;
		$limit  = isset( $input['limit'] ) ? max( 1, min( self::RESULTS_PAGE, absint( $input['limit'] ) ) ) : self::RESULTS_PAGE;
		$total  = count( $scan['results'] );
		$items  = array();
		foreach ( array_slice( $scan['results'], $offset, $limit, true ) as $key => $result ) {
			$entry   = $scan['queue'][ $scan['url_index'][ $key ] ];
			$items[] = array(
				'url'          => $entry['url'],
				'status'       => $result['status'],
				'final_url'    => $result['final_url'],
				'source_count' => $entry['source_count'],
				'sources'      => self::describe_sources( $entry['sources'] ),
			);
		}
		return array(
			'scan_id'    => $scan['scan_id'],
			'items'      => $items,
			'total'      => $total,
			'offset'     => $offset,
			'limit'      => $limit,
			'next_offset' => $offset + $limit < $total ? $offset + $limit : 0,
		);
	}

	/** Titles are read now, not at scan time, so a post that is no longer public is not named. */
	private static function describe_sources( $sources ) {
		$out = array();
		foreach ( $sources as $post_id => $type ) {
			$post = get_post( $post_id );
			if ( self::is_public_post( $post ) ) {
				$out[] = array(
					'post_id'     => (int) $post_id,
					'title'       => (string) $post->post_title,
					'permalink'   => (string) get_permalink( $post ),
					'source_type' => $type,
				);
			}
		}
		return $out;
	}

	/** Password-protected posts are behind a login, so they are neither read nor named. */
	private static function is_public_post( $post ) {
		return $post && 'publish' === $post->post_status && '' === (string) $post->post_password;
	}

	/** Process one bounded cron step. Public so the scheduled callback and the acceptance harness use the same path. */
	public static function run_step( $scan_id ) {
		$scan_id = is_string( $scan_id ) ? $scan_id : '';
		$scan    = self::load_scan( $scan_id );
		if ( ! is_array( $scan ) || ! in_array( $scan['status'], array( 'queued', 'running' ), true ) ) {
			return;
		}

		// PHP can be stopped at any moment, so the next step is scheduled first and moved forward at the end.
		self::schedule( $scan_id, self::RETRY_AFTER );
		if ( $scan['attempts'] >= self::MAX_ATTEMPTS ) {
			self::skip_current( $scan );
		}
		$scan['attempts']++;
		$scan['status'] = 'running';
		self::store_scan( $scan );

		$started       = microtime( true );
		$handled       = 0;
		$posts_handled = 0;
		$hosts         = array();
		while ( $handled < self::STEP_URLS && microtime( true ) - $started < self::STEP_SECONDS ) {
			$index = self::next_url( $scan, $hosts );
			if ( null === $index ) {
				if ( $scan['post_offset'] < count( $scan['post_ids'] ) && $posts_handled < self::STEP_POSTS ) {
					self::discover_post( $scan );
					$posts_handled++;
					continue;
				}
				break;
			}
			$handled++;
			$entry = &$scan['queue'][ $index ];
			try {
				$result = self::check_url( $entry, $hosts );
			} catch ( Throwable $e ) {
				$result = self::result( 'unknown', $entry['url'] );
			}
			if ( null !== $result ) {
				$scan['results'][ hash( 'sha256', $entry['url'] ) ] = array( 'status' => $result['status'], 'final_url' => $result['final_url'] );
				unset( $entry['at'], $entry['hops'], $entry['http'] );
			}
			unset( $entry );
			$scan['attempts'] = 0;
			self::store_scan( $scan );

			// A timeout consumes this URL as unknown but yields immediately; the next cron event goes on with the next URL.
			if ( ! empty( $result['_pause'] ) ) {
				break;
			}
		}

		if ( count( $scan['results'] ) >= count( $scan['queue'] ) && $scan['post_offset'] >= count( $scan['post_ids'] ) ) {
			$scan['status']      = 'complete';
			$scan['finished_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		$scan['attempts'] = 0;
		self::store_scan( $scan );
		wp_clear_scheduled_hook( self::CRON_HOOK, array( $scan_id ) );
		if ( 'complete' !== $scan['status'] ) {
			self::schedule( $scan_id, 1 );
		}
	}

	/** The first unchecked URL whose host may still be asked in this step, or null. */
	private static function next_url( &$scan, $hosts ) {
		$count = count( $scan['queue'] );
		while ( $scan['next_index'] < $count && isset( $scan['results'][ hash( 'sha256', $scan['queue'][ $scan['next_index'] ]['url'] ) ] ) ) {
			$scan['next_index']++;
		}
		for ( $index = $scan['next_index']; $index < $count; $index++ ) {
			$entry = $scan['queue'][ $index ];
			if ( isset( $scan['results'][ hash( 'sha256', $entry['url'] ) ] ) ) {
				continue;
			}
			$url  = isset( $entry['at'] ) ? $entry['at'] : $entry['url'];
			$host = self::url_host( $url );
			// An internal URL may need no request, so it is tried once even when its host is at the limit.
			if ( ! isset( $hosts[ $host ] ) || $hosts[ $host ] < self::HOST_URLS || ( empty( $entry['http'] ) && self::internal_url( $url ) ) ) {
				return $index;
			}
		}
		return null;
	}

	/** Gives up the URL or post on which several steps in a row died. */
	private static function skip_current( &$scan ) {
		$index = self::next_url( $scan, array() );
		if ( null !== $index ) {
			$url = $scan['queue'][ $index ]['url'];
			$scan['results'][ hash( 'sha256', $url ) ] = self::result( 'unknown', $url );
		} elseif ( $scan['post_offset'] < count( $scan['post_ids'] ) ) {
			$scan['post_offset']++;
		}
		$scan['attempts'] = 0;
	}

	private static function discover_post( &$scan ) {
		$post_id = absint( $scan['post_ids'][ $scan['post_offset'] ] );
		$scan['post_offset']++;
		$post = $post_id ? get_post( $post_id ) : null;
		if ( self::is_public_post( $post ) ) {
			$permalink = (string) get_permalink( $post );
			try {
				$sources = self::extract_post_urls( $post );
			} catch ( Throwable $e ) {
				$sources = array();
			}
			$seen = array();
			foreach ( $sources as $source ) {
				$url = self::canonical_url( self::resolve_url( $source['url'], $permalink ) );
				$key = hash( 'sha256', $url );
				if ( '' === $url || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				if ( ! isset( $scan['url_index'][ $key ] ) ) {
					if ( count( $scan['queue'] ) >= self::MAX_URLS ) {
						$scan['truncated'] = true;
						continue;
					}
					$scan['url_index'][ $key ] = count( $scan['queue'] );
					$scan['queue'][]           = array( 'url' => $url, 'sources' => array(), 'source_count' => 0 );
				}
				$entry = &$scan['queue'][ $scan['url_index'][ $key ] ];
				if ( ! isset( $entry['sources'][ $post_id ] ) ) {
					$entry['source_count']++;
					if ( count( $entry['sources'] ) < self::MAX_SOURCES ) {
						$entry['sources'][ $post_id ] = $source['type'];
					}
				}
				unset( $entry );
			}
		}
		$scan['attempts'] = 0;
		self::store_scan( $scan );
	}

	/**
	 * Follows one URL to its end. Returns null when a host is at its limit for this step or busy: $entry then keeps the
	 * place in the redirect chain, and a later step goes on from there.
	 *
	 * @param array<string, mixed> $entry Queue entry.
	 * @param array<string, int>   $hosts URLs sent to each host in this step.
	 * @return array<string, mixed>|null
	 */
	private static function check_url( &$entry, &$hosts ) {
		$current = isset( $entry['at'] ) ? $entry['at'] : $entry['url'];
		$visited = array();
		$counted = array();
		for ( $hop = isset( $entry['hops'] ) ? $entry['hops'] : 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$redirect = $hop > 0;
			$key      = hash( 'sha256', $current );
			if ( isset( $visited[ $key ] ) ) {
				return self::result( 'unknown', $current );
			}
			$visited[ $key ] = true;
			if ( empty( $entry['http'] ) && self::internal_url( $current ) ) {
				$post_id = function_exists( 'url_to_postid' ) ? absint( url_to_postid( $current ) ) : 0;
				if ( $post_id ) {
					if ( ! self::is_public_post( get_post( $post_id ) ) ) {
						return self::result( 'unknown', $current );
					}
					return self::result( $redirect ? 'redirected' : 'ok', $current );
				}
				if ( self::internal_file_exists( $current ) ) {
					return self::result( $redirect ? 'redirected' : 'ok', $current );
				}
			}

			$host = self::url_host( $current );
			if ( ! isset( $counted[ $host ] ) && isset( $hosts[ $host ] ) && $hosts[ $host ] >= self::HOST_URLS ) {
				return self::wait( $entry, $current, $hop );
			}

			$ip     = '';
			$safety = self::safe_to_request( $current, $ip );
			if ( 'safe' !== $safety ) {
				return self::result( 'dns' === $safety ? 'broken' : 'unknown', $current );
			}
			if ( ! self::acquire_host_lock( $host ) ) {
				$hosts[ $host ] = self::HOST_URLS;
				return self::wait( $entry, $current, $hop );
			}
			if ( ! isset( $counted[ $host ] ) ) {
				$counted[ $host ] = true;
				$hosts[ $host ]   = isset( $hosts[ $host ] ) ? $hosts[ $host ] + 1 : 1;
			}
			$entry['http'] = false;
			try {
				self::set_pin( $current, $ip );
				$args = array( 'timeout' => self::REQUEST_TIMEOUT, 'redirection' => 0, 'reject_unsafe_urls' => true );
				$head = wp_safe_remote_head( $current, $args );
				if ( is_wp_error( $head ) ) {
					$timeout = self::is_timeout_error( $head );
					return self::result( self::is_dns_error( $head ) ? 'broken' : 'unknown', $current, $timeout );
				}
				$code = (int) wp_remote_retrieve_response_code( $head );
				if ( in_array( $code, array( 403, 405, 501 ), true ) ) {
					$get_args = $args;
					$get_args['limit_response_size'] = 4096;
					$response = wp_safe_remote_get( $current, $get_args );
					if ( is_wp_error( $response ) ) {
						$timeout = self::is_timeout_error( $response );
						return self::result( self::is_dns_error( $response ) ? 'broken' : 'unknown', $current, $timeout );
					}
					$code = (int) wp_remote_retrieve_response_code( $response );
				} else {
					$response = $head;
				}
			} finally {
				self::$curl_options = null;
				self::release_host_lock( $host );
			}

			if ( self::is_redirect_code( $code ) ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$location = is_string( $location ) ? trim( $location ) : '';
				$next     = '' === $location ? '' : self::canonical_url( self::resolve_url( $location, $current ) );
				if ( '' === $next || $hop >= self::MAX_REDIRECTS ) {
					return self::result( 'unknown', $current );
				}
				$current = $next;
				continue;
			}

			if ( 200 <= $code && 299 >= $code ) {
				return self::result( $redirect ? 'redirected' : 'ok', $current );
			}
			if ( in_array( $code, array( 408, 429, 503, 504 ), true ) || 500 <= $code ) {
				return self::result( 'unknown', $current, in_array( $code, array( 408, 504 ), true ) );
			}
			if ( in_array( $code, array( 401, 403 ), true ) || 0 === $code ) {
				return self::result( 'unknown', $current );
			}
			if ( 400 <= $code && 499 >= $code ) {
				return self::result( 'broken', $current );
			}
			return self::result( 'unknown', $current );
		}
		return self::result( 'unknown', $current );
	}

	private static function wait( &$entry, $current, $hop ) {
		$entry['at']   = $current;
		$entry['hops'] = $hop;
		$entry['http'] = true;
		return null;
	}

	/** cURL must connect to the address that was checked. Without this, a second DNS lookup could give another one. */
	private static function set_pin( $url, $ip ) {
		$parts   = parse_url( $url );
		$port    = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $parts['scheme'] ? 443 : 80 );
		$options = array( CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false );
		if ( $ip !== $parts['host'] ) {
			$options[ CURLOPT_RESOLVE ] = array( $parts['host'] . ':' . $port . ':' . $ip );
		}
		self::$curl_options = $options;
	}

	/** Runs on http_api_curl. Requests of other code are left alone. */
	public static function pin_connection( $handle ) {
		if ( null !== self::$curl_options ) {
			curl_setopt_array( $handle, self::$curl_options );
		}
	}

	/** @return array<int, mixed>|null cURL options for the request in flight. */
	public static function curl_options() {
		return self::$curl_options;
	}

	private static function result( $status, $final_url, $pause = false ) {
		$result = array( 'status' => $status, 'final_url' => $final_url );
		if ( $pause ) {
			$result['_pause'] = true;
		}
		return $result;
	}

	/** Returns safe, unsafe or dns. For safe, $address is the checked IP address to connect to. */
	private static function safe_to_request( $url, &$address ) {
		// Only cURL can be held to the checked address. A proxy does its own DNS lookup.
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_exec' ) || self::uses_proxy( $url ) ) {
			return 'unsafe';
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return 'unsafe';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return 'unsafe';
		}
		if ( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443, 8080 ), true ) ) {
			return 'unsafe';
		}

		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$address = $host;
			return self::is_public_ip( $host ) && false !== wp_http_validate_url( $url ) ? 'safe' : 'unsafe';
		}
		// Plain host names only, so PHP and cURL cannot read the name in different ways.
		if ( 1 !== preg_match( '/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\z/', $host ) ) {
			return 'unsafe';
		}

		$ips = self::resolve_host_ips( $host );
		if ( is_wp_error( $ips ) ) {
			return 'dns';
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return 'unsafe';
			}
		}
		$address = $ips[0];
		return false !== wp_http_validate_url( $url ) ? 'safe' : 'unsafe';
	}

	private static function uses_proxy( $url ) {
		if ( ! class_exists( 'WP_HTTP_Proxy' ) ) {
			return false;
		}
		$proxy = new WP_HTTP_Proxy();
		return $proxy->is_enabled() && $proxy->send_through_proxy( $url );
	}

	/** IPv4 addresses come first, because more servers can reach them. Each type is asked alone, so one failure does not hide the other. */
	private static function resolve_host_ips( $host ) {
		$ips = array();
		if ( is_callable( self::$lookup ) ) {
			foreach ( array( DNS_A => 'ip', DNS_AAAA => 'ipv6' ) as $type => $field ) {
				$records = @call_user_func( self::$lookup, $host, $type );
				foreach ( is_array( $records ) ? $records : array() as $record ) {
					if ( ! empty( $record[ $field ] ) ) {
						$ips[] = $record[ $field ];
					}
				}
			}
		}
		$ips = array_values( array_unique( $ips ) );
		return $ips ? $ips : new WP_Error( 'wpcmcp_link_dns_failed', 'DNS lookup failed.' );
	}

	private static function is_public_ip( $ip ) {
		if ( ! is_string( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$packed = @inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		if ( 4 === strlen( $packed ) ) {
			$b = array_values( unpack( 'C4', $packed ) );
			$a = $b[0];
			$c = $b[1];
			$d = $b[2];
			if (
				0 === $a || 10 === $a || 127 === $a || 224 <= $a ||
				( 100 === $a && 64 <= $c && 127 >= $c ) ||
				( 169 === $a && 254 === $c ) ||
				'168.63.129.16' === inet_ntop( $packed ) || // Azure's platform address.
				( 172 === $a && 16 <= $c && 31 >= $c ) ||
				( 192 === $a && 168 === $c ) ||
				( 192 === $a && 0 === $c && 0 === $d ) ||
				( 192 === $a && 0 === $c && 2 === $d ) ||
				( 192 === $a && 88 === $c && 99 === $d ) ||
				( 198 === $a && 18 <= $c && 19 >= $c ) ||
				( 198 === $a && 51 === $c && 100 === $d ) ||
				( 203 === $a && 0 === $c && 113 === $d ) || 255 === $a
			) {
				return false;
			}
			return true;
		}

		// IPv4-mapped IPv6 addresses inherit the embedded IPv4 address's restrictions.
		if ( 16 === strlen( $packed ) && substr( $packed, 0, 10 ) === str_repeat( "\0", 10 ) && "\xff\xff" === substr( $packed, 10, 2 ) ) {
			return self::is_public_ip( inet_ntop( substr( $packed, 12, 4 ) ) );
		}
		// Of the rest, only global unicast (2000::/3) is public. Not in it: loopback, unique local, link-local, site-local, multicast and NAT64.
		$b = array_values( unpack( 'C4', $packed ) );
		if ( 0x20 !== ( $b[0] & 0xe0 ) ) {
			return false;
		}
		// 2001::/23 (Teredo and other special uses), 2001:db8::/32 and 3fff::/20 (documentation), 2002::/16 (6to4).
		return ! (
			( 0x20 === $b[0] && 0x01 === $b[1] && ( $b[2] < 2 || ( 0x0d === $b[2] && 0xb8 === $b[3] ) ) ) ||
			( 0x20 === $b[0] && 0x02 === $b[1] ) ||
			( 0x3f === $b[0] && 0xff === $b[1] && $b[2] < 0x10 )
		);
	}

	private static function is_dns_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$message = strtolower( $error->get_error_message() );
		foreach ( array( 'could not resolve', 'name or service not known', 'temporary failure in name resolution', 'getaddrinfo', 'dns lookup', 'no such host' ) as $needle ) {
			if ( false !== strpos( $message, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_timeout_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$message = strtolower( $error->get_error_message() );
		return false !== strpos( $message, 'timed out' ) || false !== strpos( $message, 'timeout' ) || false !== strpos( $message, 'curl error 28' );
	}

	private static function is_redirect_code( $code ) {
		return in_array( (int) $code, array( 301, 302, 303, 307, 308 ), true );
	}

	private static function extract_post_urls( $post ) {
		$out = array();
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new WP_HTML_Tag_Processor( (string) $post->post_content );
			while ( $tags->next_tag() ) {
				$tag = strtoupper( (string) $tags->get_tag() );
				if ( in_array( $tag, array( 'A', 'AREA', 'LINK' ), true ) ) {
					self::append_url( $out, $tags->get_attribute( 'href' ), 'html' );
				}
				if ( in_array( $tag, array( 'IMG', 'SOURCE', 'IMAGE' ), true ) ) {
					self::append_url( $out, $tags->get_attribute( 'src' ), 'html' );
					self::append_srcset( $out, $tags->get_attribute( 'srcset' ) );
					if ( 'IMAGE' === $tag ) {
						self::append_url( $out, $tags->get_attribute( 'href' ), 'html' );
						self::append_url( $out, $tags->get_attribute( 'xlink:href' ), 'html' );
					}
				}
				if ( 'VIDEO' === $tag ) {
					self::append_url( $out, $tags->get_attribute( 'poster' ), 'html' );
				}
			}
		}

		if ( class_exists( 'WPCMCP_Elementor_Support' ) && metadata_exists( 'post', $post->ID, '_elementor_data' ) ) {
			try {
				$data = WPCMCP_Elementor_Support::get_raw_data( $post->ID );
				if ( ! is_array( $data ) ) {
					// Cron runs without a user, and Elementor then refuses the document. The post is public, so the saved data is read.
					$saved = get_post_meta( $post->ID, '_elementor_data', true );
					$data  = is_string( $saved ) ? json_decode( $saved, true ) : $saved;
				}
				if ( is_array( $data ) ) {
					self::collect_elementor_urls( $data, $out );
				}
			} catch ( Throwable $e ) {
				// An unavailable Elementor document does not prevent the normal content scan.
			}
		}
		return $out;
	}

	private static function append_srcset( &$out, $srcset ) {
		if ( ! is_string( $srcset ) || '' === trim( $srcset ) ) {
			return;
		}
		// A URL may contain commas, so only a comma before a space or after a descriptor (300w, 2x) splits.
		foreach ( preg_split( '/,\s+|(?<=[0-9]w|[0-9]x),/', $srcset ) as $candidate ) {
			$pieces = preg_split( '/\s+/', trim( $candidate ) );
			if ( ! empty( $pieces[0] ) ) {
				self::append_url( $out, $pieces[0], 'html' );
			}
		}
	}

	private static function append_url( &$out, $url, $type ) {
		if ( is_string( $url ) && '' !== trim( $url ) ) {
			$out[] = array( 'url' => trim( $url ), 'type' => $type );
		}
	}

	private static function collect_elementor_urls( $value, &$out, $key = '' ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $name => $item ) {
				$name = strtolower( (string) $name );
				if ( in_array( $name, array( 'url', 'href', 'src' ), true ) && is_string( $item ) ) {
					self::append_url( $out, $item, 'elementor' );
				}
				if ( is_array( $item ) ) {
					self::collect_elementor_urls( $item, $out, $name );
				}
			}
		} elseif ( is_string( $value ) && in_array( strtolower( $key ), array( 'url', 'href', 'src' ), true ) ) {
			self::append_url( $out, $value, 'elementor' );
		}
	}

	private static function resolve_url( $reference, $base ) {
		$reference = trim( (string) $reference );
		if ( '' === $reference || '#' === $reference[0] ) {
			return '';
		}
		if ( preg_match( '/^[a-z][a-z0-9+.-]*:/i', $reference ) ) {
			$parts = parse_url( $reference );
			return is_array( $parts ) && isset( $parts['scheme'] ) && in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ? $reference : '';
		}

		$base_parts = parse_url( (string) $base );
		if ( ! is_array( $base_parts ) || empty( $base_parts['scheme'] ) || empty( $base_parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $base_parts['scheme'] );
		if ( 0 === strpos( $reference, '//' ) ) {
			return $scheme . ':' . $reference;
		}

		$ref_parts = parse_url( $reference );
		if ( false === $ref_parts ) {
			return '';
		}
		$authority = $base_parts['host'];
		if ( isset( $base_parts['port'] ) ) {
			$authority .= ':' . $base_parts['port'];
		}
		$base_path = isset( $base_parts['path'] ) && '' !== $base_parts['path'] ? $base_parts['path'] : '/';
		if ( isset( $ref_parts['path'] ) && '' !== $ref_parts['path'] ) {
			if ( '/' === $ref_parts['path'][0] ) {
				$path = $ref_parts['path'];
			} else {
				$directory = substr( $base_path, 0, strrpos( $base_path, '/' ) + 1 );
				$path      = $directory . $ref_parts['path'];
			}
			$path = self::remove_dot_segments( $path );
			$query = isset( $ref_parts['query'] ) ? '?' . $ref_parts['query'] : '';
		} else {
			$path  = $base_path;
			$query = isset( $ref_parts['query'] ) ? '?' . $ref_parts['query'] : ( isset( $base_parts['query'] ) ? '?' . $base_parts['query'] : '' );
		}
		$fragment = isset( $ref_parts['fragment'] ) ? '#' . $ref_parts['fragment'] : '';
		return $scheme . '://' . $authority . $path . $query . $fragment;
	}

	private static function remove_dot_segments( $path ) {
		$leading = 0 === strpos( $path, '/' );
		$trailing = '' !== $path && '/' === substr( $path, -1 );
		$parts = explode( '/', $path );
		$out   = array();
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				if ( $out ) {
					array_pop( $out );
				}
				continue;
			}
			$out[] = $part;
		}
		$result = ( $leading ? '/' : '' ) . implode( '/', $out );
		if ( $trailing && '' !== $result && '/' !== substr( $result, -1 ) ) {
			$result .= '/';
		}
		return '' === $result ? '/' : $result;
	}

	private static function canonical_url( $url ) {
		$parts = parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}
		$host = strtolower( $parts['host'] );
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = 0;
		}
		$authority = $host . ( $port ? ':' . $port : '' );
		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		return $scheme . '://' . $authority . $path . $query;
	}

	private static function internal_url( $url ) {
		$site = parse_url( home_url( '/' ) );
		$link = parse_url( $url );
		return is_array( $site ) && is_array( $link ) && ! empty( $site['host'] ) && ! empty( $link['host'] ) && strtolower( $site['host'] ) === strtolower( $link['host'] );
	}

	private static function internal_file_exists( $url ) {
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['path'] ) || ! defined( 'ABSPATH' ) ) {
			return false;
		}
		$home = parse_url( home_url( '/' ) );
		$home_path = is_array( $home ) && isset( $home['path'] ) ? rtrim( rawurldecode( $home['path'] ), '/' ) : '';
		$path = rawurldecode( $parts['path'] );
		if ( false !== strpos( $path, '/.' ) || false !== strpos( $path, "\0" ) ) {
			return false; // Servers usually refuse hidden files such as .env, so the file being there proves nothing.
		}
		if ( '' !== $home_path ) {
			if ( $path === $home_path ) {
				$path = '/';
			} elseif ( 0 === strpos( $path, $home_path . '/' ) ) {
				$path = substr( $path, strlen( $home_path ) );
			} else {
				return false;
			}
		}
		$root = realpath( ABSPATH );
		if ( false === $root ) {
			return false;
		}
		$candidate = realpath( rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR . ltrim( $path, '/\\' ) );
		if ( false === $candidate || ! is_file( $candidate ) ) {
			return false;
		}
		$root_prefix = rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR;
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			return 0 === strpos( strtolower( $candidate ), strtolower( $root_prefix ) );
		}
		return 0 === strpos( $candidate, $root_prefix );
	}

	private static function url_host( $url ) {
		$parts = parse_url( (string) $url );
		return is_array( $parts ) && isset( $parts['host'] ) ? strtolower( trim( $parts['host'], '[]' ) ) : '';
	}

	private static function acquire_host_lock( $host ) {
		if ( '' === $host || ! function_exists( 'add_option' ) ) {
			return true;
		}
		$key = 'wpcmcp_link_host_' . hash( 'sha256', $host );
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}
		$created = (int) get_option( $key, 0 );
		if ( $created > 0 && time() - $created > 15 ) {
			delete_option( $key );
			return (bool) add_option( $key, time(), '', false );
		}
		return false;
	}

	private static function release_host_lock( $host ) {
		if ( '' !== $host && function_exists( 'delete_option' ) ) {
			delete_option( 'wpcmcp_link_host_' . hash( 'sha256', $host ) );
		}
	}

	private static function schedule( $scan_id, $seconds = 1 ) {
		wp_schedule_single_event( time() + $seconds, self::CRON_HOOK, array( $scan_id ) );
	}

	private static function add_scan( $scan ) {
		$ids   = get_option( self::OPTION, array() );
		$ids   = is_array( $ids ) ? array_values( array_filter( $ids, 'is_string' ) ) : array();
		$ids[] = $scan['scan_id'];
		add_option( self::SCAN_OPTION . $scan['scan_id'], $scan, '', false );
		while ( count( $ids ) > self::KEEP_SCANS ) {
			$oldest = array_shift( $ids );
			delete_option( self::SCAN_OPTION . $oldest );
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $oldest ) );
		}
		update_option( self::OPTION, $ids, false );
	}

	/** Changes the row of an existing scan. When another process removed the scan, WordPress updates no row and adds none. */
	private static function store_scan( $scan ) {
		update_option( self::SCAN_OPTION . $scan['scan_id'], $scan, false );
	}

	private static function load_scan_from_input( $input ) {
		$scan_id = is_array( $input ) && isset( $input['scan_id'] ) && is_string( $input['scan_id'] ) ? $input['scan_id'] : '';
		$scan    = self::load_scan( $scan_id );
		return is_array( $scan ) ? $scan : new WP_Error( 'wpcmcp_link_scan_not_found', __( 'Link scan not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
	}

	private static function load_scan( $scan_id ) {
		if ( '' === $scan_id ) {
			return null;
		}
		$scan = get_option( self::SCAN_OPTION . $scan_id, null );
		return is_array( $scan ) && isset( $scan['scan_id'] ) && $scan_id === $scan['scan_id'] ? $scan : null;
	}

	private static function counts( $scan ) {
		$counts = array( 'broken' => 0, 'redirected' => 0, 'unknown' => 0 );
		foreach ( $scan['results'] as $result ) {
			if ( isset( $counts[ $result['status'] ] ) ) {
				$counts[ $result['status'] ]++;
			}
		}
		return $counts;
	}

	private static function status_schema() {
		$properties = array(
			'scan_id'     => array( 'type' => 'string' ),
			'status'      => array( 'type' => 'string', 'enum' => array( 'queued', 'running', 'complete', 'failed' ) ),
			'total'       => array( 'type' => 'integer' ),
			'processed'   => array( 'type' => 'integer' ),
			'broken'      => array( 'type' => 'integer' ),
			'redirected'  => array( 'type' => 'integer' ),
			'unknown'     => array( 'type' => 'integer' ),
			'pending'     => array( 'type' => 'integer' ),
			'discovery_pending' => array( 'type' => 'integer' ),
			'truncated'   => array( 'type' => 'boolean' ),
			'created_at'  => array( 'type' => 'string' ),
			'finished_at' => array( 'type' => 'string' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	private static function results_schema() {
		$source_properties = array(
			'post_id'     => array( 'type' => 'integer' ),
			'title'       => array( 'type' => 'string' ),
			'permalink'   => array( 'type' => 'string' ),
			'source_type' => array( 'type' => 'string', 'enum' => array( 'html', 'elementor' ) ),
		);
		$item_properties = array(
			'url'       => array( 'type' => 'string' ),
			'status'    => array( 'type' => 'string', 'enum' => array( 'ok', 'broken', 'redirected', 'unknown' ) ),
			'final_url' => array( 'type' => 'string' ),
			'source_count' => array( 'type' => 'integer' ),
			'sources'   => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object', 'properties' => $source_properties, 'required' => array_keys( $source_properties ), 'additionalProperties' => false ),
			),
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'scan_id'    => array( 'type' => 'string' ),
				'items'      => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'properties' => $item_properties, 'required' => array_keys( $item_properties ), 'additionalProperties' => false ) ),
				'total'      => array( 'type' => 'integer' ),
				'offset'     => array( 'type' => 'integer' ),
				'limit'      => array( 'type' => 'integer' ),
				'next_offset' => array( 'type' => 'integer' ),
			),
			'required'             => array( 'scan_id', 'items', 'total', 'offset', 'limit', 'next_offset' ),
			'additionalProperties' => false,
		);
	}
}
