#!/usr/bin/env bash
# Requires disposable MySQL databases and rights to create oca_bridge_restore.
set -euo pipefail
: "${OCA_BRIDGE_TEST:?Set OCA_BRIDGE_TEST=1 only for a disposable MySQL instance.}"
[[ "$OCA_BRIDGE_TEST" == 1 ]]
project="$(cd "$(dirname "$0")" && pwd)"
export OCA_BRIDGE_TEST_ROOT
OCA_BRIDGE_TEST_ROOT="$(mktemp -d)"
trap 'rm -rf "$OCA_BRIDGE_TEST_ROOT"' EXIT
site="$OCA_BRIDGE_TEST_ROOT/wordpress"
archive="$project/oca-backup-bridge-1.0.0.zip"
mkdir -p "$site" "$OCA_BRIDGE_TEST_ROOT/unpacked"
export MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}" MYSQL_TCP_PORT="${MYSQL_TCP_PORT:-3306}" MYSQL_USER="${MYSQL_USER:-root}"
client=(mysql --protocol=TCP --host="$MYSQL_HOST" --port="$MYSQL_TCP_PORT" --user="$MYSQL_USER")
[[ "$("${client[@]}" --batch --skip-column-names -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema IN ('oca_bridge_test', 'oca_bridge_restore', 'ocastagerestore')")" == 0 ]] || { echo 'All three test databases must be empty.' >&2; exit 1; }
"${client[@]}" -e 'CREATE DATABASE IF NOT EXISTS oca_bridge_test CHARACTER SET utf8mb4; CREATE DATABASE IF NOT EXISTS oca_bridge_restore CHARACTER SET utf8mb4; CREATE DATABASE IF NOT EXISTS ocastagerestore CHARACTER SET utf8mb4;'
"${client[@]}" -e "CREATE USER 'oca_ci_recovery'@'%' IDENTIFIED BY 'disposable-ci-restore'; GRANT CREATE, SELECT, INSERT, REFERENCES ON ocastagerestore.* TO 'oca_ci_recovery'@'%';"
unzip -tq "$archive"
unzip -q "$archive" -d "$OCA_BRIDGE_TEST_ROOT/unpacked"
test -f "$OCA_BRIDGE_TEST_ROOT/unpacked/oca-backup-bridge/oca-backup-bridge.php"
find "$OCA_BRIDGE_TEST_ROOT/unpacked" -name '*.php' -print0 | xargs -0 -n1 php -l
cd "$site"
wp core download --version=7.2
wp config create --dbname=oca_bridge_test --dbprefix=bridge_ --dbuser="$MYSQL_USER" --dbpass="${MYSQL_PWD:-}" --dbhost="$MYSQL_HOST:$MYSQL_TCP_PORT" --skip-check
wp core install --url=http://bridge-test.invalid --title="OCA Bridge test shop" --admin_user=qa --admin_password=disposable-example --admin_email=qa@example.test
curl --fail --silent --show-error --location --retry 2 https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip -o "$OCA_BRIDGE_TEST_ROOT/woocommerce-11.3.1.zip"
wp plugin install "$OCA_BRIDGE_TEST_ROOT/woocommerce-11.3.1.zip"
git clone --quiet --depth=1 --branch=v1.1.1 https://github.com/Organic-Chemistry-Alpha/oca-universal-store-engine.git "$OCA_BRIDGE_TEST_ROOT/engine"
engine="$OCA_BRIDGE_TEST_ROOT/engine/dist/v1.1.1"
unzip -q "$engine/oca-store-engine.zip" -d wp-content/plugins
for file in "$engine"/oca-profile-*.zip; do unzip -q "$file" -d wp-content/plugins; done
php "$project/verify.php" activate
php "$project/verify.php" install "$archive"
php "$project/verify.php" profiles
php "$project/verify.php" backups
sql="$(cat "$OCA_BRIDGE_TEST_ROOT/restore-path.txt")"
test -s "$sql"
"${client[@]}" --binary-mode=1 oca_bridge_restore < "$sql"
php "$project/verify.php" restored
export OCA_BRIDGE_RESTORE_PORT="$MYSQL_TCP_PORT" OCA_BRIDGE_RESTORE_NAME=ocastagerestore OCA_BRIDGE_RESTORE_USER=oca_ci_recovery OCA_BRIDGE_RESTORE_PASSWORD=disposable-ci-restore
cat > "$OCA_BRIDGE_TEST_ROOT/cli.php" <<'PHP'
<?php
define('OCA_BRIDGE_STORAGE', getenv('OCA_BRIDGE_TEST_ROOT') . '/private-storage');
PHP
wp --require="$OCA_BRIDGE_TEST_ROOT/cli.php" oca-bridge restore-db "$(cat "$OCA_BRIDGE_TEST_ROOT/latest-snapshot.txt")" > "$OCA_BRIDGE_TEST_ROOT/cli-restore-report.json"
php "$project/verify.php" stage
python3 "$project/test-transport.py" "$site/wp-content/plugins/oca-backup-bridge/transport.php"
