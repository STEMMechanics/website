#!/bin/bash
set -Eeuo pipefail

# Deploy latest release tag (safe, reproducible) or latest main commit (--current).
# Default mode:
# - If last_release is a tag: deploy only if a newer tag exists than that tag's commit
# - If last_release is a commit: deploy only if latest tag commit is newer than that commit
# Supports empty starting point, --force, and --current.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WORKDIR="$(cd "$SCRIPT_DIR/.." && pwd)"
RELEASE_FILE="$WORKDIR/storage/app/last_release"
DEPLOY_LOCK_PATH="$WORKDIR/storage/app/deploy.lock"
DEPLOY_GIT_CONFIG="$WORKDIR/storage/app/deploy-gitconfig"
DEPLOY_NPM_CACHE="$WORKDIR/storage/app/npm-cache"
DEPLOY_COMPOSER_HOME="$WORKDIR/storage/app/composer-home"
DEPLOY_COMPOSER_CACHE="$WORKDIR/storage/app/composer-cache"
DEPLOY_WEB_USER="${DEPLOY_WEB_USER:-www-data}"
DEPLOY_WEB_GROUP="${DEPLOY_WEB_GROUP:-www-data}"
export GIT_CONFIG_GLOBAL="${GIT_CONFIG_GLOBAL:-$DEPLOY_GIT_CONFIG}"
export NPM_CONFIG_CACHE="${NPM_CONFIG_CACHE:-$DEPLOY_NPM_CACHE}"
export COMPOSER_HOME="${COMPOSER_HOME:-$DEPLOY_COMPOSER_HOME}"
export COMPOSER_CACHE_DIR="${COMPOSER_CACHE_DIR:-$DEPLOY_COMPOSER_CACHE}"

REPO_URL="${REPO_URL:-https://www.github.com/STEMMechanics/website.git}"

# Optional Pushover notification configuration
PUSHOVER_TOKEN="${PUSHOVER_TOKEN:-}"
PUSHOVER_USER="${PUSHOVER_USER:-}"
PUSHOVER_TITLE="${PUSHOVER_TITLE:-Server Update}"

FORCE=0
CURRENT=0
AUTO_RELEASE=0
AUTO_MUTATED=0
AUTO_MAINTENANCE=0
AUTO_TAG=""
AUTO_COMMIT=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    -force|--force) FORCE=1; shift ;;
    --current) CURRENT=1; shift ;;
    --auto-release)
      if [[ $# -lt 3 ]]; then
        echo "Deploy aborted: --auto-release requires a stable version and exact commit."
        exit 1
      fi
      AUTO_RELEASE=1
      AUTO_TAG="$2"
      AUTO_COMMIT="$3"
      shift 3 ;;
    *) echo "Deploy aborted: unknown argument."; exit 1 ;;
  esac
done

stable_version() {
  [[ "$1" =~ ^(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})$ ]]
}

commit_hash() {
  [[ "$1" =~ ^[0-9a-f]{40}$ ]]
}

if [[ "$AUTO_RELEASE" -eq 1 ]]; then
  if [[ "$CURRENT" -eq 1 || "$FORCE" -eq 1 ]] || ! stable_version "$AUTO_TAG" || ! commit_hash "$AUTO_COMMIT"; then
    echo "Deploy aborted: unattended release requires a stable version and exact commit, without force/current."
    exit 1
  fi
fi

notify_pushover() {
  local message="$1"
  if [[ -z "$PUSHOVER_TOKEN" || -z "$PUSHOVER_USER" ]]; then
    return 0
  fi
  curl -fsS \
    --form-string "token=$PUSHOVER_TOKEN" \
    --form-string "user=$PUSHOVER_USER" \
    --form-string "title=$PUSHOVER_TITLE" \
    --form-string "message=$message" \
    https://api.pushover.net/1/messages.json >/dev/null || true
}

release_deploy_lock() {
  if [[ "${DEPLOY_LOCK_MODE:-}" == "dir" ]]; then
    rmdir "$DEPLOY_LOCK_PATH" >/dev/null 2>&1 || true
  fi
}

