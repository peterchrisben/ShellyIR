# ShellyIR

Bindet den **Shelly IR Controller Gen4** in Symcon ein – lokal im Heimnetz, ohne Cloud.

- Jeder Tastendruck einer im Gerät gespeicherten Fernbedienung kommt sofort in Symcon an. So wird z. B. eine alte, ungenutzte Fernbedienung zur Szenen-Fernbedienung für das ganze Haus.
- Gespeicherte Tasten lassen sich aus Symcon senden (Fernseher, Soundbar, Klimaanlage …).
- Jede Fernbedienung ist eine eigene Instanz mit einer Variable je Taste.

Aktuelle Version: 1.0 (Build 25)

## Voraussetzungen

- Symcon 9.1 oder neuer (Einrichtungsassistent)
- Shelly IR Controller Gen4 im selben Netz, Firmware 2.2.2-ir oder neuer (getestet mit 2.2.2-ir)

## Aufbau

| Instanz | Aufgabe |
|---|---|
| **ShellyIR Controller** | Verbindung zum Gerät (WebSocket über einen Client Socket). Empfängt die Tastendrücke, liest die Liste der Fernbedienungen und sendet Tasten. |
| **ShellyIR Konfigurator** | Zeigt alle im Gerät gespeicherten Fernbedienungen und legt sie per Klick als Instanz an. |
| **ShellyIR Fernbedienung** | Eine Fernbedienung mit einer Variable je Taste und der Variable „Letzte Taste“. |
| **ShellyIR Makro** | Ein Ablauf aus mehreren Schritten: IR-Tasten beliebiger Fernbedienungen, Variablen, Skripte, Pausen. |

## Einrichtung

