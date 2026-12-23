# Versions-Historie

- 2.0.1 @ 23.12.2026 15:35
  - Änderung: Schaltflächen _Modul-Informationen_ und _Ressourcenverbrauch_ im neuen Panel „Protokollierung und Debug“ statt im Experten-Bereich
  - Fix: doppelte Übersetzungen (Innen-/Außentemperatur) bereinigt
  - Änderung: Listen im Formular 5 bis 20 Zeilen hoch (scrollen)
  - interne Änderungen
    - Übersetzungsdateien: eindeutige Gliederungs-Marker (gültiges JSON), doppelte bzw. nicht mehr benutzte Einträge entfernt
  - update submodule CommonStubs
    - Panel „Protokollierung und Debug“ mit Modul-Informationen/Ressourcenverbrauch, verdeckte Felder mit _einblenden_, Zuordnung des WebHooks prüfbar, Datenfluss-Helfer, Listen im Formular (Referenzen, Ressourcenverbrauch) 5 bis 20 Zeilen hoch

- 2.0 @ 19.12.2026 14:17
  - Änderung: Umstellung auf die Basisklasse `IPSModuleStrict`
    - die Statusvariablen sind schreibgeschützt, `SetValue()` aus eigenen Skripten ist nicht mehr möglich
  - Änderung: Mindestversion Symcon 8.2
  - interne Änderungen
  - update submodule CommonStubs
    - Unterstützung von `IPSModuleStrict`

- 1.9 @ 18.12.2026 15:00
  - Neu: optional Darstellungen statt Variablenprofilen (ab Symcon 9.0; Voreinstellung bei neuen Instanzen); bei Darstellungen werden keine Variablenprofile mehr angelegt, nicht mehr benutzte lassen sich im Experten-Bereich löschen
  - Neu: „Verringern der Luftfeuchtigkeit möglich“ farbig (Ja grün, Nein rot); bei Variablenprofilen erst nach „Variablenprofile erneut einrichten“ im Experten-Bereich
  - Änderung: Konfigurationsformular: Modul-Informationen und Ressourcenverbrauch im Experten-Bereich, Version in der Kopfzeile
  - Änderung: Variablenprofile werden erst beim Übernehmen der Konfiguration angelegt
  - Änderung: Mindestversion Symcon 8.0
  - Änderung: Voreinstellung „Darstellungen statt Variablenprofilen“ jetzt über `Migrate()`: bestehende Instanzen behalten beim Update verlässlich die Variablenprofile, neue Instanzen erhalten Darstellungen
  - update submodule CommonStubs
    - Darstellungen statt Variablenprofilen
    - Formular: Modul-Informationen als Dialog und auch im Debug
    - Darstellungen: negative Werte in roter Schrift (nicht bei dBm), Wertanzeige mit Abstufung der Einheit bzw. als Dauer
    - Prüfung von Werten gegen die Profil-Definition auch ohne angelegtes Variablenprofil
    - ApiCallCollect(): wechselnde Zahlen im Fehlertext von curl vereinheitlicht
    - Darstellungen: Hilfsfunktion für eine Datenrate mit Abstufung der Einheit
    - bestehende Instanzen behalten beim Update die Variablenprofile (über `Migrate()`)

