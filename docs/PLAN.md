# ContentAgent – Architekturplan

Stand: 17.12.2026 · alle 6 Schritte umgesetzt, Test mit claude.ai offen

ContentAgent ist ein MODX-3-Extra mit eingebautem MCP-Server. Redakteure verbinden Claude oder einen anderen MCP-fähigen Agenten mit ihrer Website und bearbeiten dort Ressourcen, ContentBlocks-Inhalte und Bilder mit ihren eigenen MODX-Rechten.

## 1. Entscheidungen

| Thema | Entscheidung |
|---|---|
| Betrieb | Alles läuft im Extra, kein zusätzlicher Server. Jede Website hat ihren eigenen Connector; `list_sites` und der Parameter `site` aus dem Prompt entfallen. |
| Voraussetzungen | MODX ab 3.0, PHP ab 8.1, ContentBlocks. Entwickelt wird gegen `kickstart-ai` (MODX 3.2.4, ContentBlocks 1.15.3). |
| Aufbau | Wie SiteFeedback, das neueste eigene MODX-3-Extra: Namespace mit `bootstrap.php`, PSR-4-Klassen in `src/`, eigenes Build-Skript mit `_build/config.json`. |
| MCP-Protokoll | Eigene, schlanke Umsetzung. Das offizielle PHP-SDK verlangt PHP 8.2 und gilt laut README bis zur ersten Hauptversion als experimentell. |
| Protokollversionen | Die zustandslose Fassung 2026-07-28 und die älteren ab 2025-03-26 mit `initialize`. Gemessen: Claude Code 2.1.348 spricht 2026-07-28, der MCP Inspector 2.19 im Kommandozeilenmodus eine ältere. Für claude.ai ist es noch offen. |
| Löschen | Kein Werkzeug zum Löschen von Ressourcen oder Dateien in Version 1. |

## 2. Ordnerstruktur

```
_build/
  config.json, build.model.php, build.transport.php
  resolvers/                     Tabellen, Berechtigungen
_packages/                       fertige Transport-Pakete
assets/components/contentagent/
  mcp.php                        MCP-Endpunkt
  oauth.php                      Anmeldung, Token, Registrierung, Widerruf
  upload.php                     Upload-Seite (Einmal-Link)
  mgr.php                        Daten der Übersicht im Manager
  .htaccess                      Authorization-Header, Discovery-Adresse
  page.css, mgr/, upload/        JS und CSS
core/components/contentagent/
  bootstrap.php
  controllers/default/           Übersicht (home), Zustimmung (authorize)
  docs/, lexicon/de/, lexicon/en/
  schema/contentagent.mysql.schema.xml
  src/
    Mcp/                         Protokoll, Werkzeug-Registry
    Tools/                       eine Klasse je Werkzeug
    ContentBlocks/               Katalog, Prüfung, Änderungen, Zuschnitte
    Media/                       Upload, Dateiprüfung
    OAuth/                       Anwendungen, Codes
    Manager/                     Zustimmung, Übersicht
    Security/                    Benutzerkontext, HTML-Bereinigung, Verbindungen und Tokens
    Model/                       xPDO-Klassen
tests/
  docker/, Integration/, Unit/
```

Verbesserungen gegenüber den älteren Extras: PSR-4-Klassen statt `getService`, Geschäftslogik getrennt von den Endpunkten, automatische Tests.

## 3. ContentBlocks

### Speichern

1. ContentAgent liest das gespeicherte JSON aus den Ressourcen-Eigenschaften (`contentblocks.content`).
2. Die Änderung wird auf einer Kopie ausgeführt und gegen den Katalog der Website geprüft.
3. Das vollständige JSON geht als Feld `contentblocks` an den normalen Prozessor `Resource\Create` oder `Resource\Update`.
4. Das ContentBlocks-Plugin speichert bei `OnDocFormSave` das JSON, zählt die Felder und erzeugt das HTML in `content`.

Der Code von ContentBlocks 1.15.3 sieht diesen Weg vor. ContentAgent schreibt nie selbst in `content`, außer die Ressource nutzt ContentBlocks nicht.

### Katalog je Website

`list_blocks` liefert Layouts, Spalten, Felder, Repeater mit Unterfeldern, Einstellungen mit erlaubten Werten, Vorlagen und Verfügbarkeitsregeln. Nichts davon ist fest eingebaut.

### Änderungen

- `edit_blocks` kennt die Operationen einfügen, ändern, verschieben und entfernen. Alle übrigen Blöcke bleiben unverändert.
- `get_resource` liefert eine `revision`. Passt sie beim Speichern nicht mehr, wird abgelehnt und neu gelesen. So geht keine fremde Änderung verloren.
- Ist die Ressource im Manager geöffnet, auch vom selben Benutzer, bricht ContentAgent ab. Das prüft ContentAgent selbst, weil MODX Benutzern mit dem Recht `steal_locks` die Sperre übergibt.
- Unbekannte oder veraltete Felder bleiben unangetastet. Felder der Typen `snippet`, `code` und `chunk_selector` kann der Agent nur lesen.

