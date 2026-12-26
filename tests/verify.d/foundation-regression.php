<?php
/** Foundation behaviour that later tasks rely on and F01-foundation-test.php does not cover. Run by 10-foundation-regression.sh. */
require __DIR__ . '/../lib/harness.php';
load_foundation(); need( 'includes/class-wpcmcp-plugin.php' );
$R = 'WPCMCP_Module_Registry'; $G = 'WPCMCP_Guard';
$tmp = sys_get_temp_dir() . '/wpcmcp-probe-' . getmypid(); mkdir( $tmp );
function mod( $slug, $class, $mode, $boot = '' ) { global $tmp; mkdir( "$tmp/$slug" );
	file_put_contents( "$tmp/$slug/module.php", "<?php return array( 'slug' => '$slug', 'files' => array( 'c.php' ), 'abilities' => array( '$class', 'abilities' )" . ( $boot ? ", 'boot' => array( '$class', 'boot' )" : '' ) . " );" );
	file_put_contents( "$tmp/$slug/c.php", "<?php class $class { static function boot() { $boot } static function run( \$i ) { return array(); } static function abilities() { return array( array( 'name' => '$slug-one', 'label' => 'L', 'description' => 'D', 'mode' => '$mode', 'capability' => 'edit_pages', 'callback' => array( __CLASS__, 'run' ), 'input_schema' => array( 'type' => 'object' ), 'output_schema' => array( 'type' => 'object' ) ) ); } }" );
	return "$tmp/$slug"; }
$r = $R::load_module( mod( 'class-mod', 'Probe_A', 'read', 'return;' ) ); check( 'documented class-based module loads', true === $r, $r );
$r = $R::load_module( mod( 'meta-tools', 'Probe_B', 'meta' ) ); check( 'meta mode loads in meta-tools', true === $r, $r );
$r = $R::load_module( mod( 'not-meta', 'Probe_C', 'meta' ) ); check( 'meta mode refused elsewhere', is_wp_error( $r ) );
$R::register_abilities(); $R::register_abilities();
check( 'second register_abilities is harmless', array() === $GLOBALS['wps']['wrong'] && 2 === count( $R::definitions() ), $GLOBALS['wps']['wrong'] );
$m = wp_has_ability( WPT_PREFIX . 'meta-tools-one' ) ? wp_get_ability( WPT_PREFIX . 'meta-tools-one' )->get_meta() : array( 'show_in_rest' => null, 'mcp' => array( 'public' => null ) );
check( 'meta-tools hidden from REST and other servers', false === $m['show_in_rest'] && false === $m['mcp']['public'], $m );
file_put_contents( ( mkdir( "$tmp/parse-err" ) ? "$tmp/parse-err" : '' ) . '/module.php', '<?php return array( ;' );
check( 'parse error is contained', is_wp_error( $R::load_module( "$tmp/parse-err" ) ) );
$R::load_module( mod( 'boot-fails', 'Probe_D', 'read', "throw new RuntimeException( 'secret detail' );" ) ); $R::boot();
check( 'a module whose boot throws is dropped', isset( $R::errors()['boot-fails'] ) && ! isset( $R::definitions()[ WPT_PREFIX . 'boot-fails-one' ] ) && isset( $R::definitions()[ WPT_PREFIX . 'class-mod-one' ] ) );
if ( ! function_exists( 'get_bloginfo' ) ) { function get_bloginfo( $k ) { return '6.9'; } }
ob_start(); WPCMCP_Plugin::instance()->dependency_notices(); $html = ob_get_clean();
check( 'the admin notice names each skipped module and leaks no exception text', false !== strpos( $html, 'boot-fails' ) && false !== strpos( $html, 'parse-err' ) && false === strpos( $html, 'secret detail' ), $html );
$store = array( 'v' => 1 ); $applied = 0;
$w = static function ( $input ) { return WPCMCP_Guard::run_write( array( 'ability' => 'a', 'operation' => 'update', 'resource_type' => 't', 'resource_id' => '1', 'input' => $input, 'read' => static function () { return $GLOBALS['store']; }, 'apply' => static function () { $GLOBALS['applied']++; return true; }, 'verify' => static function () { return true; }, 'restore' => static function () { return true; } ) ); };
foreach ( array( 'true', 1, '1' ) as $d ) { $applied = 0; $w( array( 'dry_run' => $d, 'confirm' => true, 'expected_state_hash' => $G::state_hash( $store ) ) ); check( 'dry_run ' . var_export( $d, true ) . ' (valid REST boolean) never writes', 0 === $applied ); }
foreach ( array( false, 'false', 0, '0' ) as $d ) { $applied = 0; $w( array( 'dry_run' => $d, 'confirm' => true, 'expected_state_hash' => $G::state_hash( $store ) ) ); check( 'dry_run ' . var_export( $d, true ) . ' writes', 1 === $applied ); }
$r = $w( array( 'confirm' => true, 'expected_state_hash' => null ) ); check( 'null hash counts as missing', 'wpcmcp_state_hash_required' === code( $r ), $r );
$s = array( 'f' => 1.0, 'n' => array( 3 => 'x', 7 => null ), 'e' => array() ); $cp = WPCMCP_State_Checkpoint::create( 'demo', '1', 'a', $s );
check( 'float state round-trips', $s === WPCMCP_State_Checkpoint::load( $cp, 'demo', '1' ), WPCMCP_State_Checkpoint::load( $cp, 'demo', '1' ) );
check( 'state that cannot be restored exactly is refused', is_wp_error( WPCMCP_State_Checkpoint::create( 'demo', '1', 'a', array( 'o' => (object) array( 'a' => 1 ) ) ) ) );
try { $h = $G::state_hash( array( "\0k" => 1, 'z' => 2 ) ); } catch ( Throwable $e ) { $h = ''; } check( 'odd keys hash', 64 === strlen( $h ) );
check( 'invalid UTF-8 hashes by bytes', $G::state_hash( array( "\xff" ) ) !== $G::state_hash( array( "\xfe" ) ) );
check( 'hash 1 vs 1.0 vs "1" vs true differ', 4 === count( array_unique( array_map( array( $G, 'state_hash' ), array( array( 1 ), array( 1.0 ), array( '1' ), array( true ) ) ) ) ) );
foreach ( array_reverse( glob( "$tmp/*/*" ) ) as $f ) { unlink( $f ); } foreach ( glob( "$tmp/*" ) as $f ) { rmdir( $f ); } rmdir( $tmp );
finish();