acquire_deploy_lock() {
  mkdir -p "$(dirname "$DEPLOY_LOCK_PATH")" || true

  if command -v flock >/dev/null 2>&1; then
    exec 9>"$DEPLOY_LOCK_PATH"
    if ! flock -n 9; then
      abort_deploy "Deploy aborted: another deploy appears to be running ($DEPLOY_LOCK_PATH)"
    fi
    DEPLOY_LOCK_MODE="flock"
    return 0
  fi

  if ! mkdir "$DEPLOY_LOCK_PATH" 2>/dev/null; then
    abort_deploy "Deploy aborted: another deploy appears to be running ($DEPLOY_LOCK_PATH)"
  fi

  DEPLOY_LOCK_MODE="dir"
  trap release_deploy_lock EXIT
}

abort_deploy() {
  local message="$1"
  echo "$message"
  notify_pushover "$message"
  exit 1
}

on_error() {
  local exit_code=$?

  # Best-effort: if we started a deploy, try to bring the app back up
  if [[ "${DID_DEPLOY:-0}" -eq 1 ]]; then
    if [[ "$AUTO_RELEASE" -eq 0 || ( "$AUTO_MUTATED" -eq 0 && "$AUTO_MAINTENANCE" -eq 1 ) ]]; then
      ( run_app "cd $WORKDIR && php artisan up" ) >/dev/null 2>&1 || true
    elif [[ "$AUTO_MUTATED" -eq 1 ]]; then
      echo "Automatic update failed after modifying the checked-out release; maintenance remains enabled for operator recovery."
    fi
    notify_pushover "Deploy FAILED (exit $exit_code). Target: ${DEPLOY_LABEL:-unknown}"
  fi

  exit $exit_code
}
trap on_error ERR

run_app() {
  bash -lc "$*"
}

set_env_value() {
  local key="$1"
  local value="$2"
  local env_file="$WORKDIR/.env"
  local tmp_file

  tmp_file="$(mktemp "$WORKDIR/.env.tmp.XXXXXX")"
  if [[ -f "$env_file" ]]; then
    awk -v key="$key" -v value="$value" '
      BEGIN { prefix = key "="; found = 0 }
      index($0, prefix) == 1 { print prefix value; found = 1; next }
      { print }
      END { if (found == 0) print prefix value }
    ' "$env_file" > "$tmp_file"
  else
    printf '%s=%s\n' "$key" "$value" > "$tmp_file"
  fi

  mv "$tmp_file" "$env_file"
  chmod 640 "$env_file" || true
}

check_runtime_tools() {
  command -v php >/dev/null 2>&1 || abort_deploy "Deploy aborted: php not found"
  command -v composer >/dev/null 2>&1 || abort_deploy "Deploy aborted: composer not found"
  command -v node >/dev/null 2>&1 || abort_deploy "Deploy aborted: node not found"
  command -v npm >/dev/null 2>&1 || abort_deploy "Deploy aborted: npm not found"
  command -v git >/dev/null 2>&1 || abort_deploy "Deploy aborted: git not found"
  command -v pdftotext >/dev/null 2>&1 || abort_deploy "Deploy aborted: pdftotext not found (install poppler-utils)"
}

ensure_tool_caches() {
  mkdir -p "$NPM_CONFIG_CACHE" || abort_deploy "Deploy aborted: cannot create npm cache at $NPM_CONFIG_CACHE"
  mkdir -p "$COMPOSER_HOME" || abort_deploy "Deploy aborted: cannot create Composer home at $COMPOSER_HOME"
  mkdir -p "$COMPOSER_CACHE_DIR" || abort_deploy "Deploy aborted: cannot create Composer cache at $COMPOSER_CACHE_DIR"
  chmod -R 775 "$NPM_CONFIG_CACHE" || true
  chmod -R 775 "$COMPOSER_HOME" || true
  chmod -R 775 "$COMPOSER_CACHE_DIR" || true
}

