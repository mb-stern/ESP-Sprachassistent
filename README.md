# ESP-Sprachassistent

Der ESP-Sprachassistent ist eine Firmware für das **Waveshare ESP32-S3-AUDIO-Board mit 16 MB Flash**. Er erkennt das Weckwort «Hey Symcon» lokal. Nach der Aktivierung verbindet er sich für das Sprachgespräch über das Internet mit der **OpenAI-API**. Dafür braucht er einen eigenen API-Schlüssel. Ein zusätzlicher Sprachserver im Heimnetz ist nicht nötig.

Die Haussteuerung verbindet sich optional über **MCP (Model Context Protocol)** mit der eigenen Symcon-Installation. Für diese Integration verwenden wir den nativen MCP-Server der **Rust-Version von Symcon** unter **Kern-Instanzen → MCP**. Dort wird der Token mit den gewünschten Rechten eingerichtet. Die MCP-Adresse und der Token gehören ins ESP-Webinterface. [Symcon zur MCP-Schnittstelle](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/ki-agenten/mcp-server/)

Der Lautsprecher sucht Musik in Plex, LMS und Radio Browser. Er kann selbst abspielen oder freigegebene Sonos-Geräte, LMS-Radios und Bose SoundTouch ansteuern. Das optionale **Symcon-Modul** bringt diese Suche und die Wiedergabesteuerung als Musik-Kachel in Symcon. Quelle und Ausgabe werden auf dem ESP gespeichert und auch von der Sprachsteuerung verwendet.

## Verwendeter Lautsprecher

