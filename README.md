# Eightree WLAN-Steckdosen für IP-Symcon (Tuya lokal)

Autor: Zerfasm · Version 1.4

Steuert Eightree-WLAN-Steckdosen **lokal im Heimnetz** (ohne Cloud beim Schalten) und bietet je Steckdose:

- Suche im WLAN und Anlegen per Haken (Konfigurator)
- Ein/Aus-Variable, Status-Abfrage alle 15 s
- **Wochenplan je Steckdose** (Symcon-Wochenplan, in Konsole und Visualisierung bearbeitbar)
- **Dämmerungsschaltung je Steckdose**: bei Sonnenuntergang ein, bei Sonnenaufgang (oder fester Uhrzeit) aus, mit Versatz in Minuten
- **Abwesenheit**: Variable „Bei Abwesenheit“ (unverändert / ausschalten / einschalten)
- **Schaltprotokoll** je Steckdose: wann ein/aus und wodurch (Wochenplan, Dämmerung, Abwesenheit, Visualisierung, App …), beim Ausschalten mit Einschaltdauer und Verbrauch
- **Strommessung** (nur Modelle mit Messung): Leistung (W), Strom (A), Spannung (V), Verbrauch (kWh), automatisch im Archiv geloggt

Eightree-Dosen sind Tuya-Geräte (App „Smart Life“ bzw. „Tuya Smart“). In UniFi erscheinen sie als `lwip0 xx:xx`.
Unterstützt werden die Tuya-Protokolle 3.1, 3.3, 3.4 und 3.5 (Erkennung automatisch).

---

## 1. Installation

