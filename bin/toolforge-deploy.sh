#!/bin/bash
#
# Deploys Snap on Toolforge. Run from a bastion as the tool user:
#
#   become snap
#   cd ~/snap && ./bin/toolforge-deploy.sh
#
# Assumes the layout:
#   $HOME                       /data/project/snap
#   $HOME/replica.my.cnf        credentials, outside the repo
#   $HOME/snap                  this repository
#   $HOME/public_html    ->     snap/public   (symlink, the docroot)
#
# Safe to re-run: every step either is idempotent or is a no-op when
# already correct.

# Re-executes under bash when started with `sh script.sh`. Toolforge's
# /bin/sh is dash, which has no BASH_SOURCE — the path below would expand
# to nothing, the script would resolve its own location as /, and it would
# run against the wrong directory rather than stopping.
if [ -z "${BASH_VERSION:-}" ]; then
    exec bash "$0" "$@"
fi

set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO"

# $HOME is where lighttpd looks for its config and where Toolforge puts
# the credentials — the repo sits one level below it.
TOOL_HOME="$(cd "$REPO/.." && pwd)"

say() { printf '\n\033[1m==> %s\033[0m\n' "$1"; }

say "Deploying from $REPO (tool home: $TOOL_HOME)"

# Without these credentials nothing resolves: the tool's own database is
# on tools.db.svc.wikimedia.cloud and the Commons replicas are on
# commonswiki.analytics.db.svc.wikimedia.cloud, and the same user and
# password open both. Absent, every setting falls back to a local
# development default and the first query fails with "Connection refused"
# on 127.0.0.1 — a symptom that says nothing about the cause. So this
# stops here instead.
if [ -d /data/project ] && [ ! -r "$TOOL_HOME/replica.my.cnf" ]; then
    echo "ERROR: $TOOL_HOME/replica.my.cnf is missing or unreadable." >&2
    echo "" >&2
    echo "       Toolforge writes it when the tool account is created, and" >&2
    echo "       the same credentials open both the tool's own database and" >&2
    echo "       the Commons replicas. Check:" >&2
    echo "         ls -l $TOOL_HOME/replica.my.cnf" >&2
    echo "" >&2
    echo "       If it lives elsewhere, point at it with REPLICA_CNF." >&2
    exit 1
fi

say "Installing PHP dependencies"
# Toolforge has no build step for PHP, so dependencies are installed in
# place. --no-dev keeps PHPUnit and friends out of a public docroot.
#
# Without vendor/ the site serves nothing but a 500: bootstrap.php
# require_once's the autoloader before anything can report a friendlier
# error. So this is checked rather than assumed.
if command -v composer >/dev/null 2>&1; then
    composer install --no-dev --optimize-autoloader --no-interaction
elif [ -f composer.phar ]; then
    php composer.phar install --no-dev --optimize-autoloader --no-interaction
else
    echo "ERROR: composer is not installed." >&2
    echo "       Without it there is no vendor/autoload.php and every" >&2
    echo "       request fails with a 500. Install it into the tool:" >&2
    echo "         cd $REPO" >&2
    echo "         curl -sS https://getcomposer.org/installer | php" >&2
    echo "         php composer.phar install --no-dev --optimize-autoloader" >&2
    exit 1
fi

if [ ! -f vendor/autoload.php ]; then
    echo "ERROR: composer finished but vendor/autoload.php is still missing." >&2
    exit 1
fi

say "Checking the frontend build"
# The built SPA is committed, because Toolforge has no Node for the tool
# to build with. So the normal case here is that there is nothing to do
# and pnpm is absent — only its absence *and* a missing build is a
# problem.
if [ ! -f public/index.html ]; then
    echo "ERROR: public/index.html is missing — the SPA has not been built." >&2
    echo "       It is built on a developer machine and committed, since" >&2
    echo "       Toolforge has no Node. On your own machine run:" >&2
    echo "         cd frontend && pnpm install && pnpm run build" >&2
    echo "         git add public && git commit && git push" >&2
    echo "       then pull here and re-run this script." >&2
    exit 1
