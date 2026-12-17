# ContentAgent für Administratoren

## Installieren

1. Das Paket aus `_packages/` im MODX-Paketmanager hochladen und installieren.
2. **Extras → ContentAgent** öffnen und **Verbindung prüfen** anklicken. Alle vier Punkte müssen grün sein.
3. Redaktionsgruppen freischalten (nächster Abschnitt). Die Gruppe „Administrator“ hat schon Zugriff.

Die Website muss für claude.ai aus dem Internet über HTTPS auf Port 443 erreichbar sein. Programme auf demselben Rechner, zum Beispiel Claude Code, können sich auch mit einer lokalen Installation ohne HTTPS verbinden.

### Nginx

Auf Apache ist nichts zu tun. Nginx braucht diese Regel im `server`-Block:

```nginx
location ^~ /assets/components/contentagent/oauth.php/ {
    rewrite ^ /assets/components/contentagent/oauth.php last;
}
```

Liegt MODX in einem Unterordner, gehört er vor beide Pfade.

### Passwortgeschützte Website

Ein Passwortschutz (Basic Auth) sperrt auch Claude aus. Nimm `/assets/components/contentagent/` davon aus. Der Ordner ist durch die Anmeldung von ContentAgent geschützt. Den MODX-Manager erreichen Redakteure beim Verbinden im eigenen Browser, er kann geschützt bleiben.

## Rechte

| Richtlinie | Erlaubt |
|---|---|
| **ContentAgent** | KI-Agenten mit dem eigenen Benutzer verbinden, eigene Verbindungen und Einträge sehen |
| **ContentAgent Admin** | zusätzlich Verbindungen und Protokoll aller Benutzer |

Freischalten: Benutzergruppe bearbeiten → **Berechtigungen → Kontextzugriff** → Kontext `mgr`, Richtlinie „ContentAgent“. Danach müssen sich die Benutzer neu am Manager anmelden.

Alles andere regeln die normalen MODX-Rechte: Wer im Manager nicht veröffentlichen darf, kann es auch über Claude nicht. Gesperrte Seiten und Kontexte bleiben unsichtbar.

Empfehlung: Verbinde Claude mit einem Redaktionsbenutzer, nicht mit einem Admin-Konto.

## Claude einrichten

- **Einzelne Konten:** Jeder Redakteur legt den Konnektor selbst an, siehe [Anleitung für die Redaktion](redaktion.md).
- **Team und Enterprise:** Ein Owner fügt ihn einmal unter *Organization settings → Connectors → Add → Custom → Web* hinzu. Danach klickt jeder Redakteur bei sich auf **Connect** und meldet sich mit dem eigenen MODX-Benutzer an.

Jede Website ist ein eigener Konnektor. Ein klarer Name hilft, zum Beispiel „Website Müller GmbH“.

## Einstellungen

Systemeinstellungen, Namensraum `contentagent`:

| Einstellung | Vorgabe | Bedeutung |
|---|---|---|
| `base_url` | leer | Öffentliche Adresse, falls `site_url` sie nicht liefert |
| `redirect_hosts` | `claude.ai,claude.com` | Hosts, über die sich Anwendungen verbinden dürfen. Programme auf dem eigenen Rechner sind immer möglich. |
| `allowed_origins` | leer | Websites, die die Schnittstelle direkt aus dem Browser aufrufen dürfen |
| `calls_per_minute` | 120 | Aufrufe je Benutzer und Minute |
| `log_days` | 180 | Aufbewahrung des Protokolls in Tagen, 0 = unbegrenzt |
| `optimize_crops` | Ja | Zuschnitte über ImageOptim verkleinern |
| `upload_max_files` | 10 | Bilder je Upload-Link |
| `upload_max_mb` | 10 | Größe je Bild |
| `upload_max_side` | 5000 | Längste Seite in Pixel, größere Bilder werden verkleinert |
| `upload_minutes` | 10 | Gültigkeit eines Upload-Links |

Für Uploads gilt immer die kleinste Grenze. Häufig bremst `upload_maxsize` in MODX oder `upload_max_filesize` in PHP.

## Bilder

- **Zuschnitte** erzeugt ContentAgent nach den Angaben im jeweiligen ContentBlocks-Feld.
- **ImageOptimOnUpload:** Ist das Extra aktiv, laufen Originale und Zuschnitte darüber. Jeder Zuschnitt zählt bei ImageOptim als ein Bild. Liefert das Template alle Bilder über pThumb aus, bringt die Optimierung der Zuschnitte wenig, dann kann `optimize_crops` aus.
- Gibt ein Feld einen Zuschnitt aus, den es nicht definiert, bleibt das Bild leer. ContentAgent meldet das dem Agenten. Im Kickstart betrifft es Feld 57.

## Überwachen und trennen

Unter **Extras → ContentAgent** stehen alle Verbindungen und jeder Aufruf mit Benutzer, Seite und Ergebnis. **Trennen** wirkt sofort, auch auf offene Upload-Links. Wird ein Benutzer deaktiviert oder verliert er die Berechtigung, haben seine Agenten ab dem nächsten Aufruf keinen Zugriff mehr. Ohne Nutzung endet eine Verbindung nach 30 Tagen.

Mit VersionX lassen sich Änderungen wie gewohnt zurücknehmen.

## Wenn etwas nicht geht

| Meldung oder Verhalten | Ursache und Lösung |
|---|---|
| „Agenten finden die Anmeldung nicht (HTTP 403)“ | Eine Serverregel sperrt Pfade mit `/.`. Auf nginx die Regel oben ergänzen, auf Apache prüfen, ob `.htaccess`-Dateien gelten (`AllowOverride`). |
| „(HTTP 401)“ | Passwortschutz, Ausnahme ergänzen |
| „Der Server reicht den Header Authorization nicht weiter“ | Auf Apache fehlt die `.htaccess` im Ordner `assets/components/contentagent`, auf nginx `fastcgi_params` prüfen |
| „Verbindungen über … sind nicht freigegeben“ | Host in `redirect_hosts` ergänzen, aber nur, wenn du die Anwendung kennst |
| Grüne Prüfung, claude.ai verbindet trotzdem nicht | Eine Firewall oder ein Bot-Schutz (z. B. Cloudflare) hält Claude auf. Die Adressbereiche stehen unter [platform.claude.com](https://platform.claude.com/docs/en/api/ip-addresses). |
| „Die Seite ist im Manager geöffnet“ | Der Redakteur muss die Seite im Manager schließen |
| Interner Fehler | Einzelheiten im MODX-Fehlerprotokoll unter `[ContentAgent]` |

## Deinstallieren

Über den Paketmanager. Die Tabellen `contentagent_*` bleiben mit dem Protokoll stehen und können danach von Hand gelöscht werden.
