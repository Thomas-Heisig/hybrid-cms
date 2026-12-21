# CMS-14: Starterprofile für neue Websites

Ein Starterprofil legt auf Wunsch eine **neue** PHP-Installation mit
allgemeinen Seitenentwürfen an. Die Profile sind Zuordnungen für den Einstieg,
keine Kopie einer produktiven Website. Sie aktivieren keine Module und
veröffentlichen keine Inhalte.

```sh
php bin/setup-profile.php --list
php bin/setup-profile.php --plan regionalarchiv
php bin/setup-profile.php --create regionalarchiv "Neues Regionalarchiv" sqlite
php bin/set-password.php
```

`--list` und `--plan` ändern nichts und benötigen noch keinen Datenspeicher.
`--create` ist für einen neuen Checkout mit vorhandenem, leerem und privatem
`var/`-Ordner gedacht. Unterstützt sind SQLite und JSON. Bestehende oder
nicht leere Installationen werden abgewiesen. Falls ein erstmaliger Aufbau
nicht vollständig bestätigt wird, eine neue getrennte Installation verwenden;
der Assistent löscht keine Dateien.

Danach in **Redaktion → Inhalte** die Entwürfe aufrufen, Formulierungen und
Links prüfen und Seiten einzeln veröffentlichen. Die Profile definieren die
Struktur; Navigation, Farben, Medien, Altadressen, Domain und Freigabe bleiben
in der Verantwortung der jeweiligen Installation. Der statische Demo-Build
und bestehende CMS-Einrichtungen ändern sich dadurch nicht.

| Profil | Enthaltene Entwurfstypen | Absichtlich nicht enthalten |
| --- | --- | --- |
| `praxis` | Öffentliche Leistungen, Sprechzeiten, Anfahrt, befristete Hinweise | Patientendaten, Online-Anamnese, Termin- und Rezeptportal |
| `handwerk` | Betrieb, Leistungen, Materialien, freigegebene Referenzen, Kontakt | Kundenportal, Angebote, Buchhaltung, Auftrags- und Betriebsabläufe |
| `portfolio` | Profil, Projekte, Bibliothek, Publikations- und Quellenstruktur | Persönliche Daten anderer Personen, fremde Konten oder Medien |
| `themenprojekt` | Erklärung, Annahmen, Datenstand, Quellen, Änderungshinweise | Beispielzahlen, politische Empfehlungen, Steuer- oder Rechenformeln |
| `regionalarchiv` | Ortsgeschichte, Geschichten und Sagen, Gruppenaktivitäten, Bildnachweise | Bestehende Beiträge, Bilder, benutzerspezifische Spiele oder Archivimporte |
