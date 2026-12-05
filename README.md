# Sprachassistent

Symcon per Sprache über MCP bedienen, lokale Musik aus Plex und LMS abspielen und Webradio über Radio Browser hören. Die Musikzentrale steuert Sonos, LMS und Bose SoundTouch direkt aus Symcon.

Der ESP-Sprachassistent ist eine Firmware für das **Waveshare ESP32-S3-AUDIO-Board mit 16 MB Flash**. Er erkennt das Weckwort «Hey Symcon» lokal. Nach der Aktivierung verbindet er sich für das Sprachgespräch über das Internet mit der **OpenAI-API**. Dafür braucht er einen eigenen API-Schlüssel. Ein zusätzlicher Sprachserver im Heimnetz ist nicht nötig.

Die Haussteuerung verbindet sich optional über **MCP (Model Context Protocol)** mit der eigenen Symcon-Installation. Für diese Integration verwenden wir den nativen MCP-Server der **Rust-Version von Symcon** unter **Kern-Instanzen → MCP**. Dort wird der Token mit den gewünschten Rechten eingerichtet. Die MCP-Adresse und der Token gehören ins ESP-Webinterface. [Symcon zur MCP-Schnittstelle](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/ki-agenten/mcp-server/)

Die **Musikzentrale** sucht Musik in Plex, LMS und Radio Browser und steuert freigegebene Sonos-Geräte, LMS-Radios und Bose SoundTouch. Gekoppelte ESP-Lautsprecher leiten Sprachbefehle für Musik an dieselbe Musikzentrale weiter. Seit Beta 0.50.83 ist der ESP selbst ein Ziel für Sprachantworten.

## Verwendeter Lautsprecher

