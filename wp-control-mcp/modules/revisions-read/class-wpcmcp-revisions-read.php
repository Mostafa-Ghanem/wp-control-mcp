<?php

defined( 'ABSPATH' ) || exit;

/* Lists the revisions of one item and compares two of them, or one with the current version. Read only. */
final class WPCMCP_Revisions_Read {
	const DEFAULT_PER_PAGE = 20;
	const MAX_PER_PAGE     = 100;
	/* Lines returned for each compared field. A longer diff is cut, and truncated says so. */
	const MAX_DIFF_LINES = 200;
	/* Unchanged lines shown before and after each change. */
	const DIFF_CONTEXT   = 2;
	/* A changed part with more line pairs than this (old lines times new lines) is not compared line by line. It is shown as all removed, then all added. */
	const MAX_DIFF_CELLS = 250000;
	/* Elementor keeps page data here, on the item and on each revision that has its own copy. */
	const ELEMENTOR_META = '_elementor_data';

	/* Called while the module loads, so no WordPress function here. Labels are not translated for the same reason. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'revision-list',
				'label'         => 'List Revisions',
				'description'   => 'Lists the saved revisions of one item, newest first, 20 per page (at most 100): ID, date, author, title, whether it is an autosave, and whether it holds its own Elementor data. Autosaves are listed too, and labelled autosave: true. revisions_enabled is false when this content type keeps no revisions, and then the list is empty. Call revision-diff to compare two of them.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'list_revisions' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'  => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'An item ID from content-list.' ),
						'page'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Default 1.' ),
						'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE, 'description' => 'Default 20, at most 100.' ),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'           => array( 'type' => 'integer' ),
						'revisions_enabled' => array( 'type' => 'boolean' ),
						'items'             => array( 'type' => 'array', 'items' => self::revision_schema() ),
						'total'             => array( 'type' => 'integer' ),
						'page'              => array( 'type' => 'integer' ),
						'per_page'          => array( 'type' => 'integer' ),
					),
					'required'             => array( 'post_id', 'revisions_enabled', 'items', 'total', 'page', 'per_page' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'revisions', 'history', 'versions', 'autosave', 'undo' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'revision-diff',
				'label'         => 'Compare Revisions',
				'description'   => 'Compares two revisions of one item, or a revision with the current version of the item when to_revision_id is left out. Compares the title, excerpt and content, and Elementor data when either side has it. Each field gives its changed lines with two lines of context: a line starting with - was removed, a line starting with + was added, and @@ marks a gap of unchanged lines. A field gives at most 200 lines; truncated is true when lines were cut. Revisions of another item are refused.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'diff_revisions' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'The item that both revisions belong to.' ),
						'from_revision_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'A revision ID from revision-list. Removed lines come from this revision.' ),
						'to_revision_id'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'A revision ID from revision-list. Leave it out to compare with the current version of the item.' ),
					),
					'required'             => array( 'post_id', 'from_revision_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'          => array( 'type' => 'integer' ),
						'from_revision_id' => array( 'type' => 'integer' ),
						'from_autosave'    => array( 'type' => 'boolean' ),
						'to_revision_id'   => array( 'type' => array( 'integer', 'null' ), 'description' => 'Null when the current version is the second side.' ),
						'to_autosave'      => array( 'type' => 'boolean' ),
						'fields'           => array( 'type' => 'array', 'items' => self::field_schema() ),
					),
					'required'             => array( 'post_id', 'from_revision_id', 'from_autosave', 'to_revision_id', 'to_autosave', 'fields' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'revisions', 'diff', 'compare', 'changes', 'history', 'undo' ),
				'idempotent'    => true,
			),
		);
	}

	/* revision-list: the revisions of one item, newest first. Nothing is listed while revisions are off for its type. */
	public static function list_revisions( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$post  = self::item( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$per_page = isset( $input['per_page'] ) ? max( 1, min( self::MAX_PER_PAGE, absint( $input['per_page'] ) ) ) : self::DEFAULT_PER_PAGE;
		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		$enabled  = (bool) wp_revisions_enabled( $post );
		// IDs only: WordPress keeps every revision by default, and loading them all with their Elementor data can use up the memory.
		$ids   = $enabled ? array_values( (array) wp_get_post_revisions( $post->ID, array( 'fields' => 'ids' ) ) ) : array();
		$items = array();
		foreach ( array_slice( $ids, ( $page - 1 ) * $per_page, $per_page ) as $id ) {
			$revision = get_post( (int) $id );
			if ( $revision ) {
				$items[] = self::summary( $revision );
			}
		}
		return array(
			'post_id'           => (int) $post->ID,
			'revisions_enabled' => $enabled,
			'items'             => $items,
			'total'             => count( $ids ),
			'page'              => $page,
			'per_page'          => $per_page,
		);
	}

	/* revision-diff: the changed lines of each field between two versions. Without to_revision_id the second version is the current item. */
	public static function diff_revisions( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$post  = self::item( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$from = self::revision( $post, isset( $input['from_revision_id'] ) ? absint( $input['from_revision_id'] ) : 0 );
		if ( is_wp_error( $from ) ) {
			return $from;
		}
		$to_id = isset( $input['to_revision_id'] ) ? absint( $input['to_revision_id'] ) : null;
		$to    = null === $to_id ? $post : self::revision( $post, $to_id );
		if ( is_wp_error( $to ) ) {
			return $to;
		}

		$old    = self::values( $from );
		$new    = self::values( $to );
		$fields = array();
		foreach ( array( 'title', 'excerpt', 'content' ) as $name ) {
			$fields[] = self::field( $name, $old[ $name ], $new[ $name ] );
		}
		if ( null !== $old['elementor_data'] || null !== $new['elementor_data'] ) {
			$fields[] = self::field( 'elementor_data', self::pretty_json( $old['elementor_data'] ), self::pretty_json( $new['elementor_data'] ) );
		}
		return array(
			'post_id'          => (int) $post->ID,
			'from_revision_id' => (int) $from->ID,
			'from_autosave'    => self::is_autosave( $from ),
			'to_revision_id'   => null === $to_id ? null : (int) $to->ID,
			'to_autosave'      => null === $to_id ? false : self::is_autosave( $to ),
			'fields'           => $fields,
		);
	}

	/* The item named by post_id, when this module serves its type and the user may edit it. */
	private static function item( array $input ) {
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! WPCMCP_Content_Read::allowed( (string) $post->post_type ) ) {
			return new WP_Error( 'wpcmcp_content_not_found', __( 'Content not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access this content.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return $post;
	}

	/* A revision of this item, while revisions are kept for its type. A missing revision, another item's revision and a revision with revisions off get the same reply. */
	private static function revision( WP_Post $post, $revision_id ) {
		$revision = $revision_id ? get_post( $revision_id ) : null;
		if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== (int) $post->ID || ! wp_revisions_enabled( $post ) ) {
			return new WP_Error( 'wpcmcp_revision_not_found', __( 'Revision not found for this content.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		return $revision;
	}

	/* The fields that are compared, for one version. Elementor data is null when this version has none. */
	private static function values( WP_Post $version ) {
		return array(
			'title'          => (string) $version->post_title,
			'excerpt'        => (string) $version->post_excerpt,
			'content'        => (string) $version->post_content,
			'elementor_data' => metadata_exists( 'post', $version->ID, self::ELEMENTOR_META ) ? (string) get_post_meta( $version->ID, self::ELEMENTOR_META, true ) : null,
		);
	}

	private static function summary( WP_Post $revision ) {
		return array(
			'id'             => (int) $revision->ID,
			'date_gmt'       => (string) $revision->post_date_gmt,
			'author_id'      => (int) $revision->post_author,
			'title'          => (string) $revision->post_title,
			'autosave'       => self::is_autosave( $revision ),
			'elementor_data' => (bool) metadata_exists( 'post', $revision->ID, self::ELEMENTOR_META ),
		);
	}

	/* WordPress decides this with wp_is_post_autosave(): the revision name holds the parent's ID and "-autosave". */
	private static function is_autosave( WP_Post $revision ) {
		return (bool) wp_is_post_autosave( $revision );
	}

	/* One compared field: its changed lines with DIFF_CONTEXT lines around each change, a "@@" line for each gap, and at most MAX_DIFF_LINES lines. */
	private static function field( $name, $old, $new ) {
		$ops     = self::line_ops( self::split_lines( $old ), self::split_lines( $new ) );
		$count   = count( $ops );
		$changed = false;
		$show    = array();
		foreach ( $ops as $index => $op ) {
			if ( ' ' === $op[0] ) {
				continue;
			}
			$changed = true;
			for ( $k = max( 0, $index - self::DIFF_CONTEXT ); $k <= min( $count - 1, $index + self::DIFF_CONTEXT ); $k++ ) {
				$show[ $k ] = true;
			}
		}
		$out  = array();
		$last = -1;
		foreach ( $ops as $index => $op ) {
			if ( ! isset( $show[ $index ] ) ) {
				continue;
			}
			if ( $last >= 0 && $index > $last + 1 ) {
				$out[] = '@@';
			}
			$out[] = $op[0] . $op[1];
			$last  = $index;
		}
		return array(
			'name'        => $name,
			'changed'     => $changed,
			'lines'       => array_slice( $out, 0, self::MAX_DIFF_LINES ),
			'truncated'   => count( $out ) > self::MAX_DIFF_LINES,
			'total_lines' => count( $out ),
		);
	}

	/* Operations that turn $old into $new, one per line: " " unchanged, "-" removed, "+" added. The common start and end are unchanged, so only the part between them is compared. */
	private static function line_ops( array $old, array $new ) {
		$old_count = count( $old );
		$new_count = count( $new );
		$limit     = min( $old_count, $new_count );
		$start     = 0;
		while ( $start < $limit && $old[ $start ] === $new[ $start ] ) {
			++$start;
		}
		$end = 0;
		while ( $end < $limit - $start && $old[ $old_count - 1 - $end ] === $new[ $new_count - 1 - $end ] ) {
			++$end;
		}
		$ops = array();
		for ( $i = 0; $i < $start; $i++ ) {
			$ops[] = array( ' ', $old[ $i ] );
		}
		foreach ( self::middle_ops( array_slice( $old, $start, $old_count - $start - $end ), array_slice( $new, $start, $new_count - $start - $end ) ) as $op ) {
			$ops[] = $op;
		}
		for ( $i = $old_count - $end; $i < $old_count; $i++ ) {
			$ops[] = array( ' ', $old[ $i ] );
		}
		return $ops;
	}

	/* Line-by-line comparison of the changed part, using the longest common subsequence. Above MAX_DIFF_CELLS it is shown as all removed, then all added. */
	private static function middle_ops( array $a, array $b ) {
		$n   = count( $a );
		$m   = count( $b );
		$ops = array();
		if ( $n * $m > self::MAX_DIFF_CELLS ) {
			foreach ( $a as $line ) {
				$ops[] = array( '-', $line );
			}
			foreach ( $b as $line ) {
				$ops[] = array( '+', $line );
			}
			return $ops;
		}
		// $table[$i][$j] is the length of the longest common subsequence of $a from $i on and of $b from $j on.
		$table = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$table[ $i ][ $j ] = $a[ $i ] === $b[ $j ] ? $table[ $i + 1 ][ $j + 1 ] + 1 : max( $table[ $i + 1 ][ $j ], $table[ $i ][ $j + 1 ] );
			}
		}
		$i = 0;
		$j = 0;
		while ( $i < $n && $j < $m ) {
			if ( $a[ $i ] === $b[ $j ] ) {
				$ops[] = array( ' ', $a[ $i ] );
				++$i;
				++$j;
			} elseif ( $table[ $i + 1 ][ $j ] >= $table[ $i ][ $j + 1 ] ) {
				$ops[] = array( '-', $a[ $i ] );
				++$i;
			} else {
				$ops[] = array( '+', $b[ $j ] );
				++$j;
			}
		}
		for ( ; $i < $n; $i++ ) {
			$ops[] = array( '-', $a[ $i ] );
		}
		for ( ; $j < $m; $j++ ) {
			$ops[] = array( '+', $b[ $j ] );
		}
		return $ops;
	}

	private static function split_lines( $text ) {
		return '' === $text ? array() : explode( "\n", str_replace( "\r\n", "\n", $text ) );
	}

	/* Elementor data is one long JSON line, so it is pretty-printed first and a line diff can show the change. Text that is not JSON is compared as it is. */
	private static function pretty_json( $raw ) {
		$raw = null === $raw ? '' : (string) $raw;
		if ( '' === $raw ) {
			return '';
		}
		$data = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return $raw;
		}
		$pretty = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return false === $pretty ? $raw : $pretty;
	}

	private static function revision_schema() {
		$properties = array(
			'id'             => array( 'type' => 'integer' ),
			'date_gmt'       => array( 'type' => 'string' ),
			'author_id'      => array( 'type' => 'integer' ),
			'title'          => array( 'type' => 'string' ),
			'autosave'       => array( 'type' => 'boolean' ),
			'elementor_data' => array( 'type' => 'boolean' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	private static function field_schema() {
		$properties = array(
			'name'        => array( 'type' => 'string' ),
			'changed'     => array( 'type' => 'boolean' ),
			'lines'       => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			'truncated'   => array( 'type' => 'boolean' ),
			'total_lines' => array( 'type' => 'integer' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}
}
