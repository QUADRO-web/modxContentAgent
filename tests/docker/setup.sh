#!/usr/bin/env bash
# Testinstallation aufbauen: tests/docker/setup.sh [Pfad zu einer Kopie von kickstart-ai]
# Ohne Pfad wird das Repo geklont. Löscht und ersetzt nur tests/docker/site und die Test-Datenbank.
set -euo pipefail
cd "$(dirname "$0")"
REPO="${KICKSTART_REPO:-git@github.com:QUADRO-web/kickstart-ai.git}"
export PORT="${PORT:-8099}"
docker compose down -v --remove-orphans >/dev/null 2>&1 || true
rm -rf site && mkdir site
if [ -n "${1:-}" ]; then
    rsync -a --exclude .git --exclude node_modules --exclude workflow "$1/" site/
else
    git clone --depth 1 "$REPO" site && rm -rf site/.git
fi
cp site/public/ht.access site/public/.htaccess
mkdir -p site/public/core/cache site/public/core/export site/public/assets/uploads ../../core/components/contentagent ../../assets/components/contentagent
sed -e "s|^\$database_server = .*|\$database_server = 'db';|" -e "s|^\$dbase = .*|\$dbase = 'modx';|" \
    -e "s|^\$database_user = .*|\$database_user = 'root';|" -e "s|^\$database_password = .*|\$database_password = 'test';|" \
    -e "s|^\$database_dsn = .*|\$database_dsn = 'mysql:host=db;dbname=modx;charset=utf8mb4';|" \
    -e "s|^\$main_path = .*|\$main_path = '/var/www/site/';|" -e "s|^\$main_host = .*|\$main_host = 'localhost:$PORT';|" \
    site/public/core/config/config.inc.example.php > site/public/core/config/config.inc.php
docker compose up -d --build --wait
docker compose exec -T db mysql -uroot -ptest modx < site/_backup/kickstart.sql 2>/dev/null
docker compose exec -T web chown -R www-data:www-data /var/www/site/public/core/cache /var/www/site/public/assets || true
docker compose exec -T web php /var/www/extra/tests/docker/seed.php
echo "Fertig: http://localhost:$PORT/ (Manager: /modx/)"