Für dieses Projekt verwenden wir das runde **Waveshare ESP32-S3-AUDIO-Board** mit Acrylabdeckung und kleinem angeschlossenem Lautsprecher. Das Board hat zwei digitale Mikrofone, einen RGB-LED-Ring, 16 MB Flash und 8 MB PSRAM. USB-C dient zur Stromversorgung und zum Flashen. Die angebotenen BIN-Dateien sind für dieses Audio-Board gebaut. [Produktseite](https://www.waveshare.com/esp32-s3-audio-board.htm) · [Waveshare-Dokumentation](https://docs.waveshare.com/ESP32-S3-AUDIO-Board)

## Firmware auf einen neuen Lautsprecher installieren

1. Unter [GitHub Releases](https://github.com/mb-stern/ESP-Sprachassistent/releases) das USB-Vollimage `symcon-speaker-beta-<Version>.bin` für das Waveshare-Board herunterladen.
2. Das Board mit einem USB-Datenkabel verbinden. Im [Espressif Flash Download Tool](https://www.espressif.com/en/support/download/other-tools) **ESP32-S3** und den passenden COM-Port auswählen. Das Vollimage als einzigen Eintrag bei **`0x0`** aktivieren und flashen. Falls der Flashmodus nicht automatisch startet, **BOOT** gedrückt halten, **RESET** kurz drücken und danach **BOOT** loslassen.
3. Den ESP neu starten. Das Setup-WLAN öffnen und das Heim-WLAN einrichten. Nach dem Verbinden zeigt das Setup die neue IPv4-Adresse. Das Webinterface unter dieser Adresse öffnen und dort OpenAI-Schlüssel, bei Bedarf Symcon-MCP einrichten.

Für laufende Lautsprecher bietet **Firmware-Update** im ESP-Webinterface WLAN-Updates an. Die App-BIN `*-app.bin` und `ota-release.json` bilden das OTA-Paket. Ab Beta 0.40.5 ist die [GitHub-OTA-Adresse](https://mb-stern.github.io/ESP-Sprachassistent/ota/ota-release.json) voreingestellt. Lautsprecher mit dem bisherigen Nextcloud-Feed wechseln nach dem einmaligen Übergangsupdate automatisch zu GitHub, sobald Manifest und App-BIN dort verfügbar sind.

## Symcon-Modul installieren

In **Kern-Instanzen → Modules** beim Repository `https://github.com/mb-stern/ESP-Sprachassistent.git` den Zweig `development` wählen. Mit **Auf Aktualisierung prüfen** die verfügbare Modulversion anzeigen.

In der **Gerätekonfiguration** eines gekoppelten ESP unter **Einstellungen von ESP übernehmen** den Quell-ESP wählen. Mit Modul 0.2.68, Ziel-Firmware 0.50.90 und Quell-Firmware ab 0.50.89 werden auch Sprachausgabe, OpenAI-Schlüssel, MCP-Einstellungen und die Nextcloud-Links für Test-OTA und Diagnose übernommen. Der Gerätename und der Raum stammen vom Ziel-ESP.

Bei der **Ersteinrichtung** am Handy nach dem WLAN zuerst Name und Raum eingeben und danach den Quell-ESP auswählen. Beim Anlegen des neuen ESP in der **Symcon-Discovery** startet die Übernahme nach der Kopplung. Für eine bereits angelegte Instanz steht unter **ESP-Geräteeinstellungen** die Bestätigung bereit, nachdem im ESP-Webinterface eine Übernahme vorbereitet wurde.

### Musikzentrale

1. Im Objektbaum einmal die Instanz **Musikzentrale** anlegen.
2. **Im lokalen Netz suchen** wählen. Erreichbare Plex- und LMS-Server ohne zusätzliche Zugangsdaten sowie erkannte Sonos-, LMS- und Bose-SoundTouch-Player werden automatisch aktiviert. In den Listen **Musikserver** und **Player** wirkt die Checkbox **Aktiv** sofort. Die offene Kachel wird direkt aktualisiert.
3. Mit dem Stift in der Zeile den jeweiligen Server oder Player bearbeiten. Beim Speichern eines Servers wird die Verbindung geprüft. Gespeicherte Serverzugänge lassen sich in ihrer Zeile löschen. Über **+** einen Server oder einen Sonos- oder Bose-Player von Hand hinzufügen. Radio Browser ist bereits als Quelle verfügbar.
4. In der Visualisierung die **Musikzentrale** öffnen und gewünschte Quellen und Ausgaben wählen. Bei Symcon-Kacheln, die du früher manuell platziert hast, kannst du die neue Instanz als Kachel auswählen.

Alben und Titel zeigen in der Suche ihre Cover aus LMS oder Plex. Radiosender zeigen das Logo aus Radio Browser, sofern verfügbar. Bei leerem Suchfeld zeigt **Zuletzt gehört** die jüngsten Starts aus der Musikzentrale und verfügbare zuletzt gehörte Alben der ausgewählten Musikserver. Ein Tipp aufs Album öffnet dessen Titel. **▶** startet die Wiedergabe auf der gewählten Ausgabe.

Die Anzeige hält geladene Bilder bis zu 24 Stunden im Browser vor. Symcon hält kleine Vorschaubilder zusätzlich im Arbeitsspeicher bereit, wenn der Browser das Speichern einschränkt.

Mit **☆** kannst du Sender, Alben und Playlists unten bei **Favoriten** speichern. **★** entfernt einen Eintrag. Im Suchfilter **Playlist** kannst du auch mit leerem Suchfeld die Musik-Playlists aus LMS und Plex auflisten. Der Play-Knopf verwendet die gewählte Ausgabe.

LMS lädt eine eigene Playlist auf einem zugehörigen LMS-Player komplett. Bei Wiedergabe über die Modul-Warteschlange gelten die ersten 50 Titel. Die Kachel zeigt diesen Hinweis bei längeren Playlists an.

Die Musikzentrale sucht und steuert direkt vom Symcon-Server aus. Für diese Funktionen kann der ESP ausgeschaltet bleiben. Der ausgewählte Player muss den Audiostream im Netzwerk erreichen können. Bei geschütztem LMS dient ein Player desselben Servers als Ausgabe. Bose SoundTouch verwendet eine direkte HTTP-Quelle und wird einzeln angesteuert. Sonos und LMS unterstützen ihre jeweiligen Gruppen. Bei Plex enthalten direkte Dateilinks zum ausgewählten Player den Plex-Token. Die Kachel selbst erhält weder Dateilinks noch Zugangsdaten.

### ESP-Geräte

Nach der WLAN-Einrichtung die ESP-Discovery unter **Discovery-Instanzen** öffnen und die Geräteinstanz anlegen. Symcon startet die Kopplung nach dem Anlegen oder nach dem Übernehmen einer manuell eingetragenen ESP-Adresse. Symcon ermittelt seine lokale Adresse, richtet den Webhook ein und zeigt den Kopplungsstatus in der Instanz. Ist am ESP ein Web-Passwort gesetzt, dieses in der Instanz eintragen und übernehmen.

Unter **OpenAI und MCP** siehst du pro gekoppeltem ESP die Ergebnisse der Verbindungsprüfungen. Mit **Speichern und Verbindungen prüfen** prüfst du auch bereits hinterlegte Zugänge. Leere Schlüsselfelder behalten die am ESP gespeicherten Werte. Der ESP prüft MCP lesend. Die OpenAI-Schlüsselprüfung fragt ab Firmware 0.50.84 die Modellliste ohne Sprachaufnahme ab. Ältere Firmware zeigt **Speichern und MCP prüfen**.

Gekoppelte ESPs verwenden die Musikzentrale für Musik-Sprachbefehle. Die Musikzentrale gleicht ihre freigegebenen Player mit jedem ESP ab. In der jeweiligen ESP-Instanz kannst du das Ziel für Sprachantworten und die Stummschaltung während des Gesprächs einstellen.

### LMS-Sprachausgabe

In der Konfiguration der ESP-Sprachassistent-Instanz unter **LMS-Sprachausgabe** auf **PCM-Plugin herunterladen (ZIP)** klicken. Eine Installation pro LMS-Server genügt.

1. ZIP entpacken und den Ordner `ESPSprachassistentPCM` in das `Plugins`-Verzeichnis des LMS-Servers kopieren. Die Verzeichnisse stehen in LMS unter **Einstellungen → Informationen**.
2. LMS neu starten und unter **Einstellungen → Plugins** prüfen, ob **ESP Sprachassistent – PCM** aktiv ist.
3. Den LMS-Player in der Musikzentrale freigeben und in den ESP-Geräteeinstellungen unter **Sprachantwort ausgeben auf** auswählen.

Ist Version 0.1.2 bereits auf dem LMS-Server aktiv, kannst du sie weiterverwenden.

Die Geräteinstanz zeigt den installierten Firmwarestand und den Verbindungsstatus. Unter **Firmware-Update** kannst du reguläre Updates und Nextcloud-Testversionen prüfen und installieren. Der reguläre Kanal ist in der Firmware fest auf GitHub eingestellt. Für Testversionen kannst du einen optionalen HTTPS-Freigabelink zum Ordner oder die direkte Adresse zu `ota-test.json` eintragen. Unter **Nextcloud-Diagnose** kannst du eine separate Freigabe für Diagnose-Uploads hinterlegen.

Jeder gekoppelte ESP stellt automatisch eine eigene Gerätekachel bereit. In der **Gerätekonfiguration** werden Änderungen direkt übernommen. **Firmware-Update** prüft und installiert reguläre Updates und Testversionen und zeigt den Fortschritt. Verbindungsstatus und Weckwortprüfungen aktualisieren sich automatisch. Als Symcon-Administrator kannst du in der Kachel auch neue Zugangsdaten und optionale Nextcloud-Freigaben eintragen. Zum Bearbeiten werden leere Felder angezeigt.

## AirPlay

**Im lokalen Netz suchen** erkennt AirPlay-Audioempfänger per Bonjour. Gefundene Geräte werden in der Playerliste aktiviert und erscheinen in der Musikkachel unter **Ausgabe → AirPlay**. Bereits gespeicherte Namen und Freigaben werden beim erneuten Suchen übernommen. Die Audio-URLs kommen aus den bereits eingerichteten Musikquellen.

Die Musikzentrale liefert AirPlay für Windows x64 sowie Linux x64 und ARM64 (glibc ab 2.28) in `libs/airplay` mit. Beim ersten Gebrauch entpackt Symcon das passende Paket ins eigene Datenverzeichnis. Dafür sind keine Internetverbindung, keine Python-Installation und kein separater Dienst nötig.

Pro Wiedergabe lässt sich ein AirPlay-Empfänger wählen. Die Kachel bietet Start, Stopp, Titelwechsel und Lautstärke für die von der Musikzentrale gestartete Wiedergabe. Manche Empfänger verlangen vor der ersten Wiedergabe eine Kopplung. Der erste Live-Test verwendete einen LMS-MP3-Titel auf Sonos Büro.

Bei Musik aus LMS und Plex sendet die Musikzentrale das Albumcover aus der Musikkachel als JPEG an AirPlay-Empfänger, die Cover-Metadaten unterstützen. Fehlt das Bild oder antwortet der Musikserver beim Bildabruf zu spät, läuft der Titel ohne Cover.

Die Apple-TV-Wiedergabe verwendet die AirPlay-Kopplung mit PIN und PTP. Der enthaltene Decoder unterstützt MP3, WAV, FLAC und Ogg Vorbis. Für den PTP-Takt muss Symcon lokal UDP 319 und 320 belegen können. Unter Linux hängt das von den Berechtigungen des Symcon-Dienstes ab.

## Bedienung

- Eine oder mehrere Suchquellen speichern und die Suche bei Bedarf auf Interpret, Album, Titel oder Radiosender eingrenzen. Interpret und Album öffnen die nächste Ebene. Alben und Interpreten lassen sich auch zufällig abspielen.
- Freigegebene Ausgaben eines Systems auswählen. Die Firmware prüft die Gruppierung und führt die Wiedergabe aus.
- **Aktuelle Wiedergabe** steht oben. Die Musikzentrale fragt aktive Player regelmässig ab, auch wenn die Wiedergabe in einer anderen App gestartet wurde. Sonos- und LMS-Gruppen erscheinen gemeinsam. «Lautsprecher und Lautstärken» öffnet die Raumwahl und die Einzelregler. In der Trefferliste kann die Wiedergabe direkt beim Treffer gestartet werden.
- Verfügbare Albumcover erscheinen unter **Aktuelle Wiedergabe**. Bei Sonos und LMS betrifft der Transport die angezeigte Gruppe, wenn alle zugehörigen Geräte freigegeben sind. Die Gruppenlautstärke kann auf den leisesten Player angeglichen werden.
- Ein Klick aufs Cover öffnet die Detailansicht für diesen Lautsprecher über die ganze Kachel. Das Schliesskreuz oder Escape führt zurück zur Übersicht.
- **Alles** zeigt die Treffer nach Alben, Interpreten, Titeln und Radiosendern. **Mehr anzeigen** öffnet die gewählte Rubrik und lädt dort weitere Treffer nach.

Für Symcon-Skripte stehen `MUSIKZENTRALE_PlayRadio($InstanzID)` und `MUSIKZENTRALE_ControlPlayback($InstanzID, 'stop')` zur Verfügung. Weitere Steuerbefehle sind `pause`, `resume`, `previous` und `next`.

Die drei Zweige betreffen die Modulverteilung. Firmware-BINs und der OTA-Kanal werden separat bereitgestellt.
