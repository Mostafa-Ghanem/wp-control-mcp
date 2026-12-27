<?php

defined( 'ABSPATH' ) || exit;

/*
 * Read-only Search Console reports. Every request goes through WPCMCP_Google_Auth::request() with the read-only scope,
 * so the host allowlist, the token handling and the error redaction all come from that class.
 * Input is checked here before anything is sent. Each refusal names the problem and makes no request.
 */
final class WPCMCP_Search_Console {
	const CAPABILITY        = 'wpcmcp_view_insights';
	const SCOPE             = 'https://www.googleapis.com/auth/webmasters.readonly';
	const SITES_URL         = 'https://www.googleapis.com/webmasters/v3/sites';
	const INSPECT_URL       = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
	const TIME_ZONE         = 'Pacific time (America/Los_Angeles)';
	const DEFAULT_ROW_LIMIT = 100;
	const MAX_ROW_LIMIT     = 1000;
	const MAX_URL_LENGTH    = 2048;
	const MAX_FILTER_LENGTH = 4096;
	const MAX_FILTERS       = 10;

	const DIMENSIONS        = array( 'date', 'query', 'page', 'country', 'device' );
	const FILTER_DIMENSIONS = array( 'query', 'page', 'country', 'device' );
	const OPERATORS         = array( 'equals', 'notEquals', 'contains', 'notContains', 'includingRegex', 'excludingRegex' );
	const TYPES             = array( 'web', 'image', 'video', 'news', 'discover', 'googleNews', 'webMultimodal' );
	const DATA_STATES       = array( 'final', 'all', 'hourly_all' );

