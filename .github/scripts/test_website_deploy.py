"""Run the real deploy script with local fixture Git history and inert runtime tools."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / "scripts" / "deploy.sh"
TAG = "1.4.5"


class WebsiteDeployTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        root = Path(self.temp.name)
        self.remote = root / "remote"
        self.remote.mkdir()
        self.git(self.remote, "init", "-b", "main")
        self.git(self.remote, "config", "user.email", "test@example.com")
        self.git(self.remote, "config", "user.name", "Fixture")
        (self.remote / "scripts").mkdir()
        shutil.copyfile(SCRIPT, self.remote / "scripts" / "deploy.sh")
        (self.remote / "composer.lock").write_text("{}")
        (self.remote / "package-lock.json").write_text("{}")
        (self.remote / "README").write_text("first")
        self.git(self.remote, "add", ".")
        self.git(self.remote, "commit", "-m", "baseline")
        self.old = self.git(self.remote, "rev-parse", "HEAD")
        (self.remote / "README").write_text("second")
        self.git(self.remote, "add", "README")
        self.git(self.remote, "commit", "-m", "release")
        self.new = self.git(self.remote, "rev-parse", "HEAD")
        self.git(self.remote, "tag", TAG)
        self.site = root / "site"
        self.git(root, "clone", str(self.remote), str(self.site))
        self.git(self.site, "checkout", "--detach", self.old)
        for path in ["public", "storage/app", "bootstrap/cache"]:
            (self.site / path).mkdir(parents=True)
        self.release_file = self.site / "storage/app/last_release"
        self.release_file.write_text(f"TYPE=tag\nREF=1.4.4\nCOMMIT={self.old}\n")
        self.config = self.site / "storage/app/deploy-gitconfig"
        subprocess.run(["git", "config", "--file", str(self.config),
                        f"url.{self.remote.as_uri()}.insteadOf",
                        "https://github.com/STEMMechanics/website.git"], check=True)
        self.bin = root / "bin"
        self.bin.mkdir()
        # The login bash used by deploy.sh receives the same fake tools.
        self.bash_env = root / "bashenv"
        self.bash_env.write_text(f'export PATH="{self.bin}:$PATH"\n')
        self.calls = root / "calls"
        for tool in ["php", "composer", "node", "npm", "pdftotext"]:
            path = self.bin / tool
            path.write_text("""#!/bin/bash
printf '%s %s\\n' "$(basename "$0")" "$*" >> "$CALL_LOG"
case "$*" in
  'artisan website:updates-enabled') exit "${DISABLED:-0}" ;;
  'artisan database:backup') exit "${FAIL_BACKUP:-0}" ;;
  'artisan migrate --force') exit "${FAIL_MIGRATE:-0}" ;;
esac
exit 0
""")
            path.chmod(0o755)
        self.env = {**os.environ,
                    "PATH": str(self.bin) + os.pathsep + os.environ["PATH"],
                    "BASH_ENV": str(self.bash_env),
                    "CALL_LOG": str(self.calls),
                    "GIT_CONFIG_GLOBAL": str(self.config),
                    "GIT_CONFIG_NOSYSTEM": "1",
                    "GIT_ALLOW_PROTOCOL": "file",
                    "GIT_TERMINAL_PROMPT": "0",
                    "PUSHOVER_TOKEN": "", "PUSHOVER_USER": ""}

    @staticmethod
    def git(path, *args):
        return subprocess.run(["git", "-C", str(path), *args], check=True,
                              capture_output=True, text=True).stdout.strip()

    def run_deploy(self, commit=None, **extra):
        return subprocess.run(["bash", str(self.site / "scripts/deploy.sh"),
                               "--auto-release", TAG, commit or self.new],
                              env={**self.env, **extra}, capture_output=True,
                              text=True, timeout=45)

    def log(self):
        return self.calls.read_text() if self.calls.exists() else ""

    def assert_not_deployed(self):
        self.assertEqual(self.git(self.site, "rev-parse", "HEAD"), self.old)
        self.assertNotIn("website:release-notify", self.log())

    def test_verified_backup_precedes_checkout_and_notification_follows_success(self):
        result = self.run_deploy()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        log = self.log()
        self.assertEqual(self.git(self.site, "rev-parse", "HEAD"), self.new)
        self.assertLess(log.index("artisan database:backup"), log.index("composer install"))
        self.assertLess(log.index("artisan migrate --force"), log.index("artisan up"))
        self.assertLess(log.index("artisan up"), log.index("artisan website:release-notify"))
        self.assertIn(f"website:release-notify 1.4.4 {TAG} {self.new}", log)
        self.assertIn(f"COMMIT={self.new}", self.release_file.read_text())
        repeat = self.run_deploy()
        self.assertEqual(repeat.returncode, 0, repeat.stdout + repeat.stderr)
        self.assertEqual(self.log().count("website:release-notify"), 1)
        self.assertEqual(self.log().count("database:backup"), 1)

    def test_disabled_under_lock_never_fetches_or_backs_up(self):
        result = self.run_deploy(DISABLED="1")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assert_not_deployed()
        self.assertNotIn("database:backup", self.log())

    def test_wrong_tag_commit_aborts_before_backup(self):
        result = self.run_deploy(commit="a" * 40)
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("no longer matches", result.stdout)
        self.assert_not_deployed()
        self.assertNotIn("database:backup", self.log())

    def test_backup_failure_restores_original_site_without_checkout(self):
        result = self.run_deploy(FAIL_BACKUP="1")
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assert_not_deployed()
        self.assertIn("artisan database:backup", self.log())
        self.assertIn("artisan up", self.log())
        self.assertNotIn("composer install", self.log())

    def test_migration_failure_does_not_send_success_mail_or_expose_partial_site(self):
        result = self.run_deploy(FAIL_MIGRATE="1")
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(self.git(self.site, "rev-parse", "HEAD"), self.new)
        self.assertIn(f"COMMIT={self.old}", self.release_file.read_text())
        self.assertNotIn("artisan website:release-notify", self.log())
        self.assertNotIn("artisan up", self.log())

    def test_older_version_is_skipped(self):
        self.release_file.write_text(f"TYPE=tag\nREF=1.4.6\nCOMMIT={self.old}\n")
        result = self.run_deploy()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assert_not_deployed()
        self.assertNotIn("database:backup", self.log())


if __name__ == "__main__":
    unittest.main()