1. **Fernbedienungen im Gerät anlegen.** Das passiert in der Weboberfläche des Shelly (http://<IP-Adresse>) unter „Remotes“: anlernen („Learn from the remote“), von der Fernbedienung erkennen lassen („Copy your remote“), Datei importieren oder Code eintippen.
2. **ShellyIR Controller anlegen** (Instanz hinzufügen → „ShellyIR Controller“). Es öffnet sich der **Einrichtungsassistent**:
   - IP-Adresse und – falls im Gerät gesetzt – Passwort eingeben. Mit „Weiter“ prüft der Assistent sofort, ob das Gerät antwortet, ob es ein IR Controller ist und ob das Passwort stimmt.
   - Danach zeigt er, was im Gerät gespeichert ist, und legt auf Wunsch gleich den **ShellyIR Konfigurator** an (Haken „Konfigurator jetzt anlegen“).
   - Zum Schluss unten in der Instanz **„Änderungen übernehmen“** klicken – erst dann werden Adresse und Passwort gespeichert. Der Controller legt dabei seinen Client Socket selbst an und verbindet sich; der Status wird grün.
   - Den Assistenten öffnet „Einrichtung starten“ jederzeit wieder (z. B. bei neuer IP-Adresse). Adresse und Passwort lassen sich auch direkt im Formular ändern.
3. Im **ShellyIR Konfigurator** die gewünschten Fernbedienungen mit „Erstellen“ anlegen. Die Liste erscheint, sobald der Controller verbunden ist.

Andersherum geht es auch: zuerst den **ShellyIR Konfigurator** anlegen – Symcon legt dann den Controller dazu an. Nach der Einrichtung des Controllers erscheinen die Fernbedienungen im Konfigurator von selbst (sonst „Aktualisieren“).
4. In der **Fernbedienung** festlegen, für welche Tasten eine Variable angelegt wird (Standard: alle).

## Tastendrücke auswerten

Jeder Druck auf die echte Fernbedienung **aktualisiert** die Variable der Taste – auch wenn dieselbe Taste mehrmals hintereinander kommt. Eigene Aktionen hängst du deshalb an ein Ereignis **„bei Variablenaktualisierung“** (nicht „bei Änderung“). Die Variable „Letzte Taste“ enthält den Namen der zuletzt gedrückten Taste – praktisch für ein einziges Skript, das alle Tasten auswertet.

Gut zu wissen (Verhalten des Geräts, Firmware 2.2.2-ir):

- Pro Druck kommt genau eine Meldung, auch wenn die Taste gehalten wird.
- Fernbedienungen, die beim Halten nur kurze Wiederholsignale senden (z. B. LG), meldet das Gerät erst beim **Loslassen**; andere schon beim Drücken. Bei einem normalen kurzen Druck merkt man davon nichts.
- Schnell hintereinander gedrückte Tasten (ab ca. 0,4 s Abstand) kommen einzeln an.
- Tasten, die nicht im Gerät gespeichert sind, erkennt das Gerät nicht. Viele moderne Fernbedienungen (z. B. von Streaming-Sticks) senden die meisten Tasten per Bluetooth – die sieht der IR Controller nicht.

## Tasten anlernen

In der Fernbedienung öffnet **„Tasten anlernen“** einen Assistenten:

1. Fernbedienung auf den Shelly richten, **„Weiter“** klicken und innerhalb von 15 Sekunden die Taste kurz drücken.
2. Der Assistent zeigt, was er empfangen hat (z. B. „NEC 00BF / 12“). Ist die Taste schon in einer Fernbedienung gespeichert, sagt er es. Namen eingeben → **„Weiter“** speichert die Taste im Gerät, die Variable wird sofort angelegt.
3. **„Weiter“** für die nächste Taste, **„Fertig“** zum Beenden. Die neue Taste steht sofort in der Liste „Tasten mit Variable“.

Hält man die Taste gedrückt, wird nur der erste Teil des Signals gespeichert – so wie beim Anlernen in der Weboberfläche. Für das Anlernen schaltet der Controller im Gerät die Meldung von Rohsignalen ein, falls sie aus ist (steht dann im Meldungsfenster).

Eine **neue, leere Fernbedienung** (z. B. für eine alte Fernbedienung, die als Szenen-Fernbedienung dienen soll) legt der Konfigurator mit **„Neue Fernbedienung“** an. Danach in der Liste die Instanz erstellen und dort die Tasten anlernen.

## Tasten verknüpfen

Damit eine Taste direkt etwas auslöst, braucht es kein Ereignis: **„Tasten verknüpfen“** in der Fernbedienung öffnet einen Assistenten.

1. **Taste** wählen – vorgewählt ist die nächste nach der zuletzt verknüpften.
2. **Was soll passieren?** – Variable ändern, Skript starten oder Makro starten (bei einer bestehenden Verknüpfung auch „Verknüpfung entfernen“).
3. **Skript:** Skript wählen – fertig. Das Skript bekommt in `$_IPS` die Werte `REMOTE` (Name der Fernbedienung), `KEY` (Name der Taste), `CODE` (Code-ID) und `INSTANCE` (ID der Fernbedienungs-Instanz).
4. **Variable:** Variable wählen, dann je nach Typ:
   - Boolean (z. B. Licht): Umschalten, Einschalten oder Ausschalten
   - Integer/Float (z. B. Dimmer, Szene): Wert setzen, schrittweise hoch oder runter – mit Unter- und Obergrenze
   - String: Text setzen
5. **Makro:** eines der vorhandenen ShellyIR-Makros wählen – fertig (siehe „Makros“).
6. **„Weiter“** verknüpft die nächste Taste, **„Fertig“** beendet.

Alle Verknüpfungen stehen in der Liste **„Verknüpfungen“** – mit Name und ID des Ziels, z. B. „Licht Wohnzimmer“ (12345) umschalten. Entfernen geht mit dem Papierkorb am Zeilenende, ändern über „Tasten verknüpfen“. Wie alle Einstellungen gelten neue, geänderte und entfernte Verknüpfungen erst mit **„Änderungen übernehmen“**; „Verwerfen“ nimmt sie zurück. Hat die Ziel-Variable eine Aktion (z. B. ein KNX-Licht), schaltet das Modul über die Aktion – das Gerät schaltet also wirklich. Ziele werden als Referenz angemeldet: Symcon warnt, bevor ein verknüpftes Skript oder eine verknüpfte Variable gelöscht wird. Fehlt ein Ziel, steht beim Drücken eine Warnung im Meldungsfenster. Die Tasten-Variable wird weiterhin bei jedem Druck aktualisiert, eigene Ereignisse funktionieren also weiter.

## Makros

Ein Makro führt mehrere Schritte nacheinander aus, z. B. „Kino“: Licht auf 20 %, Rollo runter, TV an, 3 s warten, HDMI 2, Soundbar an. Eine Taste der Fernbedienung löst genau eine Sache aus – für Abläufe gibt es das Makro.

- **Anlegen:** im Konfigurator **„Neues Makro“** – das Makro entsteht neben dem Konfigurator im Objektbaum (oder wie jede Instanz über „Instanz hinzufügen“ → „ShellyIR Makro“). Jedes Makro ist eine eigene Instanz mit den Variablen „Ausführen“ und „Status“; der Konfigurator listet alle Makros mit der Anzahl ihrer Schritte.
- **Schritte:** im Makro **„Schritt hinzufügen“** (unter der Liste der Schritte). Der Assistent fragt, was der Schritt tun soll und an welcher Stelle er eingefügt wird:
  - **IR-Taste senden** – jede Taste jeder ShellyIR-Fernbedienung, auch von verschiedenen Shelly IR Controllern
  - **Variable ändern** – wie bei den Verknüpfungen (umschalten, ein/aus, Wert setzen, schrittweise hoch/runter, Text)
  - **Skript starten** – das Skript bekommt `MACRO` (Name) und `INSTANCE` in `$_IPS`
- **Pausen:** Nach jedem Schritt wartet das Makro die **„Pause danach“** des Schritts. Neue Schritte bekommen die Vorgabe **„Pause zwischen Schritten“** (oben im Formular, Standard 0,5 s); jede Pause lässt sich einzeln ändern. Zwischen zwei IR-Tasten direkt hintereinander liegen mindestens 0,3 s, damit das Gerät mitkommt.
- Oben im Makro steht die ungefähre **Dauer** eines Durchlaufs (Summe der Pausen, ohne die Pause nach dem letzten Schritt; das Senden selbst braucht zusätzlich etwas Zeit). Unten lässt sich das Makro über **„Umbenennen“** umbenennen.
- Die Liste **„Schritte“** zeigt alle Schritte mit Nummer, Ziel samt ID und Pause danach:
  - **Reihenfolge:** Zeilen per Drag & Drop verschieben. Danach erst „Änderungen übernehmen“, bevor weitere Schritte hinzugefügt werden.
  - **Ändern:** Bearbeiten-Symbol am Zeilenende – der Dialog passt zum Schritt (andere Fernbedienung und Taste, andere Variable/Wert, anderes Skript, Pause danach).
  - **Entfernen:** Papierkorb.
  - Wie alle Einstellungen gilt das erst mit **„Änderungen übernehmen“**.
- **Starten:** Variable **„Ausführen“** (Visualisierung, Szenen), `SIRM_Run`, eine Verknüpfung „Makro starten“ in einer Fernbedienung oder „Jetzt ausführen“ im Formular.
- Die Schritte laufen im Hintergrund ab, Symcon wartet nicht darauf. Läuft das Makro schon, wird ein weiterer Start ignoriert. Die Variable **„Status“** zeigt den laufenden Schritt bzw. wann das Makro zuletzt lief. Schlägt ein Schritt fehl (z. B. Ziel gelöscht), steht eine Warnung im Meldungsfenster und der nächste Schritt läuft trotzdem.

## Tasten senden

- In der Fernbedienung **„Senden erlauben“** anhaken: Jede Tasten-Variable wird zum Knopf „Senden“ (auch in der Visualisierung). Ohne Haken zeigen die Variablen nur „gedrückt“.
- Unten im Formular der Fernbedienung lässt sich jede Taste testweise senden.
- Die Variable **„Zuletzt gesendet“** zeigt die zuletzt gesendete Taste – egal ob aus Symcon, aus der Weboberfläche oder der App des Geräts. Die Tasten-Variablen ändern sich beim Senden nicht: Ereignisse darauf reagieren nur auf die echte Fernbedienung.
- Aus Skripten:

```php
SIRF_SendKey(12345 /* Fernbedienung */, 'Power');   // Taste nach Namen
SIRF_SendCode(12345 /* Fernbedienung */, 235);      // Taste nach ID im Gerät (Spalte „ID“)
SIR_SendCode(23456 /* Controller */, 235);          // dasselbe über den Controller
RequestAction(34567 /* Tasten-Variable */, 1);      // über die Variable der Taste – nur mit „Senden erlauben“
```

Mehrere Tasten nacheinander, auch von verschiedenen Fernbedienungen:

```php
SIRF_SendKey(12345, 'Power');
IPS_Sleep(3000);                 // 3 s warten
SIRF_SendKey(45678, 'Power');
IPS_Sleep(300);                  // zwischen zwei Tasten direkt hintereinander mindestens ~0,3 s
SIRF_SendKey(45678, 'VOL up');
```

Alle Funktionen geben `true` oder `false` zurück. Für Abläufe ohne Skript gibt es die Makros.

## Öffentliche Funktionen

| Funktion | Beschreibung |
|---|---|
| `SIR_ReloadRemotes(int $ControllerID): bool` | Fernbedienungen und Tasten neu aus dem Gerät lesen |
| `SIR_SendCode(int $ControllerID, int $CodeID): bool` | Gespeicherte Taste senden (ID im Gerät) |
| `SIRF_SendKey(int $FernbedienungID, string $Name): bool` | Taste nach Namen senden (unabhängig von „Senden erlauben“) |
| `SIRF_Refresh(int $FernbedienungID): bool` | Tasten neu aus dem Gerät lesen und Variablen anpassen |
| `SIR_GetConnectionLog(int $ControllerID): string` | Verbindungsprotokoll als Text |
| `SIRF_SendCode(int $FernbedienungID, int $CodeID): bool` | Taste über ihre Code-ID senden |
| `SIRF_GetKeys(int $FernbedienungID): string` | Tasten als JSON `{"<Code-ID>": "<Name>"}` |
| `SIRK_AddRemote(int $KonfiguratorID, string $Name): bool` | Neue, leere Fernbedienung im Gerät anlegen |
| `SIRK_AddMacro(int $KonfiguratorID, string $Name): bool` | Neues ShellyIR-Makro anlegen |
| `SIRM_Run(int $MakroID): bool` | Makro starten (false, wenn es schon läuft oder keine Schritte hat) |

Die Funktionen `SIR_Wizard…`, `SIRF_Wizard…`, `SIRF_RemoveLink`, `SIRM_Wizard…`, `SIRM_RemoveStep`, `SIRM_StepEditForm`, `SIRM_StepEdited` und `SIRM_StepsReordered` gehören zu den Assistenten und sind nicht für eigene Skripte gedacht.

## Änderungen im Gerät

Lernst du im Gerät neue Tasten an, benennst sie um oder löschst sie, liest der Controller die Liste nach wenigen Sekunden neu. Die Fernbedienung legt dann Variablen für neue Tasten an und entfernt die von gelöschten – **archivierte Variablen bleiben erhalten** (erst die Archivierung abschalten, dann lassen sie sich entfernen). Eine im Gerät gelöschte Fernbedienung behält ihre Variablen; ihr Status zeigt „Fernbedienung ist im Gerät nicht mehr gespeichert“.

## Fehlersuche

- **Verbindungsprobleme:** Im Controller unten „Verbindungsprotokoll“ aufklappen. Dort steht jeder Schritt beim Verbinden und Anmelden mit Uhrzeit – auch über Modul-Updates hinweg. Zum Weitergeben „Als Text anzeigen“ (Text im Fenster kopieren) oder „Herunterladen“ (Textdatei).

- **Status „Keine Verbindung zum Gerät“:** IP-Adresse prüfen, Gerät erreichbar? Der Client Socket unter dem Controller muss grün sein.
- **„Gerät ist passwortgeschützt – Passwort fehlt“ / „Passwort falsch“:** Passwort wie in der Weboberfläche des Geräts eintragen (Benutzer ist immer „admin“).
- **„Gerät sperrt Anmeldungen vorübergehend (zu viele Fehlversuche)“:** Der Shelly schützt sich nach vielen falschen Anmeldungen und nimmt eine Weile keine an. Der Controller wartet dann von selbst 5½ Minuten und meldet sich danach wieder an – bitte in der Zeit nicht ständig „Änderungen übernehmen“ klicken. Schneller geht es mit einem Neustart des Shelly (kurz vom Strom), der hebt die Sperre auf. Andere Programme mit falschem Passwort (Smartphone-App, Home Assistant, alte Browser-Fenster) können die Sperre ebenfalls auslösen.
- **Kurze Ablehnung nach einer Störung:** Lehnt das Gerät ein Passwort ab, mit dem die Anmeldung vorher schon ging (z. B. direkt nach einem Neustart des Geräts), versucht der Controller still weiter und meldet erst nach 5 Minuten einen Fehler. Das Verbindungsprotokoll zeigt die Versuche und nach der Anmeldung, wie lange das Gerät schon läuft.
- **Taste kommt nicht an:** Debug-Fenster des Controllers öffnen und drücken. „Rohsignal“ ohne „Taste“ heißt: Das Gerät empfängt das Signal, kennt die Taste aber nicht – mit „Tasten anlernen“ in der Fernbedienung anlernen.
- Die unterste Zeile jedes Formulars zeigt die installierte Version.

## Lizenz und Hinweise

CC BY-NC-SA 4.0 – siehe [LICENSE](LICENSE).

Shelly ist eine Marke ihres jeweiligen Inhabers. ShellyIR ist ein privates Projekt und steht in keiner Verbindung zum Hersteller.
