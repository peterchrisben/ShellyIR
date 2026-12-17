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

| Anlernen | Konfigurator → Neue Fernbedienung „Alte Fernbedienung“, Instanz erstellen, Tasten anlernen (kurz drücken, gehalten, bekannte Taste, nichts drücken), danach Druck auf die angelernte Taste kommt an (Build 5) | sofort | offen |

| Verknüpfen | Taste → Licht umschalten (KNX-Variable mit Aktion), Taste → Dimmer schrittweise hoch/runter, Taste → Skript (Werte in $_IPS), Verknüpfung entfernen, Ziel löschen → Symcon warnt (Referenz) (Build 9) | sofort | offen |

| Makros | Konfigurator → Neues Makro „Kino“; Schritte: IR-Taste (2 Fernbedienungen), Warten 3 s, Licht ein, Skript; Einfügen vor Schritt 1; Übernehmen; „Jetzt ausführen“ (Reihenfolge, Pausen, Status); zweimal schnell starten → zweiter ignoriert; Taste → „Makro starten“; Papierkorb + Verwerfen (Build 17) | sofort | offen |

| Passwort nach Störung | Gerät kurz vom Strom (oder nachts abwarten): keine rote Meldung „Gerät lehnt das Passwort ab“ mehr; im Verbindungsprotokoll ggf. „Anmeldung abgelehnt … neuer Versuch in …“, dann „Angemeldet“ und „Gerät läuft seit …“ (Build 23) | bei nächster Störung | offen |

| Anmeldung beim ersten Versuch | Shelly mehrmals ≥ 10 s vom Strom: im Verbindungsprotokoll jedes Mal „Anmeldung 1“ → Fehler 401 → „Anmeldung 2“ → „Angemeldet (Antwort 2)“, nie „Anmeldung abgelehnt“ (Build 25) | sofort | offen |

| Sperre (429) | Gerät gesperrt: Status „Gerät sperrt Anmeldungen“, Überblick „gesperrt bis …“, nach 5½ min von selbst angemeldet und „wieder verbunden“ (lila); Shelly neu starten hebt die Sperre auf (Build 24) | bei nächster Sperre | offen |

| Makro-Bearbeitung | Pause zwischen Schritten 1 s, neuer Schritt bekommt 1 s; Schritt per Drag & Drop verschieben → Übernehmen → Reihenfolge beim Ausführen; Bearbeiten-Symbol: Taste, Variable/Wert, Pause ändern; Konfigurator zeigt Makros (Build 18) | sofort | offen |

## Ideen für die nächsten Builds

- Mehrfachklick 1×/2×/3× je Taste (Loxone-Stil), Zeitfenster einstellbar – ausprobieren, was das Gerät hergibt.
- Fernbedienungen aus Online-Bibliotheken importieren (Flipper-IRDB u. a., nur auf Knopfdruck laden, vor dem Import testen).
- Langer Druck (aus dem Rohsignal nach dem Loslassen, Wiederholrahmen zählen).
- Option „Rohsignale empfangen“ im Controller (setzt `raw_receive` im Gerät).
- Unbekannte Tasten am Controller als Variable (dekodierter Code).
- Fernbedienungs-Kachel im Stil der Weboberfläche (Layout aus `function`).
- Klimaanlage als eigenes Gerät (Modus, Temperatur, Lüfter).
- RGBW-LED des Geräts (`IR_UI.SetConfig`): je Anlass (Anlernen, gespeichert, Zeitüberschreitung, gesendet) ein/aus, Farbe, Helligkeit im Controller-Formular; Variable „LED beim Senden“ für einen Nachtmodus. Freie Steuerung der LED bietet das Gerät nicht.
