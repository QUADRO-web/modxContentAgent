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
