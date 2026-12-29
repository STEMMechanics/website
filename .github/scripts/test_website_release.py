import unittest

from website_release import next_tag, run_ready


class ReleaseTests(unittest.TestCase):
    def setUp(self):
        self.sha = "a" * 40
        self.run = dict(headSha=self.sha, headBranch="main", event="push",
                        status="completed", conclusion="success",
                        databaseId=1, createdAt="2026-12-30T00:00:00Z")
        self.required = {"audit", "auto-merge-audit"}
        self.jobs = [{"name": name, "conclusion": "success"} for name in self.required]

    def ready(self, runs=None, jobs=None):
        return run_ready(runs if runs is not None else [self.run], self.sha,
                         self.required, lambda _: jobs if jobs is not None else self.jobs)

    def test_increment_stable_tag(self):
        self.assertEqual(next_tag(["1.4.4", "1.3.99", "2.0.0-rc.1"]), "1.4.5")
        self.assertEqual(next_tag(["1.10.9", "1.9.99"]), "1.10.10")

    def test_all_exact_checks_pass(self):
        self.assertTrue(self.ready())
        self.assertTrue(self.ready(jobs=self.jobs + [{"name": "notify", "conclusion": "skipped"}]))

    def test_reject_wrong_sha_pr_or_branch(self):
        for change in ({"headSha": "b" * 40}, {"event": "pull_request"}, {"headBranch": "other"}):
            self.assertFalse(self.ready([dict(self.run, **change)]))

    def test_reject_failed_or_pending_newest(self):
        for change in ({"conclusion": "failure"}, {"status": "in_progress"}):
            self.assertFalse(self.ready([self.run, dict(self.run, databaseId=2, **change)]))

    def test_reject_missing_skipped_or_failed_checks(self):
        self.assertFalse(self.ready(jobs=self.jobs[:-1]))
        for conclusion in ("failure", "skipped", None):
            self.assertFalse(self.ready(jobs=[dict(self.jobs[0], conclusion=conclusion), self.jobs[1]]))
        self.assertFalse(self.ready(jobs=self.jobs + [{"name": "extra", "conclusion": "failure"}]))


if __name__ == "__main__":
    unittest.main()
