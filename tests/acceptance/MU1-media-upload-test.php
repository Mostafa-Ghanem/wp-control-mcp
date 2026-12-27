<?php
/**
 * MU1: media-upload. Images are built by hand (no GD here). The stub image editor copies its input, which is the worst
 * case: a real editor that keeps metadata (Imagick does). So the checks on metadata prove the module's own stripping.
 */
require __DIR__ . '/../lib/harness.php';

/* ---- Images. ---- */
function t_chunk( $type, $data ) { return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) ); }
function t_png( $w = 4, $h = 4, $extra = '', $tail = '' ) {
	return "\x89PNG\r\n\x1a\n" . t_chunk( 'IHDR', pack( 'NN', $w, $h ) . "\x08\x02\x00\x00\x00" ) . $extra . t_chunk( 'IDAT', gzcompress( 'x' ) ) . t_chunk( 'IEND', '' ) . $tail;
}
function t_segment( $marker, $data ) { return "\xff" . chr( $marker ) . pack( 'n', strlen( $data ) + 2 ) . $data; }
function t_jpeg( $w = 4, $h = 4, $tail = '', $extra = '' ) {
	return "\xff\xd8" . t_segment( 0xe0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0" ) . t_segment( 0xe1, "Exif\0\0GPS-SECRET-30.04" ) . t_segment( 0xfe, 'comment-SECRET' ) . $extra
		. t_segment( 0xc0, "\x08" . pack( 'nn', $h, $w ) . "\x01\x01\x11\x00" ) . t_segment( 0xda, "\x01\x01\x00\x00\x3f\x00" ) . "\x12\x34\xff\x00\x56\xff\xd0\x78\xff\xd9" . $tail;
}
function t_gif( $frames = 1, $w = 4, $h = 4, $fw = null, $fh = null ) {
	$frame = "\x2c" . pack( 'vvvv', 0, 0, null === $fw ? $w : $fw, null === $fh ? $h : $fh ) . "\x00\x02\x02\x4c\x01\x00";
	return 'GIF89a' . pack( 'vv', $w, $h ) . "\x80\x00\x00" . "\0\0\0\xff\xff\xff" . "\x21\xfe\x06SECRET\x00" . str_repeat( $frame, $frames ) . "\x3b" . 'appended-SECRET';
}
function t_riff( $chunks ) { return 'RIFF' . pack( 'V', 4 + strlen( $chunks ) ) . 'WEBP' . $chunks; }
function t_wchunk( $type, $data ) { return $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' ); }
function t_webp( $animated = false, $w = 4, $h = 4 ) {
	$vp8x = t_wchunk( 'VP8X', chr( 0x0c | ( $animated ? 0x02 : 0 ) ) . "\0\0\0" . substr( pack( 'V', $w - 1 ), 0, 3 ) . substr( pack( 'V', $h - 1 ), 0, 3 ) );
	$vp8l = t_wchunk( 'VP8L', "\x2f" . pack( 'V', ( $w - 1 ) | ( ( $h - 1 ) << 14 ) ) . "\0\0\0\0" );
	return t_riff( $vp8x . $vp8l . t_wchunk( 'EXIF', 'GPS-SECRET' ) . t_wchunk( 'XMP ', 'XMP-SECRET' ) );
}

/* ---- WordPress functions the stubs do not have. ---- */
$GLOBALS['t_dir'] = sys_get_temp_dir() . '/mu1-' . bin2hex( random_bytes( 6 ) );
mkdir( $GLOBALS['t_dir'] . '/tmp', 0700, true );
mkdir( $GLOBALS['t_dir'] . '/uploads', 0700, true );
function add_option( $k, $v, $d = '', $autoload = true ) { if ( array_key_exists( $k, $GLOBALS['wps']['options'] ) ) { return false; } $GLOBALS['wps']['options'][ $k ] = $v; return true; }
function wp_set_current_user( $id ) { $GLOBALS['wps']['user'] = (int) $id; $GLOBALS['t_switches'][] = (int) $id; return (object) array( 'ID' => (int) $id ); }
function sanitize_file_name( $n ) { $n = str_replace( array( '?', '[', ']', '/', '\\', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%', '+', chr( 0 ) ), '', $n ); $n = preg_replace( '/[\r\n\t -]+/', '-', $n ); return trim( $n, '.-_' ); }
function rest_url( $p = '' ) { return 'https://example.test/wp-json/' . ltrim( $p, '/' ); }
function register_rest_route( $ns, $route, $args ) { $GLOBALS['t_routes'][ $ns . $route ] = $args; return true; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['t_events'][] = array( $time, $hook ); return true; }
function wp_next_scheduled( $hook ) { return false; }
function wp_tempnam( $name = '' ) { $f = $GLOBALS['t_dir'] . '/tmp/' . bin2hex( random_bytes( 8 ) ) . '.tmp'; file_put_contents( $f, '' ); return $f; }
function WP_Filesystem() { $GLOBALS['wp_filesystem'] = new T_Filesystem(); return true; }
class T_Filesystem {
	public function put_contents( $f, $data ) { return false !== file_put_contents( $f, $data ); }
	public function get_contents( $f ) { return is_file( $f ) ? file_get_contents( $f ) : false; }
}
function wp_delete_file( $f ) { if ( is_file( $f ) ) { unlink( $f ); } return true; }
function wp_check_filetype_and_ext( $file, $name ) {
	$i = @getimagesize( $file ); $ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	$map = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp' );
	return $i && isset( $map[ $ext ] ) && $map[ $ext ] === $i['mime'] ? array( 'ext' => $ext, 'type' => $i['mime'], 'proper_filename' => false ) : array( 'ext' => false, 'type' => false, 'proper_filename' => false );
}
class T_Editor {
	private $file;
	public function __construct( $file ) { $this->file = $file; }
	public function maybe_exif_rotate() { $GLOBALS['t_rotated']++; return false; }
	public function set_quality( $q ) { return true; }
	public function save( $dest, $mime ) { if ( $GLOBALS['t_fail'] === 'save' ) { return new WP_Error( 'image_save_error', 'x' ); } copy( $this->file, $dest ); return array( 'path' => $dest, 'file' => basename( $dest ), 'mime-type' => $mime ); }
}
function wp_get_image_editor( $path, $args = array() ) { $GLOBALS['t_editor_calls']++; return 'editor' === $GLOBALS['t_fail'] ? new WP_Error( 'image_no_editor', 'x' ) : new T_Editor( $path ); }
function wp_handle_sideload( &$file, $overrides = false ) {
	$GLOBALS['t_sideload'] = array( $file, $overrides );
	if ( 'sideload' === $GLOBALS['t_fail'] ) { return array( 'error' => 'x' ); }
	$path = $GLOBALS['t_dir'] . '/uploads/' . $file['name'];
	for ( $i = 1; is_file( $path ); $i++ ) { $path = $GLOBALS['t_dir'] . '/uploads/' . $i . '-' . $file['name']; }
	rename( $file['tmp_name'], $path );
	return array( 'file' => $path, 'url' => 'https://example.test/uploads/' . basename( $path ), 'type' => $file['type'] );
}
function wp_insert_attachment( $args, $file = false, $parent = 0, $wp_error = false ) {
	if ( 'insert' === $GLOBALS['t_fail'] ) { return new WP_Error( 'db_insert_error', 'x' ); }
	$id = wp_insert_post( array( 'post_type' => 'attachment' ) + $args ); update_post_meta( $id, '_wp_attached_file', wp_slash( $file ) ); return $id;
}
function wp_generate_attachment_metadata( $id, $file ) {
	if ( 'metadata' === $GLOBALS['t_fail'] ) { return array(); }
	if ( 'metadata-throws' === $GLOBALS['t_fail'] ) { throw new RuntimeException( 'x' ); }
	$i = getimagesize( $file ); return array( 'width' => $i[0], 'height' => $i[1], 'file' => basename( $file ) );
}
function wp_update_attachment_metadata( $id, $meta ) { update_post_meta( $id, '_wp_attachment_metadata', $meta ); return true; }
function wp_get_attachment_metadata( $id ) { return get_post_meta( $id, '_wp_attachment_metadata', true ); }
function wp_get_attachment_url( $id ) { return 'https://example.test/uploads/' . basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ); }
function wp_delete_attachment( $id, $force = false ) { $f = (string) get_post_meta( $id, '_wp_attached_file', true ); wp_delete_file( $f ); unset( $GLOBALS['wps']['posts'][ $id ], $GLOBALS['wps']['meta'][ $id ] ); return true; }

class T_Request {
	public $headers; public $body; public $reads = 0;
	public function __construct( $headers, $body ) { $this->headers = array_change_key_case( $headers ); $this->body = $body; }
	public function get_header( $k ) { $k = strtolower( $k ); return isset( $this->headers[ $k ] ) ? $this->headers[ $k ] : null; }
	public function get_body() { $this->reads++; return $this->body; }
}

/* ---- Load: guardrails first, so that its wrapper is in place when media-upload registers. ---- */
load_foundation();
need( 'modules/media-upload/module.php' );
foreach ( array( 'guardrails', 'media-upload' ) as $slug ) {
	need( "modules/$slug/module.php" );
	$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
	check( "module $slug loads", true === $r, $r );
}
WPCMCP_Module_Registry::boot();
WPCMCP_Module_Registry::register_abilities();
do_action( 'rest_api_init' );
$M = 'WPCMCP_Media_Upload';

function t_reset() {
	wps_reset();
	register_post_type( 'attachment', array( 'public' => true ) );
	$GLOBALS['t_fail'] = ''; $GLOBALS['t_editor_calls'] = 0; $GLOBALS['t_rotated'] = 0; $GLOBALS['t_switches'] = array(); $GLOBALS['t_events'] = array();
	WPCMCP_Media_Upload::$delete_ticket = 'delete_option';
	foreach ( glob( $GLOBALS['t_dir'] . '/*/*' ) as $f ) { unlink( $f ); }
}
function t_files() { return glob( $GLOBALS['t_dir'] . '/*/*' ); }
function t_stored() { $f = glob( $GLOBALS['t_dir'] . '/uploads/*' ); return $f ? file_get_contents( $f[0] ) : ''; }
function t_attachments() { $o = array(); foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( 'attachment' === $p->post_type ) { $o[] = $p; } } return $o; }
function t_input( $data, $name = 'photo.jpg', $more = array() ) {
	return $more + array( 'filename' => $name, 'sha256' => hash( 'sha256', $data ), 'bytes' => strlen( $data ), 'alt_text' => 'صورة "q" \\ x', 'title' => 'عنوان "q" \\ y' );
}
/** Dry run, then confirm. */
function t_call( $input ) {
	$dry = call( 'media-upload', array( 'dry_run' => true ) + $input );
	if ( is_wp_error( $dry ) ) { return $dry; }
	return call( 'media-upload', array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) + $input );
}
function t_direct( $data, $name = 'photo.jpg', $more = array() ) { return t_call( t_input( $data, $name, $more + array( 'data_base64' => base64_encode( $data ) ) ) ); }
function t_ticket( $data, $name = 'photo.jpg', $more = array() ) { $r = t_call( t_input( $data, $name, $more ) ); return is_wp_error( $r ) || ! isset( $r['ticket'] ) ? $r : $r['ticket']; }
/** An anonymous POST to the route. */
function t_post( $token, $body, $length = null ) {
	$headers = array( 'content-length' => (string) ( null === $length ? strlen( $body ) : $length ) );
	if ( null !== $token ) { $headers['x-wpcmcp-upload'] = $token; }
	$user = $GLOBALS['wps']['user']; $GLOBALS['wps']['user'] = 0;
	$GLOBALS['t_request'] = new T_Request( $headers, $body );
	$r = WPCMCP_Media_Upload::rest_upload( $GLOBALS['t_request'] );
	$GLOBALS['t_after_user'] = $GLOBALS['wps']['user']; $GLOBALS['wps']['user'] = $user;
	return $r;
}
function t_clean( $label, $r, $want = null ) {
	check( "$label is refused", is_wp_error( $r ) && ( null === $want || $want === code( $r ) || $want === err( $r, 'cause' ) ), $r );
	check( "$label leaves no file and no attachment", array() === t_files() && array() === t_attachments(), array( t_files(), count( t_attachments() ) ) );
}

/* ---- Definition and route. ---- */
t_reset();
$defs = WPCMCP_Module_Registry::definitions();
$def  = isset( $defs[ WPT_PREFIX . 'media-upload' ] ) ? $defs[ WPT_PREFIX . 'media-upload' ] : array();
check( 'write mode with upload_files', isset( $def['mode'] ) && 'write' === $def['mode'] && 'upload_files' === $def['capability'], $def );
check( 'manifest matches', array( 'media-upload' ) === preg_split( '/\s+/', trim( file_get_contents( dirname( __DIR__ ) . '/manifest/media-upload.txt' ) ) ) );
foreach ( array( 'confirm', 'dry_run', 'expected_state_hash' ) as $k ) { check( "schema has $k", isset( $def['input_schema']['properties'][ $k ] ) ); }
$route = isset( $GLOBALS['t_routes']['wp-control-mcp/v1/media-upload'] ) ? $GLOBALS['t_routes']['wp-control-mcp/v1/media-upload'] : array();
check( 'route is registered for POST', isset( $route['methods'] ) && 'POST' === $route['methods'], $route );
$targets = apply_filters( 'wpcmcp_guardrail_targets', array() );
check( 'guardrail target of type attachment', isset( $targets[ WPT_PREFIX . 'media-upload' ] ) && array( 'types' => array( 'attachment' ) ) === call_user_func( $targets[ WPT_PREFIX . 'media-upload' ], array() ) );

/* ---- Base64, stored at once. ---- */
t_reset();
$jpeg = t_jpeg( 4, 4, '<?php system($_GET["c"]); ?>' );
$r = t_direct( $jpeg );
check( 'base64 upload is stored', ! is_wp_error( $r ) && true === $r['applied'] && isset( $r['attachment']['id'] ) && 'image/jpeg' === $r['attachment']['mime_type'], $r );
check( 'one attachment and only its file is left', 1 === count( t_attachments() ) && 1 === count( t_files() ), t_files() );
check( 'PHP code after the JPEG is gone', '' !== t_stored() && false === strpos( t_stored(), '<?php' ), t_stored() );
check( 'EXIF GPS and comments are gone', false === strpos( t_stored(), 'SECRET' ) );
check( 'the image is still a JPEG with the same size', 4 === getimagesizefromstring( t_stored() )[0] && "\xff\xd9" === substr( t_stored(), -2 ) );
check( 'orientation is applied before metadata goes', 1 === $GLOBALS['t_rotated'] );
$p = t_attachments() ? t_attachments()[0] : null;
check( 'title and alt keep Arabic, quotes and backslashes', $p && 'عنوان "q" \\ y' === $p->post_title && 'صورة "q" \\ x' === get_post_meta( $p->ID, '_wp_attachment_image_alt', true ), $p );
check( 'source hash is stored', $p && hash( 'sha256', $jpeg ) === get_post_meta( $p->ID, '_wpcmcp_source_sha256', true ) );
check( 'sideload does not ask for a form', isset( $GLOBALS['t_sideload'][1]['test_form'] ) && false === $GLOBALS['t_sideload'][1]['test_form'] );
$statuses = array(); foreach ( audits() as $a ) { $statuses[] = $a['status']; }
check( 'audit at start and at end', in_array( 'started', $statuses, true ) && in_array( 'success', $statuses, true ), $statuses );

/* ---- Same image twice. ---- */
$r2 = t_direct( $jpeg, 'other-name.jpg' );
check( 'the same image returns the first attachment', ! is_wp_error( $r2 ) && $r2['attachment']['id'] === $r['attachment']['id'] && true === $r2['attachment']['reused'] && 1 === count( t_attachments() ) && 1 === count( t_files() ), $r2 );
$r3 = t_call( t_input( $jpeg ) );
check( 'no ticket for an image that is already there', ! is_wp_error( $r3 ) && ! isset( $r3['ticket'] ) && $r3['attachment']['id'] === $r['attachment']['id'], $r3 );
$GLOBALS['wps']['denied'] = array( 'edit_post:' . $r['attachment']['id'] );
$r4 = t_direct( $jpeg );
check( 'an attachment the user cannot edit is not returned', ! is_wp_error( $r4 ) && $r4['attachment']['id'] !== $r['attachment']['id'], $r4 );

/* ---- Guarded write. ---- */
t_reset();
$png = t_png();
$in  = t_input( $png, 'a.png', array( 'data_base64' => base64_encode( $png ) ) );
check( 'confirm is required', 'wpcmcp_confirmation_required' === code( call( 'media-upload', $in ) ) );
check( 'state hash is required', 'wpcmcp_state_hash_required' === code( call( 'media-upload', array( 'confirm' => true ) + $in ) ) );
$d = call( 'media-upload', array( 'dry_run' => true, 'confirm' => true ) + $in );
check( 'dry run writes nothing', ! is_wp_error( $d ) && false === $d['applied'] && array() === t_files() && array() === t_attachments(), $d );
check( 'base64 over 256 KB is refused', is_wp_error( t_direct( t_png( 4, 4, '', str_repeat( 'a', 262144 ) ), 'a.png' ) ) && array() === t_attachments() );
check( 'invalid base64 is refused', is_wp_error( t_call( t_input( $png, 'a.png', array( 'data_base64' => '!!!!' ) ) ) ) && array() === t_attachments() );
$GLOBALS['wps']['denied'] = array( 'upload_files' );
check( 'upload_files is needed', is_wp_error( t_direct( $png, 'a.png' ) ) && array() === t_attachments() );

/* ---- Names and types. ---- */
foreach ( array( 'shell.php.jpg' => array( $jpeg, 'jpg' ), '../../x.png' => array( $png, 'png' ), 'named.jpg' => array( $png, 'png' ), 'صورة رائعة.PNG' => array( $png, 'png' ), '.htaccess' => array( $png, 'png' ), 'a.phtml' => array( $jpeg, 'jpg' ) ) as $name => $case ) {
	t_reset();
	$r = t_direct( $case[0], $name );
	$stored = is_wp_error( $r ) ? '' : basename( $r['attachment']['url'] );
	check( "$name is stored with a safe name and the real extension", 1 === preg_match( '/\A[^.\/\\\\]+\.' . $case[1] . '\z/u', $stored ), is_wp_error( $r ) ? $r : $stored );
}
foreach ( array( 'SVG named .png' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'PDF' => '%PDF-1.4 x', 'ZIP' => "PK\x03\x04xxxx", 'PHP' => '<?php echo 1;', 'BMP' => "BM" . pack( 'VvvVVVVvv', 70, 0, 0, 54, 40, 2, 2, 1, 24 ) . str_repeat( "\0", 30 ) ) as $label => $data ) {
	t_reset();
	t_clean( $label, t_direct( $data, 'x.png' ), 'wpcmcp_upload_type' );
}

/* ---- Hash, size, pixels, animation. ---- */
t_reset();
t_clean( 'wrong hash', t_direct( $png, 'a.png', array( 'sha256' => str_repeat( '0', 64 ) ) ), 'wpcmcp_upload_mismatch' );
t_reset();
t_clean( 'wrong size', t_direct( $png, 'a.png', array( 'bytes' => strlen( $png ) + 1 ) ), 'wpcmcp_upload_mismatch' );
t_reset();
t_clean( '10 MB + 1 byte by ability input', call( 'media-upload', array( 'dry_run' => true ) + t_input( $png, 'a.png', array( 'bytes' => 10485761 ) ) ) );
$big = t_png( 7100, 7100, '', str_repeat( 'a', 1048576 ) );
t_reset();
$t = t_ticket( $big, 'big.png' );
t_clean( '50 megapixel image of 1 MB', t_post( $t['token'], $big ), 'wpcmcp_upload_pixels' );
check( 'refused before decoding', 0 === $GLOBALS['t_editor_calls'] );
foreach ( array(
	'GIF frame larger than its screen' => array( t_gif( 1, 1, 1, 9000, 9000 ), 'wpcmcp_upload_pixels' ),
	'animated GIF'                     => array( t_gif( 2 ), 'wpcmcp_upload_animated' ),
	'animated PNG'                     => array( t_png( 4, 4, t_chunk( 'acTL', pack( 'NN', 2, 0 ) ) ), 'wpcmcp_upload_animated' ),
	'animated WebP'                    => array( t_webp( true ), 'wpcmcp_upload_animated' ),
) as $label => $case ) {
	t_reset();
	t_clean( $label, t_direct( $case[0], 'x.gif' ), $case[1] );
	check( "$label: refused before decoding", 0 === $GLOBALS['t_editor_calls'] );
}
foreach ( array(
	'GIF'  => t_gif(),
	'PNG'  => t_png( 4, 4, t_chunk( 'eXIf', 'GPS-SECRET' ) . t_chunk( 'tEXt', "c\0SECRET" ), 'appended-SECRET' ),
	'WebP' => t_webp() . 'appended-SECRET',
) as $label => $data ) {
	t_reset();
	$r = t_direct( $data, 'x.' . strtolower( $label ) );
	check( "$label is stored without metadata or appended data", ! is_wp_error( $r ) && '' !== t_stored() && false === strpos( t_stored(), 'SECRET' ) && getimagesizefromstring( t_stored() ), is_wp_error( $r ) ? $r : t_stored() );
}

/* getimagesize() reads the two bytes after a stray restart marker as a length and skips them. A decoder does not, so it would
   see the 9000 x 9000 frame here while getimagesize() sees the 4 x 4 one that is hidden in a comment. */
$frame = static function ( $w, $h ) { return t_segment( 0xc0, "\x08" . pack( 'nn', $h, $w ) . "\x01\x01\x11\x00" ); };
$real  = $frame( 9000, 9000 );
$trick = "\xff\xd8\xff\xd0" . $real . t_segment( 0xfe, str_repeat( 'a', 0xffc0 - strlen( $real ) - 4 ) . $frame( 4, 4 ) ) . t_segment( 0xda, "\x01\x01\x00\x00\x3f\x00" ) . "\x12\xff\xd9";
check( 'the trick works on getimagesize()', array( 4, 4 ) === array_slice( (array) @getimagesizefromstring( $trick ), 0, 2 ) );
t_reset();
t_clean( 'a JPEG that hides its real size', t_direct( $trick ) );
check( 'a JPEG that hides its real size: refused before decoding', 0 === $GLOBALS['t_editor_calls'] );
$parsed = WPCMCP_Media_Image::parse( t_jpeg( 9000, 9000 ), 'image/jpeg' );
check( 'the frame of a JPEG is measured', 81000000 === $parsed['pixels'], $parsed['pixels'] );
check( 'a JPEG with two frames is refused', null === WPCMCP_Media_Image::parse( t_jpeg( 4, 4, '', $real ), 'image/jpeg' ) );

/* A query cached before the wait for the lock would hide the attachment that another request just made. */
t_reset();
t_direct( $png, 'a.png', array( 'dry_run' => true ) );
check( 'the search for the same file does not use the query cache', isset( $GLOBALS['wps']['last_query']['cache_results'] ) && false === $GLOBALS['wps']['last_query']['cache_results'], $GLOBALS['wps']['last_query'] );

/* File systems allow 255 bytes, and WordPress adds a suffix such as -scaled or -2048x2048. */
foreach ( array( '漢', '😀' ) as $letter ) {
	t_reset();
	$r = t_direct( $png, str_repeat( $letter, 60 ) . '.png' );
	check( "a long name of $letter leaves room for the size suffix", ! is_wp_error( $r ) && strlen( basename( $r['attachment']['url'] ) ) <= 220, is_wp_error( $r ) ? $r : strlen( basename( $r['attachment']['url'] ) ) );
}

/* ---- No editor, and failures after files exist. ---- */
foreach ( array( 'editor' => 'wpcmcp_upload_no_editor', 'save' => null, 'sideload' => null, 'insert' => null, 'metadata' => null, 'metadata-throws' => null ) as $fail => $want ) {
	t_reset();
	$GLOBALS['t_fail'] = $fail;
	t_clean( "failure at $fail", t_direct( $jpeg ), $want );
	check( "failure at $fail is audited", 'success' !== last_audit( 'status' ) && 'started' !== last_audit( 'status' ), last_audit( 'status' ) );
}

/* ---- Tickets. ---- */
t_reset();
$t = t_ticket( $jpeg );
check( 'a confirmed call without data returns a ticket', is_array( $t ) && isset( $t['token'], $t['upload_url'], $t['header'], $t['expires_at'] ) && 'X-WPCMCP-Upload' === $t['header'] && 'https://example.test/wp-json/wp-control-mcp/v1/media-upload' === $t['upload_url'], $t );
check( 'the token is long and not in the URL', 64 === strlen( $t['token'] ) && false === strpos( $t['upload_url'], $t['token'] ) );
check( 'expires in 10 minutes', abs( strtotime( $t['expires_at'] ) - time() - 600 ) < 5, $t['expires_at'] );
check( 'only the hash of the token is stored', false === strpos( serialize( $GLOBALS['wps']['options'] ), $t['token'] ) && isset( $GLOBALS['wps']['options'][ 'wpcmcp_mu_ticket_' . hash( 'sha256', $t['token'] ) ] ) );
check( 'no attachment yet', array() === t_attachments() );
$r = t_post( $t['token'], $jpeg );
check( 'the ticket uploads the file', ! is_wp_error( $r ) && isset( $r['attachment']['id'] ) && 1 === count( t_attachments() ), $r );
check( 'the ticket user is set only during the request', 0 === $GLOBALS['t_after_user'] && in_array( 7, $GLOBALS['t_switches'], true ), $GLOBALS['t_switches'] );
check( 'the attachment belongs to the ticket user', t_attachments() && 7 === (int) t_attachments()[0]->post_author );
$again = t_post( $t['token'], $jpeg );
check( 'a ticket works once', 'wpcmcp_upload_unauthorized' === code( $again ) && 401 === err( $again, 'status' ), $again );
check( 'the body of a refused request is not read', 0 === $GLOBALS['t_request']->reads );
check( 'the token is in no audit entry', false === strpos( json_encode( audits() ), $t['token'] ) && false === strpos( serialize( $GLOBALS['wps']['posts'] ), $t['token'] ) );

/* At the same time: another request deletes the ticket between our read and our delete. */
t_reset();
$t = t_ticket( $jpeg );
$M::$delete_ticket = static function ( $name ) { delete_option( $name ); return false; };
$r = t_post( $t['token'], $jpeg );
t_clean( 'the loser of two requests', $r, 'wpcmcp_upload_unauthorized' );

t_reset();
$t = t_ticket( $jpeg );
$key = 'wpcmcp_mu_ticket_' . hash( 'sha256', $t['token'] );
$GLOBALS['wps']['options'][ $key ]['expires_at'] = time() - 1;
$expired = t_post( $t['token'], $jpeg );
t_clean( 'an expired ticket', $expired, 'wpcmcp_upload_unauthorized' );
$none  = t_post( null, $jpeg );
$wrong = t_post( str_repeat( 'a', 64 ), $jpeg );
$junk  = t_post( "x' OR 1=1", $jpeg );
foreach ( array( 'no ticket' => $none, 'wrong ticket' => $wrong, 'malformed ticket' => $junk ) as $label => $x ) {
	check( "$label gets the same 401 as an expired one", code( $x ) === code( $expired ) && $x->get_error_message() === $expired->get_error_message() && $x->get_error_data() === $expired->get_error_data(), $x );
}

t_reset();
$t = t_ticket( $jpeg );
$GLOBALS['wps']['denied'] = array( 'upload_files' );
t_clean( 'the user lost upload_files', t_post( $t['token'], $jpeg ) );
check( 'the user is put back after a refusal', 0 === $GLOBALS['t_after_user'] );

foreach ( array( 'wrong Content-Length' => array( $jpeg, strlen( $jpeg ) + 1 ), 'missing Content-Length' => array( $jpeg, '' ), 'body longer than declared' => array( $jpeg . 'x', strlen( $jpeg ) ), 'body of 10 MB + 1' => array( str_repeat( 'a', 10485761 ), 10485761 ), 'other body of the same size' => array( str_repeat( 'a', strlen( $jpeg ) ), strlen( $jpeg ) ) ) as $label => $case ) {
	t_reset();
	$t = t_ticket( $jpeg );
	t_clean( $label, t_post( $t['token'], $case[0], $case[1] ) );
}
/* The size limit does not depend on the ticket or the schema. */
t_reset();
$huge = t_png( 4, 4, '', str_repeat( 'a', 10485761 ) );
$t = t_ticket( $png, 'a.png' );
$key = 'wpcmcp_mu_ticket_' . hash( 'sha256', $t['token'] );
$GLOBALS['wps']['options'][ $key ]['bytes'] = strlen( $huge );
$GLOBALS['wps']['options'][ $key ]['sha256'] = hash( 'sha256', $huge );
t_clean( 'a file over 10 MB', t_post( $t['token'], $huge ), 'wpcmcp_upload_too_large' );

/* Five open tickets per user. */
t_reset();
for ( $i = 0; $i < 5; $i++ ) { $t = t_ticket( t_png( 4 + $i ), 'a.png' ); check( "ticket $i issued", is_array( $t ) && isset( $t['token'] ), $t ); }
$sixth = t_ticket( t_png( 20 ), 'a.png' );
check( 'a sixth open ticket is refused', is_wp_error( $sixth ) && 'wpcmcp_upload_ticket_limit' === code( $sixth ), $sixth );
t_post( $t['token'], t_png( 8 ) );
$next = t_ticket( t_png( 20 ), 'a.png' );
check( 'a used ticket frees a place', is_array( $next ) && isset( $next['token'] ), $next );
$GLOBALS['wps']['user'] = 8;
$other = t_ticket( t_png( 21 ), 'a.png' );
check( 'the limit is per user', is_array( $other ) && isset( $other['token'] ), $other );

/* Cleanup. */
check( 'a cleanup event is scheduled', $GLOBALS['t_events'] && 'wpcmcp_media_upload_cleanup' === $GLOBALS['t_events'][0][1], $GLOBALS['t_events'] );
foreach ( $GLOBALS['wps']['options'] as $k => $v ) { if ( 0 === strpos( $k, 'wpcmcp_mu_ticket_' ) ) { $GLOBALS['wps']['options'][ $k ]['expires_at'] = time() - 1; } }
$index = $GLOBALS['wps']['options']['wpcmcp_mu_tickets'];
foreach ( $index as $h => $row ) { $index[ $h ]['expires_at'] = time() - 1; }
$GLOBALS['wps']['options']['wpcmcp_mu_tickets'] = $index;
do_action( 'wpcmcp_media_upload_cleanup' );
check( 'expired tickets are removed', array() === preg_grep( '/\Awpcmcp_mu_ticket_/', array_keys( $GLOBALS['wps']['options'] ) ) && array() === get_option( 'wpcmcp_mu_tickets', array() ), array_keys( $GLOBALS['wps']['options'] ) );
check( 'every option of the module starts with wpcmcp_', array() === preg_grep( '/\Awpcmcp_/', array_keys( $GLOBALS['wps']['options'] ), PREG_GREP_INVERT ) );

/* ---- A guardrail on attachment refuses both ways. ---- */
foreach ( array( 'post_type rule' => array( 'post_type', 'attachment' ), 'ability rule' => array( 'ability', WPT_PREFIX . 'media-upload' ) ) as $label => $rule ) {
	t_reset();
	$t = t_ticket( $jpeg );
	update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'rules' => array( array( 'id' => 'r1', 'type' => $rule[0], 'value' => $rule[1], 'note' => 'no uploads' ) ), 'managed_code' => 'allow' ) );
	t_clean( "$label: base64", t_direct( $jpeg ), 'wpcmcp_guardrail_blocked' );
	t_clean( "$label: new ticket", t_ticket( $jpeg ), 'wpcmcp_guardrail_blocked' );
	t_clean( "$label: a ticket issued before the rule", t_post( $t['token'], $jpeg ), 'wpcmcp_guardrail_blocked' );
}

foreach ( glob( $GLOBALS['t_dir'] . '/*/*' ) as $f ) { unlink( $f ); }
rmdir( $GLOBALS['t_dir'] . '/tmp' ); rmdir( $GLOBALS['t_dir'] . '/uploads' ); rmdir( $GLOBALS['t_dir'] );
finish();
