# Changelog

## Version 1.0

### Build 25 (17.12.2026)

#### Behoben
- Controller: Ursache der abgelehnten Anmeldungen gefunden. Die Nonce des Geräts enthält oft ein „/“; PHP schreibt es im JSON als „\/“, und das Gerät erkennt die Nonce dann nicht wieder – etwa jede zweite Anmeldung wurde abgelehnt („Gerät lehnt das Passwort ab“, nachts nach einer Störung, und über Wiederholungen bis zur Sperre 429). Alles, was ans Gerät geht, wird jetzt ohne „\/“ geschrieben. Die Anmeldung klappt damit beim ersten Versuch.

#### Geändert
- Controller: nur noch ein Anmeldeversuch je Verbindung (die zweite Schreibweise und das Merken aus Build 24 sind überflüssig und entfallen) – ein falsches Passwort kostet beim Gerät so nur einen Fehlversuch.

### Build 24 (17.12.2026)

#### Behoben
- Controller: Sperrt der Shelly Anmeldungen nach vielen Fehlversuchen (Antwort 429, Schutz gegen Passwort-Raten ab Firmware 2.0), blieb die Instanz bisher hängen („verbindet“, rot) und kam von selbst nicht wieder. Jetzt: Status „Gerät sperrt Anmeldungen vorübergehend“, eine Warnung im Log, 5½ Minuten gar keine Versuche (auch nicht nach „Änderungen übernehmen“ oder beim Senden – jeder Versuch würde die Sperre verlängern), danach automatisch neu anmelden. Der Überblick zeigt, bis wann gesperrt ist.
- Controller: Build 23 fragte nach der Anmeldung die Laufzeit des Geräts über den WebSocket ohne Anmeldedaten ab. Das Gerät antwortete mit 401, der Controller hielt das für eine abgelehnte Anmeldung und baute die Verbindung in einer Schleife neu auf – jede Runde ein Fehlversuch, bis das Gerät sperrte. Jetzt: 401 auf andere Anfragen beendet die Verbindung nicht mehr, die Laufzeit kommt per HTTP.
- Controller: Der Controller merkt sich, welche Schreibweise der Anmeldung das Gerät annimmt (an der Anlage nur „nc als Zahl“), und versucht sie zuerst – eine normale Anmeldung kostet so keinen Fehlversuch mehr.
- Controller: längere Pausen, wenn das Gerät ein bekanntes Passwort ablehnt (30 s, 1 min, dann alle 2 min) – weniger Fehlversuche, damit es gar nicht erst zur Sperre kommt.
- Controller: Gerät kurz ausgelastet (429 vor der Anmeldung): nach 10 s neu versuchen.

### Build 23 (17.12.2026)

#### Behoben
- Controller: Nach einer Störung (Gerät neu gestartet, WLAN kurz weg) lehnt der Shelly die Anmeldung manchmal eine Weile ab. Bisher gab es nach drei Versuchen in 15 s schon „Gerät lehnt das Passwort ab“ (rot). Jetzt versucht der Controller mit wachsenden Pausen (5, 10, 20, 30, dann alle 60 s) still weiter und meldet erst nach 5 Minuten Ablehnung am Stück einen Fehler – und versucht auch danach alle 5 Minuten weiter, sodass die Verbindung von selbst wiederkommt („wieder verbunden“, lila).

#### Neu
- Verbindungsprotokoll: nach jeder Anmeldung die Laufzeit des Geräts („Gerät läuft seit …“) – zeigt, ob eine Störung von einem Neustart des Geräts kam.

### Build 22 (13.12.2026)

#### Geändert
- Fernbedienungs-Formular: „Tasten anlernen“ unter der Liste „Tasten mit Variable“, „Tasten verknüpfen“ unter der Liste „Verknüpfungen“; unten nur noch Testen, „Tasten neu aus dem Gerät lesen“ und der Name.

#### Neu
- Fernbedienung: Name der Instanz im Formular ändern („Umbenennen“).

### Build 21 (13.12.2026)

