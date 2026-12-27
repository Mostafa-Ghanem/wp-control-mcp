<?php
/**
 * G03: GA4 reports through the Data API, runReport and runRealtimeReport. Read only. The property comes from the
 * constant WPCMCP_GA4_PROPERTY_ID, and every request goes through WPCMCP_Google_Auth::request() with the read-only
 * analytics scope. There is no admin API and no user-level export.
 * Task: docs/tasks/G03.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_GA4 {
	const CAPABILITY       = 'wpcmcp_view_insights';
	const SCOPE            = 'https://www.googleapis.com/auth/analytics.readonly';
	const API_BASE         = 'https://analyticsdata.googleapis.com/v1beta/';
	const MAX_DIMENSIONS   = 9;
	const MAX_METRICS      = 10;
	const MAX_ROWS         = 1000;
	const DEFAULT_ROWS     = 100;
	const NAME_PATTERN     = '/\A[A-Za-z][A-Za-z0-9_:]{0,99}\z/';
	const PROPERTY_PATTERN = '/\A[1-9][0-9]{0,18}\z/';

	/* Google's names for the quota buckets in propertyQuota, and the snake_case names this module returns. */
	const QUOTA_NAMES = array(
		'tokensPerDay'                          => 'tokens_per_day',
		'tokensPerHour'                         => 'tokens_per_hour',
		'concurrentRequests'                    => 'concurrent_requests',
		'serverErrorsPerProjectPerHour'         => 'server_errors_per_project_per_hour',
		'potentiallyThresholdedRequestsPerHour' => 'potentially_thresholded_requests_per_hour',
		'tokensPerProjectPerHour'               => 'tokens_per_project_per_hour',
	);

	/** @return array<int, array<string, mixed>> */
	public static function abilities() {
		return array(
			array(
				'name'          => 'ga4-run-report',
				'label'         => 'GA4 Run Report',
				'description'   => 'Runs a read-only Google Analytics 4 report for the property in WPCMCP_GA4_PROPERTY_ID: up to 9 dimensions, up to 10 metrics, one date range (YYYY-MM-DD, today, yesterday or NdaysAgo such as 7daysAgo) and up to 1000 rows. Returns the rows, the total row count, the remaining property quota, and the thresholding, sampling and (other) row flags that GA4 reports. The service account needs Viewer access to the property.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'run_report' ),
				'input_schema'  => self::report_input_schema(),
				'output_schema' => self::report_output_schema(),
				'keywords'      => array( 'ga4', 'analytics', 'traffic', 'conversions', 'users', 'sessions', 'report', 'google' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'ga4-realtime',
				'label'         => 'GA4 Realtime Report',
				'description'   => 'Runs a read-only Google Analytics 4 realtime report for the property in WPCMCP_GA4_PROPERTY_ID over the default window of the last 30 minutes: up to 9 dimensions, up to 10 metrics and up to 1000 rows. Returns the rows, the total row count and the remaining realtime quota. GA4 sends no thresholding, sampling or (other) flags for realtime reports, so none are returned.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'realtime' ),
				'input_schema'  => self::realtime_input_schema(),
				'output_schema' => self::realtime_output_schema(),
				'keywords'      => array( 'ga4', 'analytics', 'realtime', 'live', 'users', 'now', 'google' ),
				'idempotent'    => true,
			),
		);
	}

	/**
	 * Runs a runReport request for the configured property. Every limit is checked before the request is sent.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run_report( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$resource = self::property_resource_from_constant();
		if ( is_wp_error( $resource ) ) {
			return $resource;
		}

		$start = isset( $input['start_date'] ) ? $input['start_date'] : null;
		$end   = isset( $input['end_date'] ) ? $input['end_date'] : null;
		$dates = self::check_dates( $start, $end );
		if ( is_wp_error( $dates ) ) {
			return $dates;
		}

		$shape = self::check_shape( $input );
		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		$body = array(
			'dateRanges'          => array( array( 'startDate' => $start, 'endDate' => $end ) ),
			'metrics'             => self::named_list( $shape['metrics'] ),
			'limit'               => (string) $shape['limit'],
			'returnPropertyQuota' => true,
		);
		if ( array() !== $shape['dimensions'] ) {
			$body['dimensions'] = self::named_list( $shape['dimensions'] );
		}

		$json = self::request_json( $resource, ':runReport', $body );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		list( $dimension_headers, $metric_headers, $rows ) = self::table( $json );
		$meta                                              = isset( $json['metadata'] ) && is_array( $json['metadata'] ) ? $json['metadata'] : array();

		return array(
			'dimension_headers' => $dimension_headers,
			'metric_headers'    => $metric_headers,
			'rows'              => $rows,
			'row_count'         => self::row_count( $json, $rows ),
			'data_quality'      => self::data_quality( $meta ),
			'currency_code'     => self::optional_string( $meta, 'currencyCode' ),
			'time_zone'         => self::optional_string( $meta, 'timeZone' ),
			'property_quota'    => self::quota( $json ),
		);
	}

	/**
	 * Runs a runRealtimeReport request for the configured property. Realtime responses carry no metadata, so the
	 * result has no data-quality block.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function realtime( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$resource = self::property_resource_from_constant();
		if ( is_wp_error( $resource ) ) {
			return $resource;
		}

		$shape = self::check_shape( $input );
		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		$body = array(
			'metrics'             => self::named_list( $shape['metrics'] ),
			'limit'               => (string) $shape['limit'],
			'returnPropertyQuota' => true,
		);
		if ( array() !== $shape['dimensions'] ) {
			$body['dimensions'] = self::named_list( $shape['dimensions'] );
		}

		$json = self::request_json( $resource, ':runRealtimeReport', $body );
		if ( is_wp_error( $json ) ) {
			return $json;
		}

		list( $dimension_headers, $metric_headers, $rows ) = self::table( $json );

		return array(
			'dimension_headers' => $dimension_headers,
			'metric_headers'    => $metric_headers,
			'rows'              => $rows,
			'row_count'         => self::row_count( $json, $rows ),
			'property_quota'    => self::quota( $json ),
		);
	}

	/**
	 * A GA4 property ID as a resource name, or a WP_Error. Only digits are accepted, so the value cannot change the
	 * request path.
	 *
	 * @param mixed $value
	 * @return string|WP_Error
	 */
	public static function property_resource( $value ) {
		if ( is_int( $value ) && $value > 0 ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( self::PROPERTY_PATTERN, $value ) ) {
			return new WP_Error( 'wpcmcp_ga4_property_invalid', 'The GA4 property ID in WPCMCP_GA4_PROPERTY_ID must be a number, such as 123456789.', array( 'status' => 500 ) );
		}
		return 'properties/' . $value;
	}

	private static function property_resource_from_constant() {
		if ( ! defined( 'WPCMCP_GA4_PROPERTY_ID' ) ) {
			return new WP_Error( 'wpcmcp_ga4_not_configured', 'The constant WPCMCP_GA4_PROPERTY_ID is not defined in wp-config.php.', array( 'status' => 503 ) );
		}
		return self::property_resource( constant( 'WPCMCP_GA4_PROPERTY_ID' ) );
	}

	/** @return true|WP_Error */
	private static function check_dates( $start, $end ) {
		if ( ! self::valid_date( $start ) || ! self::valid_date( $end ) ) {
			return self::refuse( 'wpcmcp_ga4_date_invalid', 'Dates must be YYYY-MM-DD, today, yesterday or NdaysAgo, such as 7daysAgo.' );
		}
		if ( self::is_absolute_date( $start ) && self::is_absolute_date( $end ) && $start > $end ) {
			return self::refuse( 'wpcmcp_ga4_date_invalid', 'start_date must not be after end_date.' );
		}
		return true;
	}

	private static function valid_date( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		if ( 'today' === $value || 'yesterday' === $value ) {
			return true;
		}
		if ( 1 === preg_match( '/\A[0-9]{1,5}daysAgo\z/', $value ) ) {
			return true;
		}
		if ( self::is_absolute_date( $value ) ) {
			$parts = explode( '-', $value );
			return checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] );
		}
		return false;
	}

	private static function is_absolute_date( $value ) {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value );
	}

	/**
	 * Dimensions, metrics and the row limit, checked against the limits in this module.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private static function check_shape( $input ) {
		$dimensions = isset( $input['dimensions'] ) ? $input['dimensions'] : array();
		$metrics    = isset( $input['metrics'] ) ? $input['metrics'] : array();
		$limit      = isset( $input['limit'] ) ? $input['limit'] : self::DEFAULT_ROWS;

		if ( ! is_array( $dimensions ) ) {
			return self::refuse( 'wpcmcp_ga4_name_invalid', 'dimensions must be a list of GA4 dimension names.' );
		}
		if ( count( $dimensions ) > self::MAX_DIMENSIONS ) {
			return self::refuse( 'wpcmcp_ga4_too_many_dimensions', sprintf( 'Ask for at most %d dimensions.', self::MAX_DIMENSIONS ) );
		}
		if ( ! is_array( $metrics ) || array() === $metrics ) {
			return self::refuse( 'wpcmcp_ga4_metric_required', 'Ask for at least one metric.' );
		}
		if ( count( $metrics ) > self::MAX_METRICS ) {
			return self::refuse( 'wpcmcp_ga4_too_many_metrics', sprintf( 'Ask for at most %d metrics.', self::MAX_METRICS ) );
		}

		$dimension_names = self::names( $dimensions );
		if ( is_wp_error( $dimension_names ) ) {
			return $dimension_names;
		}
		$metric_names = self::names( $metrics );
		if ( is_wp_error( $metric_names ) ) {
			return $metric_names;
		}

		if ( ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_ROWS ) {
			return self::refuse( 'wpcmcp_ga4_limit_invalid', sprintf( 'limit must be a whole number from 1 to %d.', self::MAX_ROWS ) );
		}

		return array(
			'dimensions' => $dimension_names,
			'metrics'    => $metric_names,
			'limit'      => $limit,
		);
	}

	/** @return array<int, string>|WP_Error */
	private static function names( $list ) {
		$out = array();
		foreach ( $list as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( self::NAME_PATTERN, $name ) || in_array( $name, $out, true ) ) {
				return self::refuse( 'wpcmcp_ga4_name_invalid', 'Dimension and metric names must be GA4 API names, such as country or activeUsers, and each may be used once.' );
			}
			$out[] = $name;
		}
		return $out;
	}

	/**
	 * Sends one request to the Data API. Google errors are mapped only for 403 and 429; the rest are passed on.
	 *
	 * @param string               $resource  properties/<id>
	 * @param string               $method    ":runReport" or ":runRealtimeReport"
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>|WP_Error
	 */
	private static function request_json( $resource, $method, $body ) {
		if ( ! class_exists( 'WPCMCP_Google_Auth' ) ) {
			return new WP_Error( 'wpcmcp_ga4_auth_missing', 'The Google connection module is not loaded.', array( 'status' => 503 ) );
		}

		$response = WPCMCP_Google_Auth::request( 'POST', self::API_BASE . $resource . $method, $body, self::SCOPE );
		if ( is_wp_error( $response ) ) {
			return self::map_google_error( $response, $resource );
		}

		if ( ! is_array( $response['json'] ) ) {
			return new WP_Error( 'wpcmcp_ga4_bad_response', 'GA4 returned an answer that is not JSON.', array( 'status' => 502 ) );
		}
		return $response['json'];
	}

	private static function map_google_error( $error, $resource ) {
		if ( 'wpcmcp_google_api_error' !== $error->get_error_code() ) {
			return $error;
		}

		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 403 === $status ) {
			$email = self::service_email();
			return new WP_Error(
				'wpcmcp_ga4_access_denied',
				sprintf(
					'Google refused access to %s (403). Add %s as a Viewer in Google Analytics under Admin, Property access management. Also check that the Google Analytics Data API is enabled in the Google Cloud project of the key. Google said: %s',
					$resource,
					$email,
					$error->get_error_message()
				),
				array(
					'status'        => 403,
					'service_email' => $email,
				)
			);
		}

		if ( 429 === $status ) {
			return new WP_Error(
				'wpcmcp_ga4_quota_exhausted',
				sprintf(
					'The GA4 quota for this property is used up. Google said: %s Wait before you retry. Daily quotas reset at midnight Pacific time, and hourly quotas within the hour.',
					$error->get_error_message()
				),
				array(
					'status'      => 429,
					'retry_after' => isset( $data['retry_after'] ) && is_numeric( $data['retry_after'] ) ? (int) $data['retry_after'] : null,
				)
			);
		}

		return $error;
	}

	private static function service_email() {
		$account = WPCMCP_Google_Auth::load_service_account();
		return is_wp_error( $account ) || ! isset( $account['client_email'] ) ? 'the service account' : $account['client_email'];
	}

	private static function row_count( $json, $rows ) {
		return isset( $json['rowCount'] ) && is_numeric( $json['rowCount'] ) ? (int) $json['rowCount'] : count( $rows );
	}

	/** @return array{0: array<int, string>, 1: array<int, array<string, string>>, 2: array<int, array<string, mixed>>} */
	private static function table( $json ) {
		$dimension_headers = array();
		foreach ( self::items( $json, 'dimensionHeaders' ) as $header ) {
			$dimension_headers[] = self::text( $header, 'name' );
		}

		$metric_headers = array();
		foreach ( self::items( $json, 'metricHeaders' ) as $header ) {
			$metric_headers[] = array(
				'name' => self::text( $header, 'name' ),
				'type' => self::text( $header, 'type' ),
			);
		}

		$rows = array();
		foreach ( self::items( $json, 'rows' ) as $row ) {
			$rows[] = array(
				'dimensions' => self::cells( $row, 'dimensionValues' ),
				'metrics'    => self::cells( $row, 'metricValues' ),
			);
		}

		return array( $dimension_headers, $metric_headers, $rows );
	}

	/** Flags are copied only when GA4 sets them. Nothing is inferred. */
	private static function data_quality( $meta ) {
		$sampling = array();
		foreach ( self::items( $meta, 'samplingMetadatas' ) as $item ) {
			$sampling[] = array(
				'samples_read_count'  => self::text( $item, 'samplesReadCount' ),
				'sampling_space_size' => self::text( $item, 'samplingSpaceSize' ),
			);
		}

		$truncation = array();
		foreach ( self::items( $meta, 'dataTruncationReasons' ) as $item ) {
			$truncation[] = array(
				'type'    => self::text( $item, 'dataTruncationType' ),
				'message' => self::text( $item, 'dataTruncationMessage' ),
			);
		}

		return array(
			'thresholded'         => isset( $meta['subjectToThresholding'] ) && true === $meta['subjectToThresholding'],
			'sampled'             => array() !== $sampling,
			'sampling'            => $sampling,
			'other_row_data_loss' => isset( $meta['dataLossFromOtherRow'] ) && true === $meta['dataLossFromOtherRow'],
			'empty_reason'        => self::optional_string( $meta, 'emptyReason' ),
			'data_truncation'     => $truncation,
		);
	}

	/** The buckets GA4 sent, under snake_case names. Null when GA4 sent none. A field left out of a bucket is 0, as in protobuf JSON. */
	private static function quota( $json ) {
		$buckets = isset( $json['propertyQuota'] ) && is_array( $json['propertyQuota'] ) ? $json['propertyQuota'] : array();
		$out     = array();
		foreach ( self::QUOTA_NAMES as $google_name => $name ) {
			$bucket = isset( $buckets[ $google_name ] ) && is_array( $buckets[ $google_name ] ) ? $buckets[ $google_name ] : array();
			$consumed  = isset( $bucket['consumed'] ) ? $bucket['consumed'] : 0;
			$remaining = isset( $bucket['remaining'] ) ? $bucket['remaining'] : 0;
			if ( array() !== $bucket && is_numeric( $consumed ) && is_numeric( $remaining ) ) {
				$out[ $name ] = array(
					'consumed'  => (int) $consumed,
					'remaining' => (int) $remaining,
				);
			}
		}
		return array() === $out ? null : $out;
	}

	/** The list under $key, as a list of arrays. Anything else counts as empty. */
	private static function items( $source, $key ) {
		if ( ! isset( $source[ $key ] ) || ! is_array( $source[ $key ] ) ) {
			return array();
		}
		return array_values( array_filter( $source[ $key ], 'is_array' ) );
	}

	private static function cells( $row, $key ) {
		$out = array();
		foreach ( self::items( $row, $key ) as $cell ) {
			$out[] = self::text( $cell, 'value' );
		}
		return $out;
	}

	private static function text( $source, $key ) {
		return is_array( $source ) && isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) ? (string) $source[ $key ] : '';
	}

	private static function optional_string( $source, $key ) {
		return isset( $source[ $key ] ) && is_string( $source[ $key ] ) && '' !== $source[ $key ] ? $source[ $key ] : null;
	}

	private static function named_list( $names ) {
		$out = array();
		foreach ( $names as $name ) {
			$out[] = array( 'name' => $name );
		}
		return $out;
	}

	private static function refuse( $code, $message ) {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}

	private static function report_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'start_date' => self::date_schema( 'First day of the report: YYYY-MM-DD, today, yesterday or NdaysAgo such as 7daysAgo. GA4 reads relative dates in the property time zone.' ),
				'end_date'   => self::date_schema( 'Last day of the report, in the same formats. Must not be before start_date.' ),
				'dimensions' => self::names_schema( 'Up to 9 GA4 dimension names, such as country, date or sessionSource. Optional.', 0, self::MAX_DIMENSIONS ),
				'metrics'    => self::names_schema( 'One to 10 GA4 metric names, such as activeUsers, sessions or eventCount.', 1, self::MAX_METRICS ),
				'limit'      => self::limit_schema(),
			),
			'required'             => array( 'start_date', 'end_date', 'metrics' ),
			'additionalProperties' => false,
		);
	}

	private static function realtime_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'dimensions' => self::names_schema( 'Up to 9 GA4 dimension names, such as country or deviceCategory. Optional.', 0, self::MAX_DIMENSIONS ),
				'metrics'    => self::names_schema( 'One to 10 GA4 metric names, such as activeUsers or eventCount.', 1, self::MAX_METRICS ),
				'limit'      => self::limit_schema(),
			),
			'required'             => array( 'metrics' ),
			'additionalProperties' => false,
		);
	}

	private static function report_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'dimension_headers' => self::string_list_schema(),
				'metric_headers'    => self::metric_headers_schema(),
				'rows'              => self::rows_schema(),
				'row_count'         => array( 'type' => 'integer' ),
				'data_quality'      => self::data_quality_schema(),
				'currency_code'     => array( 'type' => array( 'string', 'null' ) ),
				'time_zone'         => array( 'type' => array( 'string', 'null' ) ),
				'property_quota'    => self::quota_schema(),
			),
			'required'             => array( 'dimension_headers', 'metric_headers', 'rows', 'row_count', 'data_quality', 'currency_code', 'time_zone', 'property_quota' ),
			'additionalProperties' => false,
		);
	}

	private static function realtime_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'dimension_headers' => self::string_list_schema(),
				'metric_headers'    => self::metric_headers_schema(),
				'rows'              => self::rows_schema(),
				'row_count'         => array( 'type' => 'integer' ),
				'property_quota'    => self::quota_schema(),
			),
			'required'             => array( 'dimension_headers', 'metric_headers', 'rows', 'row_count', 'property_quota' ),
			'additionalProperties' => false,
		);
	}

	private static function data_quality_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'thresholded'         => array( 'type' => 'boolean' ),
				'sampled'             => array( 'type' => 'boolean' ),
				'sampling'            => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'samples_read_count'  => array( 'type' => 'string' ),
							'sampling_space_size' => array( 'type' => 'string' ),
						),
						'required'             => array( 'samples_read_count', 'sampling_space_size' ),
						'additionalProperties' => false,
					),
				),
				'other_row_data_loss' => array( 'type' => 'boolean' ),
				'empty_reason'        => array( 'type' => array( 'string', 'null' ) ),
				'data_truncation'     => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'type'    => array( 'type' => 'string' ),
							'message' => array( 'type' => 'string' ),
						),
						'required'             => array( 'type', 'message' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'thresholded', 'sampled', 'sampling', 'other_row_data_loss', 'empty_reason', 'data_truncation' ),
			'additionalProperties' => false,
		);
	}

	private static function quota_schema() {
		$properties = array();
		foreach ( self::QUOTA_NAMES as $google_name => $name ) {
			$properties[ $name ] = array(
				'type'                 => 'object',
				'properties'           => array(
					'consumed'  => array( 'type' => 'integer' ),
					'remaining' => array( 'type' => 'integer' ),
				),
				'required'             => array( 'consumed', 'remaining' ),
				'additionalProperties' => false,
			);
		}
		return array(
			'type'                 => array( 'object', 'null' ),
			'properties'           => $properties,
			'additionalProperties' => false,
		);
	}

	private static function rows_schema() {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'properties'           => array(
					'dimensions' => self::string_list_schema(),
					'metrics'    => self::string_list_schema(),
				),
				'required'             => array( 'dimensions', 'metrics' ),
				'additionalProperties' => false,
			),
		);
	}

	private static function metric_headers_schema() {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'properties'           => array(
					'name' => array( 'type' => 'string' ),
					'type' => array( 'type' => 'string' ),
				),
				'required'             => array( 'name', 'type' ),
				'additionalProperties' => false,
			),
		);
	}

	private static function string_list_schema() {
		return array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
	}

	private static function date_schema( $description ) {
		return array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 20,
			'description' => $description,
		);
	}

	private static function names_schema( $description, $min, $max ) {
		return array(
			'type'        => 'array',
			'items'       => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 100,
			),
			'minItems'    => $min,
			'maxItems'    => $max,
			'description' => $description,
		);
	}

	private static function limit_schema() {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => self::MAX_ROWS,
			'description' => sprintf( 'Rows to return, from 1 to %d. The default is %d. row_count is the total, even when fewer rows are returned.', self::MAX_ROWS, self::DEFAULT_ROWS ),
		);
	}
}
