"""Fail-closed auto-merge for Dependabot's compatible lockfile updates.

This script runs only from the trusted default branch. Git fetches proposed
commits as data; no PR checkout, installation, scripts or code are executed
with write credentials. Main's ruleset remains authoritative at merge time.
"""
import json
import os
import re
import subprocess

MANIFESTS = {
    "composer.json": ("require", "require-dev"),
    "package.json": ("dependencies", "devDependencies", "optionalDependencies"),
}
LOCKS = ("composer.lock", "package-lock.json")
ALLOWED = set(MANIFESTS) | set(LOCKS)
REQUIRED = {
    ("dependency-audit", "audit"),
    ("dependency-audit", "auto-merge-audit"),
    ("Laravel", "laravel-tests"),
    ("SAST", "semgrep"),
    ("SAST", "phpstan"),
}
PR_FIELDS = ("number,author,headRefName,headRefOid,baseRefName,baseRefOid,"
             "isCrossRepository,isDraft,mergeStateStatus")


def command(*args):
    return subprocess.run(args, text=True, capture_output=True, check=True).stdout.strip()


def version(value):
    # Reject ranges, prereleases and non-semver branches rather than guess.
    match = re.fullmatch(r"v?(\d+)\.(\d+)\.(\d+)", str(value))
    return tuple(map(int, match.groups())) if match else None


def compatible(old, new):
    a, b = version(old), version(new)
    return (a is not None and b is not None and b > a and a[0] == b[0]
            and (a[0] != 0 or a[1] == b[1]))


def manifest_safe(old, new, sections):
    if {k: v for k, v in old.items() if k not in sections} != {
            k: v for k, v in new.items() if k not in sections}:
        return False
    for section in sections:
        a, b = old.get(section, {}), new.get(section, {})
        if set(a) != set(b):
            return False
        for name, value in a.items():
            if b[name] != value and (name == "php" or name.startswith(("ext-", "lib-"))):
                return False
    return True


def locked_packages(path, lock):
    if path == "composer.lock":
        return {(scope, p["name"]): p for scope in ("packages", "packages-dev")
                for p in lock[scope]}
    return {name: data for name, data in lock["packages"].items() if name}


def lock_changes(path, old, new):
    # Lockfile policy/platform metadata must not change with an unattended update.
    ignored = {"packages", "packages-dev", "content-hash"} if path == "composer.lock" else {"packages"}
    if {k: v for k, v in old.items() if k not in ignored} != {
            k: v for k, v in new.items() if k not in ignored}:
        return None
    if path == "package-lock.json" and not manifest_safe(
            old["packages"].get("", {}), new["packages"].get("", {}),
            MANIFESTS["package.json"]):
        return None
    a, b = locked_packages(path, old), locked_packages(path, new)
    # Newly introduced or removed packages require review, as do changed
    # package records without a version bump (e.g. integrity or source changes).
    if set(a) != set(b):
        return None
    changed = 0
    for name in a:
        if a[name] == b[name]:
            continue
        if not compatible(a[name].get("version"), b[name].get("version")):
            return None
        changed += 1
    return changed


def eligible(paths, read_before, read_after):
    if not paths or not set(paths) <= ALLOWED or not set(paths) & set(LOCKS):
        return False
    if ("composer.json" in paths and "composer.lock" not in paths
            or "package.json" in paths and "package-lock.json" not in paths):
        return False
    changed = 0
    for path in paths:
        old, new = read_before(path), read_after(path)
        if path in MANIFESTS:
            if not manifest_safe(old, new, MANIFESTS[path]):
                return False
        else:
            count = lock_changes(path, old, new)
            if count is None:
                return False
            changed += count
    return changed > 0


def trusted(pr, default):
    author = pr.get("author") or {}
    return (author.get("is_bot") is True
            and author.get("login") in {"app/dependabot", "dependabot[bot]"}
            and pr["headRefName"].startswith("dependabot/")
            and pr["baseRefName"] == default
            and not pr["isCrossRepository"] and not pr["isDraft"])


def checks_pass(checks):
    seen = {(c["workflow"], c["name"]) for c in checks if c["state"] == "SUCCESS"}
    # Don't count skipped/neutral mandatory gates as passing and don't ignore
    # a failing, pending or cancelled additional check.
    return REQUIRED <= seen and all(c["state"] in {"SUCCESS", "SKIPPED"} for c in checks)


def read_json(ref, path):
    return json.loads(command("git", "show", f"{ref}:{path}"))


def main():
    default = os.environ["DEFAULT_BRANCH"]
    candidates = json.loads(command("gh", "pr", "list", "--state", "open",
                                    "--limit", "100", "--json", PR_FIELDS))
    for candidate in candidates:
        if not trusted(candidate, default):
            continue
        number = str(candidate["number"])
        try:
            # Re-read live PR metadata and check exact current head, not stale
            # event data; strict rules also require up-to-date status checks.
            pr = json.loads(command("gh", "pr", "view", number, "--json", PR_FIELDS))
            if not trusted(pr, default) or pr["mergeStateStatus"] != "CLEAN":
                continue
            base, head = pr["baseRefOid"], pr["headRefOid"]
            if not all(re.fullmatch(r"[0-9a-f]{40}", sha) for sha in (base, head)):
                continue
            command("git", "fetch", "--no-tags", "origin", default, f"pull/{number}/head")
            if command("git", "rev-parse", f"origin/{default}") != base:
                continue
            command("git", "merge-base", "--is-ancestor", base, head)
            paths = command("git", "diff", "--name-only", base, head).splitlines()
            if not eligible(paths, lambda path: read_json(base, path),
                            lambda path: read_json(head, path)):
                print(f"PR #{number}: dependency scope or version requires manual review")
                continue
            checks = json.loads(command("gh", "pr", "checks", number,
                                        "--json", "name,state,bucket,workflow"))
            if not checks_pass(checks):
                continue
            # Exact SHA prevents a race if Dependabot changes the branch.
            # No --admin: the main ruleset must enforce every required check.
            command("gh", "pr", "merge", number, "--squash", "--match-head-commit", head)
            print(f"PR #{number}: squash-merged after all checks passed")
            # GITHUB_TOKEN merges may not trigger push workflows; request the
            # trusted audit explicitly so the alert issue can close promptly.
        except (subprocess.CalledProcessError, ValueError, KeyError, TypeError) as error:
            print(f"PR #{number}: not eligible or checks unavailable ({type(error).__name__})")
            continue
        # If dispatch fails, fail this run and leave the existing daily audit
        # to reconcile the issue; do not pretend that the merge failed.
        # A merge made with GITHUB_TOKEN does not trigger normal push runs.
        # Dispatch every gate explicitly so the release can verify this exact main SHA.
        for workflow in ("dependency-audit.yml", "laravel.yml", "sast.yml"):
            command("gh", "workflow", "run", workflow, "--ref", default)
        return  # Re-evaluate the next PR against the new main on the next run.
    print("No other eligible dependency PRs ready to merge")


if __name__ == "__main__":
    main()