1. Im Modul-Verzeichnis von IP-Symcon einen Ordner `WLAN_Steckdosen` anlegen und den Inhalt der ZIP-Datei hinein entpacken (`library.json` liegt direkt in diesem Ordner). Bei einem Update den Inhalt des vorhandenen Modulordners ersetzen, keinen zweiten Ordner anlegen:
   - Windows: `C:\ProgramData\Symcon\modules\`
   - Linux / SymBox / Raspberry Pi: `/var/lib/symcon/modules/`
   - Docker: in das gemappte Verzeichnis `.../symcon/modules/`
2. IP-Symcon-Dienst neu starten (SymBox: über die Verwaltungsoberfläche neu starten).
3. Konsole → Objektbaum → Instanz hinzufügen → „Eightree Konfigurator“ anlegen.

(Alternativ: den Ordner in ein Git-Repository legen und dessen URL unter *Kern Instanzen → Modules → +* eintragen.)

## 2. Local Keys besorgen (einmalig)

Für die lokale Steuerung braucht jede Steckdose ihren **Local Key** (16 Zeichen). Den kennt nur die Tuya-Cloud.
Am bequemsten lädt der Konfigurator die Keys selbst – dafür brauchst du einen kostenlosen Tuya-Entwicklerzugang:

1. Auf <https://platform.tuya.com> registrieren und anmelden (anderes Passwort als in der App ist ok).
2. *Cloud → Development → Create Cloud Project*:
   - Development Method: **Smart Home**
   - Data Center: **Central Europe Data Center** (für Deutschland üblich)
3. Bei den API-Diensten mindestens **IoT Core** und **Authorization Token Management** aktiviert lassen.
4. Im Projekt: *Devices → Link App Account → Add App Account* → QR-Code erscheint.
   In der Smart-Life-App (bzw. Eightree-/Tuya-App): *Ich → Scan-Symbol oben rechts* → QR-Code scannen → bestätigen.
   Danach stehen deine Steckdosen im Tuya-Projekt.
5. Im Projekt unter *Overview* stehen **Access ID/Client ID** und **Access Secret/Client Secret**.
6. Im Konfigurator unter „Tuya-Cloud-Zugang“: Rechenzentrum „Mitteleuropa“ und Access ID eintragen und **übernehmen**. Danach unter „Local Keys aus der Tuya-Cloud laden“ das Access Secret eingeben → **Local Keys aus Tuya-Cloud laden**.
   Das Secret wird nur für diesen Abruf verwendet und nicht gespeichert.

Hinweise:
- Der „IoT Core“-Testzeitraum läuft nach einigen Monaten ab und muss dann kostenlos verlängert werden. Für den laufenden Betrieb ist das egal – die Cloud wird nur zum Abrufen der Keys gebraucht.
- **Wenn du eine Steckdose neu in der App anlernst, ändert sich ihr Local Key.** Dann Keys erneut laden und „Angehakte Steckdosen anlegen“ drücken (aktualisiert die bestehende Instanz).
- Ohne Cloud-Zugang kannst du die Keys auch manuell (z. B. mit dem Python-Tool `tinytuya wizard`) ermitteln und in der Liste in die Spalte „Neuer Local Key“ eintragen.
- Die Liste zeigt nur „vorhanden“ mit den letzten 3 Zeichen oder „fehlt“. Bleibt „Neuer Local Key“ leer, behält die Steckdose ihren gespeicherten Key.
- Sobald eine Steckdose angelegt ist, wird ihr Key aus den Cloud-Daten des Konfigurators entfernt. **Cloud-Daten löschen** entfernt auch alle übrigen geladenen Namen und Keys. Angelegte Steckdosen sind davon nicht betroffen.

## 3. Steckdosen suchen und anlegen

1. **Netzwerk nach Steckdosen durchsuchen** (dauert ca. 10 s).
2. In der Liste die gewünschten Dosen **anhaken**, Namen ggf. direkt in der Liste ändern.
3. **Angehakte Steckdosen anlegen** – fertig. Bereits angelegte Dosen sind grün markiert.

Die Suche lauscht auf die UDP-Broadcasts der Dosen (Ports 6666, 6667, 7000). Wenn nichts gefunden wird:
- IP-Symcon muss im **selben Netz/VLAN** wie die Steckdosen sein.
- UniFi-WLAN-Einstellungen prüfen: **Client Device Isolation** aus, **Multicast and Broadcast Control/Filtering** aus (oder IP-Symcon als Ausnahme).
- Tipp: In UniFi für jede Steckdose eine **feste IP (Fixed IP)** vergeben. Ein erneuter Scan trägt geänderte IPs aber auch automatisch nach, sofern die Steckdose dort die Prüfung mit ihrem gespeicherten Local Key besteht. Sonst bleibt die bisherige IP und es erscheint ein Hinweis.
- Wurde eine Dose neu angelernt und hat zugleich eine neue IP: zuerst den neuen Key laden und übernehmen, dann erneut suchen. Bei Dosen mit dem alten Protokoll 3.1 ist die Prüfung nicht möglich, dort die neue IP von Hand eintragen.

## 4. Pro Steckdose

| Variable | Bedeutung |
|---|---|
| Status | Ein/Aus (schaltbar) |
| Zeitplan aktiv | schaltet den Wochenplan dieser Dose ein/aus |
| Wochenplan | Symcon-Wochenplan mit den Aktionen „An“/„Aus“ – Zeiten frei pro Wochentag einstellbar |
| Dämmerungsschaltung aktiv | schaltet die Sonnenuntergang/-aufgang-Automatik dieser Dose ein/aus |
| Nächste Dämmerungsschaltung | zeigt den nächsten Schaltzeitpunkt |
| Bei Abwesenheit | unverändert / ausschalten / einschalten |
| Schaltprotokoll | Tabelle der letzten Schaltvorgänge mit Zeit, Aktion, Einschaltdauer, Verbrauch (nur mit Strommessung) und Auslöser |
| Leistung, Verbrauch, Strom, Spannung | nur bei Dosen mit Messung, werden automatisch angelegt und archiviert |

**Abwesenheit:** In der Instanz unter „Abwesenheit“ eine vorhandene Boolean-Variable wählen (z. B. Anwesenheit oder „Alarmanlage scharf“ mit Haken „TRUE bei Abwesenheit“).
Bei Abwesenheit schaltet die Dose wie eingestellt und der Wochenplan wird ignoriert. Bei Rückkehr gilt wieder der Zustand vor der Abwesenheit bzw. der zuletzt geplante Zustand.

**Wochenplan:** Beim Anlegen entsteht ein Plan Mo–So mit Ein um 07:00 und Aus um 22:00 – er ist zunächst **inaktiv**. Zeiten im Wochenplan anpassen und „Zeitplan aktiv“ einschalten.

**Dämmerungsschaltung:** In der Instanz unter „Dämmerungsschaltung“ einstellen:
- Einschalten bei Sonnenuntergang, Versatz in Minuten (z. B. -30 = eine halbe Stunde vorher)
- Ausschalten bei Sonnenaufgang (mit Versatz) **oder** zu einer festen Uhrzeit (z. B. 23:00)
- Der Standort kommt aus dem Location Control von Symcon (Kern Instanzen → Location). Nur falls dort keiner hinterlegt ist, Breiten-/Längengrad in der Instanz eintragen.
- „Nächste Schaltzeiten anzeigen“ prüft die Berechnung. Beim Aktivieren wird sofort der passende Zustand gesetzt (nachts an, tagsüber aus).

Wochenplan und Dämmerungsschaltung lassen sich je Dose einzeln oder gemeinsam nutzen. Sind beide aktiv, gilt jeweils der zuletzt fällige Schaltbefehl. Bei Abwesenheit (Modus aus/ein) werden beide ignoriert.

**Schaltprotokoll:** Jeder Schaltvorgang wird mit Zeit und Auslöser festgehalten: Visualisierung, Wochenplan, Dämmerung, Abwesenheit/Rückkehr, „Ein für X Min.“, Skript/Konsole und auch **extern** (App oder Taste an der Dose, erkannt bei der nächsten Statusabfrage). Fehlgeschlagene Schaltversuche erscheinen rot, ignorierte Planbefehle während der Abwesenheit ebenfalls. Unter „Schaltprotokoll“ lassen sich die Anzahl der Einträge einstellen, das Protokoll löschen und optional alle Vorgänge zusätzlich in die Symcon-Meldungen schreiben. Der Status Ein/Aus wird außerdem im Archiv geloggt (Verlauf als Graph).

Bei jedem **Ausschalten** stehen in eigenen Spalten die **Einschaltdauer** (seit dem letzten Einschalten) und – nur bei Dosen mit Strommessung – der **Verbrauch in kWh** in dieser Zeit. Die Spalte „Verbrauch“ erscheint nur bei Dosen mit Messung. Ein „–“ bedeutet, dass der Einschaltzeitpunkt nicht bekannt ist (z. B. war die Dose schon an, als das Modul eingerichtet oder auf 1.3 aktualisiert wurde). Der Verbrauch wird aus den Messwerten der Statusabfragen berechnet und ist daher so genau wie das Abfrageintervall.

**Verbrauch:** Wird aus der gemessenen Leistung aufsummiert (kWh) und im Archiv als Zähler geloggt, sodass Tages-/Monatswerte im Graphen erscheinen.

## 5. Befehle für Skripte

```php
ETS_SetState($id, true);       // ein
ETS_SetState($id, false);      // aus
ETS_Toggle($id);
ETS_SwitchOnFor($id, 30);      // 30 Minuten ein, dann aus
ETS_Update($id);               // Status sofort abfragen
ETS_ClearLog($id);             // Schaltprotokoll löschen
```

## 6. Fehlersuche

- Instanzstatus „Local Key oder Protokollversion falsch“: Key neu laden (siehe oben) – meist wurde die Dose neu angelernt.
- „nicht erreichbar“: IP prüfen; die Dose erlaubt oft nur wenige gleichzeitige lokale Verbindungen.
- Debug-Fenster der Instanz zeigt alle Datenpunkte (DPs). Abweichende DP-Nummern für die Messung lassen sich unter „Strommessung“ einstellen.

## Änderungsprotokoll

**1.4** (27.12.2026)
- Konfigurator zeigt Local Keys nur noch verdeckt; neue Keys werden in einer eigenen Spalte eingegeben
- Geänderte IP-Adressen werden erst nach geprüfter Verbindung mit dem gespeicherten Local Key übernommen
- Access Secret wird nicht mehr gespeichert, ein früher gespeichertes wird beim Update entfernt
- Keys angelegter Steckdosen werden aus den Cloud-Daten entfernt, neuer Knopf „Cloud-Daten löschen“

**1.3** (20.12.2026)
- Schaltprotokoll: beim Ausschalten Einschaltdauer und Verbrauch (kWh) in der Zeit, jeweils eigene Spalte; Verbrauch nur bei Dosen mit Strommessung
- Einschaltdauer und Verbrauch auch in den Symcon-Meldungen (falls aktiviert)

**1.2** (12.12.2026)
- Schaltprotokoll je Steckdose (Zeit, Aktion, Auslöser, Fehler), optional in den Symcon-Meldungen
- Ein/Aus-Status wird im Archiv geloggt
- Autor: Zerfasm

**1.1** (12.12.2026)
- Dämmerungsschaltung: bei Sonnenuntergang ein, bei Sonnenaufgang oder fester Uhrzeit aus, jeweils mit Versatz
- Anzeige der nächsten Dämmerungsschaltung

**1.0** (11.12.2026)
- Konfigurator: Suche im WLAN, Auswahl per Haken, Local Keys aus der Tuya-Cloud
- Lokale Steuerung (Tuya-Protokoll 3.1/3.3/3.4/3.5), Wochenplan je Dose
- Abwesenheitsverhalten je Dose, Strommessung mit Archiv-Logging