- 1.8.1 @ 04.12.2026 10:42
  - Fix: bei deaktivierter Instanz wurden beim Systemstart trotzdem die Bedingungen geprüft
  - Fix: eine laufende Lüftungsphase (Verzögerung, Absenkung, Benachrichtigung) ging bei einem Neustart verloren; der Zeitpunkt der nächsten Aktion wird nun gespeichert und der Timer wiederhergestellt, ebenso die Überwachung der Soll-Temperaturen (ging auch beim Speichern der Konfiguration verloren)
  - Fix: beim Deaktivieren der Instanz bzw. ungültiger Konfiguration lief eine Lüftungsphase weiter (Benachrichtigungen, abgesenkte Temperatur); sie wird nun beendet und die Temperatur zurückgesetzt
  - Fix: das Benachrichtigungs-Script lief innerhalb der Sperre; dauerte es länger als 5 s, gingen gleichzeitige Fenster-Ereignisse (z. B. Schließen) verloren
  - Fix: "Schimmelbildung" wurde nur berechnet, wenn auch die Außenfeuchte konfiguriert war
  - Fix: Absenkung per Script erhielt beim Absenken den alten Sicherungsstand statt der aktuell gesicherten Werte
  - Fix: Taupunkt wird auf eine Nachkommastelle (statt ganze Grad) berechnet, die Schwellen der Schimmel-Warnung (1 K / 2 K) greifen damit genauer
  - Fix: bei 0 % Luftfeuchte wurden ungültige Werte (-INF/NAN) berechnet
  - Fix: Rechner für den Wärmeübergangswiderstand erlaubt negative Außentemperaturen
  - Fix: Bezeichnungen (Außenfeuchte in der Konfigurationsprüfung, Innen-Taupunkt im Experten-Bereich), fehlende Übersetzung
  - Neu: README beschreibt die Parameter des Absenkungs-Scripts sowie das Verhalten bei Neustart/Deaktivierung
  - Änderung: Versions-Historie aus dem README in CHANGELOG.md ausgelagert
  - interne Änderungen
    - GitHub-Action (Style-Check) entfernt
    - Build-Nummer in library.json fortlaufend (Anzahl der Commits)
  - update submodule CommonStubs
    - GetArrayElem() korrigiert
    - neu: GetOAuthState(), CheckOAuthState(), ClearOAuthState()
    - neu: MaskSecrets() inkl. optional unmaskierter Ausgabe im Debug
    - neu: UnregisterOAuth(), Fix UnregisterHook()

- 1.8 @ 12.05.2026 18:07
  - Fix: Änderung von deprecated php code
  - update submodule CommonStubs

- 1.7 @ 02.01.2025 14:28
  - Fix: Link zur Dokumentation korrigiert
  - interne Änderung
  - update submodule CommonStubs

- 1.6 @ 06.02.2024 09:46
  - Verbesserung: Angleichung interner Bibliotheken anlässlich IPS 7
  - update submodule CommonStubs

- 1.5 @ 03.11.2023 11:06
  - Neu: Ermittlung von Speicherbedarf und Laufzeit (aktuell und für 31 Tage) und Anzeige im Panel "Information"
  - update submodule CommonStubs

- 1.4 @ 06.07.2023 09:41
  - Neu: Angabe der Aussentemperatur bis zu der geheizt wird (also eine Absenkung Sinn macht)
  - Vorbereitung auf IPS 7 / PHP 8.2
  - update submodule CommonStubs
    - Absicherung bei Zugriff auf Objekte und Inhalte

- 1.3 @ 20.11.2022 15:51
  - Fix: die erste Wartezeit bis zur Meldung wird um die Verzögerung verkürzt
  - Neu: bei aktivierter "Lüften möglich"-Prüfung wird eine Benachrichtigung ausgelöst
  - update submodule CommonStubs

- 1.2.1 @ 18.10.2022 15:12
  - Fix: Korrektur zu 1.2 (VM_UPDATE-Handling)

- 1.2 @ 18.10.2022 11:37
  - Neu: optionale Variable zur temporären Unterdrückung von Benachrichtigungen
  - Fix: Verbesserung in MessageSink() um VM_UPDATE-Meldungen zu vermeiden 
  - update submodule CommonStubs

- 1.1 @ 08.10.2022 14:48
  - Neu: Absicherung des Zugriffs via Semaphore

- 1.0.4 @ 07.10.2022 13:31
  - update submodule CommonStubs
    Fix: Update-Prüfung wieder funktionsfähig

- 1.0.3 @ 27.09.2022 11:56
  - Neu: Einstellung zum Verhalten, falls die eingestellte Temperatur in der Absenkphase geändert wird

- 1.0.2 @ 19.09.2022 17:45
  - Neu: max. Anzahl von Wiederholung der Benachrichgtigung

- 1.0.1 @ 19.09.2022 10:10
  - Neu: Übergabe-Paramater an das "notice_script" erweitert und dokumentiert

- 1.0 @ 17.09.2022 11:57
  - Initiale Version