ensure_repo_present() {
  mkdir -p "$WORKDIR"
  mkdir -p "$(dirname "$RELEASE_FILE")" || true
  touch "$GIT_CONFIG_GLOBAL" || abort_deploy "Deploy aborted: cannot write git config at $GIT_CONFIG_GLOBAL"
  chmod 664 "$GIT_CONFIG_GLOBAL" || true

  if [[ ! -d "$WORKDIR/.git" ]]; then
    echo "Empty directory detected. Performing initial clone..."
    run_app "git clone \"$REPO_URL\" \"$WORKDIR\""
  fi

  # For newer git versions. Use an app-local global config because web users
  # may not have a writable HOME for /var/www/.gitconfig.
  run_app "git config --global --replace-all safe.directory \"$WORKDIR\""
}

get_latest_tag() {
  # Fetch tags, then pick the newest tag by tag commit date.
  run_app "cd $WORKDIR && git fetch --tags --prune origin"
  run_app "cd $WORKDIR && git describe --tags \$(git rev-list --tags --max-count=1)"
}

get_latest_main_commit() {
  run_app "cd $WORKDIR && git fetch --prune origin main"
  run_app "cd $WORKDIR && git rev-parse origin/main"
}

get_commit_for_tag() {
  local tag="$1"
  run_app "cd $WORKDIR && git rev-list -n 1 \"$tag\""
}

is_ancestor() {
  local older="$1"
  local newer="$2"
  run_app "cd $WORKDIR && git merge-base --is-ancestor \"$older\" \"$newer\""
}

parse_last_release() {
  # Sets: LAST_TYPE, LAST_REF, LAST_COMMIT
  LAST_TYPE=""
  LAST_REF=""
  LAST_COMMIT=""

  [[ -f "$RELEASE_FILE" ]] || return 0

  # New key=value format
  if grep -q '^TYPE=' "$RELEASE_FILE" 2>/dev/null; then
    LAST_TYPE="$(grep -E '^TYPE=' "$RELEASE_FILE" | head -n1 | cut -d= -f2- || true)"
    LAST_REF="$(grep -E '^REF=' "$RELEASE_FILE" | head -n1 | cut -d= -f2- || true)"
    LAST_COMMIT="$(grep -E '^COMMIT=' "$RELEASE_FILE" | head -n1 | cut -d= -f2- || true)"
    return 0
  fi

  # Back-compat old single-line formats:
  # - tag:v1.2.3
  # - main:abcdef...
  local line
  line="$(cat "$RELEASE_FILE" 2>/dev/null || true)"
  case "$line" in
    tag:*)
      LAST_TYPE="tag"
      LAST_REF="${line#tag:}"
      ;;
    main:*)
      LAST_TYPE="commit"
      LAST_REF="main"
      LAST_COMMIT="${line#main:}"
      ;;
    *)
      # Unknown format, ignore
      ;;
  esac
}

write_last_release() {
  local type="$1"   # tag | commit
  local ref="$2"    # tag name or "main"
  local commit="$3" # full hash

  mkdir -p "$(dirname "$RELEASE_FILE")" || true
  {
    echo "TYPE=$type"
    echo "REF=$ref"
    echo "COMMIT=$commit"
  } > "$RELEASE_FILE"
  chmod 664 "$RELEASE_FILE" || true
}

fix_permissions() {
  local chown_paths=(
    "$WORKDIR/.git"
    "$WORKDIR/bootstrap/cache"
    "$WORKDIR/node_modules"
    "$WORKDIR/public/build"
    "$WORKDIR/storage"
    "$WORKDIR/vendor"
  )

  chmod 755 "$WORKDIR" || true
  chmod 755 "$WORKDIR/public" || true

  find "$WORKDIR/public" -type d -exec chmod 755 {} \; || true
  find "$WORKDIR/public" -type f -exec chmod 644 {} \; || true
  [[ -f "$WORKDIR/public/.htaccess" ]] && chmod 644 "$WORKDIR/public/.htaccess" || true

  # Preserve the existing permissions for separate PHP and Nginx containers.
  # Nginx must be able to read media after an authorised X-Accel-Redirect.
  chmod -R 775 "$WORKDIR/storage" "$WORKDIR/bootstrap/cache" || true
  [[ -f "$WORKDIR/.env" ]] && chmod 640 "$WORKDIR/.env" || true

  if [[ "$(id -u)" -eq 0 ]]; then
    for path in "${chown_paths[@]}"; do
      [[ -e "$path" ]] && chown -R "$DEPLOY_WEB_USER:$DEPLOY_WEB_GROUP" "$path" || true
    done
    [[ -f "$WORKDIR/.env" ]] && chown "$DEPLOY_WEB_USER:$DEPLOY_WEB_GROUP" "$WORKDIR/.env" || true
  fi
}

