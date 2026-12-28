# Gestaltungsverlauf

Der gemeinsame CMS-Core sichert beim Schreiben über die redaktionellen Funktionen
für Theme-Auswahl, Theme-Einstellungen und Website-Bausteine die vorherigen Daten
in `private/state/design-history`. Die bestehenden Konfigurationsdateien bleiben
die einzige aktive Datenbasis. Das Verzeichnis liegt außerhalb von `public/`; es
gehört zur vollständigen privaten Instanzsicherung, nicht zum öffentlichen Core
oder zu einem reinen Inhaltsexport.

Unter **Website – Gestaltungsverlauf** oder `admin-design-history.php` sehen
Administratoren Vorfassungen je Bereich. Vor der Übernahme sind Details zu prüfen
und die Wiederherstellung ausdrücklich zu bestätigen. Eine neue Wiederherstellung
sichert den bisherigen Stand erneut; keine Historie wird gelöscht. Ein Fehler beim
Sichern verhindert die Änderung. Gespeichert werden ausschließlich zuvor gelesene
Konfigurationen der vorbereiteten drei Bereiche, keine Zugangsdaten, Inhalte oder
Medien. Unveränderte Einstellungen legen keine neue Vorfassung an. Wenn eine
Datei vorher fehlte, werden die Core-Standardwerte gekennzeichnet.

- **Aktives Theme:** Die historische Theme-Auswahl kann erneut beantragt werden.
  Freigabe und Zeitpunkt werden vom aktuellen System neu geregelt; historische
  Freigaben oder aktive Zeitpläne werden nicht wieder eingespielt.
- **Theme-Einstellungen:** Alle Theme-Overrides werden zusammen anhand der
  aktuell installierten Pakete geprüft und atomar geschrieben.
- **Website-Bausteine:** Navigation, Fußzeile, Startseite und Sammlungen werden
  über die normale Validierung gespeichert. Nicht mehr öffentliche Inhalte und
  Medien werden nicht neu verlinkt; bei Konflikten wird nichts verändert.

Die Historie ist eine Vorfassung einer beantragten Änderung: Wenn die eigentliche
Aktivierung anschließend scheitert, bleibt ein gültiger, möglicherweise
identischer Sicherungspunkt erhalten. Nicht durch das CMS erfolgte Git-/Dateiänderungen
werden nicht automatisch rückwirkend aufgezeichnet. Mehrere Konfigurationsgruppen
werden absichtlich getrennt wiederhergestellt, da ihr Datenmodell getrennt ist.

`php tests/split-design-history.php` erstellt eine isolierte Website und prüft
Änderung, No-op, Restore, Rückversion, Mandantentrennung, Rollen und konkurrierende
Revisionen. Die tatsächliche Sicherung und Wiederherstellung einer gesamten
Instanz erfolgt mit den vorhandenen Backup-/Restore-Werkzeugen und schließt die
private Gestaltungshistorie ein.
