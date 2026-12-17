#!/usr/bin/env bash
# Tests in der laufenden Docker-Installation: tests/test.sh [Filter]
cd "$(dirname "$0")/docker" && exec docker compose exec -T -u www-data web php /var/www/extra/tests/run.php "$@"
