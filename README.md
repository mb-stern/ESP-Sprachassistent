# ESP-Sprachassistent

Für die Instanzkonfiguration mit Passwortfeldern wird Symcon ab 8.1 benötigt.

Der ESP erkennt «Hey Symcon» lokal. Für das anschliessende Sprachgespräch benötigt er eine Internetverbindung und einen eigenen OpenAI-API-Schlüssel. Über einen kompatiblen MCP-Server kannst du zusätzlich dein Zuhause abfragen und steuern.

**Die Musikzentrale ist optional.** Auch ohne sie kann der Assistent über den Lautsprecher am ESP, Sonos, Bose SoundTouch oder einen LMS-Player antworten. Wenn du Musik aus deiner Bibliothek oder Webradio per Sprache auswählen und steuern möchtest, verbindest du den ESP mit der separaten [Musikzentrale](https://github.com/mb-stern/Musikzentrale/tree/development).

## OpenAI-Modelle

Ab Firmware 0.50.114 findest du unter **Zentrale Konfiguration → OpenAI** die Modellauswahl für alle gekoppelten ESPs. Für Gespräche ist GPT-Live-1.1 voreingestellt. Ab Modul 0.3.22 ist für alle drei Funktionen die automatische Wahl des günstigsten unterstützten Modells voreingestellt. Du kannst vor dem Firmware-Update eine feste Auswahl speichern. Die Preisvergleiche beziehen sich auf die jeweils erste Modelloption. Bei der Websuche kommt die gleiche Suchgebühr hinzu. Speichere Änderungen wie gewohnt in Symcon. Laufende Gespräche bleiben unberührt. GPT-Transcribe prüft weiterhin das Weckwort, sofern die OpenAI-Prüfung eingeschaltet ist.

Die ESPs prüfen den Modellkatalog nach dem WLAN-Verbindungsaufbau und danach täglich. Fällt eine Modellfreigabe weg, nutzt der betroffene ESP nach Möglichkeit eine kompatible, höchstens gleich teure Alternative. Die zentrale Vorgabe bleibt erhalten. Abweichungen erscheinen beim erneuten Öffnen der Konfiguration. Die [OpenAI-Preise](https://developers.openai.com/api/docs/pricing) sind Richtwerte und werden mit dem Modul aktualisiert.

## Unterstützte Lautsprecher

Die gemeinsame Firmware erkennt beim Start automatisch, welches der beiden Waveshare-Boards angeschlossen ist. Du musst beim Installieren kein Hardwareprofil auswählen.

| Gerät | Gespräch starten und beenden | Statusanzeige |
| --- | --- | --- |
| [Waveshare ESP32-S3-AUDIO-Board](https://docs.waveshare.com/ESP32-S3-AUDIO-Board) mit angeschlossenem Lautsprecher | **BOOT** kurz drücken | RGB-LED-Ring |
| [Waveshare ESP32-S3-Touch-LCD-1.85B](https://docs.waveshare.com/ESP32-S3-Touch-LCD-1.85B) mit rundem Touchdisplay und kleinem Lautsprecher | Auf **Sprechen** oder **Beenden** tippen | Gesprächsstatus auf dem Display |

Beide Geräte lassen sich auch mit «Hey Symcon» wecken. **Beim 1.85B startet ein kurzer Druck auf BOOT das Gerät neu.** Halte BOOT rund drei Sekunden gedrückt und lass die Taste los, um das Setup-WLAN zu öffnen.

## Firmware per Sprache aktualisieren

Mit Firmware 0.50.117 und Modul 0.3.23 fragt «Hey Symcon, gibt es Updates?» die reguläre GitHub-Version und die eingerichtete Nextcloud-Testversion ab. Für weitere gekoppelte ESPs prüft Symcon die Quellen jedes Geräts einzeln. Die Suche startet keine Installation.

- «Installiere die Testversion von Nextcloud hier.»
- «Installiere das reguläre Update im Büro.»
- «Installiere die Testversion auf allen Lautsprechern.»

Jeder ESP verwendet seinen eigenen Link und installiert nur eine neuere, passende Version. Andere freie Geräte können sofort mit dem Update beginnen. Der angesprochene ESP wartet bis zum Ende des Gesprächs. Den Neustart kannst du in der Kachel prüfen. Sprachbefehle können Updates auf allen gekoppelten Geräten auslösen, ohne separate Benutzeranmeldung.

Bei nur einem ESP findest du die Modellauswahl direkt unter **OpenAI** am Gerät. Ab zwei ESPs erscheint die zentrale Konfiguration.

## Firmware installieren und WLAN einrichten

1. Unter [GitHub Releases](https://github.com/mb-stern/ESP-Sprachassistent/releases) das USB-Vollimage `symcon-speaker-beta-<Version>.bin` herunterladen. Die Unterstützung für das 1.85B beginnt mit Beta 0.50.87. Ältere Images sind nur für das Audio-Board ausgelegt.
2. Das Board mit einem USB-Datenkabel verbinden. Im [Espressif Flash Download Tool](https://www.espressif.com/en/support/download/other-tools) **ESP32-S3** und den passenden COM-Port auswählen. Das Vollimage als einzigen Eintrag bei **`0x0`** aktivieren und flashen. Beim Audio-Board kannst du den Flashmodus bei Bedarf manuell starten. Halte **BOOT** gedrückt, drücke kurz **RESET** und lass dann **BOOT** los.
3. Den ESP neu starten, mit dem Setup-WLAN verbinden und das Heim-WLAN einrichten. Das Webinterface unter der angezeigten IPv4-Adresse öffnen.
4. Gerätenamen und Raum eingeben. Anschliessend kannst du den ESP neu einrichten oder unter **Einstellungen übernehmen von** einen vorhandenen Lautsprecher auswählen.

Für die direkte Übernahme muss der bisherige ESP eingeschaltet und im Heimnetz erreichbar sein und mindestens Beta 0.50.91 verwenden. Falls ein Web-Passwort gesetzt ist, gib es ein und wähle **Übernehmen**. Die Übernahme umfasst auch den OpenAI-Schlüssel, die MCP-Zugangsdaten und die Nextcloud-Links. Name und Raum des neuen ESP bleiben erhalten. Dafür brauchst du noch keine Symcon-Instanz.

## Symcon-Modul installieren

In **Kern-Instanzen → Modules** beim Repository `https://github.com/mb-stern/ESP-Sprachassistent.git` den Zweig `development` wählen. In Symcon erscheint die Bibliothek als **ESP-Sprachassistent**. Mit **Auf Aktualisierung prüfen** die verfügbare Modulversion anzeigen.

### Eine Instanz für alle ESPs

Bei einer bestehenden Installation übernimmt die gekoppelte Instanz mit der kleinsten Objekt-ID die weiteren ESPs automatisch. Diese Instanz behält ihren Namen und ihre ID. Vor dem Update empfiehlt sich ein Symcon-Backup. Alte Objekt-IDs in eigenen Skripten oder externen Anwendungen können nicht automatisch erkannt oder umgeschrieben werden.

Jeder ESP behält seine Einstellungen, seine Zugangsdaten und seinen Webhook. Erst nach Prüfung der Gerätekennung, der authentifizierten Verbindung, der übernommenen Daten und des Webhooks wird die alte Instanz entfernt. Bei nicht erreichbaren Geräten wird die Prüfung wiederholt. Instanzen mit Kindern, Links oder registrierten Referenzen bleiben nach der Übernahme als inaktive Objekte erhalten.

Für eine neue Installation nach der WLAN-Einrichtung den ersten ESP über **Discovery-Instanzen** anlegen. In der gemeinsamen Instanz oben **ESP suchen** wählen, neue Geräte anhaken und mit Symcon übernehmen. Neu gekoppelte ESPs erhalten die gemeinsamen Zugänge. Symcon startet die Kopplung nach dem Anlegen oder nach dem Übernehmen einer manuell eingetragenen ESP-Adresse. Symcon ermittelt seine lokale Adresse, richtet den Webhook ein und zeigt den Kopplungsstatus in der Instanz. Ist am ESP ein Web-Passwort gesetzt, dieses in der Instanz eintragen und übernehmen.

### OpenAI und Haussteuerung

Unter **OpenAI und MCP** hinterlegst du den OpenAI-Schlüssel und bei Bedarf die Adresse und den Token deines MCP-Servers. Du kannst beispielsweise den [MCP-Server von Symcon](https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/ki-agenten/mcp-server/) unter **Kern-Instanzen → MCP** einrichten oder den Hausagenten von bumaas verwenden.

Unter **OpenAI und MCP** siehst du pro gekoppeltem ESP die Ergebnisse der Verbindungsprüfungen. Nach dem Übernehmen kannst du mit **Verbindungen prüfen** die hinterlegten Zugänge testen. Leere Schlüsselfelder behalten die am ESP gespeicherten Werte. Der ESP prüft MCP lesend. Die OpenAI-Schlüsselprüfung fragt ab Firmware 0.50.84 die Modellliste ohne Sprachaufnahme ab.

Öffne in der Instanzkonfiguration den **Ziel-ESP**. Wähle bei **Einstellungen übernehmen von** einen anderen gekoppelten Lautsprecher und bestätige mit **Auf … übernehmen**. Der Kopiervorgang startet sofort. Name, Raum, Kopplung und zentrale Vorgaben bleiben erhalten. Das Sprachausgabeziel muss am Zielgerät verfügbar sein. Ohne zentral verwaltete Zugänge übernimmt der Ziel-ESP ab Firmware 0.50.90 auch OpenAI-Schlüssel, MCP-Zugang und Nextcloud-Links verschlüsselt vom Quell-ESP (ab 0.50.89). Sobald ein Zugang zentral verwaltet wird, bleiben alle Zugänge des Zielgeräts erhalten.

## Sprachausgabe ohne Musikzentrale

Wenn der ESP selbst antworten soll, wähle ihn unter **Sprachantwort ausgeben auf**. Für einen externen Lautsprecher gehst du in der ESP-Instanz so vor.

1. Unter **Musikzentrale (optional)** die Option **Keine** wählen und die Änderung übernehmen.
2. **Sprachlautsprecher suchen** wählen. Die Suche findet Sonos, Bose SoundTouch und Player frei zugänglicher LMS-Server im Heimnetz.
3. Die Liste prüfen und **Gefundene Sprachziele übernehmen** wählen. Erst dieser Schritt ersetzt die bisherige Liste.
4. Unter **Sprachantwort ausgeben auf** den Lautsprecher wählen. Du kannst zusätzlich festlegen, welche Geräte während des Gesprächs stumm bleiben.

Für einen passwortgeschützten LMS-Server hinterlegst du die Zugangsdaten in der Musikzentrale und verbindest sie mit dem ESP. AirPlay ist nur für die Musikwiedergabe verfügbar.

### LMS-Sprachausgabe

In der Konfiguration der ESP-Sprachassistent-Instanz unter **LMS-Sprachausgabe** auf **PCM-Plugin herunterladen (ZIP)** klicken. Eine Installation pro LMS-Server genügt.

1. ZIP entpacken und den Ordner `ESPSprachassistentPCM` in das `Plugins`-Verzeichnis des LMS-Servers kopieren. Die Verzeichnisse stehen in LMS unter **Einstellungen → Informationen**.
2. LMS neu starten und unter **Einstellungen → Plugins** prüfen, ob **ESP Sprachassistent – PCM** aktiv ist.
3. Den LMS-Player über die Lautsprechersuche finden oder in der Musikzentrale freigeben und in den ESP-Geräteeinstellungen unter **Sprachantwort ausgeben auf** auswählen.

Ist Version 0.1.2 bereits auf dem LMS-Server aktiv, kannst du sie weiterverwenden.

## Musik und Webradio per Sprache steuern

Die [Musikzentrale](https://github.com/mb-stern/Musikzentrale/tree/development) ist ein eigenes Symcon-Modul mit einer gemeinsamen Musikkachel. Dort richtest du Musikquellen wie LMS, Plex und Webradio sowie die Wiedergabegeräte ein. Die Kachel funktioniert auch ohne ESP und ohne OpenAI.

Für jeden ausgewählten ESP legst du unter **Musikzentrale (optional)** fest, ob der Sprachassistent Musikbefehle an die Zentrale weitergibt.

| Auswahl | Wirkung |
| --- | --- |
| **Keine** | Musikbefehle und automatischer Geräteabgleich sind aus. Gespeicherte Sprachziele bleiben erhalten. |
| **Automatisch** | Der ESP verwendet die erste verfügbare Musikzentrale. |
| **Bestimmte Instanz** | Du wählst die gewünschte Musikzentrale aus der Liste. |

Bei einer verbundenen Musikzentrale verwaltest du die freigegebenen Lautsprecher zentral. Auf welchem Lautsprecher der Assistent antwortet, bestimmst du weiterhin pro ESP.

## Gerätekachel, Updates und Diagnose

Die Geräteinstanz zeigt den installierten Firmwarestand und den Verbindungsstatus. Unter **Firmware-Update** kannst du reguläre Updates und Nextcloud-Testversionen prüfen und installieren. Der reguläre Kanal ist in der Firmware fest auf GitHub eingestellt. Für Testversionen kannst du einen optionalen HTTPS-Freigabelink zum Ordner oder die direkte Adresse zu `ota-test.json` eintragen. Unter **Nextcloud-Diagnose** kannst du eine separate Freigabe für Diagnose-Uploads hinterlegen.

Unter **Nextcloud-Diagnose** lässt sich ab Firmware 0.50.102 pro ESP das **Weckworttraining** aktivieren. Bei aktivem Diagnose-Upload lädt das Gerät bestätigte und abgewiesene Weckwortprüfungen als WAV mit der Entscheidung von OpenAI hoch. Die Aufnahmen können auch Hintergrundgespräche enthalten. Adresse und Schalter werden beim Übernehmen der Instanzkonfiguration gespeichert. Das Training ist standardmässig aus. Die von OpenAI verstandenen Worte werden beim Weckworttraining automatisch mitgesendet.

Die Kachel zeigt alle ESPs gleichzeitig. Auf schmalen Bildschirmen stehen die Geräte untereinander. Bei jedem ESP findest du die individuellen Einstellungen, die Firmware-Updates und bei vorhandenen Einträgen den Weckwortverlauf. OpenAI und MCP sowie die Nextcloud-Diagnose richtest du in der Instanzkonfiguration ein.

### Gemeinsame Einstellungen und Ausnahmen

Unter **Für alle ESPs** stehen Stimme, Gesprächsnachlauf, Standort und Zeitzone. Symcon übernimmt beim ersten Abgleich übereinstimmende Werte für diese Einstellungen, Websuche, Erinnerungen, Abstimmung der ESPs, Sprachprüfung und Musikzentrale als gemeinsame Vorgaben. Unterschiedliche Werte bleiben erhalten. Änderungen oben gelten für alle Geräte ausser den festgelegten Ausnahmen.

Öffne die Zeile eines ESPs für Name, Raum, Ausgabe, Lautstärke und Empfindlichkeit. Die gemeinsamen Werte sind vorausgefüllt. Überschreibe einen Wert und speichere, um ihn nur für diesen ESP zu ändern. **Für alle ESPs** zeigt die Abweichungen je Gerät. Unter **Ausnahmen für dieses Gerät** entfernst du das Häkchen, um wieder die gemeinsame Vorgabe zu übernehmen.

In der Instanz gilt der normale Symcon-Speicherdialog. Der Entwurf verfällt nach 30 Minuten ohne Bearbeitung. Die HTML-Kachel hat einen eigenen Speichervorgang.

Symcon speichert jede gemeinsame Vorgabe dauerhaft. Sie gilt auch für neu gekoppelte Geräte. Der Abgleich läuft unabhängig von geöffneten Menüs und der Visualisierung. Ein ESP, der offline ist, spricht oder ein Update installiert, holt den Abgleich später nach. Die Übersicht meldet die Übernahme, sobald der ESP die Werte zurückliefert. Beim Abschalten der gemeinsamen Vorgabe bleiben die zuletzt übertragenen Werte auf den Geräten.

Gerätename, Raum, Ziel der Sprachausgabe und Stummschaltung bleiben immer individuell.

### Gemeinsame Zugänge und Nextcloud

Unter **Für alle ESPs** zeigt die Übersicht, wie viele ESPs den jeweiligen Zugang gespeichert haben. Die Anzeige unterscheidet gespeicherte Werte und bestätigte Verbindungen. Unter **OpenAI, MCP und Nextcloud für alle ändern** lassen sich Musikzentrale, OpenAI-Schlüssel, MCP-Adresse mit Token, Nextcloud-Testlink und Diagnosefreigabe unabhängig voneinander zentral hinterlegen. Pro Zugang kannst du einzelne Geräte ausnehmen. Die Eingabe eines zentralen Zugangs ist freiwillig. Bestehende Schlüssel werden nicht aus den ESPs ausgelesen. Trage sie für die zentrale Verwendung einmal in Symcon ein. Die Kachel enthält keine Eingabefelder für die zentralen Zugänge.

Symcon speichert diese Werte in Instanzattributen. Schütze die Symcon-Installation und ihre Sicherungen entsprechend. Die Übertragung erfolgt über die bestehende lokale HTTP-Verbindung zum gekoppelten ESP. Verwende dafür ein vertrauenswürdiges Netz. Die Bestätigung der Übertragung ersetzt keinen Verbindungstest beim jeweiligen Dienst. Unter **OpenAI und MCP** am jeweiligen Gerät kannst du die Verbindungen prüfen.

Der Diagnose-Upload und das Weckworttraining werden für jeden ESP separat freigegeben. Eine neue gemeinsame Freigabe ändert das Ziel bereits aktiver Uploads. Die Deaktivierung der zentralen Verwaltung löscht die auf den ESPs gespeicherten Zugangsdaten nicht.

Die Repository-Umbenennung ändert bestehende Firmware nicht. Beta 0.50.96 verwendet für reguläre Updates weiterhin den bisherigen Pfad unter Musik-und-Sprache. Der Nextcloud-Testkanal ist davon unabhängig.

## Wechsel von «Musik & Sprache»

Vor dem Wechsel ein Symcon-Backup erstellen und die Instanz-IDs notieren. Zuerst die bestehende Bibliothek über ESP-Sprachassistent auf development aktualisieren. Wenn du die bisherige Musikinstanz weiterverwenden möchtest, anschliessend die separate Musikzentrale auf `development` hinzufügen. Die alte und die neue Musikzentrale dürfen wegen der identischen Modul-GUID nicht gleichzeitig geladen werden. Während des Wechsels kann die bisherige Musikinstanz vorübergehend als unbekannt erscheinen. Die Instanz und ihre Kachel behalten, keine zweite Instanz erstellen. Nach dem Laden beider Bibliotheken dieselbe Instanz-ID, Player, Favoriten und ESP-Verknüpfungen prüfen.

## Unterstützung

[Weiterentwicklung über PayPal unterstützen](https://paypal.me/mbstern)

### Gemeinsame Kachel

Die **ESP-Konfiguration** ist beim Öffnen eingeklappt. Aufklappen zeigt die einzelnen Geräte. Die Weckwortprüfungen bleiben auch bei eingeklappter Konfiguration sichtbar und werden weiter aktualisiert. **Letzte Weckwortprüfungen** zeigt den Verlauf aller Geräte nach Uhrzeit mit ESP-Name, Wortlaut und Ergebnis. Pro Gerät werden bis zu 16 Einträge angezeigt.

Unter **Firmware-Update für alle ESPs** als Administrator die reguläre Firmware oder Testversion wählen und **Alle prüfen** drücken. Die Übersicht zeigt für jeden ESP die installierte Version und das Ergebnis. Vor dem Installieren werden die beteiligten Geräte mit ihrer jeweiligen Zielversion aufgelistet. Nicht erreichbare oder beschäftigte ESPs und Geräte ohne passendes Angebot werden übersprungen. Die Kachel bis zum Versand aller Aufträge offen lassen. Die Bestätigung des Neustarts erfolgt für jedes Gerät einzeln.

### Zweite lokale KI-Prüfung testen

Ab Firmware 0.50.105 lässt sich die **Zweite lokale KI-Prüfung (Test)** unter **Für alle ESPs → Ton und Weckwort** gemeinsam einstellen. Sie ist anfangs aus. Die OpenAI-Prüfung bleibt unabhängig davon einstellbar.

Für eine Ausnahme ändere den Schalter beim jeweiligen ESP unter **Geräteeinstellungen** und speichere mit **Übernehmen**. Entferne das Häkchen unter **Ausnahmen für dieses Gerät**, um wieder den gemeinsamen Wert zu verwenden.

Unter **Letzte Weckwortprüfungen** zeigt die Kachel die lokale Entscheidung, die Rechenzeit und gegebenenfalls das separate OpenAI-Ergebnis. Ein lokaler Treffer ist noch kein bestätigter Weckruf. Die Zähler gelten seit dem Neustart.

Für einen Vergleich bei laufendem Radio die Sprachprüfung und die Empfindlichkeit gleich lassen und nur die zweite KI umschalten. **Sprachprüfung → Aus** überspringt die OpenAI-Gegenprüfung. Dann entfällt auch die automatische Anhebung der lokalen Empfindlichkeit um zehn Punkte. Durchgelassene Treffer starten weiterhin ein Online-Gespräch.

Mit aktiviertem Diagnose-Upload und Weckworttraining werden bei aktiver zweiter KI oder ausgeschalteter Sprachprüfung auch lokale Kandidaten als WAV und JSON gespeichert. Die Aufnahmen können Hintergrundgespräche enthalten. Lokal abgewiesene Kandidaten haben keinen OpenAI-Wortlaut. Die Aufnahmen sind unbestätigt und müssen vor dem Training geprüft werden.