Für dieses Projekt verwenden wir das runde **Waveshare ESP32-S3-AUDIO-Board** mit Acrylabdeckung und kleinem angeschlossenem Lautsprecher. Das Board hat zwei digitale Mikrofone, einen RGB-LED-Ring, 16 MB Flash und 8 MB PSRAM. USB-C dient zur Stromversorgung und zum Flashen. Die angebotenen BIN-Dateien sind für dieses Audio-Board gebaut. [Produktseite](https://www.waveshare.com/esp32-s3-audio-board.htm) · [Waveshare-Dokumentation](https://docs.waveshare.com/ESP32-S3-AUDIO-Board)

## Firmware auf einen neuen Lautsprecher installieren

1. Unter [GitHub Releases](https://github.com/mb-stern/ESP-Sprachassistent/releases) das USB-Vollimage `symcon-speaker-beta-<Version>.bin` für das Waveshare-Board herunterladen.
2. Das Board mit einem USB-Datenkabel verbinden. Im [Espressif Flash Download Tool](https://www.espressif.com/en/support/download/other-tools) **ESP32-S3** und den passenden COM-Port auswählen. Das Vollimage als einzigen Eintrag bei **`0x0`** aktivieren und flashen. Falls der Flashmodus nicht automatisch startet, **BOOT** gedrückt halten, **RESET** kurz drücken und danach **BOOT** loslassen.
3. Den ESP neu starten. Das Setup-WLAN öffnen und das Heim-WLAN einrichten. Nach dem Verbinden zeigt das Setup die neue IPv4-Adresse. Das Webinterface unter dieser Adresse öffnen und dort OpenAI-Schlüssel, bei Bedarf Symcon-MCP und die gewünschten Musikquellen einrichten.

Für laufende Lautsprecher bietet **Firmware-Update** im ESP-Webinterface WLAN-Updates an. Die App-BIN `*-app.bin` und `ota-release.json` bilden das OTA-Paket. Ab Beta 0.40.5 ist die [GitHub-OTA-Adresse](https://mb-stern.github.io/ESP-Sprachassistent/ota/ota-release.json) voreingestellt. Lautsprecher mit dem bisherigen Nextcloud-Feed wechseln nach dem einmaligen Übergangsupdate automatisch zu GitHub, sobald Manifest und App-BIN dort verfügbar sind.

## Symcon-Modul installieren

In Symcon unter **Kern-Instanzen → Modules** das Repository `https://github.com/mb-stern/ESP-Sprachassistent.git` hinzufügen. Für Modul 0.2.23 den Zweig `development` wählen und **Auf Aktualisierung prüfen** anklicken.

1. Nach der WLAN-Einrichtung das **Web-Passwort** am ESP setzen. Für die Kopplung muss Beta 0.50.79 oder neuer auf dem Gerät laufen.
2. In Symcon **ESP-Sprachassistent Discovery** unter **Discovery-Instanzen** öffnen. Das Gerät auswählen und seine Instanz anlegen oder öffnen. Pro ESP eine Instanz verwenden. Bei getrennten Netzen die ESP-IPv4-Adresse manuell eintragen.
3. Das Web-Passwort in der Geräteinstanz eintragen und die Änderung übernehmen. **ESP koppeln** wählen. Symcon registriert den Webhook automatisch. Nach einigen Sekunden **Kopplung prüfen** wählen. Falls die Rückmeldung ausbleibt, die lokale IPv4-Adresse von Symcon mit HTTP-Port eintragen und nochmals koppeln. Der Standardport ist 3777.
4. Die normalen Einstellungen wie Standort, Sprache und Lautstärke in der Geräteinstanz ändern. Auf Symcon 7.1 gibt es dafür eine gemeinsame Schaltfläche. Ab Symcon 8.1 werden die Änderungen beim Bearbeiten übernommen. OpenAI- und MCP-Schlüssel im ESP-Webinterface verwalten.
5. Die **Musikzentrale** in der Visualisierung öffnen. Über **Diesen ESP für die Musikzentrale bevorzugen** kannst du den ESP für die Kachel auswählen. Ohne Auswahl verwendet das Modul die konfigurierte Instanz mit der kleinsten ID. Musikquellen und freigegebene Wiedergabeziele kommen vom ausgewählten ESP.

Die Kachel setzt Symcon 7.1 oder neuer voraus und läuft auch mit der bisherigen Musik-Webschnittstelle ab Beta 0.40.4. Kopplung und Gerätekonfiguration verwenden die lokale HTTP-Verbindung und brauchen die private IPv4-Adresse von Symcon.

## Bedienung

- Eine oder mehrere Suchquellen speichern und die Suche bei Bedarf auf Interpret, Album, Titel oder Radiosender eingrenzen. Interpret und Album öffnen die nächste Ebene. Alben und Interpreten lassen sich auch zufällig abspielen.
- Freigegebene Ausgaben eines Systems auswählen. Die Firmware prüft die Gruppierung und führt die Wiedergabe aus.
- **Aktuelle Wiedergabe** steht oben. Die sichtbare Kachel liest ab Firmware Beta 0.50.24 den zuletzt vom ESP empfangenen Wiedergabestatus im Sekundentakt. Ältere Firmware-Versionen werden alle fünf Sekunden abgefragt. Ab Beta 0.50.25 erscheinen laufende Sonos- und LMS-Gruppen gemeinsam. «Lautsprecher und Lautstärken» öffnet die Raumwahl und die Einzelregler. In der Trefferliste einen Eintrag auswählen und über die gemeinsamen Schaltflächen abspielen.
- Die Kachel zeigt ab Firmware Beta 0.50.4 verfügbare Cover unter **Aktuelle Wiedergabe**. Solange der ESP ein aktives Gespräch meldet, wartet sie mit neuen Cover-Anfragen an den ESP. Ab Beta 0.50.5 stehen Lautstärke und Wiedergabebefehle direkt beim jeweiligen freigegebenen Gerät, auch bei Wiedergabe aus einer anderen App. Bei Sonos und LMS betrifft der Transport die angezeigte Gruppe, wenn alle zugehörigen Geräte freigegeben sind.
- Ein Klick aufs Cover öffnet die Detailansicht für diesen Lautsprecher über die ganze Kachel. Das Schliesskreuz oder Escape führt zurück zur Übersicht.
- **Alles** zeigt die Treffer nach Alben, Interpreten, Titeln und Radiosendern. **Mehr anzeigen** öffnet die gewählte Rubrik und lädt dort weitere Treffer nach.

Für Symcon-Skripte stehen `ESPVOICE_PlayRadio($InstanzID)` und `ESPVOICE_ControlPlayback($InstanzID, 'stop')` zur Verfügung. Weitere Steuerbefehle sind `pause`, `resume`, `previous` und `next`.

Die drei Zweige betreffen die Modulverteilung. Firmware-BINs und der OTA-Kanal werden separat bereitgestellt.