#### Geändert
- Makro-Formular: „Schritt hinzufügen“ direkt unter der Liste der Schritte; unten nur noch Testen („Jetzt ausführen“) und Umbenennen.
- Konfigurator: schmalere Namensspalte – das Symbol für vorhandene Instanzen steht direkt hinter dem Namen.

### Build 20 (13.12.2026)

#### Neu
- Makro: ungefähre Dauer eines Durchlaufs im Überblick (aktualisiert sich sofort beim Bearbeiten).
- Makro: Name im Formular ändern („Umbenennen“).

#### Geändert
- Makro: Spalte „Pause danach“ einheitlich als „0,5 s“.

### Build 19 (13.12.2026)

#### Geändert
- Makro, Schritt bearbeiten: Fernbedienung und Taste in einem Auswahlfeld über alle Fernbedienungen; breitere Felder im Dialog.

#### Behoben
- Konfigurator: Makros wurden rot (wie verwaiste Instanzen) angezeigt.

#### Dokumentation
- README: mehrere Tasten aus einem Skript senden, Senden über die Tasten-Variable.

### Build 18 (13.12.2026)

#### Neu
- Makro: Pause nach jedem Schritt („Pause danach“), Vorgabe „Pause zwischen Schritten“ (Standard 0,5 s) für neue Schritte; ersetzt den eigenen Schritt „Warten“ (bestehende Warte-Schritte laufen weiter).
- Makro: Reihenfolge der Schritte per Drag & Drop, Schritte bearbeiten über das Bearbeiten-Symbol (Dialog passend zum Schritt, inkl. Pause).
- Konfigurator listet alle Makros (Typ „Makro“, Anzahl der Schritte) – öffnen und löschen wie Fernbedienungen; neu angelegte erscheinen sofort.

### Build 17 (13.12.2026)

#### Neu
- Neue Instanz **ShellyIR Makro**: Ablauf aus mehreren Schritten – IR-Tasten beliebiger Fernbedienungen (auch verschiedener Controller), Variable ändern, Skript starten, Warten. Assistent „Schritt hinzufügen“ (mit Einfügestelle), Liste „Schritte“ mit Papierkorb, gilt mit „Änderungen übernehmen“. Start über die Variable „Ausführen“, `SIRM_Run`, eine Tasten-Verknüpfung oder „Jetzt ausführen“. Läuft im Hintergrund, zweiter Start während des Ablaufs wird ignoriert, Variable „Status“.
- Konfigurator: „Neues Makro“.
- Tasten verknüpfen: „Makro starten“ – alle Makros zur Auswahl.
- Fernbedienung: `SIRF_SendCode` und `SIRF_GetKeys`.

#### Geändert
- Verknüpfungen und Makro-Schritte nutzen dieselben Aktionen (gemeinsamer Baustein).

### Build 16 (12.12.2026)

#### Geändert
- Verknüpfungen sind jetzt normale Einstellungen der Fernbedienung (Liste „Verknüpfungen“): Neue, geänderte und per Papierkorb entfernte Verknüpfungen gelten erst mit „Änderungen übernehmen“, „Verwerfen“ nimmt sie zurück. Bestehende Verknüpfungen werden übernommen.

### Build 15 (12.12.2026)

#### Neu
- Fernbedienung: Übersicht „Verknüpfungen“ mit allen Verknüpfungen (Taste → Ziel mit ID); Entfernen per Papierkorb am Zeilenende, gilt sofort. Neue Funktion `SIRF_RemoveLink`.

#### Geändert
- Formular aufgeräumt: „Tasten anlernen“ und „Tasten verknüpfen“ nebeneinander, darunter die Übersicht „Verknüpfungen“; die Spalte „Verknüpfung“ in „Tasten mit Variable“ entfällt.

### Build 14 (12.12.2026)

#### Neu
- Verbindungsprotokoll: Knöpfe „Als Text anzeigen“ (Fenster zum Kopieren) und „Herunterladen“ (Textdatei), dazu `SIR_GetConnectionLog`.

### Build 13 (12.12.2026)