if [[ "$CURRENT" -eq 1 ]]; then
  echo "Starting current-main deploy. Repo: $REPO_URL"
else
  echo "Starting release-based deploy. Repo: $REPO_URL"
fi

if [[ "$AUTO_RELEASE" -eq 1 && ! -d "$WORKDIR/.git" ]]; then
  abort_deploy "Automatic release update requires an existing website checkout."
fi
ensure_repo_present
acquire_deploy_lock
parse_last_release

if [[ "$AUTO_RELEASE" -eq 1 ]]; then
  # Re-check the site option and recent visitors after acquiring the same lock
  # used by manual deployments. The scheduled command's earlier check is not enough.
  if ! (cd "$WORKDIR" && php artisan website:updates-enabled); then
    echo "Automatic update deferred by the website."
    exit 0
  fi
  # Never operate on a partially deployed or unrecorded baseline. An operator
  # must resolve failures before the next automatic attempt.
  if ! commit_hash "$LAST_COMMIT" || [[ "$(git -C "$WORKDIR" rev-parse HEAD)" != "$LAST_COMMIT" ]]; then
    abort_deploy "Automatic update requires the recorded deployed commit to match HEAD."
  fi
  if ! git -C "$WORKDIR" diff --quiet || ! git -C "$WORKDIR" diff --cached --quiet; then
    abort_deploy "Automatic update will not overwrite local tracked changes."
  fi
  if [[ "$LAST_TYPE" == tag ]] && stable_version "$LAST_REF"; then
    AUTO_FROM="$LAST_REF"
    IFS=. read -r old_major old_minor old_patch <<< "$LAST_REF"
    IFS=. read -r new_major new_minor new_patch <<< "$AUTO_TAG"
    if (( new_major < old_major || (new_major == old_major && new_minor < old_minor) || (new_major == old_major && new_minor == old_minor && new_patch <= old_patch) )); then
      echo "No newer published release version."
      exit 0
    fi
  elif [[ "$LAST_TYPE" == commit && "$LAST_REF" == main ]]; then
    AUTO_FROM="main@${LAST_COMMIT:0:10}"
  else
    abort_deploy "Automatic update requires a recognised deployed version or main commit."
  fi
  if [[ "$AUTO_COMMIT" == "$LAST_COMMIT" ]]; then
    echo "Already at the published release commit."
    exit 0
  fi
  # The tag and commit came from GitHub's published release API. Fetch only
  # from the canonical repository and refuse any moved tag, divergent history
  # or release not in protected main. Do not use an environment-provided remote.
  git -C "$WORKDIR" fetch --no-tags https://github.com/STEMMechanics/website.git \
    '+refs/heads/main:refs/remotes/stem-release/main' \
    "refs/tags/$AUTO_TAG:refs/tags/$AUTO_TAG"
  if [[ "$(git -C "$WORKDIR" rev-parse --verify "refs/tags/$AUTO_TAG^{commit}")" != "$AUTO_COMMIT" ]]; then
    abort_deploy "Published release tag no longer matches its verified commit."
  fi
  if ! git -C "$WORKDIR" merge-base --is-ancestor "$AUTO_COMMIT" refs/remotes/stem-release/main; then
    abort_deploy "Published release is not part of main history."
  fi
  if ! git -C "$WORKDIR" merge-base --is-ancestor "$LAST_COMMIT" "$AUTO_COMMIT"; then
    echo "Published release is not newer than the deployed commit."
    exit 0
  fi
