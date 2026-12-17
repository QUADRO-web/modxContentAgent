# ContentAgent

Mit ContentAgent bearbeiten Claude und andere KI-Agenten die Seiten einer MODX-3-Website: Seiten lesen, anlegen, bearbeiten und veröffentlichen, dazu Bilder hochladen. ContentBlocks wird vollständig unterstützt, samt Layouts, Repeatern und Bildzuschnitten je Feld.

- **Kein eigener Server.** Das Extra bringt den MCP-Server mit und läuft auf der Website selbst.
- **Jeder arbeitet mit dem eigenen MODX-Benutzer.** Ein Agent darf nie mehr als dieser Benutzer im Manager.
- **Löschen ist nicht möglich.** Neue Seiten sind unveröffentlicht.

Voraussetzungen: MODX 3, PHP 8.1, HTTPS. ContentBlocks 1.15 für Blöcke und Bild-Upload. Geprüft mit MODX 3.2.4, PHP 8.1 und 8.4, Apache und nginx.

## Anleitungen

| Für | Inhalt |
|---|---|
| [Administratoren](docs/admin.md) | Installation, Rechte, Einstellungen, Fehlersuche |
| [Redaktion](docs/redaktion.md) | Claude verbinden, Seiten bearbeiten, Bilder hochladen |
| [Entwicklung: Tests](tests/README.md) | Testumgebung mit Docker |
| [Entwicklung: Aufbau](docs/PLAN.md) | Architektur und Entscheidungen |

## Paket

Das installierbare Paket liegt in [_packages/](_packages/). Selbst bauen:

```sh
composer install --no-dev -d core/components/contentagent
php _build/build.transport.php /pfad/zu/modx/public
```

Version, Einstellungen und Menüs stehen in `_build/config.json`. Die Version muss mit `Service::VERSION` übereinstimmen.
