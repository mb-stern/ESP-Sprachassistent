# ESP-Sprachassistent

Der ESP erkennt «Hey Symcon» lokal und führt Sprachgespräche über OpenAI. Zur Haussteuerung kannst du einen kompatiblen MCP-Server anbinden. Der Assistent funktioniert auch ohne Musikzentrale.

Für Sprachgespräche benötigt der ESP einen OpenAI-API-Schlüssel. Für die Haussteuerung kannst du den nativen MCP-Server von Symcon unter **Kern-Instanzen → MCP** einrichten. MCP-Adresse und Token lassen sich bei einem gekoppelten ESP in Symcon unter **OpenAI und MCP** hinterlegen. [Symcon zur MCP-Schnittstelle](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/ki-agenten/mcp-server/)

## Verwendeter Lautsprecher

Für dieses Projekt verwenden wir das runde **Waveshare ESP32-S3-AUDIO-Board** mit Acrylabdeckung und kleinem angeschlossenem Lautsprecher. Das Board hat zwei digitale Mikrofone, einen RGB-LED-Ring, 16 MB Flash und 8 MB PSRAM. USB-C dient zur Stromversorgung und zum Flashen. Die angebotenen BIN-Dateien sind für dieses Audio-Board gebaut. [Produktseite](https://www.waveshare.com/esp32-s3-audio-board.htm) · [Waveshare-Dokumentation](https://docs.waveshare.com/ESP32-S3-AUDIO-Board)

## Firmware auf einen neuen Lautsprecher installieren

1. Unter [GitHub Releases](https://github.com/mb-stern/ESP-Sprachassistent/releases) das USB-Vollimage `symcon-speaker-beta-<Version>.bin` für das Waveshare-Board herunterladen.
2. Das Board mit einem USB-Datenkabel verbinden. Im [Espressif Flash Download Tool](https://www.espressif.com/en/support/download/other-tools) **ESP32-S3** und den passenden COM-Port auswählen. Das Vollimage als einzigen Eintrag bei **`0x0`** aktivieren und flashen. Falls der Flashmodus nicht automatisch startet, **BOOT** gedrückt halten, **RESET** kurz drücken und danach **BOOT** loslassen.
3. Den ESP neu starten. Das Setup-WLAN öffnen und das Heim-WLAN einrichten. Nach dem Verbinden zeigt das Setup die neue IPv4-Adresse. Das Webinterface unter dieser Adresse öffnen und dort OpenAI-Schlüssel, bei Bedarf Symcon-MCP einrichten.

Bei gekoppelten Geräten lassen sich Updates über die ESP-Instanz prüfen. Die Repository-Umbenennung ändert bestehende Firmware nicht. Beta 0.50.96 verwendet für reguläre Updates weiterhin den bisherigen Pfad unter Musik-und-Sprache. Der Nextcloud-Testkanal ist davon unabhängig.

## Symcon-Modul installieren

In **Kern-Instanzen → Modules** beim Repository `https://github.com/mb-stern/ESP-Sprachassistent.git` den Zweig `development` wählen. In Symcon erscheint die Bibliothek als **ESP-Sprachassistent**. Mit **Auf Aktualisierung prüfen** die verfügbare Modulversion anzeigen.

In der **Gerätekonfiguration** eines gekoppelten ESP unter **Einstellungen von ESP übernehmen** den Quell-ESP wählen. Mit Modul 0.2.68, Ziel-Firmware 0.50.90 und Quell-Firmware ab 0.50.89 werden auch Sprachausgabe, OpenAI-Schlüssel, MCP-Einstellungen und die Nextcloud-Links für Test-OTA und Diagnose übernommen. Der Gerätename und der Raum stammen vom Ziel-ESP.

Bei der **Ersteinrichtung** am Handy nach dem WLAN zuerst Name und Raum eingeben und danach den Quell-ESP auswählen. Beim Anlegen des neuen ESP in der **Symcon-Discovery** startet die Übernahme nach der Kopplung. Für eine bereits angelegte Instanz steht unter **ESP-Geräteeinstellungen** die Bestätigung bereit, nachdem im ESP-Webinterface eine Übernahme vorbereitet wurde.

## Wechsel von Musik und Sprache

Vor dem Wechsel ein Symcon-Backup erstellen und die Instanz-IDs notieren. Zuerst die bestehende Bibliothek über ESP-Sprachassistent auf development aktualisieren. Anschliessend Musikzentrale auf development hinzufügen. Die alte und die neue Musikzentrale dürfen wegen der identischen Modul-GUID nicht gleichzeitig geladen werden. Während des Wechsels kann die bisherige Musikinstanz vorübergehend als unbekannt erscheinen. Die Instanz und ihre Kachel behalten, keine zweite Instanz erstellen. Nach dem Laden beider Bibliotheken dieselbe Instanz-ID, Player, Favoriten und ESP-Verknüpfungen prüfen.

### ESP-Geräte

Nach der WLAN-Einrichtung die ESP-Discovery unter **Discovery-Instanzen** öffnen und die Geräteinstanz anlegen. Symcon startet die Kopplung nach dem Anlegen oder nach dem Übernehmen einer manuell eingetragenen ESP-Adresse. Symcon ermittelt seine lokale Adresse, richtet den Webhook ein und zeigt den Kopplungsstatus in der Instanz. Ist am ESP ein Web-Passwort gesetzt, dieses in der Instanz eintragen und übernehmen.

Unter **OpenAI und MCP** siehst du pro gekoppeltem ESP die Ergebnisse der Verbindungsprüfungen. Mit **Speichern und Verbindungen prüfen** prüfst du auch bereits hinterlegte Zugänge. Leere Schlüsselfelder behalten die am ESP gespeicherten Werte. Der ESP prüft MCP lesend. Die OpenAI-Schlüsselprüfung fragt ab Firmware 0.50.84 die Modellliste ohne Sprachaufnahme ab. Ältere Firmware zeigt **Speichern und MCP prüfen**.

### Optionale Musikzentrale

Im Feld **Musikzentrale** wählst du pro ESP **Keine**, die automatische Zuordnung oder die aktive Instanz der [Musikzentrale](https://github.com/mb-stern/Musikzentrale/tree/development). Automatisch verwendet wie bisher die erste Musikzentrale. Mit **Keine** werden Musikbefehle und der automatische Playerabgleich getrennt. Bereits gespeicherte Sprachziele am ESP bleiben erhalten.

Ohne angebundene Zentrale kannst du über **Sprachlautsprecher suchen** Sonos, Bose SoundTouch und Player frei zugänglicher LMS-Server im Heimnetz finden. Erst **Gefundene Sprachziele übernehmen** ersetzt die bisherige Liste. Bei geschütztem LMS die Musikzentrale mit den Serverzugangsdaten verwenden. Wähle danach die Sprachausgabe und die Stummschaltung im jeweiligen ESP. AirPlay steht nur als Musikausgabe zur Verfügung.

### LMS-Sprachausgabe

In der Konfiguration der ESP-Sprachassistent-Instanz unter **LMS-Sprachausgabe** auf **PCM-Plugin herunterladen (ZIP)** klicken. Eine Installation pro LMS-Server genügt.

1. ZIP entpacken und den Ordner `ESPSprachassistentPCM` in das `Plugins`-Verzeichnis des LMS-Servers kopieren. Die Verzeichnisse stehen in LMS unter **Einstellungen → Informationen**.
2. LMS neu starten und unter **Einstellungen → Plugins** prüfen, ob **ESP Sprachassistent – PCM** aktiv ist.
3. Den LMS-Player über die Lautsprechersuche finden oder in der Musikzentrale freigeben und in den ESP-Geräteeinstellungen unter **Sprachantwort ausgeben auf** auswählen.

Ist Version 0.1.2 bereits auf dem LMS-Server aktiv, kannst du sie weiterverwenden.

Die Geräteinstanz zeigt den installierten Firmwarestand und den Verbindungsstatus. Unter **Firmware-Update** kannst du reguläre Updates und Nextcloud-Testversionen prüfen und installieren. Der reguläre Kanal ist in der Firmware fest auf GitHub eingestellt. Für Testversionen kannst du einen optionalen HTTPS-Freigabelink zum Ordner oder die direkte Adresse zu `ota-test.json` eintragen. Unter **Nextcloud-Diagnose** kannst du eine separate Freigabe für Diagnose-Uploads hinterlegen.

Jeder gekoppelte ESP stellt automatisch eine eigene Gerätekachel bereit. In der **Gerätekonfiguration** werden Änderungen direkt übernommen. **Firmware-Update** prüft und installiert reguläre Updates und Testversionen und zeigt den Fortschritt. Verbindungsstatus und Weckwortprüfungen aktualisieren sich automatisch. Als Symcon-Administrator kannst du in der Kachel auch neue Zugangsdaten und optionale Nextcloud-Freigaben eintragen. Zum Bearbeiten werden leere Felder angezeigt.

## Unterstützung

[Weiterentwicklung über PayPal unterstützen](https://paypal.me/mbstern)
