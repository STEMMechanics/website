"""Publish an immutable patch release only after all gates pass on exact main."""
import json
import re
import subprocess

WORKFLOWS = {
    "laravel.yml": {"laravel-tests", "PHPUnit shard 1/4", "PHPUnit shard 2/4",
                    "PHPUnit shard 3/4", "PHPUnit shard 4/4",
                    "MariaDB 10.6 migration smoke test", "MariaDB 11.8 migration smoke test"},
    "sast.yml": {"semgrep", "phpstan"},
    "dependency-audit.yml": {"audit", "auto-merge-audit"},
}
EVENTS = {"push", "workflow_dispatch", "schedule"}


def command(*args):
    return subprocess.run(args, check=True, capture_output=True, text=True).stdout.strip()


def next_tag(tags):
    versions = [tuple(map(int, m.groups())) for tag in tags
                if (m := re.fullmatch(r"(\d+)\.(\d+)\.(\d+)", tag))]
    major, minor, patch = max(versions, default=(1, 0, 0))
    return f"{major}.{minor}.{patch + 1}"


def run_ready(runs, sha, required, jobs):
    # Newest run is authoritative: don't use an older successful attempt to
    # bypass a pending/failed re-run. Exclude pull_request and foreign heads.
    candidates = [r for r in runs if r["headSha"] == sha
                  and r["headBranch"] == "main" and r["event"] in EVENTS]
    if not candidates:
        return False
    latest = max(candidates, key=lambda r: (r["createdAt"], r["databaseId"]))
    if latest["status"] != "completed" or latest["conclusion"] != "success":
        return False
    results = jobs(latest["databaseId"])
    return (required <= {j["name"] for j in results if j["conclusion"] == "success"}
            and all(j["conclusion"] in {"success", "skipped"} for j in results))


def main_head():
    return command("gh", "api", "repos/{owner}/{repo}/branches/main", "--jq", ".commit.sha")


def main():
    sha = main_head()
    if not re.fullmatch(r"[0-9a-f]{40}", sha) or command("git", "rev-parse", "HEAD") != sha:
        print("Main advanced; wait for the next run")
        return
    tags = command("git", "tag", "--list").splitlines()
    stable_tags = [tag for tag in tags if re.fullmatch(r"\d+\.\d+\.\d+", tag)]
    # Avoid duplicate tags for a commit (including existing historical tags).
    if any(command("git", "rev-list", "-n", "1", tag) == sha for tag in stable_tags):
        print("Main already has a version tag")
        return
    for workflow, required in WORKFLOWS.items():
        runs = json.loads(command("gh", "run", "list", "--workflow", workflow,
                                  "--branch", "main", "--commit", sha, "--limit", "30",
                                  "--json", "databaseId,headSha,headBranch,event,status,conclusion,createdAt"))
        def jobs(run_id):
            return json.loads(command("gh", "run", "view", str(run_id), "--json", "jobs"))["jobs"]
        if not run_ready(runs, sha, required, jobs):
            print(f"Waiting for successful {workflow} on {sha[:10]}")
            return
    if main_head() != sha:
        print("Main advanced during verification; wait for the next run")
        return
    tag = next_tag(stable_tags)
    # gh creates the release and tag together, targeting an immutable SHA.
    # A concurrent tag collision fails safely rather than replacing a tag.
    command("gh", "release", "create", tag, "--target", sha,
            "--title", f"Website {tag}", "--generate-notes", "--latest")
    print(f"Published Website {tag} at {sha}")


if __name__ == "__main__":
    main()