fi

# Decide target and whether to deploy
TARGET_REF=""
DEPLOY_LABEL=""

if [[ "$AUTO_RELEASE" -eq 1 ]]; then
  TARGET_REF="$AUTO_TAG"
  DEPLOY_LABEL="$AUTO_TAG"
elif [[ "$CURRENT" -eq 1 ]]; then
  TARGET_REF="$(get_latest_main_commit)"
  DEPLOY_LABEL="main@${TARGET_REF:0:10}"

  if [[ "$FORCE" -ne 1 && -n "${LAST_COMMIT:-}" && "$TARGET_REF" == "$LAST_COMMIT" ]]; then
    notify_pushover "Deploy skipped: no new deployment target detected ($DEPLOY_LABEL)"
    echo "No new deployment target detected ($DEPLOY_LABEL). Skipping deploy. Use --force to redeploy."
    exit 0
  fi
else
  LATEST_TAG="$(get_latest_tag)"
  if [[ -z "$LATEST_TAG" ]]; then
    echo "No tags found. Create a release tag (e.g. v1.0.0) before using this deploy script."
    exit 1
  fi

  LATEST_TAG_COMMIT="$(get_commit_for_tag "$LATEST_TAG")"
  TARGET_REF="$LATEST_TAG"
  DEPLOY_LABEL="$LATEST_TAG"

  if [[ "$FORCE" -ne 1 ]]; then
    # Baseline commit is what we last deployed (tag commit or commit).
    BASE_COMMIT=""

    if [[ "${LAST_TYPE:-}" == "tag" && -n "${LAST_REF:-}" ]]; then
      # Make sure tags are present locally
      run_app "cd $WORKDIR && git fetch --tags --prune origin" >/dev/null 2>&1 || true
      if run_app "cd $WORKDIR && git rev-parse -q --verify \"$LAST_REF\" >/dev/null 2>&1"; then
        BASE_COMMIT="$(get_commit_for_tag "$LAST_REF")"
      fi
    elif [[ "${LAST_TYPE:-}" == "commit" && -n "${LAST_COMMIT:-}" ]]; then
      BASE_COMMIT="$LAST_COMMIT"
    elif [[ -n "${LAST_COMMIT:-}" ]]; then
      # If TYPE missing but COMMIT exists (future proof)
      BASE_COMMIT="$LAST_COMMIT"
    fi

    if [[ -n "$BASE_COMMIT" ]]; then
      if [[ "$BASE_COMMIT" == "$LATEST_TAG_COMMIT" ]]; then
        notify_pushover "Deploy skipped: already at latest release target ($LATEST_TAG)"
        echo "Already at latest release tag target ($LATEST_TAG). Skipping deploy."
        exit 0
      fi

      # Deploy only if latest tag commit is newer in history than baseline commit
      if ! is_ancestor "$BASE_COMMIT" "$LATEST_TAG_COMMIT"; then
        notify_pushover "Deploy skipped: latest tag $LATEST_TAG ($LATEST_TAG_COMMIT) is not newer than deployed baseline ($BASE_COMMIT)"
        echo "Latest tag $LATEST_TAG ($LATEST_TAG_COMMIT) is not newer than deployed baseline ($BASE_COMMIT). Skipping deploy."
        exit 0
      fi
    fi
  fi
fi

echo "Deploying target: $DEPLOY_LABEL"
DID_DEPLOY=1
notify_pushover "Deploy starting: $DEPLOY_LABEL"
check_runtime_tools
ensure_tool_caches

echo "Deployment status: Enabling maintenance mode"

# Put app into maintenance mode before mutating the checked-out code or built assets.
if [[ "$AUTO_RELEASE" -eq 1 ]]; then
  run_app "cd $WORKDIR && php artisan down"
  AUTO_MAINTENANCE=1
  echo "Deployment status: Creating verified pre-release database backup"
  run_app "cd $WORKDIR && php artisan database:backup"
else
  run_app "cd $WORKDIR && php artisan down || true"
fi

