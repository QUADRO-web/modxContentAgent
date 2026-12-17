# Tests

Voraussetzungen: Docker Desktop, Composer, Zugriff auf `QUADRO-web/kickstart-ai`.

```sh
composer install -d core/components/contentagent   # HTML Purifier
tests/docker/setup.sh                              # Testinstallation aufbauen (http://localhost:8099/)
tests/test.sh                                      # alle Tests
tests/test.sh Zuschnitte                           # nur Tests mit diesem Wort im Namen
docker compose -f tests/docker/compose.yml down    # beenden, die Testdatenbank ist danach weg
```

- Andere PHP-Version: `PHP_VERSION=8.4 tests/docker/setup.sh`
- `setup.sh` ersetzt `tests/docker/site` und die Testdatenbank, sonst nichts.
- ImageOptimOnUpload ist in der Testinstallation abgeschaltet, damit keine Testbilder an den Dienst gehen.
- Testdaten (Layouts und Felder ab ID 900, gesperrter Kontext, Benutzer) stehen in `tests/docker/seed.php`.

## MCP-Server ausprobieren

Mit Anmeldung, wie später auf einer echten Website (Benutzer `redakteur`, Passwort `test-redakteur-1`):

```sh
claude mcp add --transport http contentagent-test http://localhost:8099/assets/components/contentagent/mcp.php
claude mcp login contentagent-test
```

Ohne Anmeldung: `tests/token.php` stellt ein Token aus, das einen Tag gilt. `autor` hat absichtlich keinen Zugriff. `tests/upload-link.php` erzeugt einen Link zur Upload-Seite.

```sh
TOKEN=$(docker compose -f tests/docker/compose.yml exec -T -u www-data web php /var/www/extra/tests/token.php redakteur)
URL=http://localhost:8099/assets/components/contentagent/mcp.php

# MCP Inspector
npx @modelcontextprotocol/inspector --cli $URL --transport http --header "Authorization: Bearer $TOKEN" --method tools/list

# Claude Code
claude mcp add --transport http contentagent-test $URL --header "Authorization: Bearer $TOKEN"
```

- Der Webserver übernimmt geänderte PHP-Dateien erst nach etwa zwei Sekunden (OPcache). Wer direkt nach einer Änderung testet, testet noch den alten Stand.
- Nach Änderungen am Datenbankschema: `docker compose -f tests/docker/compose.yml exec web php /var/www/extra/_build/build.model.php /var/www/site/public`
- Transportpaket bauen: `docker compose -f tests/docker/compose.yml exec web php /var/www/extra/_build/build.transport.php /var/www/site/public`
