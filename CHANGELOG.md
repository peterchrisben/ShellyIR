# Changelog

## Version 1.0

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
