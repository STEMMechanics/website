import unittest

from dependency_auto_merge import compatible, eligible, checks_pass, trusted, REQUIRED


def composer(version, extra=False):
    packages = [{"name": "test/foo", "version": version}]
    if extra:
        packages.append({"name": "test/bar", "version": "1.0.0"})
    return {"packages": packages, "packages-dev": []}


def npm(version):
    return {"packages": {"": {"dependencies": {"test": "^1.0.0"}},
                         "node_modules/test": {"version": version}}}


class EligibilityTests(unittest.TestCase):
    def check(self, path, before, after):
        return eligible([path], lambda _: before, lambda _: after)

    def test_stable_patch_and_minor(self):
        self.assertTrue(compatible("v3.15.2", "3.17.0"))
        self.assertTrue(compatible("1.0.0", "1.0.1"))
        self.assertTrue(compatible("0.2.0", "0.2.1"))

    def test_major_downgrade_prerelease_zero_minor(self):
        for a, b in [("1.0.0", "2.0.0"), ("1.1.0", "1.0.0"),
                     ("1.0.0", "1.1.0-beta.1"), ("0.2.0", "0.3.0"),
                     ("dev-main", "1.0.0")]:
            self.assertFalse(compatible(a, b), (a, b))

    def test_composer_carbon_style_update(self):
        self.assertTrue(self.check("composer.lock", composer("3.15.2"), composer("3.17.0")))

    def test_new_or_removed_package_requires_review(self):
        self.assertFalse(self.check("composer.lock", composer("1.0.0"), composer("1.1.0", True)))
        self.assertFalse(self.check("composer.lock", composer("1.0.0", True), composer("1.1.0")))

    def test_npm_patch(self):
        self.assertTrue(self.check("package-lock.json", npm("1.0.0"), npm("1.0.1")))
        self.assertFalse(self.check("package-lock.json", npm("1.0.0"), npm("2.0.0")))

    def test_code_or_actions_changes_disallowed(self):
        self.assertFalse(eligible(["composer.lock", "app/A.php"], None, None))
        self.assertFalse(eligible([".github/workflows/laravel.yml"], None, None))

    def test_manifest_scripts_disallowed(self):
        before = {"package.json": {"scripts": {"test": "test"}, "dependencies": {"test": "1.0.0"}},
                  "package-lock.json": npm("1.0.0")}
        after = {"package.json": {"scripts": {"test": "changed"}, "dependencies": {"test": "1.0.1"}},
                 "package-lock.json": npm("1.0.1")}
        self.assertFalse(eligible(list(before), before.get, after.get))
        after["package.json"]["scripts"] = before["package.json"]["scripts"]
        self.assertTrue(eligible(list(before), before.get, after.get))

    def test_same_version_integrity_change_disallowed(self):
        before, after = npm("1.0.0"), npm("1.0.0")
        after["packages"]["node_modules/test"]["integrity"] = "changed"
        self.assertFalse(self.check("package-lock.json", before, after))

    def test_lock_metadata_changes_require_review(self):
        before, after = composer("1.0.0"), composer("1.1.0")
        before["platform-overrides"] = {"php": "8.4.17"}
        after["platform-overrides"] = {"php": "8.3.0"}
        self.assertFalse(self.check("composer.lock", before, after))

    def test_checks_missing_failed_or_skipped(self):
        passed = [{"workflow": w, "name": n, "state": "SUCCESS"} for w, n in REQUIRED]
        self.assertTrue(checks_pass(passed))
        self.assertFalse(checks_pass(passed[:-1]))
        for state in ["FAILURE", "PENDING", "SKIPPED"]:
            self.assertFalse(checks_pass(passed[:-1] + [dict(passed[-1], state=state)]))
        self.assertFalse(checks_pass(passed + [{"workflow": "other", "name": "extra", "state": "FAILURE"}]))

    def test_only_real_dependabot_from_same_repo(self):
        pr = {"author": {"login": "app/dependabot", "is_bot": True},
              "headRefName": "dependabot/composer/test", "baseRefName": "main",
              "isCrossRepository": False, "isDraft": False}
        self.assertTrue(trusted(pr, "main"))
        self.assertFalse(trusted(dict(pr, isCrossRepository=True), "main"))
        self.assertFalse(trusted(dict(pr, isDraft=True), "main"))
        self.assertFalse(trusted(dict(pr, author={"login": "app/dependabot", "is_bot": False}), "main"))


if __name__ == "__main__":
    unittest.main()