fi

if command -v pnpm >/dev/null 2>&1 && [ "${REBUILD_FRONTEND:-}" = "1" ]; then
    say "Rebuilding the frontend (REBUILD_FRONTEND=1)"
    (cd frontend && pnpm install --frozen-lockfile && pnpm run build)
else
    echo "  Using the committed build in public/ ($(find public/assets -name '*.js' 2>/dev/null | wc -l) chunks)."
fi

say "Checking the database connection"
# Reports which host and database were resolved before anything tries to
# use them, so a misresolved setting is named rather than surfacing as a
# driver error partway through the schema update.
php bin/console db:check

say "Updating the database schema"
# The schema is derived from the entity mappings rather than from a
# migration history: doctrine-migrations is a dependency, but no
# migrations have been written and there is no configuration file for it,
# so calling it here only fails.
#
# schema:update adds new tables and columns. It stops rather than apply a
# DROP, which ORM 3 will generate for anything in the database that the
# entity mappings do not describe — an unattended deploy is the last place
# a table should disappear without being asked about.
php bin/console schema:update

say "Linking older activity entries to their campaigns"
# activity_log.campaign_id is what a campaign's own activity page reads.
# Entries from before it existed are filled in from their subjects; only
# empty rows are touched, so this is a no-op on every later deploy.
php bin/console activity:backfill

# Everything past here writes into the tool's home directory and drives
# the Toolforge webservice, so it is meaningless — and untidy — anywhere
# else. Running the script locally still exercises every step above.
#
# Detected by the tool directory rather than by the `toolforge` command:
# that command is absent inside `webservice shell`, which is exactly where
# a deploy is usually run, and testing for it there skipped every step
# below while claiming not to be on Toolforge.
if [ ! -d /data/project ]; then
    say "Not on Toolforge"
    echo "  Dependencies, frontend and schema are up to date."
    echo "  Skipping the docroot symlink, lighttpd config and restart,"
    echo "  which only apply to a Toolforge deployment."
    exit 0
fi

say "Linking the document root"
# lighttpd serves $HOME/public_html; point it at the built SPA. Replaced
# only when it is not already the right symlink, so a real directory is
# never clobbered without being seen.
if [ -L "$TOOL_HOME/public_html" ]; then
    ln -sfn "$REPO/public" "$TOOL_HOME/public_html"
elif [ -e "$TOOL_HOME/public_html" ]; then
    echo "ERROR: $TOOL_HOME/public_html exists and is not a symlink." >&2
    echo "       Move it aside, then re-run:" >&2
    echo "         mv $TOOL_HOME/public_html $TOOL_HOME/public_html.bak" >&2
    exit 1
else
    ln -s "$REPO/public" "$TOOL_HOME/public_html"
fi

say "Installing the lighttpd configuration"
# The web server reads $HOME/.lighttpd.conf, which is outside the repo, so
# it is symlinked back to the copy that is version-controlled.
ln -sfn "$REPO/.lighttpd.conf" "$TOOL_HOME/.lighttpd.conf"

say "Restarting the web service"
# php8.4: the ORM uses native lazy objects on 8.4 and falls back to
# generated proxies below it, so this picks the faster path.
#
# The command exists on the bastion but not inside `webservice shell`,
# which is where this script is often run — so its absence is reported as
# the one remaining step rather than treated as a failure.
if command -v toolforge >/dev/null 2>&1; then
    toolforge webservice php8.4 restart
else
    echo "  The 'toolforge' command is not available here — it exists on"
    echo "  the bastion, not inside 'webservice shell'. Everything else is"
    echo "  deployed; finish by running this from the bastion:"
    echo ""
    echo "    toolforge webservice php8.4 restart"
fi

say "Done"
echo "  https://snap.toolforge.org/"
echo "  Check which Commons source is live at /api/commons/status"
echo "  Errors are logged to $TOOL_HOME/error.log"