	/** @return array<int, array<string, mixed>> */
	public static function abilities() {
		return array(
			array(
				'name'          => 'gsc-site-list',
				'label'         => 'List Search Console Properties',
				'description'   => 'Lists the Search Console properties the service account can read, with its permission level on each. Call it first to get the property string the other gsc-* abilities need. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'site_list' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'sites' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'property'         => array( 'type' => 'string' ),
									'permission_level' => array( 'type' => 'string' ),
								),
								'required'             => array( 'property', 'permission_level' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'sites' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'search console', 'gsc', 'google', 'property', 'site', 'permission' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
			array(
				'name'          => 'gsc-search-analytics',
				'label'         => 'Search Console Performance',
				'description'   => 'Clicks, impressions, CTR and average position from Search Console, grouped by date, query, page, country or device, with optional filters. Google returns the top rows only, not every row: use start_row to read more. Dates are Pacific time. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'search_analytics' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'property'   => self::property_schema(),
						'start_date' => self::date_schema( 'First day of the range, YYYY-MM-DD in Pacific time. Included in the range.' ),
						'end_date'   => self::date_schema( 'Last day of the range, YYYY-MM-DD in Pacific time. Included in the range; not before start_date.' ),
						'dimensions' => array(
							'type'        => 'array',
							'description' => 'Group rows by these, in this order. Leave empty for one total row.',
							'items'       => array(
								'type' => 'string',
								'enum' => self::DIMENSIONS,
							),
							'maxItems'    => count( self::DIMENSIONS ),
						),
						'type'       => array(
							'type'        => 'string',
							'enum'        => self::TYPES,
							'default'     => 'web',
							'description' => 'Search type. web is the All tab of Google Search.',
						),
						'data_state' => array(
							'type'        => 'string',
							'enum'        => self::DATA_STATES,
							'default'     => 'final',
							'description' => 'final: finalized data only (default). all: includes fresh data that may still change. hourly_all: hourly breakdown, meant for the hour dimension, which this module does not offer.',
						),
						'row_limit'  => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_ROW_LIMIT,
							'default'     => self::DEFAULT_ROW_LIMIT,
							'description' => 'Rows to return, from 1 to 1000.',
						),
						'start_row'  => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
							'description' => 'Zero-based index of the first row, to page through the top rows.',
						),
						'filters'    => array(
							'type'        => 'array',
							'description' => 'Every filter must match (AND).',
							'maxItems'    => self::MAX_FILTERS,
							'items'       => array(
								'type'                 => 'object',
								'properties'           => array(
									'dimension'  => array(
										'type' => 'string',
										'enum' => self::FILTER_DIMENSIONS,
									),
									'operator'   => array(
										'type'    => 'string',
										'enum'    => self::OPERATORS,
										'default' => 'equals',
									),
									'expression' => array(
										'type'      => 'string',
										'minLength' => 1,
										'maxLength' => self::MAX_FILTER_LENGTH,
									),
								),
								'required'             => array( 'dimension', 'expression' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'property', 'start_date', 'end_date' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'property'             => array( 'type' => 'string' ),
						'date_range'           => array(
							'type'                 => 'object',
							'properties'           => array(
								'start_date' => array( 'type' => 'string' ),
								'end_date'   => array( 'type' => 'string' ),
								'time_zone'  => array( 'type' => 'string' ),
							),
							'required'             => array( 'start_date', 'end_date', 'time_zone' ),
							'additionalProperties' => false,
						),
						'type'                 => array( 'type' => 'string' ),
						'data_state'           => array( 'type' => 'string' ),
						'dimensions'           => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'row_limit'            => array( 'type' => 'integer' ),
						'start_row'            => array( 'type' => 'integer' ),
						'rows'                 => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'keys'        => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'clicks'      => array( 'type' => 'number' ),
									'impressions' => array( 'type' => 'number' ),
									'ctr'         => array( 'type' => 'number' ),
									'position'    => array( 'type' => array( 'number', 'null' ) ),
								),
								'required'             => array( 'keys', 'clicks', 'impressions', 'ctr', 'position' ),
								'additionalProperties' => false,
							),
						),
						'next_start_row'       => array( 'type' => array( 'integer', 'null' ) ),
						'incomplete_data_from' => array( 'type' => array( 'string', 'null' ) ),
						'notes'                => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					'required'             => array( 'property', 'date_range', 'type', 'data_state', 'dimensions', 'row_limit', 'start_row', 'rows', 'next_start_row', 'incomplete_data_from', 'notes' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'search console', 'gsc', 'google', 'clicks', 'impressions', 'ctr', 'position', 'query', 'page', 'country', 'device', 'performance' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
			array(
				'name'          => 'gsc-sitemap-list',
				'label'         => 'List Search Console Sitemaps',
				'description'   => 'Lists the sitemaps submitted for a Search Console property, with their last submission and download dates, error and warning counts, and submitted and indexed counts per content type. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'sitemap_list' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'property' => self::property_schema(),
					),
					'required'             => array( 'property' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'property' => array( 'type' => 'string' ),
						'sitemaps' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'path'            => array( 'type' => 'string' ),
									'type'            => array( 'type' => array( 'string', 'null' ) ),
									'is_index'        => array( 'type' => array( 'boolean', 'null' ) ),
									'is_pending'      => array( 'type' => array( 'boolean', 'null' ) ),
									'last_submitted'  => array( 'type' => array( 'string', 'null' ) ),
									'last_downloaded' => array( 'type' => array( 'string', 'null' ) ),
									'warnings'        => array( 'type' => array( 'integer', 'null' ) ),
									'errors'          => array( 'type' => array( 'integer', 'null' ) ),
									'contents'        => array(
										'type'  => 'array',
										'items' => array(
											'type'                 => 'object',
											'properties'           => array(
												'type'      => array( 'type' => 'string' ),
												'submitted' => array( 'type' => array( 'integer', 'null' ) ),
												'indexed'   => array( 'type' => array( 'integer', 'null' ) ),
											),
											'required'             => array( 'type', 'submitted', 'indexed' ),
											'additionalProperties' => false,
										),
									),
								),
								'required'             => array( 'path', 'type', 'is_index', 'is_pending', 'last_submitted', 'last_downloaded', 'warnings', 'errors', 'contents' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'property', 'sitemaps' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'search console', 'gsc', 'google', 'sitemap', 'submitted', 'indexed', 'errors' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
			array(
				'name'          => 'gsc-url-inspect',
				'label'         => 'Inspect URL in Search Console',
				'description'   => 'Shows the index status Google has for one URL of a property: verdict, coverage, robots.txt and indexing state, last crawl, canonical URLs and the sitemaps that list it. It shows the version in Google\'s index, not a live test. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'url_inspect' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'property'      => self::property_schema(),
						'url'           => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => self::MAX_URL_LENGTH,
							'description' => 'Absolute http or https URL to inspect. It must be under the property.',
						),
						'language_code' => array(
							'type'        => 'string',
							'maxLength'   => 35,
							'description' => 'Language for issue messages, as a BCP-47 code such as en-US. Google defaults to en-US.',
						),
					),
					'required'             => array( 'property', 'url' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'property'               => array( 'type' => 'string' ),
						'url'                    => array( 'type' => 'string' ),
						'inspection_result_link' => array( 'type' => array( 'string', 'null' ) ),
						'index_status'           => array(
							'type'                 => array( 'object', 'null' ),
							'properties'           => array(
								'verdict'          => array( 'type' => array( 'string', 'null' ) ),
								'coverage_state'   => array( 'type' => array( 'string', 'null' ) ),
								'robots_txt_state' => array( 'type' => array( 'string', 'null' ) ),
								'indexing_state'   => array( 'type' => array( 'string', 'null' ) ),
								'last_crawl_time'  => array( 'type' => array( 'string', 'null' ) ),
								'page_fetch_state' => array( 'type' => array( 'string', 'null' ) ),
								'google_canonical' => array( 'type' => array( 'string', 'null' ) ),
								'user_canonical'   => array( 'type' => array( 'string', 'null' ) ),
								'crawled_as'       => array( 'type' => array( 'string', 'null' ) ),
								'sitemaps'         => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								'referring_urls'   => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
							),
							'required'             => array( 'verdict', 'coverage_state', 'robots_txt_state', 'indexing_state', 'last_crawl_time', 'page_fetch_state', 'google_canonical', 'user_canonical', 'crawled_as', 'sitemaps', 'referring_urls' ),
							'additionalProperties' => false,
						),
						'notes'                  => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					'required'             => array( 'property', 'url', 'inspection_result_link', 'index_status', 'notes' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'search console', 'gsc', 'google', 'index', 'indexed', 'coverage', 'canonical', 'crawl', 'url' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function site_list( $input = array() ) {
		$json = self::send( 'GET', self::SITES_URL );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		$sites = array();
		foreach ( self::list_of( $json, 'siteEntry' ) as $entry ) {
			$sites[] = array(
				'property'         => self::text( $entry, 'siteUrl' ),
				'permission_level' => self::text( $entry, 'permissionLevel' ),
			);
		}

		return array( 'sites' => $sites );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function search_analytics( $input = array() ) {
		$query = self::query_options( is_array( $input ) ? $input : array() );
		if ( is_wp_error( $query ) ) {
			return $query;
		}

		$body = array(
			'startDate'  => $query['start_date'],
			'endDate'    => $query['end_date'],
			'dimensions' => $query['dimensions'],
			'type'       => $query['type'],
			'dataState'  => $query['data_state'],
			'rowLimit'   => $query['row_limit'],
			'startRow'   => $query['start_row'],
		);
		if ( array() !== $query['filters'] ) {
			$body['dimensionFilterGroups'] = array(
				array(
					'groupType' => 'and',
					'filters'   => $query['filters'],
				),
			);
		}

		$json = self::send( 'POST', self::property_url( $query['property'], '/searchAnalytics/query' ), $body );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		$rows = array();
		foreach ( self::list_of( $json, 'rows' ) as $row ) {
			$rows[] = self::row( $row );
		}

		$metadata   = isset( $json['metadata'] ) && is_array( $json['metadata'] ) ? $json['metadata'] : array();
		$incomplete = self::text_or_null( $metadata, 'first_incomplete_date' );
		if ( null === $incomplete ) {
			$incomplete = self::text_or_null( $metadata, 'first_incomplete_hour' );
		}

		// Only a grouped request can have more rows than one page. A total row with row_limit 1 is the whole answer.
		$more = array() !== $query['dimensions'] && count( $rows ) === $query['row_limit'];

		return array(
			'property'             => $query['property'],
			'date_range'           => array(
				'start_date' => $query['start_date'],
				'end_date'   => $query['end_date'],
				'time_zone'  => self::TIME_ZONE,
			),
			'type'                 => $query['type'],
			'data_state'           => $query['data_state'],
			'dimensions'           => $query['dimensions'],
			'row_limit'            => $query['row_limit'],
			'start_row'            => $query['start_row'],
			'rows'                 => $rows,
			'next_start_row'       => $more ? $query['start_row'] + $query['row_limit'] : null,
			'incomplete_data_from' => $incomplete,
			'notes'                => array(
				'Google returns the top rows, not all rows. Rows are sorted by clicks, highest first, unless you group by date. To read more, call again with start_row set to next_start_row.',
				'Dates are in Pacific time (America/Los_Angeles), the time zone Search Console uses.',
			),
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function sitemap_list( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$property = self::check_property( self::arg( $input, 'property' ) );
		if ( is_wp_error( $property ) ) {
			return $property;
		}

		$json = self::send( 'GET', self::property_url( $property, '/sitemaps' ) );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		$sitemaps = array();
		foreach ( self::list_of( $json, 'sitemap' ) as $entry ) {
			$sitemaps[] = self::sitemap( $entry );
		}

		return array(
			'property' => $property,
			'sitemaps' => $sitemaps,
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function url_inspect( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$property = self::check_property( self::arg( $input, 'property' ) );
		if ( is_wp_error( $property ) ) {
			return $property;
		}
		$url = self::check_url( self::arg( $input, 'url' ), $property );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$body = array(
			'inspectionUrl' => $url,
			'siteUrl'       => $property,
		);
		$language = self::arg( $input, 'language_code' );
		if ( null !== $language ) {
			$language = self::check_language( $language );
			if ( is_wp_error( $language ) ) {
				return $language;
			}
			$body['languageCode'] = $language;
		}

		$json = self::send( 'POST', self::INSPECT_URL, $body );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		$result = isset( $json['inspectionResult'] ) && is_array( $json['inspectionResult'] ) ? $json['inspectionResult'] : array();
		$status = isset( $result['indexStatusResult'] ) && is_array( $result['indexStatusResult'] ) ? $result['indexStatusResult'] : null;

		return array(
			'property'               => $property,
			'url'                    => $url,
			'inspection_result_link' => self::text_or_null( $result, 'inspectionResultLink' ),
			'index_status'           => null === $status ? null : array(
				'verdict'          => self::text_or_null( $status, 'verdict' ),
				'coverage_state'   => self::text_or_null( $status, 'coverageState' ),
				'robots_txt_state' => self::text_or_null( $status, 'robotsTxtState' ),
				'indexing_state'   => self::text_or_null( $status, 'indexingState' ),
				'last_crawl_time'  => self::text_or_null( $status, 'lastCrawlTime' ),
				'page_fetch_state' => self::text_or_null( $status, 'pageFetchState' ),
				'google_canonical' => self::text_or_null( $status, 'googleCanonical' ),
				'user_canonical'   => self::text_or_null( $status, 'userCanonical' ),
				'crawled_as'       => self::text_or_null( $status, 'crawledAs' ),
				'sitemaps'         => self::strings( $status, 'sitemap' ),
				'referring_urls'   => self::strings( $status, 'referringUrls' ),
			),
			'notes'                  => array(
				"This is the version in Google's index. It is not a live test of the page.",
			),
		);
	}

	/**
	 * Check every input of gsc-search-analytics and apply the defaults. Nothing is sent when a check fails.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	private static function query_options( $input ) {
		$property = self::check_property( self::arg( $input, 'property' ) );
		if ( is_wp_error( $property ) ) {
			return $property;
		}
		$start = self::check_date( self::arg( $input, 'start_date' ), 'start_date' );
		if ( is_wp_error( $start ) ) {
			return $start;
		}
		$end = self::check_date( self::arg( $input, 'end_date' ), 'end_date' );
		if ( is_wp_error( $end ) ) {
			return $end;
		}
		// Both are YYYY-MM-DD, so a string comparison is a date comparison.
		if ( $end < $start ) {
			return self::refuse( 'wpcmcp_gsc_date_range_invalid', 'The end date is before the start date.' );
		}
		$dimensions = self::check_dimensions( self::arg( $input, 'dimensions', array() ) );
		if ( is_wp_error( $dimensions ) ) {
			return $dimensions;
		}
		$type = self::choice( self::arg( $input, 'type', 'web' ), self::TYPES, 'type' );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$data_state = self::choice( self::arg( $input, 'data_state', 'final' ), self::DATA_STATES, 'data_state' );
		if ( is_wp_error( $data_state ) ) {
			return $data_state;
		}
		$row_limit = self::check_int( self::arg( $input, 'row_limit', self::DEFAULT_ROW_LIMIT ), 1, self::MAX_ROW_LIMIT, 'wpcmcp_gsc_row_limit_invalid', 'row_limit must be a whole number from 1 to 1000.' );
		if ( is_wp_error( $row_limit ) ) {
			return $row_limit;
		}
		$start_row = self::check_int( self::arg( $input, 'start_row', 0 ), 0, PHP_INT_MAX, 'wpcmcp_gsc_start_row_invalid', 'start_row must be a whole number, 0 or more.' );
		if ( is_wp_error( $start_row ) ) {
			return $start_row;
		}
		$filters = self::check_filters( self::arg( $input, 'filters', array() ) );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		return array(
			'property'   => $property,
			'start_date' => $start,
			'end_date'   => $end,
			'dimensions' => $dimensions,
			'type'       => $type,
			'data_state' => $data_state,
			'row_limit'  => $row_limit,
			'start_row'  => $start_row,
			'filters'    => $filters,
		);
	}

	/**
	 * A property is a URL-prefix property (ending in /) or a domain property (sc-domain:example.com).
	 *
	 * @param mixed $property
	 * @return string|WP_Error
	 */
	private static function check_property( $property ) {
		$message = 'The property must be a URL-prefix property ending in / (for example https://www.example.com/) or a domain property (for example sc-domain:example.com).';
		if ( ! is_string( $property ) || '' === $property || strlen( $property ) > self::MAX_URL_LENGTH || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $property ) ) {
			return self::refuse( 'wpcmcp_gsc_property_invalid', $message );
		}
		if ( 0 === strpos( $property, 'sc-domain:' ) ) {
			$domain = substr( $property, strlen( 'sc-domain:' ) );
			return 1 === preg_match( '/\A[a-z0-9-]+(\.[a-z0-9-]+)+\z/i', $domain ) ? $property : self::refuse( 'wpcmcp_gsc_property_invalid', $message );
		}
		$parts = parse_url( $property );
		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || '/' !== substr( $property, -1 ) ) {
			return self::refuse( 'wpcmcp_gsc_property_invalid', $message );
		}
		return $property;
	}

	/**
	 * @param mixed  $url
	 * @param string $property
	 * @return string|WP_Error
	 */
	private static function check_url( $url, $property ) {
		$message = 'The URL must be an absolute http or https address under the property.';
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > self::MAX_URL_LENGTH || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $url ) ) {
			return self::refuse( 'wpcmcp_gsc_url_invalid', $message );
		}
		$parts = parse_url( $url );
		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return self::refuse( 'wpcmcp_gsc_url_invalid', $message );
		}
		if ( ! self::url_in_property( $url, $property ) ) {
			return self::refuse( 'wpcmcp_gsc_url_invalid', $message );
		}
		return $url;
	}

	private static function url_in_property( $url, $property ) {
		if ( 0 === strpos( $property, 'sc-domain:' ) ) {
			$domain = strtolower( substr( $property, strlen( 'sc-domain:' ) ) );
			$host   = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
			return $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain;
		}
		return 0 === strpos( $url, $property );
	}

	/** @return string|WP_Error */
	private static function check_language( $language ) {
		if ( ! is_string( $language ) || 1 !== preg_match( '/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*\z/', $language ) ) {
			return self::refuse( 'wpcmcp_gsc_language_invalid', 'language_code must be a BCP-47 code such as en-US.' );
		}
		return $language;
	}

	/** @return string|WP_Error */
	private static function check_date( $value, $name ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return self::refuse( 'wpcmcp_gsc_date_invalid', "The $name must be a real date in YYYY-MM-DD format." );
		}
		return $value;
	}

	/** @return array<int, string>|WP_Error */
	private static function check_dimensions( $value ) {
		$message = 'Dimensions must be a list of up to five of: ' . implode( ', ', self::DIMENSIONS ) . ', each used once.';
		if ( ! is_array( $value ) || count( $value ) > count( self::DIMENSIONS ) ) {
			return self::refuse( 'wpcmcp_gsc_dimension_invalid', $message );
		}
		$out = array();
		foreach ( $value as $dimension ) {
			if ( ! is_string( $dimension ) || ! in_array( $dimension, self::DIMENSIONS, true ) || in_array( $dimension, $out, true ) ) {
				return self::refuse( 'wpcmcp_gsc_dimension_invalid', $message );
			}
			$out[] = $dimension;
		}
		return $out;
	}

	/** @return array<int, array<string, string>>|WP_Error */
	private static function check_filters( $value ) {
		$message = 'Each filter needs a dimension (query, page, country or device), an operator from the allowed list, and an expression of 1 to 4096 characters.';
		if ( ! is_array( $value ) || count( $value ) > self::MAX_FILTERS ) {
			return self::refuse( 'wpcmcp_gsc_filter_invalid', $message );
		}
		$out = array();
		foreach ( $value as $filter ) {
			if ( ! is_array( $filter ) || ! isset( $filter['dimension'], $filter['expression'] ) ) {
				return self::refuse( 'wpcmcp_gsc_filter_invalid', $message );
			}
			$dimension  = $filter['dimension'];
			$operator   = isset( $filter['operator'] ) ? $filter['operator'] : 'equals';
			$expression = $filter['expression'];
			if ( ! is_string( $dimension ) || ! in_array( $dimension, self::FILTER_DIMENSIONS, true ) || ! is_string( $operator ) || ! in_array( $operator, self::OPERATORS, true ) || ! is_string( $expression ) || '' === $expression || strlen( $expression ) > self::MAX_FILTER_LENGTH ) {
				return self::refuse( 'wpcmcp_gsc_filter_invalid', $message );
			}
			$out[] = array(
				'dimension'  => $dimension,
				'operator'   => $operator,
				'expression' => $expression,
			);
		}
		return $out;
	}

	/** @return string|WP_Error */
	private static function choice( $value, $allowed, $name ) {
		if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
			return self::refuse( 'wpcmcp_gsc_' . $name . '_invalid', "$name must be one of: " . implode( ', ', $allowed ) . '.' );
		}
		return $value;
	}

	/** @return int|WP_Error */
	private static function check_int( $value, $min, $max, $code, $message ) {
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			return self::refuse( $code, $message );
		}
		return $value;
	}

	/**
	 * Send one request through the Google connection. A 403 and a 429 get their own messages; every other error is passed on as WPCMCP_Google_Auth made it.
	 *
	 * @param string            $method
	 * @param string            $url
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>|WP_Error
	 */
	private static function send( $method, $url, $body = null ) {
		if ( ! class_exists( 'WPCMCP_Google_Auth' ) ) {
			return self::refuse( 'wpcmcp_gsc_auth_missing', 'The Google connection module is not loaded.', 503 );
		}
		$response = WPCMCP_Google_Auth::request( $method, $url, $body, self::SCOPE );
		if ( is_wp_error( $response ) ) {
			return self::map_error( $response );
		}
		// Google sends {} for an empty result. Anything that is not JSON must not look like "no data".
		if ( ! isset( $response['json'] ) || ! is_array( $response['json'] ) ) {
			return self::refuse( 'wpcmcp_gsc_response_invalid', 'Google sent an answer that could not be read.', 502 );
		}
		return $response['json'];
	}

	/** @return WP_Error */
	private static function map_error( $error ) {
		$data   = $error->get_error_data();
		$data   = is_array( $data ) ? $data : array();
		$status = isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 403 === $status ) {
			$account = WPCMCP_Google_Auth::load_service_account();
			$who     = is_array( $account ) ? 'the service account email ' . $account['client_email'] : 'the service account email shown in the Google connection status';
			return self::refuse( 'wpcmcp_gsc_forbidden', 'Google refused access. Add ' . $who . ' to the property in Search Console as a user, then try again. Google\'s reason: ' . $error->get_error_message(), 403 );
		}

		if ( 429 === $status ) {
			$retry_after = isset( $data['retry_after'] ) && is_numeric( $data['retry_after'] ) ? (int) $data['retry_after'] : null;
			return new WP_Error(
				'wpcmcp_gsc_rate_limited',
				'Google is limiting requests for this property. Wait before you try again. This tool does not retry.',
				array(
					'status'      => 429,
					'retry_after' => $retry_after,
				)
			);
		}

		return $error;
	}

	/** @return array<string, mixed> */
	private static function sitemap( $entry ) {
		$contents = array();
		foreach ( self::list_of( $entry, 'contents' ) as $part ) {
			$contents[] = array(
				'type'      => self::text( $part, 'type' ),
				'submitted' => self::count_or_null( $part, 'submitted' ),
				'indexed'   => self::count_or_null( $part, 'indexed' ),
			);
		}

		return array(
			'path'            => self::text( $entry, 'path' ),
			'type'            => self::text_or_null( $entry, 'type' ),
			'is_index'        => self::bool_or_null( $entry, 'isSitemapsIndex' ),
			'is_pending'      => self::bool_or_null( $entry, 'isPending' ),
			'last_submitted'  => self::text_or_null( $entry, 'lastSubmitted' ),
			'last_downloaded' => self::text_or_null( $entry, 'lastDownloaded' ),
			'warnings'        => self::count_or_null( $entry, 'warnings' ),
			'errors'          => self::count_or_null( $entry, 'errors' ),
			'contents'        => $contents,
		);
	}

	/** @return array<string, mixed> */
	private static function row( $row ) {
		$keys = array();
		foreach ( self::list_of( $row, 'keys' ) as $key ) {
			$keys[] = is_scalar( $key ) ? (string) $key : '';
		}

		return array(
			'keys'        => $keys,
			'clicks'      => self::number( $row, 'clicks' ),
			'impressions' => self::number( $row, 'impressions' ),
			'ctr'         => self::number( $row, 'ctr' ),
			'position'    => self::number_or_null( $row, 'position' ),
		);
	}

	/** The property goes into the path once, percent-encoded once. Google's API expects exactly one encoding. */
	private static function property_url( $property, $suffix ) {
		return self::SITES_URL . '/' . rawurlencode( $property ) . $suffix;
	}

	/** @return array<string, mixed> */
	private static function property_schema() {
		return array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => self::MAX_URL_LENGTH,
			'description' => 'The property as Search Console lists it: a URL-prefix property ending in / (https://www.example.com/) or a domain property (sc-domain:example.com). Use gsc-site-list to find it.',
		);
	}