## 4. Bildzuschnitte

**Jedes Bildfeld hat eigene Zuschnitte.** Sie stehen in den Feld-Eigenschaften, im Kickstart zum Beispiel `standard:width=2500,aspect=1|mobile:width=1000,aspect=2`.

ContentBlocks erzeugt sie im Manager erst, wenn der Redakteur im Zuschnitt-Fenster speichert. Über den Agenten passiert das nicht von selbst. Deshalb gilt:

1. Wird ein Bild in ein Feld gesetzt, liest ContentAgent die Zuschnitte **dieses Felds**, auch in Repeatern. Galerien haben in ContentBlocks normalerweise keine Zuschnitte.
2. Für jeden Zuschnitt berechnet ContentAgent Ausschnitt und Zielgröße und ruft den ContentBlocks-Prozessor `content/image/crop` auf.
3. Adresse und Maße werden im selben Format gespeichert wie im Manager. Der Redakteur kann den Zuschnitt dort nachbearbeiten.
4. Der Ausschnitt ist mittig oder folgt einem Fokuspunkt, den der Agent angibt.
5. Dasselbe Bild in einem anderen Feld bekommt einen eigenen Satz Zuschnitte.
6. Schlägt ein Zuschnitt fehl, wird die Ressource nicht gespeichert.

Besonderheiten aus dem Code:

- Zielbreite **und** Zielhöhe müssen übergeben werden. Fehlt eine, rechnet ContentBlocks mit dem Seitenverhältnis des Originals, und das Bild wird verzerrt.
- Ist das Original kleiner als der Zuschnitt, wird es hochgerechnet. ContentAgent meldet das als Hinweis.
- Verwendet ein Template einen Zuschnitt, den das Feld nicht definiert, meldet ContentAgent einen Konfigurationsfehler. Im Kickstart betrifft das das Feld 57 „Bild“ im Repeater „Bilder“: Es gibt `crops.standard` aus, hat aber keine Zuschnitte definiert.

## 5. Bild-Upload

1. `request_image_upload` erzeugt einen Einmal-Link, auf Wunsch für ein bestimmtes Bildfeld. Media Source, Ordner und Dateitypen kommen dann aus diesem Feld.
2. Der Redakteur öffnet den Link und lädt die Bilder per Drag and Drop hoch.
3. Jede Datei geht einzeln durch den ContentBlocks-Upload. Das ist nötig, weil ImageOptimOnUpload je Aufruf nur die erste Datei verarbeitet.
4. `get_upload_result` liefert Pfade, Maße und eine kleine Vorschau. Damit kann ein Agent mit Bildverständnis Alt-Text und Fokuspunkt vorschlagen. `list_media` liefert Vorschauen auf Wunsch auch für vorhandene Bilder.

Der Link ist so abgesichert:

- Das Token (256 Bit) steht in der Adresse nach dem `#`. Es erreicht damit weder Server-Logs noch andere Websites, und Link-Vorschauen in Chats verbrauchen den Link nicht.
- Mit der ersten Datei wird der Link an diesen Browser gebunden (Cookie, in der Datenbank nur der Hash). Alle anderen Browser werden abgewiesen. Die 10 Minuten beginnen dann noch einmal, damit ein begonnener Upload zu Ende gehen kann.
- Mit „Fertig“ ist der Link verbraucht.
- Benutzer, Ordner und Grenzen stehen in der Datenbank, nie in der Anfrage. Rechte werden bei jeder Datei neu geprüft.
- Der Dateityp wird am Inhalt erkannt, die Endung danach gesetzt.

| Grenze | Standard |
|---|---|
| Dateigröße | 10 MB |
| Dateien je Vorgang | 10 |
| Längste Seite | 5000 px, größere Bilder werden verkleinert (WebP wird abgelehnt) |
| Gültigkeit des Links | 10 Minuten, ab der ersten Datei noch einmal 10 |
| Dateitypen | JPG, PNG, GIF, WebP, soweit das Feld sie erlaubt; kein SVG |

Alle Werte sind Systemeinstellungen. Es gilt immer die strengste Grenze aus ContentAgent, MODX, PHP und ContentBlocks.

### ImageOptimOnUpload

Das Plugin greift, aber nur teilweise:

