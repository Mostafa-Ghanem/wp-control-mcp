from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wp-control-mcp"
INCLUDES = PLUGIN / "includes"


def source(name: str) -> str:
    return (INCLUDES / name).read_text(encoding="utf-8")


class Phase7MediaTrashTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.abilities = source("class-wpcmcp-abilities.php")
        cls.media = source("class-wpcmcp-media-abilities.php")
        cls.lifecycle = source("class-wpcmcp-page-lifecycle-abilities.php")
        cls.checkpoint = source("class-wpcmcp-content-checkpoint.php")

    def test_ability_ids_are_listed_and_registered(self) -> None:
        for ability in (
            "media-list-missing-alt",
            "media-update-alt",
            "wordpress-trash-page",
            "wordpress-restore-page",
        ):
            with self.subTest(ability=ability):
                self.assertGreaterEqual(self.abilities.count(f"grenada-wp-control/{ability}"), 2)

    def test_missing_alt_query_only_lists_inherited_image_attachments(self) -> None:
        self.assertIn("'post_type'      => 'attachment'", self.media)
        self.assertIn("'post_status'    => 'inherit'", self.media)
        self.assertIn("'post_mime_type' => 'image'", self.media)
        self.assertIn("'compare' => 'NOT EXISTS'", self.media)
        self.assertIn("'value'   => ''", self.media)

    def test_missing_alt_query_has_bounded_pagination(self) -> None:
        self.assertIn("min( 100, max( 1, absint( $input['per_page'] ) ) )", self.media)
        self.assertIn("'posts_per_page' => $per_page + 1", self.media)
        self.assertIn("$has_more = count( $posts ) > $per_page", self.media)

    def test_media_update_requires_confirmation_version_and_object_permission(self) -> None:
        for required in (
            "true !== ( isset( $input['confirm'] )",
            "expected_modified_gmt",
            "current_user_can( 'edit_post', $attachment_id )",
            "wp_attachment_is_image( $attachment_id )",
        ):
            with self.subTest(required=required):
                self.assertIn(required, self.media)

    def test_media_update_checkpoints_before_mutation_and_audits_success(self) -> None:
        checkpoint = self.media.index("WPCMCP_Content_Checkpoint::create( 'media'")
        write = self.media.index("update_post_meta( $attachment_id, self::ALT_META_KEY")
        touch = self.media.index("wp_update_post(", write)
        audit = self.media.index("$before, $after, 'success', '', $checkpoint_id")
        self.assertLess(checkpoint, write)
        self.assertLess(write, touch)
        self.assertLess(touch, audit)

    def test_media_update_verifies_and_rolls_back_failed_changes(self) -> None:
        self.assertIn("$verified_alt !== $requested_alt", self.media)
        self.assertIn("WPCMCP_Content_Checkpoint::restore( $checkpoint_id, 'media'", self.media)
        self.assertIn("'rolled_back'", self.media)

    def test_page_writes_share_confirmation_version_and_trash_guard(self) -> None:
        for required in (
            "true !== ( isset( $input['confirm'] )",
            "expected_modified_gmt",
            "! defined( 'EMPTY_TRASH_DAYS' ) || 0 === (int) EMPTY_TRASH_DAYS",
        ):
            with self.subTest(required=required):
                self.assertIn(required, self.lifecycle)
        self.assertEqual(2, self.lifecycle.count("self::validate_write_request( $input"))

    def test_trash_checks_delete_capability_and_page_state(self) -> None:
        self.assertIn("current_user_can( 'delete_post', $page->ID )", self.lifecycle)
        self.assertIn("'trash' === $page->post_status", self.lifecycle)
        self.assertIn("wp_trash_post( $page->ID )", self.lifecycle)
        self.assertIn("'trash' !== $after_page->post_status", self.lifecycle)

    def test_restore_checks_trash_state_and_uses_core_restore_function(self) -> None:
        self.assertIn("'trash' !== $page->post_status", self.lifecycle)
        self.assertIn("wp_untrash_post( $page->ID )", self.lifecycle)
        self.assertIn("'trash' === $after_page->post_status", self.lifecycle)

    def test_page_lifecycle_writes_checkpoint_verify_and_audit(self) -> None:
        self.assertEqual(2, self.lifecycle.count("WPCMCP_Content_Checkpoint::create( 'page'"))
        self.assertIn("WPCMCP_Content_Checkpoint::restore( $checkpoint_id, 'page'", self.lifecycle)
        self.assertIn("'checkpoint_id'", self.lifecycle)
        self.assertIn("'success', '', $checkpoint_id", self.lifecycle)
        self.assertIn("'rolled_back'", self.lifecycle)

    def test_checkpoint_is_private_and_stores_recovery_state(self) -> None:
        self.assertIn("const POST_TYPE = 'wpcmcp_content_cp'", self.checkpoint)
        self.assertIn("'public'              => false", self.checkpoint)
        self.assertIn("'show_in_rest'        => false", self.checkpoint)
        self.assertIn("'alt_text'        => (string) get_post_meta", self.checkpoint)
        self.assertIn("'status'                    => (string) $page->post_status", self.checkpoint)

    def test_bootstrap_loads_and_registers_new_classes(self) -> None:
        plugin_file = (PLUGIN / "wp-control-mcp.php").read_text(encoding="utf-8")
        plugin_class = source("class-wpcmcp-plugin.php")
        self.assertIn("class-wpcmcp-content-checkpoint.php", plugin_file)
        self.assertIn("class-wpcmcp-media-abilities.php", plugin_file)
        self.assertIn("class-wpcmcp-page-lifecycle-abilities.php", plugin_file)
        self.assertIn("WPCMCP_Content_Checkpoint', 'register_post_type'", plugin_class)
        self.assertIn("array('WPCMCP_Media_Abilities','update_alt')", self.abilities)
        self.assertIn("array('WPCMCP_Page_Lifecycle_Abilities','restore_page')", self.abilities)

    def test_existing_static_verifier_covers_new_files_and_manifests(self) -> None:
        verifier = (ROOT / "tests" / "verify.sh").read_text(encoding="utf-8")
        legacy_verifier = (ROOT / "tests" / "verify.d" / "00-legacy.sh").read_text(encoding="utf-8")
        for file_name in (
            "class-wpcmcp-content-checkpoint.php",
            "class-wpcmcp-media-abilities.php",
            "class-wpcmcp-page-lifecycle-abilities.php",
        ):
            self.assertTrue((INCLUDES / file_name).is_file())
        self.assertIn('find "$PLUGIN" -type f -name \'*.php\' -print0', legacy_verifier)
        self.assertIn('tests/acceptance/*-test.php', verifier)
        self.assertTrue((ROOT / "tests" / "acceptance" / "F02-manifest-test.php").is_file())
        self.assertNotIn('test "$ability_count" = "43"', legacy_verifier)
        self.assertNotIn('grep -q "elementor/get-page-structure" "$PLUGIN/includes/class-wpcmcp-elementor-support.php"', legacy_verifier)
        self.assertNotIn('wp_get_ability', legacy_verifier)

    def test_readme_documents_core_behavior_and_scope(self) -> None:
        readme = (ROOT / "README.md").read_text(encoding="utf-8")
        for phrase in (
            "media-list-missing-alt",
            "media-update-alt",
            "wordpress-trash-page",
            "wordpress-restore-page",
            "EMPTY_TRASH_DAYS",
            "wp_untrash_post()",
        ):
            with self.subTest(phrase=phrase):
                self.assertIn(phrase, readme)


if __name__ == "__main__":
    unittest.main(verbosity=2)