	/** @return array<string, mixed> */
	private static function date_schema( $description ) {
		return array(
			'type'        => 'string',
			'pattern'     => '^\d{4}-\d{2}-\d{2}$',
			'description' => $description,
		);
	}

	/** @return WP_Error */
	private static function refuse( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function arg( $input, $key, $default = null ) {
		return array_key_exists( $key, $input ) && null !== $input[ $key ] ? $input[ $key ] : $default;
	}

	private static function list_of( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_array( $source[ $key ] ) ? array_values( $source[ $key ] ) : array();
	}

	private static function text( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? $source[ $key ] : '';
	}

	private static function text_or_null( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? $source[ $key ] : null;
	}

	private static function bool_or_null( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_bool( $source[ $key ] ) ? $source[ $key ] : null;
	}

	/** Google sends long counts as JSON strings, so a numeric string is accepted too. */
	private static function count_or_null( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_numeric( $source[ $key ] ) ? (int) $source[ $key ] : null;
	}

	private static function number( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_numeric( $source[ $key ] ) ? $source[ $key ] + 0 : 0;
	}

	private static function number_or_null( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_numeric( $source[ $key ] ) ? $source[ $key ] + 0 : null;
	}

	private static function strings( $source, $key ) {
		$out = array();
		foreach ( self::list_of( $source, $key ) as $value ) {
			if ( is_string( $value ) ) {
				$out[] = $value;
			}
		}
		return $out;
	}
}
