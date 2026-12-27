<?php
/** C04: wordpress-update-page Elementor content guard and lock_conflict checks on update_page/publish_page. */
require __DIR__ . '/../lib/harness.php';

if ( ! function_exists( 'wp_get_theme' ) ) {
	function wp_get_theme() {
		return new C04_Theme();
	}
	class C04_Theme {
		public function get_page_templates( $post = null, $type = 'page' ) {
			return array( 'landing.php' => 'Landing', 'full-width.php' => 'Full Width' );
		}
	}
}

need( 'includes/class-wpcmcp-audit.php' );
need( 'includes/class-wpcmcp-page-support.php' );
need( 'includes/class-wpcmcp-write-abilities.php' );

$snapshot = static function ( $page_id ) {
	$post = get_post( $page_id );
	return array(
		'post'    => $post ? get_object_vars( $post ) : null,
		'meta'    => isset( $GLOBALS['wps']['meta'][ $page_id ] ) ? $GLOBALS['wps']['meta'][ $page_id ] : array(),
		'next_id' => $GLOBALS['wps']['next_id'],
		'audits'  => count( audits() ),
	);
};

/* 1. Elementor page with content: 409 wpcmcp_use_elementor_tools, nothing written. */
wps_reset();
$orig_title   = 'صفحة "إليمينتور" الأولى \\';
$orig_content = '<p>محتوى "أصلي" \\ محفوظ</p>';
$el_json      = '[{"id":"el1","elType":"section","elements":[]}]';
wps_post( 201, array(
	'post_type'         => 'page',
	'post_status'       => 'draft',
	'post_title'        => $orig_title,
	'post_content'      => $orig_content,
	'post_modified_gmt' => '2026-01-01 00:00:00',
) );
update_post_meta( 201, '_elementor_data', wp_slash( $el_json ) );
update_post_meta( 201, '_wp_page_template', 'landing.php' );

$before = $snapshot( 201 );
$res    = WPCMCP_Write_Abilities::update_page( array(
	'page_id'  => 201,
	'title'    => 'عنوان "جديد" \\',
	'content'  => '<p>تعديل غير مسموح</p>',
	'template' => 'full-width.php',
) );
$after = $snapshot( 201 );
check( 'Elementor page with content returns wpcmcp_use_elementor_tools', 'wpcmcp_use_elementor_tools' === code( $res ), $res );
check( 'Elementor page with content returns HTTP 409', 409 === err( $res, 'status' ), $res );
check( 'Elementor page with content writes nothing (same post, meta, no wp_update_post)', $before === $after, array( 'before' => $before, 'after' => $after ) );

/* 2. Elementor page with content equal to the present text: also refused, nothing written. */
$before_same = $snapshot( 201 );
$res_same    = WPCMCP_Write_Abilities::update_page( array(
	'page_id' => 201,
	'content' => $orig_content,
) );
$after_same = $snapshot( 201 );
check( 'Elementor page with identical content returns wpcmcp_use_elementor_tools', 'wpcmcp_use_elementor_tools' === code( $res_same ), $res_same );
check( 'Elementor page with identical content returns HTTP 409', 409 === err( $res_same, 'status' ), $res_same );
check( 'Elementor page with identical content writes nothing', $before_same === $after_same, array( 'before' => $before_same, 'after' => $after_same ) );

/* 3. Elementor page with title and template only: works. */
$new_title = 'عنوان "محدث" لصفحة إليمينتور';
$res_meta  = WPCMCP_Write_Abilities::update_page( array(
	'page_id'  => 201,
	'title'    => $new_title,
	'template' => 'full-width.php',
) );
check( 'Elementor page with title and template only succeeds', is_array( $res_meta ) && isset( $res_meta['page'], $res_meta['audit_request_id'] ), $res_meta );
check( 'Elementor page title updated', $new_title === get_post( 201 )->post_title, get_post( 201 )->post_title );
check( 'Elementor page template updated', 'full-width.php' === get_post_meta( 201, '_wp_page_template', true ), get_post_meta( 201, '_wp_page_template', true ) );
check( 'Elementor page content and _elementor_data untouched', $orig_content === get_post( 201 )->post_content && $el_json === get_post_meta( 201, '_elementor_data', true ), array( get_post( 201 )->post_content, get_post_meta( 201, '_elementor_data', true ) ) );