| Datei | Optimiert? | Grund |
|---|---|---|
| Originalbild | ja, danach neu gespeichert | Das Plugin läuft bei `OnFileManagerUpload`. ContentBlocks kodiert das Bild danach noch einmal und kann einen Teil der Einsparung aufheben. |
| Zuschnitte | nein | Sie entstehen über `createObject`, das kein Upload-Event auslöst. |
| WebP | nein | Fehlt in `imageoptimonupload.filetypes`. |

ContentBlocks verkleinert beim Hochladen selbst auf `contentblocks.image.max_upload_width` und `_height`. Im Kickstart sind das 4096 px, dort gilt also dieser Wert. Im Kickstart steht außerdem `imageoptimonupload.options` auf `3000`. Mit aktivem Plugin werden Originale dort auf 3000 px begrenzt. Für die vorhandenen Zuschnitte (höchstens 2500 px) reicht das.

Deshalb schickt `Media/Optimizer` fertige Zuschnitte selbst an ImageOptim, mit dem Zugang und den Einstellungen des Plugins. Das geschieht nur, wenn das Plugin aktiv ist, und lässt sich mit `contentagent.optimize_crops` abschalten. Übernommen wird eine Antwort nur, wenn Format und Maße stimmen und die Datei kleiner ist.

Gemessen mit vier Fotos (4000 px, Feld 41 aus dem Kickstart): Der Zuschnitt `standard` hat als JPG 280 bis 785 KB. Besucher bekommen über pThumb WebP mit 43 bis 210 KB. Die Optimierung der Zuschnitte hilft also vor allem Feldern, die den Zuschnitt direkt ausgeben.

## 6. Werkzeuge

| Werkzeug | Zweck |
|---|---|
| `get_site_info` | Website, Kontexte, Grenzen und eigene Rechte |
| `search_resources` | Suche nach Titel, Alias oder Inhalt |
| `get_resource_tree` | Ausschnitt des Ressourcenbaums |
| `get_resource` | Ressource mit Feldern, TVs, Blöcken und `revision` |
| `list_templates` | Templates mit TVs und erlaubten Werten |
| `list_blocks` | ContentBlocks-Katalog, passend zu Ressource oder Template |
| `create_resource` | Neue Ressource, immer unveröffentlicht |
| `update_resource` | Seitenfelder und TVs, nur die übergebenen |
| `edit_blocks` | Blöcke einfügen, ändern, verschieben, entfernen |
| `set_published` | Veröffentlichen oder zurückziehen |
| `request_image_upload` | Einmal-Link für Bilder |
| `get_upload_result` | Ergebnis eines Uploads |
| `list_media` | Bilder in einem Ordner |

Änderungen an bereits veröffentlichten Seiten sind sofort live, weil MODX keine Entwürfe kennt. `update_resource` und `edit_blocks` verlangen dort deshalb `confirm_live: true`. Die Werkzeugbeschreibung weist den Agenten an, vorher nachzufragen. Erzwingen kann der Server die Rückfrage nicht.

## 7. Anmeldung und Sicherheit

- **OAuth 2.1 mit PKCE.** Die Zustimmung ist eine Seite im MODX-Manager. Davor steht der normale MODX-Login samt seiner Sperren, ContentAgent sieht nie ein Passwort.
- **Registrierung von Agenten:** Client ID Metadata Documents (so meldet sich Claude Code) und dynamische Registrierung. Die Angaben einer Anwendung sind unbestätigt. Deshalb dürfen sich nur Hosts aus `contentagent.redirect_hosts` verbinden, Vorgabe `claude.ai` und `claude.com`, dazu Programme auf dem eigenen Rechner.
- **Tokens:** Zugriff 1 Stunde, Erneuerung 30 Tage mit Wechsel bei jeder Nutzung. In der Datenbank liegen nur Hashes. Wird ein Code oder ein altes Erneuerungs-Token ein zweites Mal verwendet, trennt ContentAgent die Verbindung.
- **HTTPS** ist Pflicht, ausgenommen `localhost`.
- **Rechte:** Jeder Aufruf läuft als angemeldeter Benutzer. Zusätzlich braucht er das neue Recht `contentagent_use`.
- **Manager-Seite:** Verbindungen ansehen und trennen, Protokoll. Jeder sieht die eigenen Einträge (Benutzermenü → KI-Agenten), mit `contentagent_manage` alle samt Verbindungsprüfung (Extras → ContentAgent). Beim Trennen verfallen auch offene Upload-Links.
- **Inhalte:** HTML Purifier entfernt Skripte und Event-Handler. Neue MODX-Tags werden abgelehnt, ausgenommen Links wie `[[~12]]`. Vorhandene Tags in unveränderten Blöcken bleiben erhalten.
- **Uploads:** Echter Dateityp wird geprüft, Token mit 256 Bit, nur der Hash gespeichert, gebunden an Benutzer und Ziel.
- **Gleichzeitige Aufrufe:** Änderungen an derselben Seite laufen nacheinander (Datenbank-Sperre je Seite). Sonst könnten zwei Aufrufe mit derselben `revision` einander überschreiben.
- **Protokoll:** Jeder Werkzeugaufruf wird mit Benutzer, Seite, Ergebnis und Kurzfassung gespeichert, ohne vollständige Inhalte.
- **Limits:** 120 Aufrufe je Benutzer und Minute, 2 MB je Anfrage, 100 Registrierungen je Stunde. Anmeldeversuche begrenzt MODX selbst.
- **Aufbewahrung:** Protokoll 180 Tage, Upload-Links 30 Tage. `Support/Cleanup` räumt einmal am Tag beim ersten Aufruf auf.

