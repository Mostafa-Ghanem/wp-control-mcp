<?php
/**
 * EL2: the checks around Elementor's native V4 writes (elementor/build-composition and elementor/manage-elements).
 * The state and the restore are those of the elementor-document module. Everything here fails closed.
 * Task: docs/tasks/EL2.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_External_Elementor {
	/* Atomic (e-*) types with one of these words in the name hold markup, code, form fields or another document. */
	const BLOCKED_ATOMIC = '/html|shortcode|script|form|code|embed|component|template|input|textarea|select|checkbox|radio|submit/';

	/* Markup that a text setting may hold. Every other tag is custom HTML. */
	const INLINE_TAGS = array( 'a', 'b', 'blockquote', 'br', 'code', 'del', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'i', 'li', 'mark', 'ol', 'p', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u', 'ul' );

	public static function resource( $input ) {
		$post_id = self::post_id( $input );
		return $post_id ? array( 'type' => 'elementor_document', 'id' => (string) $post_id ) : self::invalid( __( 'A post_id is required.', 'wp-control-mcp' ) );
	}

	/* Null means unknown, and a guardrail then refuses. */
	public static function targets( $input ) {
		$post_id = self::post_id( $input );
		return $post_id ? array( 'posts' => array( $post_id ) ) : null;
	}

	public static function state( $input ) {
		return class_exists( 'WPCMCP_Elementor_Document' ) ? WPCMCP_Elementor_Document::state( self::post_id( $input ) ) : self::unavailable();
	}

	public static function restore( $before, $input ) {
		return class_exists( 'WPCMCP_Elementor_Document' ) ? WPCMCP_Elementor_Document::restore( self::post_id( $input ), $before ) : self::unavailable();
	}

	/* ---- Before the native ability runs. ---- */

	public static function check_build( $arguments, $input ) {
		$input = self::prepared( $input );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		// The native preview saves nothing, but the guarded write would report it as applied and use up a checkpoint.
		if ( ! empty( $input['dry_run'] ) ) {
			return self::invalid( __( 'The native dry_run is not supported through the bridge, so nothing was run.', 'wp-control-mcp' ) );
		}
		$xml = isset( $input['xml_structure'] ) ? $input['xml_structure'] : null;
		// Without comments, CDATA and declarations, every "<" in well-formed XML starts a tag.
		if ( ! is_string( $xml ) || false !== strpos( $xml, '<!' ) || false !== strpos( $xml, '<?' ) ) {
			return self::blocked( __( 'xml_structure must be a string of element tags, without comments, CDATA or declarations.', 'wp-control-mcp' ) );
		}
		preg_match_all( '#<(?!/)([^\s/>]*)#', $xml, $tags );
		foreach ( $tags[1] as $tag ) {
			if ( ! self::type_allowed( $tag ) ) {
				return self::blocked( __( 'xml_structure holds an element type that may not be written. Custom HTML, shortcode, script, form, component and template elements are refused.', 'wp-control-mcp' ) );
			}
		}
		// The configuration-id becomes the layer name in the editor.
		preg_match_all( '#=\s*(?:"([^"]*)"|\'([^\']*)\')#', $xml, $values, PREG_SET_ORDER );
		foreach ( $values as $value ) {
			if ( ! self::safe_text( html_entity_decode( end( $value ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) ) ) {
				return self::blocked( __( 'An attribute value in xml_structure holds markup or a shortcode.', 'wp-control-mcp' ) );
			}
		}
		unset( $input['xml_structure'] );
		return self::check_values( $input );
	}

	public static function check_manage( $arguments, $input ) {
		$input = self::prepared( $input );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$operations = isset( $input['operations'] ) ? $input['operations'] : null;
		if ( ! is_array( $operations ) || ! $operations ) {
			return self::invalid( __( 'operations must be a non-empty list.', 'wp-control-mcp' ) );
		}
		$document = self::state( $input );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$known = self::index( $document['elements'] );
		foreach ( $operations as $operation ) {
			if ( ! is_array( $operation ) || ! isset( $operation['action'], $operation['element_id'] ) || ! is_string( $operation['action'] ) || ! is_string( $operation['element_id'] ) ) {
				return self::invalid( __( 'Every operation needs an action and an element_id.', 'wp-control-mcp' ) );
			}
			$action = $operation['action'];
			$id     = $operation['element_id'];
			// Updating writes into the element, duplicating writes a new copy of it and of everything inside it.
			if ( isset( $known[ $id ] ) && ( 'update' === $action || 'duplicate' === $action ) ) {
				foreach ( 'duplicate' === $action ? self::subtree( $known, $id ) : array( $id ) as $written ) {
					if ( ! self::type_allowed( $known[ $written ]['type'] ) ) {
						return self::blocked( __( 'Custom HTML, shortcode, script, form, component and template elements cannot be changed or duplicated here.', 'wp-control-mcp' ) );
					}
				}
			}
			$known = self::moved( $known, $operation );
		}
		return self::check_values( $input );
	}

	/* ---- After the native ability ran. A refusal here restores the document. ---- */

	public static function verify_build( $result, $before, $after, $input ) {
		if ( ! is_array( $result ) || ! isset( $result['success'] ) || true !== $result['success'] || ! empty( $result['staged'] ) ) {
			return self::failed( __( 'Elementor did not report a saved composition.', 'wp-control-mcp' ) );
		}
		$known   = self::index( $before['elements'] );
		$removed = array();
		if ( isset( $input['mode'] ) && 'replace_children' === $input['mode'] ) {
			$parent = isset( $input['parent_id'] ) ? (string) $input['parent_id'] : 'document';
			foreach ( $known as $id => $element ) {
				if ( (string) $element['parent'] === $parent ) {
					$removed = array_merge( $removed, self::subtree( $known, $id ) );
				}
			}
		}
		return self::untouched( $before, $after, array(), $removed );
	}

	public static function verify_manage( $result, $before, $after, $input ) {
		$rows   = is_array( $result ) && isset( $result['results'] ) && is_array( $result['results'] ) ? $result['results'] : array();
		$errors = array();
		foreach ( $rows as $position => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['status'] ) || 'ok' !== $row['status'] ) {
				$errors[] = array(
					'index' => isset( $row['index'] ) ? (int) $row['index'] : (int) $position,
					'code'  => isset( $row['code'] ) ? sanitize_key( (string) $row['code'] ) : '',
				);
			}
		}
		if ( $errors || ! isset( $result['status'] ) || 'ok' !== $result['status'] || isset( $result['save_error'] ) || ! empty( $result['staged'] ) || count( $rows ) !== count( $input['operations'] ) ) {
			return new WP_Error( 'wpcmcp_elementor_operations_failed', __( 'Not every operation was saved.', 'wp-control-mcp' ), array( 'operation_errors' => $errors ) );
		}

		$known   = self::index( $before['elements'] );
		$changed = array();
		$removed = array();
		foreach ( $input['operations'] as $operation ) {
			$operation = (array) $operation;
			$id        = (string) $operation['element_id'];
			if ( 'update' === $operation['action'] || 'move' === $operation['action'] ) {
				$changed[] = $id;
			} elseif ( 'delete' === $operation['action'] && isset( $known[ $id ] ) ) {
				$removed = array_merge( $removed, self::subtree( $known, $id ) );
			}
			$known = self::moved( $known, $operation );
		}
		return self::untouched( $before, $after, $changed, $removed );
	}

	/*
	 * Elementor's save filters the whole tree for a user without unfiltered_html, so a small change can damage another
	 * element. Everything that was not asked for must be as it was.
	 */
	private static function untouched( $before, $after, $changed, $removed ) {
		foreach ( array( 'post_type', 'status', 'title', 'page_settings', 'template', 'edit_mode' ) as $key ) {
			if ( WPCMCP_Guard::state_hash( $before[ $key ] ) !== WPCMCP_Guard::state_hash( $after[ $key ] ) ) {
				return self::failed( __( 'The write changed the document itself, not only its elements.', 'wp-control-mcp' ) );
			}
		}
		$old     = self::index( $before['elements'] );
		$new     = self::index( $after['elements'] );
		$changed = array_flip( array_map( 'strval', $changed ) );
		$removed = array_flip( array_map( 'strval', $removed ) );
		foreach ( $old as $id => $element ) {
			if ( isset( $removed[ $id ] ) ) {
				continue;
			}
			if ( ! isset( $new[ $id ] ) || ( ! isset( $changed[ $id ] ) && $new[ $id ]['own'] !== $element['own'] ) ) {
				return self::failed( __( 'The write changed or lost an element that it was not asked to change.', 'wp-control-mcp' ) );
			}
		}
		return true;
	}

	/* id => type, parent ID and a hash of the element without its children. */
	private static function index( $elements, $parent = 'document', &$known = array() ) {
		foreach ( is_array( $elements ) ? $elements : array() as $element ) {
			if ( ! is_array( $element ) || ! isset( $element['id'] ) || ! is_scalar( $element['id'] ) ) {
				continue;
			}
			$id       = (string) $element['id'];
			$children = isset( $element['elements'] ) ? $element['elements'] : array();
			unset( $element['elements'] );
			$type         = isset( $element['widgetType'] ) && '' !== $element['widgetType'] ? $element['widgetType'] : ( isset( $element['elType'] ) ? $element['elType'] : '' );
			$known[ $id ] = array( 'type' => $type, 'parent' => $parent, 'own' => WPCMCP_Guard::state_hash( $element ) );
			self::index( $children, $id, $known );
		}
		return $known;
	}

	/* Elementor applies the operations in order to one tree, so a move decides what a later one copies or removes. */
	private static function moved( $known, $operation ) {
		$id     = $operation['element_id'];
		$parent = isset( $operation['new_parent_id'] ) ? $operation['new_parent_id'] : null;
		if ( 'move' !== $operation['action'] || ! isset( $known[ $id ] ) || ! is_string( $parent ) || ( 'document' !== $parent && ! isset( $known[ $parent ] ) ) ) {
			return $known;
		}
		// Elementor refuses a move into the element itself. Here it would make a loop.
		if ( ! in_array( $parent, self::subtree( $known, $id ), true ) ) {
			$known[ $id ]['parent'] = $parent;
		}
		return $known;
	}

	/* The element and every element inside it. */
	private static function subtree( $known, $root ) {
		$ids = array( (string) $root );
		foreach ( $known as $id => $element ) {
			if ( (string) $element['parent'] === (string) $root ) {
				$ids = array_merge( $ids, self::subtree( $known, $id ) );
			}
		}
		return $ids;
	}

	/* The post is a draft page or template that the user may edit. Returns the input with objects as arrays. */
	private static function prepared( $input ) {
		if ( ! class_exists( 'WPCMCP_Elementor_Document' ) || ! class_exists( 'WPCMCP_Elementor_Policy' ) ) {
			return self::unavailable();
		}
		$json  = wp_json_encode( $input );
		$input = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $input ) ) {
			return self::invalid( __( 'The input cannot be read.', 'wp-control-mcp' ) );
		}
		$post_id = self::post_id( $input );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! in_array( (string) $post->post_type, WPCMCP_Elementor_Document::POST_TYPES, true ) ) {
			return new WP_Error( 'wpcmcp_page_not_found', __( 'Only pages and Elementor templates can be edited here.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access this Elementor document.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( 'draft' !== (string) $post->post_status ) {
			return new WP_Error( 'wpcmcp_elementor_draft_only', __( 'Only drafts can be edited here. On a published page Elementor stages the change in an autosave, and the other Elementor tools then refuse the page.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		// The kit holds the global styles of the whole site.
		if ( (int) get_option( 'elementor_active_kit', 0 ) === $post_id || 'kit' === get_post_meta( $post_id, '_elementor_template_type', true ) ) {
			return new WP_Error( 'wpcmcp_elementor_kit_refused', __( 'The Elementor kit cannot be changed here.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return $input;
	}

	private static function post_id( $input ) {
		$id = is_array( $input ) && isset( $input['post_id'] ) ? $input['post_id'] : 0;
		return is_int( $id ) && $id > 0 ? $id : 0;
	}

	private static function type_allowed( $type ) {
		if ( ! is_string( $type ) ) {
			return false;
		}
		$type = strtolower( $type );
		if ( 0 === strpos( $type, 'e-' ) ) {
			return 1 !== preg_match( self::BLOCKED_ATOMIC, $type );
		}
		// A widget with a reviewed key list is writable only where that list is enforced. The native writes do not know it.
		return ! WPCMCP_Elementor_Policy::has_listed_keys( $type ) && WPCMCP_Elementor_Policy::widget_allowed( $type );
	}

	/** @return true|WP_Error */
	private static function check_values( $value, $key = '' ) {
		$name = strtolower( (string) $key );
		if ( '__dynamic__' === $name || ( ( 'attributes' === $name || false !== strpos( $name, 'custom_attributes' ) ) && ! empty( $value ) ) ) {
			return self::blocked( __( 'Dynamic tags and custom attributes cannot be set here.', 'wp-control-mcp' ) );
		}
		if ( '$$type' === $name && is_string( $value ) && in_array( strtolower( $value ), array( 'dynamic', 'attributes' ), true ) ) {
			return self::blocked( __( 'Dynamic tags and custom attributes cannot be set here.', 'wp-control-mcp' ) );
		}
		if ( is_string( $value ) ) {
			return self::safe_text( $value ) && self::safe_text( (string) $key ) ? true : self::blocked( __( 'Custom HTML, scripts and shortcodes cannot be written here. Text may hold simple inline markup only.', 'wp-control-mcp' ) );
		}
		foreach ( is_array( $value ) ? $value : array() as $child_key => $child ) {
			$problem = self::check_values( $child, $child_key );
			if ( is_wp_error( $problem ) ) {
				return $problem;
			}
		}
		return true;
	}

	private static function safe_text( $text ) {
		// A browser reads "<" as markup only before a letter, "/", "!" or "?".
		if ( preg_match_all( '#<(?=[a-z/!?])/?([a-z0-9-]*)#i', $text, $tags ) ) {
			foreach ( $tags[1] as $tag ) {
				if ( ! in_array( strtolower( $tag ), self::INLINE_TAGS, true ) ) {
					return false;
				}
			}
			// An event handler. A quoted "<" or ">" does not end a tag, so everything after the first tag is searched.
			if ( preg_match( '#<[a-z]#i', $text, $first, PREG_OFFSET_CAPTURE ) && 0 !== preg_match( '#[\s/"\']on[a-z]+\s*=#i', substr( $text, $first[0][1] ) ) ) {
				return false;
			}
		}
		// Browsers read entities and drop control characters before they look at a URL scheme.
		$decoded = preg_replace( '/[\x00-\x1F\x7F]+/', '', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( preg_match( '#(?:\A|(?:href|src|action)\s*=\s*["\']?)\s*(?:javascript:|vbscript:|data:[a-z]+/)#i', (string) $decoded ) ) {
			return false;
		}
		// Only registered shortcodes: "[1]" and other brackets are ordinary text.
		$shortcodes = isset( $GLOBALS['shortcode_tags'] ) && is_array( $GLOBALS['shortcode_tags'] ) ? array_keys( $GLOBALS['shortcode_tags'] ) : array();
		foreach ( $shortcodes as $shortcode ) {
			if ( preg_match( '#\[/?' . preg_quote( (string) $shortcode, '#' ) . '(?![\w-])#i', $text ) ) {
				return false;
			}
		}
		return true;
	}

	private static function invalid( $message ) {
		return new WP_Error( 'wpcmcp_elementor_input_invalid', $message, array( 'status' => 400 ) );
	}

	private static function blocked( $message ) {
		return new WP_Error( 'wpcmcp_elementor_input_blocked', $message, array( 'status' => 400 ) );
	}

	private static function failed( $message ) {
		return new WP_Error( 'wpcmcp_elementor_verify_failed', $message, array( 'status' => 500 ) );
	}

	private static function unavailable() {
		return new WP_Error( 'wpcmcp_elementor_unavailable', __( 'The Elementor document service is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
	}
}