echo "Deployment status: Downloading the selected release"

# Checkout the selected target
if [[ "$AUTO_RELEASE" -eq 1 ]]; then
  AUTO_MUTATED=1
  git -C "$WORKDIR" checkout --detach "$AUTO_COMMIT"
elif [[ "$CURRENT" -eq 1 ]]; then
  run_app "cd $WORKDIR && git fetch --prune origin main"
  run_app "cd $WORKDIR && git checkout -f origin/main"
else
  run_app "cd $WORKDIR && git fetch --tags origin"
  run_app "cd $WORKDIR && git checkout -f \"$TARGET_REF\""
fi

COMMIT_HASH="$(run_app "cd $WORKDIR && git rev-parse HEAD")"
SHORT_HASH="${COMMIT_HASH:0:10}"

# Lockfile safety
[[ -f "$WORKDIR/composer.lock" ]] || abort_deploy "Deploy aborted: composer.lock missing"
[[ -f "$WORKDIR/package-lock.json" ]] || abort_deploy "Deploy aborted: package-lock.json missing"

# Permissions pre-install
fix_permissions

# Update version and commit in .env
if [[ "$CURRENT" -eq 1 ]]; then
  VERSION_STRING="main"
else
  VERSION_STRING="$TARGET_REF"
fi

set_env_value "APP_VERSION" "$VERSION_STRING"
set_env_value "APP_COMMIT" "$COMMIT_HASH"

echo "Deployment status: Installing PHP dependencies"

# PHP deps
#run_app "cd $WORKDIR && composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader"
run_app "cd $WORKDIR && composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader --no-progress --classmap-authoritative"

echo "Deployment status: Building website assets"

# Frontend build (required for Vite manifest.json) (was npm install + npm run build)
#run_app "cd $WORKDIR && npm install"
run_app "cd $WORKDIR && rm -rf public/build node_modules"
run_app "cd $WORKDIR && npm ci"
run_app "cd $WORKDIR && npm run build"

echo "Deployment status: Updating the database"

# DB migrations
run_app "cd $WORKDIR && php artisan migrate --force"

# Permissions post-build
fix_permissions

echo "Deployment status: Rebuilding caches"

# Clear/rebuild caches
#run_app "cd $WORKDIR && php artisan cache:clear"
#run_app "cd $WORKDIR && php artisan view:clear"
#run_app "cd $WORKDIR && php artisan config:clear"
#run_app "cd $WORKDIR && php artisan route:clear"
run_app "cd $WORKDIR && php artisan optimize:clear"
run_app "cd $WORKDIR && php artisan optimize"
if ! run_app "cd $WORKDIR && php artisan security:deployment-check"; then
  abort_deploy "Deployment security checks failed. Application remains in maintenance mode; correct configuration and rerun deployment."
fi
run_app "cd $WORKDIR && php artisan queue:restart"
run_app "cd $WORKDIR && php artisan search:index-documents"

echo "Deployment status: Bringing the site online"

# Bring app back up
run_app "cd $WORKDIR && php artisan up"

# Record deployed state
if [[ "$CURRENT" -eq 1 ]]; then
  write_last_release "commit" "main" "$COMMIT_HASH"
else
  write_last_release "tag" "$TARGET_REF" "$COMMIT_HASH"
fi

echo "Deployment finished at $DEPLOY_LABEL ($COMMIT_HASH)."
notify_pushover "Deploy applied: $DEPLOY_LABEL ($SHORT_HASH)"

if [[ "$AUTO_RELEASE" -eq 1 ]]; then
  # Execute the newly deployed Artisan code after cached config is rebuilt,
  # the site is online and the successful deployment is recorded.
  if ! (cd "$WORKDIR" && php artisan website:release-notify "$AUTO_FROM" "$AUTO_TAG" "$AUTO_COMMIT"); then
    echo "Website deployed successfully but administrator release notification failed; retry website:release-notify $AUTO_FROM $AUTO_TAG $AUTO_COMMIT."
    notify_pushover "Release $AUTO_TAG deployed; administrator email notification failed."
  fi
fi
