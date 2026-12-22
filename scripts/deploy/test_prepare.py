import tempfile
import unittest
from pathlib import Path
from prepare import MARKER, PLUGIN_DIR, PLUGIN_FILES, manual_targets, prepare, read_managed_config, render_config, select_targets


CONFIG = "<?php\n" + MARKER + "\ndefine('WP_CACHE', true);\ndefine('WP_DEBUG', false);\n"


class DeploymentTests(unittest.TestCase):
    def test_only_changed_components(self):
        for path, target in [
            ("public/reservas.html", "html"), ("js/apuntar-resultados-api.js", "js"),
            (PLUGIN_DIR + "/club-api.js", "plugin"), ("functions.php", "functions"),
            ("wp-config.php", "config"),
        ]:
            self.assertEqual([k for k, v in select_targets([path]).items() if v], [target])
        self.assertFalse(any(select_targets([PLUGIN_DIR + "/tests/global-contract.php", ".github/workflows/deploy-ftp.yml"]).values()))
        self.assertEqual([k for k, v in manual_targets("frontend").items() if v], ["html", "js"])
        self.assertEqual([k for k, v in manual_targets("config").items() if v], ["config"])

    def test_config_excludes_secrets_and_arbitrary_code(self):
        flags = read_managed_config(CONFIG)
        output = render_config(flags)
        self.assertIn("CLUB_PADEL_LOAD_MANAGED_CONFIG", output)
        self.assertIn("define('WP_CACHE', true)", output)
        for bad in ["define('DB_PASSWORD', 'fixture');", "define('CP_RESULTS_API_PASSWORD', 'fixture');",
                    "define('JWT_AUTH_SECRET_KEY', 'fixture');", "require 'fixture.php';",
                    "define('WP_DEBUG', true);", "define('WP_DEBUG_LOG', 'some/path');"]:
            with self.assertRaises(ValueError):
                read_managed_config(CONFIG + bad)
        with self.assertRaises(ValueError):
            read_managed_config(CONFIG.replace(MARKER, ""))

    def test_stage_has_only_runtime_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "wp-config.php").write_text(CONFIG)
            (root / "functions.php").write_text("<?php // fixture")
            (root / PLUGIN_DIR).mkdir(parents=True)
            for name in PLUGIN_FILES + ("README.md",):
                (root / PLUGIN_DIR / name).write_text("fixture")
            stage = root / "stage"
            prepare(root, stage, select_targets(["wp-config.php", "functions.php", PLUGIN_DIR + "/club-api.js"]))
            self.assertEqual({p.name for p in (stage/"plugin").iterdir()}, set(PLUGIN_FILES))
            self.assertEqual({p.name for p in (stage/"functions").iterdir()}, {"functions.php"})
            self.assertEqual({p.name for p in (stage/"config").iterdir()}, {"wp-config-managed.php"})
            self.assertFalse((stage/"config/wp-config.php").exists())


if __name__ == "__main__":
    unittest.main(verbosity=2)
