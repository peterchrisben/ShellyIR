# Tests und nächste Schritte

## Tests am echten Gerät (Build 1)

| Was | Wie prüfen | Wann | Status |
|---|---|---|---|
| Verbindung | Controller anlegen, IP eintragen → Status grün, Überblick zeigt Gerät, Firmware, 2 Fernbedienungen / 39 Tasten | sofort | offen |
| Konfigurator | listet „LG AKB76043102“ (35) und „Waipu TV remote“ (4), Erstellen legt Instanz an | sofort | offen |
| Empfang | Waipu Power drücken → Variable „Power“ aktualisiert, „Letzte Taste“ = Power, Debug „Taste“ | sofort | offen |
| Mehrfachdruck | Stumm 3× schnell → 3 Aktualisierungen | sofort | offen |
| Senden | „Test senden“ und „Senden erlauben“ → Knopf in der Visu | sofort | offen |
| Änderung im Gerät | Taste in der Weboberfläche anlernen/löschen → Variable kommt/geht nach wenigen Sekunden | sofort | offen |
| Passwort | Passwortschutz im Gerät ein → ohne Passwort Status „Passwort fehlt“, mit Passwort grün, Tasten kommen weiter (Build 1: „Passwort falsch“ trotz richtigem Passwort → Build 2) | sofort | offen |
| Client Socket | Neue Controller-Instanz: Client Socket bekommt Adresse/Port ohne eigenes „Übernehmen“ (Build 1: musste von Hand übernommen werden → Build 2) | sofort | offen |
| Verbindungsverlust | Gerät kurz vom Strom → Warnung, danach „Wieder verbunden“ (lila) und Tasten kommen wieder | später | offen |
| Lebenszeichen | Debug: jede Minute Shelly.GetDeviceInfo, keine Trennung im Dauerbetrieb | nach 1 Tag | offen |

| Assistent | Neuen Controller anlegen → kein Client-Socket-Dialog, Assistent öffnet sich, Prüfung (falsche IP / falsches Passwort), Konfigurator wird angelegt, nach „Änderungen übernehmen“ grün (Build 3) | sofort | offen |
| Zuletzt gesendet | Test senden, Knopf in der Kachel, Senden aus der Weboberfläche des Geräts → „Zuletzt gesendet“ je genau einmal aktualisiert (Build 3) | sofort | offen |

## Ideen für die nächsten Builds

- Build 4: Anlern-Assistent in der Fernbedienung (Symcon-9.1-Assistent): Taste drücken → erkannt → Name → speichern (`IRDevice.StoreCode`) → nächste.

- Langer Druck (aus dem Rohsignal nach dem Loslassen, Wiederholrahmen zählen) und Doppelklick als eigene Variablen.
- Anlernen aus Symcon über das Rohsignal (Taste drücken → Name eingeben → speichern), ohne den Ablauf der Weboberfläche.
- Option „Rohsignale empfangen“ im Controller (setzt `raw_receive` im Gerät).
- Unbekannte Tasten am Controller als Variable (dekodierter Code).
- Fernbedienungs-Kachel im Stil der Weboberfläche (Layout aus `function`).
- Klimaanlage als eigenes Gerät (Modus, Temperatur, Lüfter).
