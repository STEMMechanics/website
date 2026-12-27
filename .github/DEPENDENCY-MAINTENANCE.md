# Dependency maintenance

Dependabot checks Composer and npm daily; GitHub Actions references remain monthly
and must be reviewed manually. Security updates are enabled at repository level.
The dependency audit reports advisories in the recurring issue and closes it
when the applicable report is resolved.

The dependency auto-merge workflow runs after CI completes and hourly as a
fallback. It only considers same-repository, non-draft, authentic Dependabot
PRs targeting the default branch. Only stable forward patch and minor version
bumps (patch only for 0.x) with dependency manifests and lockfiles are eligible.
Package additions/removals, major changes, workflow changes, changed scripts,
platform changes, and suspicious same-version lock changes need manual review.

The PR must be up to date, have a clean dependency report at all severities, and
have successful Laravel tests, SAST and required audit checks. Any other
unsuccessful or pending check stops auto-merge; an expected skipped optional
job does not count as success for a required gate. Main's existing ruleset is
not bypassed. The workflow only merges the exact inspected commit, one PR per
run, and triggers the default-branch audit afterward. It never checks out or
executes proposed PR code with a write token, and never deploys production.

For a blocked PR, review its CI results, dependency changes and upstream
advisories. Do not bypass the required checks.