#### Neu
- Controller: „Verbindungsprotokoll“ (aufklappbar unten im Formular) – jeder Schritt beim Verbinden und Anmelden mit Uhrzeit, übersteht Modul-Updates, ohne Passwort. Knopf „Protokoll leeren“.

#### Behoben
- Lehnt das Gerät die Anmeldung ab, obwohl dasselbe Passwort vorher funktioniert hat (an der Anlage nach Modul-Updates), versucht der Controller es bis zu dreimal mit einer frischen Verbindung, bevor er „Passwort falsch“ meldet und rot wird.
- Eigene Absenderkennung je Verbindung, damit eine noch nicht abgebaute alte Verbindung die neue nicht stören kann.

### Build 12 (12.12.2026)

#### Geändert
- Verknüpfungen zeigen das Ziel mit ID, z. B. „Licht Wohnzimmer“ (12345) umschalten – in der Tastenliste und im Assistenten.

### Build 11 (12.12.2026)

#### Behoben
- Nach dem Modul-Update kam „Gerät lehnt das Passwort ab“: Seit Build 8 meldete sich der Controller auf der schon angemeldeten Verbindung neu an – das lehnt das Gerät ab (vermutlich auch die Ursache mancher „reset by peer“). Jetzt bleibt eine angemeldete Verbindung bei Update und „Änderungen übernehmen“ völlig unangetastet. Nur wenn sich Adresse oder Passwort geändert haben, wird die Verbindung sauber neu geöffnet und frisch angemeldet.

### Build 10 (12.12.2026)

#### Behoben
- Beim Modul-Update kam weiterhin „Connection reset by peer“ im Client Socket: Der Controller weiß nach dem Update nicht, ob auf der Verbindung schon ein WebSocket läuft. Ist das unklar, öffnet er die Verbindung jetzt zuerst sauber neu und baut den WebSocket erst danach auf. Meldet der Client Socket selbst eine neue Verbindung, geht es wie bisher direkt los.
- Tasten verknüpfen: Auf der Seite „Wie“ kam „Bitte eine Variable wählen“, obwohl eine gewählt war, und die Taste wurde als „0“ angezeigt – die Skripte des Assistenten sehen Felder früherer Seiten nicht. Taste und Variable merkt sich jetzt das Modul. Seite heißt jetzt „Aktion“.

### Build 9 (12.12.2026)

#### Neu
- Fernbedienung: Assistent „Tasten verknüpfen“ – je Taste ein Skript starten oder eine Variable ändern (Boolean umschalten/ein/aus, Zahl setzen oder schrittweise hoch/runter mit Grenzen, Text setzen). Gilt sofort, Variablen mit Aktion werden über die Aktion geschaltet, Ziele als Referenz angemeldet.
- Tastenliste mit Spalte „Verknüpfung“.

### Build 8 (12.12.2026)

#### Behoben
- Nach jedem Modul-Update (und bei „Änderungen übernehmen“) baute der Controller die Verbindung auf der noch offenen WebSocket-Verbindung neu auf. Das Gerät trennte hart („Connection reset by peer“ im Client Socket), zwei Anmeldungen liefen durcheinander, und es kam „Gerät lehnt das Passwort ab“, teils blieb der Status rot. Jetzt bleibt eine bestehende Verbindung zum selben Gerät stehen, der Controller meldet sich darauf nur neu an. Antworten, die zu keiner laufenden Anmeldung gehören, werden ignoriert.

### Build 7 (12.12.2026)

#### Geändert
- Anlern-Assistent: Auf der Seite „Gespeichert“ keine Auswahlliste mehr – „Weiter“ lernt die nächste Taste an, „Fertig“ beendet.

#### Behoben
- Nach dem Anlernen und nach „Tasten neu aus dem Gerät lesen“ zeigte das offene Formular die neue Taste erst nach dem Neuöffnen (Tastenliste, Überblick, Test senden). Es wird jetzt sofort nachgezogen.

### Build 6 (12.12.2026)

#### Behoben
- Fernbedienung aus dem Konfigurator angelegt: blieb „inaktiv“ und ohne Tasten-Variablen, bis die Einstellungen einmal übernommen wurden. Sie lädt jetzt ihre Tasten, sobald sie mit dem Controller verbunden ist und sobald der Controller (wieder) aktiv wird.

