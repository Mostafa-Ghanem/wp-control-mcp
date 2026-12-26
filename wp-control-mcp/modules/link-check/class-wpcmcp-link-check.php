<?php

defined( 'ABSPATH' ) || exit;

/** Read-only link scans, processed in bounded WordPress cron steps. */
final class WPCMCP_Link_Check {
	const OPTION      = 'wpcmcp_link_scans';
	const CRON_HOOK   = 'wpcmcp_link_check_step';
	const MAX_URLS    = 2000;
	const STEP_URLS   = 20;
	const STEP_POSTS  = 100;
	const REQUEST_TIMEOUT = 5;
	const MAX_REDIRECTS = 5;
	const RESULTS_PAGE = 100;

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
		);
		self::store_scan( $scan );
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
		$items  = array_values( $scan['results'] );
		$total  = count( $items );
		return array(
			'scan_id'    => $scan['scan_id'],
			'items'      => array_slice( $items, $offset, $limit ),
			'total'      => $total,
			'offset'     => $offset,
			'limit'      => $limit,
			'next_offset' => $offset + $limit < $total ? $offset + $limit : 0,
		);
	}

	/** Process one bounded cron step. Public so the scheduled callback and the acceptance harness use the same path. */
	public static function run_step( $scan_id ) {
		$scan_id = is_string( $scan_id ) ? $scan_id : '';
		$scan    = self::load_scan( $scan_id );
		if ( ! is_array( $scan ) || ! in_array( $scan['status'], array( 'queued', 'running' ), true ) ) {
			return;
		}

		$handled       = 0;
		$posts_handled = 0;
		while ( $handled < self::STEP_URLS ) {
			if ( $scan['next_index'] >= count( $scan['queue'] ) ) {
				if ( $scan['post_offset'] < count( $scan['post_ids'] ) && $posts_handled < self::STEP_POSTS ) {
					self::discover_post( $scan );
					$posts_handled++;
					continue;
				}
				break;
			}
			$entry = $scan['queue'][ $scan['next_index'] ];
			try {
				$result = self::check_url( $entry['url'] );
			} catch ( Throwable $e ) {
				$result = self::result( 'unknown', $entry['url'] );
			}
			if ( ! empty( $result['_deferred'] ) ) {
				self::store_scan( $scan );
				self::schedule( $scan_id );
				return;
			}
			$pause = ! empty( $result['_pause'] );
			unset( $result['_pause'] );

			$result['url']     = $entry['url'];
			$result['sources'] = array_values( $entry['sources'] );
			$key               = hash( 'sha256', $entry['url'] );
			$scan['results'][ $key ] = $result;
			$scan['next_index']++;
			$scan['status'] = 'running';
			$handled++;
			self::store_scan( $scan );

			// A timeout consumes this URL as unknown but yields immediately; the next cron event resumes at the next index.
			if ( $pause ) {
				self::schedule( $scan_id );
				return;
			}
		}

		if ( $scan['next_index'] >= count( $scan['queue'] ) && $scan['post_offset'] >= count( $scan['post_ids'] ) ) {
			$scan['status']      = 'complete';
			$scan['finished_at'] = gmdate( 'Y-m-d H:i:s' );
			self::store_scan( $scan );
			return;
		}
		self::schedule( $scan_id );
	}

	private static function discover_post( &$scan ) {
		$post_id = absint( $scan['post_ids'][ $scan['post_offset'] ] );
		$scan['post_offset']++;
		$post = $post_id ? get_post( $post_id ) : null;
		if ( $post && 'publish' === $post->post_status ) {
			$permalink = (string) get_permalink( $post );
			try {
				$sources = self::extract_post_urls( $post );
			} catch ( Throwable $e ) {
				$sources = array();
			}
			foreach ( $sources as $source ) {
				$url = self::canonical_url( self::resolve_url( $source['url'], $permalink ) );
				if ( '' === $url ) {
					continue;
				}
				$key = hash( 'sha256', $url );
				if ( ! isset( $scan['url_index'][ $key ] ) ) {
					if ( count( $scan['queue'] ) >= self::MAX_URLS ) {
						continue;
					}
					$scan['url_index'][ $key ] = count( $scan['queue'] );
					$scan['queue'][] = array( 'url' => $url, 'sources' => array() );
				}
				$index  = $scan['url_index'][ $key ];
				$source = array(
					'post_id'     => $post_id,
					'title'       => (string) $post->post_title,
					'permalink'   => $permalink,
					'source_type' => $source['type'],
				);
				if ( ! isset( $scan['queue'][ $index ]['sources'][ $post_id ] ) ) {
					$scan['queue'][ $index ]['sources'][ $post_id ] = $source;
				}
				if ( isset( $scan['results'][ $key ] ) ) {
					$scan['results'][ $key ]['sources'] = array_values( $scan['queue'][ $index ]['sources'] );
				}
			}
		}
		$scan['status'] = 'running';
		self::store_scan( $scan );
	}

	private static function check_url( $url ) {
		$current  = $url;
		$visited  = array();
		$redirect = false;
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$key = hash( 'sha256', $current );
			if ( isset( $visited[ $key ] ) ) {
				return self::result( 'unknown', $current );
			}
			$visited[ $key ] = true;
			if ( self::internal_url( $current ) ) {
				$post_id = function_exists( 'url_to_postid' ) ? absint( url_to_postid( $current ) ) : 0;
				if ( $post_id ) {
					$linked_post = get_post( $post_id );
					if ( ! $linked_post || 'publish' !== $linked_post->post_status || '' !== (string) $linked_post->post_password ) {
						return self::result( 'unknown', $current );
					}
					return self::result( $redirect ? 'redirected' : 'ok', $current );
				}
				if ( self::internal_file_exists( $current ) ) {
					return self::result( $redirect ? 'redirected' : 'ok', $current );
				}
			}

			$safety = self::safe_to_request( $current );
			if ( 'safe' !== $safety ) {
				return self::result( 'dns' === $safety ? 'broken' : 'unknown', $current );
			}

			$host = self::url_host( $current );
			if ( ! self::acquire_host_lock( $host ) ) {
				return self::result( 'unknown', $current, false, true );
			}
			try {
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
				self::release_host_lock( $host );
			}

			if ( self::is_redirect_code( $code ) ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$location = is_string( $location ) ? trim( $location ) : '';
				if ( '' === $location || $hop >= self::MAX_REDIRECTS ) {
					return self::result( 'unknown', $current );
				}
				$next = self::resolve_url( $location, $current );
				if ( '' === $next ) {
					return self::result( 'unknown', $current );
				}
				$current  = self::canonical_url( $next );
				$redirect = true;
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

	private static function result( $status, $final_url, $pause = false, $deferred = false ) {
		$result = array( 'status' => $status, 'final_url' => $final_url );
		if ( $pause ) {
			$result['_pause'] = true;
		}
		if ( $deferred ) {
			$result['_deferred'] = true;
		}
		return $result;
	}

	private static function safe_to_request( $url ) {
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
			return self::is_public_ip( $host ) ? ( false !== wp_http_validate_url( $url ) ? 'safe' : 'unsafe' ) : 'unsafe';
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
		return false !== wp_http_validate_url( $url ) ? 'safe' : 'unsafe';
	}

	private static function resolve_host_ips( $host ) {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return new WP_Error( 'wpcmcp_link_dns_failed', 'DNS lookup failed.' );
		}
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
		$ips     = array();
		if ( is_array( $records ) ) {
			foreach ( $records as $record ) {
				if ( ! empty( $record['ip'] ) ) {
					$ips[] = $record['ip'];
				}
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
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
		if ( 16 === strlen( $packed ) && ( "\x20\x02" === substr( $packed, 0, 2 ) || "\x20\x01\x00\x00" === substr( $packed, 0, 4 ) || "\x00\x64\xff\x9b" === substr( $packed, 0, 4 ) ) ) {
			// 6to4, Teredo, and NAT64 can encode an otherwise private IPv4 destination.
			return false;
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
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
		foreach ( explode( ',', $srcset ) as $candidate ) {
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

	private static function schedule( $scan_id ) {
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 1, self::CRON_HOOK, array( $scan_id ) );
		}
	}

	private static function store_scan( $scan ) {
		$state = get_option( self::OPTION, array( 'order' => array(), 'items' => array() ) );
		if ( ! is_array( $state ) ) {
			$state = array( 'order' => array(), 'items' => array() );
		}
		if ( ! isset( $state['order'] ) || ! is_array( $state['order'] ) ) {
			$state['order'] = array();
		}
		if ( ! isset( $state['items'] ) || ! is_array( $state['items'] ) ) {
			$state['items'] = array();
		}
		if ( ! isset( $state['items'][ $scan['scan_id'] ] ) ) {
			$state['order'][] = $scan['scan_id'];
		}
		$state['items'][ $scan['scan_id'] ] = $scan;
		$state['order'] = array_values( array_unique( $state['order'] ) );
		while ( count( $state['order'] ) > 3 ) {
			$oldest = array_shift( $state['order'] );
			unset( $state['items'][ $oldest ] );
		}
		update_option( self::OPTION, $state, false );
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
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) && isset( $state['items'][ $scan_id ] ) && is_array( $state['items'][ $scan_id ] ) ? $state['items'][ $scan_id ] : null;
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