## 8. Datenmodell

| Tabelle | Inhalt |
|---|---|
| `contentagent_clients` | registrierte Anwendungen, erlaubte Rücksprungadressen |
| `contentagent_codes` | kurzlebige Anmeldecodes mit PKCE-Prüfwert |
| `contentagent_connections` | Benutzer, Anwendung, letzte Nutzung, Ablauf, Widerruf |
| `contentagent_tokens` | Token-Hashes einer Verbindung, Art, Ablauf |
| `contentagent_uploads` | Upload-Links als Hash, Benutzer, Ziel, Ablauf, Ergebnis |
| `contentagent_log` | Benutzer, Zeit, Werkzeug, Ressource, Kurzfassung der Änderung |

## 9. Risiken

| Risiko | Umgang |
|---|---|
| **Benutzerrechte ohne Manager-Sitzung.** Bestätigt: Ohne laufende Sitzung gibt MODX alle Rechte frei, auch anonym. | Gelöst: `Security/AgentModX` führt die Sitzung nur im Speicher, Rechte werden immer geprüft. Alle Endpunkte müssen diese Klasse statt `modX` verwenden. |
| **Andere Extras beim Speichern.** SEO Suite setzt ohne Formulardaten die Angaben zu Sitemap und Canonical zurück, der MODX-Prozessor alle nicht übergebenen TVs. | Gelöst und getestet. Weitere Extras, die beim Speichern `$_POST` lesen, vor dem Einsatz prüfen. |
| **OAuth-Discovery.** Die `.htaccess` des Kickstarts reicht `/.well-known/` nicht an MODX weiter. | Gelöst für Apache: Discovery-Adresse unter `assets/components/contentagent/oauth.php/` mit eigener `.htaccess`. Nginx braucht eine Serverregel (geprüft, siehe `docs/admin.md`). Die Verbindungsprüfung zeigt, was fehlt. |
| **Erreichbarkeit.** Claude verbindet sich aus der Cloud, per HTTPS auf Port 443. | Lokal mit Claude Code und MCP Inspector testen, mit claude.ai auf einem öffentlichen Dev-Host. Ein Passwortschutz per Basic Auth braucht eine Ausnahme für die Endpunkte. |
| **Ausgaben anderer Plugins.** ImageOptimOnUpload gibt bei API-Fehlern Text aus und würde die JSON-Antwort zerstören. | Ausgaben abfangen und ins MODX-Log schreiben. |
| **Speicherbedarf** bei Bildern mit 5000 px. | Gelöst: Gemessen sind bis zu 16 Byte je Pixel. ContentAgent hebt das Speicherlimit für diesen Aufruf bei Bedarf auf höchstens 1 GB an, sonst wird das Bild verständlich abgelehnt. |

## 10. Schritte

1. **Plan** (dieses Dokument)
2. **Extra und Lesen** (fertig): Docker-Testumgebung, Grundgerüst, Rechte-Test, lesende Funktionen, Anlegen und Bearbeiten mit ContentBlocks, Zuschnitte für vorhandene Bilder
3. **MCP-Server** (fertig): alle Werkzeuge außer Upload, mit Test-Token, Prüfung im MCP Inspector
4. **Bild-Upload** (fertig)
5. **OAuth und Manager-Seite** (fertig), dazu ein installierbares Testpaket `0.1.0-beta1`
6. **Härtung** (fertig: Limits, Aufbewahrung von Protokoll und Upload-Links), **Bildoptimierung, Anleitungen**, Transport-Paket. Nach dem Test mit claude.ai wird aus `1.0.0-rc1` die Version `1.0.0`

Pflichttests: fremder Kontext und fremde Ressourcengruppe, gesperrte Ressource, veraltete `revision`, unveränderte Nachbarblöcke, verschiedene Zuschnitte je Feld, Repeater und verschachtelte Layouts, abgelaufener und wiederverwendeter Upload-Link, falscher Dateityp, zu große Datei.