### Build 5 (12.12.2026)

#### Neu
- Fernbedienung: Assistent „Tasten anlernen“ – Taste drücken, Erkanntes ansehen (Protokoll, schon gespeicherte Taste), Namen eingeben, speichern; Variable wird sofort angelegt; beliebig viele Tasten hintereinander. Bei gehaltener Taste wird nur der erste Rahmen gespeichert.
- Konfigurator: „Neue Fernbedienung“ legt eine leere Fernbedienung im Gerät an.
- Controller schaltet für das Anlernen die Meldung von Rohsignalen im Gerät ein, falls aus.

### Build 4 (12.12.2026)

#### Geändert
- Konfigurator: Die Liste der Fernbedienungen erscheint von selbst, sobald der Controller sie gelesen hat (vorher erst nach „Aktualisieren“). Solange sie fehlt, steht ein Hinweis auf „Aktualisieren“ da.

### Build 3 (12.12.2026)

#### Neu
- Einrichtungsassistent im Controller (Symcon 9.1): öffnet sich beim Anlegen von selbst, prüft Adresse, Gerät und Passwort, zeigt die gespeicherten Fernbedienungen und legt auf Wunsch den ShellyIR Konfigurator an. Knopf „Einrichtung starten“ öffnet ihn wieder.
- Fernbedienung: Variable „Zuletzt gesendet“ – jede gesendete Taste, auch aus der Weboberfläche oder App des Geräts (Meldung „emit“ des Geräts); eigenes Senden wird nicht doppelt gezählt.

#### Geändert
- Mindestversion Symcon 9.1.
- Der Client Socket wird erst angelegt, wenn eine Adresse übernommen wird – kein leerer Client Socket mehr beim Anlegen des Controllers.
- Überblick im Controller aktualisiert sich im offenen Formular, sobald Gerät und Fernbedienungen gelesen sind.
- Konfigurator: Spalte „Typ“ breiter, Überblick oben statt leerem Bereich.

### Build 2 (12.12.2026)

#### Behoben
- Passwortgeschützte Geräte: Anmeldung über den WebSocket wurde abgelehnt („Passwort falsch“ bei richtigem Passwort) – cnonce wird jetzt als Zahl geschickt; lehnt das Gerät trotzdem ab, wird eine zweite Schreibweise (nc als Zahl) versucht, bevor „Passwort falsch“ gemeldet wird.
- Der Client Socket übernahm Adresse und Port erst nach „Änderungen übernehmen“ in seinem eigenen Formular. Der Controller übernimmt die Werte jetzt selbst und öffnet einen Client Socket im Fehlerzustand höchstens alle 30 s neu.

### Build 1 (12.12.2026)

#### Neu
- ShellyIR Controller: Verbindung zum Shelly IR Controller Gen4 per WebSocket (über Client Socket), Anmeldung bei Passwortschutz, Lebenszeichen jede Minute, Meldung bei Verbindungsverlust und bei Wiederverbindung.
- Tastendrücke (Ereignis „receive“) werden sofort an die passende Fernbedienung weitergegeben.
- Fernbedienungen und Tasten werden seitenweise aus dem Gerät gelesen; Änderungen im Gerät werden erkannt und neu gelesen.
- Erkennung des NEC-Protokolls (auch erweiterte Adresse) – Anzeige z. B. „NEC 04 / 08“ in der Tastenliste und im Debug.
- ShellyIR Konfigurator: listet die Fernbedienungen des Geräts und legt Instanzen an.
- ShellyIR Fernbedienung: Variable je Taste (Auswahl per Haken, archivierte Variablen bleiben erhalten), Variable „Letzte Taste“, optional „Senden erlauben“ (Tasten werden zu Knöpfen), Test-Senden im Formular.
- Öffentliche Funktionen SIR_ReloadRemotes, SIR_SendCode, SIRF_SendKey, SIRF_Refresh.
- Deutsch und Englisch, installierte Version unten in jedem Formular.
