# Öffentliche Redaktionswerkstatt

Die Werkstatt ergänzt eine bereits veröffentlichte CMS-Seite. Die Task-Liste ist eine deklarative projektspezifische Datei `config/workshop-tasks.json` (Schema 1, feste Kennungen, Gruppen, Quellen und Arbeitsaufträge); sie enthält weder Besucherangaben noch Zugangsdaten. Die neutrale Funktion ist ohne Katalog ausgeblendet. Die vorhandenen CMS-Seiten und Beiträge bleiben unverändert.

## Mitmachen

Aufgabe in der Themenwerkstatt öffnen, Hinweis und optional JPEG, PNG, WebP, PDF oder TXT einreichen. Bei einer Datei Herkunft, Zeitpunkt und Rechte angeben (unbekannte Angaben ausdrücklich kennzeichnen). Nur ein Anhang je Einsendung, bis 10 MiB; weitere Dateien separat derselben Aufgabe zuordnen. Kein öffentliches Forum und keine automatische Veröffentlichung. Namen und E-Mail sind freiwillig. Die Aufgabe bleibt offen, bis die Redaktion ihren Status ändert.

## Redaktion und lokale Bearbeitung

Im Hauptadministrator-Konto **Redaktion → Themenwerkstatt** öffnen. Eingänge, Herkunft, Rechte und Aufgabe prüfen. Jede Einsendung lässt sich als JSON und unveränderte Quarantänedatei herunterladen, mit PHP-ZIP zusätzlich als gemeinsames ZIP. Vor Öffnen oder Umbenennen der Quarantänedatei Sicherheitsprüfung durchführen; das CMS führt keine hochgeladenen Dateien aus und zeigt sie nicht inline. Nach lokaler Verarbeitung als bearbeitet markieren, Aufgabe nach fachlicher Prüfung auf „Erledigt“ setzen. Nicht mehr benötigte Einträge nach ausdrücklicher Bestätigung löschen.

Der private Eingang gehört ausschließlich zum Laufzeitbestand der jeweiligen Website. `var/workshop-inbox.json`, `var/workshop-*.upload` und die Sperrdatei bleiben außerhalb des Dokumentenstamms (`public/`), außerhalb von Git und der öffentlichen Inhaltsprojektion. **Nicht** durch eine lokale Kopie von var überschreiben. Vor Updates separat schützen und sichern; bei FileZilla Programmdateien / Aufgabenkatalog aktualisieren, nie den privaten Eingang ersetzen. In Git nur geprüfte, freigegebene Inhalte und Medien übernehmen, keine Besuchernachrichten oder Kontaktdaten. Downloads ändern den Eingang nicht. Eine private Datensicherung muss den Eingang und Anhänge gemeinsam umfassen; es ist absichtlich kein öffentliches CMS-Inhaltsbackup.

Die Werkstatt verwendet HTTPS-Sitzung, CSRF, Honeypot, MIME-/Größenprüfung, nicht ausführbare zufällige Dateinamen, Eigentümer-Authentifizierung und ein begrenztes Stunden-/Speicherkontingent. Maximal 250 Einsendungen / 512 MiB Anhangdaten, 30 Sendungen pro Stunde auf der Site, 5 je Sitzung. Keine Virenscan-Garantie. Der Server muss fileinfo und mbstring, für ZIP zusätzlich ZipArchive, sowie geeignete upload_max_filesize/post_max_size (mindestens 10 MiB plus Formular-Overhead) unterstützen. Bei abweichendem oder öffentlich zugänglichem Speicherpfad sind Uploads gesperrt. Vor Freigabe auf der Zielsite Datenschutzinformation, HTTPS, Dateirechte, HTTP-Schutz von var und tatsächlichen Upload/Download kontrollieren; neue Einsendungen können in der Redaktion pausiert werden.

## Abnahme

`python3 tests/workshop-http.py sqlite` bzw. `python3 tests/workshop-http.py json` startet eine getrennte Loopback-Testinstanz und prüft aufgabenbezogene Einsendung, CSRF, Dateityp, private Eigentümerdownloads, ZIP, Statuswechsel und Löschung. Die tatsächliche Hostinstallation ist separat abzunehmen.

## Split-CMS: vorhandene Inhalte zur Rechercheaufgabe

Der optionale Katalogschlüssel related_content_id bezeichnet eine stabile, 32-stellige CMS-Inhalts-ID. Ein explizit gespeicherter Zuordnungswert im Adminbereich hat Vorrang. Die öffentliche Aufgabendetailseite zeigt den Beitrag ausschließlich über die bestehende veröffentlichte Projektion (keine Entwürfe, zurückgezogenen, abgelaufenen oder ungelisteten Inhalte); der Link ändert weder den Aufgabenstatus noch die redaktionelle Freigabe. Im Admin wird der Katalogverweis als Vorschlag angezeigt und kann als Zuordnung gespeichert oder geändert werden. Unbekannte IDs werden nicht als öffentliche Inhalte angezeigt. Der Split-Katalog liegt in content-data/config/workshop-tasks.json. Betriebsdaten und private Einsendungen bleiben davon getrennt.