/* 4. Normal page with content: works as before. */
wps_post( 202, array(
	'post_type'         => 'page',
	'post_status'       => 'draft',
	'post_title'        => 'صفحة عادية "قبل"',
	'post_content'      => '<p>نص قديم</p>',
	'post_modified_gmt' => '2026-01-01 00:00:00',
) );
$updated_content = '<p>محتوى "جديد" لصفحة عادية</p>';
$res_normal      = WPCMCP_Write_Abilities::update_page( array(
	'page_id' => 202,
	'content' => $updated_content,
) );
check( 'Normal page with content succeeds', is_array( $res_normal ) && isset( $res_normal['page'], $res_normal['audit_request_id'] ), $res_normal );
check( 'Normal page content updated', $updated_content === get_post( 202 )->post_content, get_post( 202 )->post_content );

/* 5. Fresh lock: 409 wpcmcp_content_locked for update_page and publish_page, nothing written. */
wps_post( 203, array(
	'post_type'         => 'page',
	'post_status'       => 'draft',
	'post_title'        => 'صفحة "مقفولة" \\',
	'post_content'      => '<p>نص "مقفل" \\</p>',
	'post_modified_gmt' => '2026-01-01 00:00:00',
) );
$fresh_lock = ( time() - 10 ) . ':42';
update_post_meta( 203, '_edit_lock', $fresh_lock );

$before_lock_update = $snapshot( 203 );
$res_lock_update    = WPCMCP_Write_Abilities::update_page( array(
	'page_id' => 203,
	'title'   => 'محاولة تعديل مقفولة',
) );
$after_lock_update = $snapshot( 203 );
check( 'Fresh lock on update_page returns wpcmcp_content_locked', 'wpcmcp_content_locked' === code( $res_lock_update ), $res_lock_update );
check( 'Fresh lock on update_page returns HTTP 409 with retry_after', 409 === err( $res_lock_update, 'status' ) && is_int( err( $res_lock_update, 'retry_after' ) ) && err( $res_lock_update, 'retry_after' ) > 0, $res_lock_update );
check( 'Fresh lock on update_page writes nothing', $before_lock_update === $after_lock_update, array( 'before' => $before_lock_update, 'after' => $after_lock_update ) );

wps_post( 204, array(
	'post_type'         => 'page',
	'post_status'       => 'draft',
	'post_title'        => 'صفحة "مقفولة" للنشر \\',
	'post_content'      => '<p>نص "مقفل" للنشر \\</p>',
	'post_modified_gmt' => '2026-01-01 00:00:00',
) );
update_post_meta( 204, '_edit_lock', $fresh_lock );

$before_lock_publish = $snapshot( 204 );
$res_lock_publish    = WPCMCP_Write_Abilities::publish_page( array(
	'page_id'               => 204,
	'confirm'               => true,
	'expected_modified_gmt' => '2026-01-01 00:00:00',
) );
$after_lock_publish = $snapshot( 204 );
check( 'Fresh lock on publish_page returns wpcmcp_content_locked', 'wpcmcp_content_locked' === code( $res_lock_publish ), $res_lock_publish );
check( 'Fresh lock on publish_page returns HTTP 409 with retry_after', 409 === err( $res_lock_publish, 'status' ) && is_int( err( $res_lock_publish, 'retry_after' ) ) && err( $res_lock_publish, 'retry_after' ) > 0, $res_lock_publish );
check( 'Fresh lock on publish_page writes nothing', $before_lock_publish === $after_lock_publish, array( 'before' => $before_lock_publish, 'after' => $after_lock_publish ) );

/* Expired lock does not block publish_page. */
wps_post( 205, array(
	'post_type'         => 'page',
	'post_status'       => 'draft',
	'post_title'        => 'صفحة بقفل منتهي',
	'post_content'      => '<p>نص جاهز للنشر</p>',
	'post_modified_gmt' => '2026-01-01 00:00:00',
) );
update_post_meta( 205, '_edit_lock', ( time() - 200 ) . ':42' );
$res_pub_ok = WPCMCP_Write_Abilities::publish_page( array(
	'page_id'               => 205,
	'confirm'               => true,
	'expected_modified_gmt' => '2026-01-01 00:00:00',
) );
check( 'Expired lock allows publish_page to succeed', is_array( $res_pub_ok ) && 'publish' === get_post( 205 )->post_status, $res_pub_ok );

finish();
