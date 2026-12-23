# CMS-15 · Stufe 1: lokale Redaktionskonten und Audit

## Was diese Stufe leistet

Die bisherige Owner-Anmeldung bleibt unverändert. **Lokale Rollen und Audit** unter `admin-roles.php` (auch über die CMS-19-Redaktion erreichbar) aktiviert nur nach ausdrücklicher Owner-Bestätigung ein eigenes, installationsgebundenes Konto- und Audit-Verzeichnis. Für Websites mit vorhandener eigener Rollenverwaltung bzw. einem vertrauenswürdigen `app/site-proposal-access.php`-Adapter ist diese neutrale Einrichtung gesperrt: bestehende Konten und Auditdaten werden weder gelesen noch überschrieben. Keine automatische Migration.

Zwei Zusatzrollen nutzen einen **eigenen begrenzten Arbeitsbereich** unter `editor-access.php`. Ein vorhandenes Owner-Konto wird nie durch ein Zusatzkonto ersetzt.

| Zugang | Möglich | Nicht möglich |
|---|---|---|
| Owner | Bestehende Administration; lokale Konten anlegen, sperren, Rolle ändern, Kennwort neu setzen; Audit sehen | Keine zusätzliche automatische Veröffentlichung |
| Redaktion (`editor`) | CMS-19-Vorschläge mit Quellen privat vorbereiten, bestätigen und eine neue private Arbeitsfassung erstellen; eigene übernommene Erstfassungen lesen | Keine Bearbeitung vorhandener Inhalte, kein Zugriff auf fremde Mitarbeiterentwürfe, keine Freigabe, Veröffentlichung, Rücknahme, Sicherung oder Administration |
| Prüfung (`reviewer`) | Übernommene CMS-19-Erstfassungen **dieser Installation** lesend prüfen, einschließlich neuer Owner-Vorschläge | Keine Erstellung von Entwürfen, kein Zugriff auf andere bestehende private Inhalte, keine Freigabe, Veröffentlichung oder Administration |

Prüfkonten nur Personen geben, die alle nach der Aktivierung übernommenen CMS-19-Vorschläge des Projekts tatsächlich sehen dürfen. Die Ansicht zeigt maximal die letzten 100 zulässigen Auditereignisse und lädt ausschließlich die bestätigte Erstfassung aus der vorhandenen Versionshistorie, nicht eine später von anderen bearbeitete Arbeitsfassung.

## Einrichtung, Anmeldung, Widerruf

1. Im vorhandenen Owner-Editor anmelden. `admin-roles.php` öffnen und lokale Zusatzzugänge ausdrücklich aktivieren.
2. Benutzername und Rolle wählen, eigenes Kennwort zweimal eingeben. Verwenden Sie für jedes Konto ein eigenes, vom Owner-Kennwort verschiedenes starkes Kennwort. Es werden keine E-Mail-Einladungen oder Zugangsdaten verschickt. Teilen Sie Zugangsdaten selbst über einen geeigneten sicheren Weg.
3. In einer getrennten Browsersitzung unter `editor-access.php` anmelden. Owner und Redaktionszugang können nicht gleichzeitig dieselbe Sitzung verwenden. Ein Redaktionsteam erhält ausschließlich die begrenzte Vorschlagsbearbeitung; reine Prüfung bleibt lesend.
4. Rolle oder Kennwort neu setzen oder Konto sperren. Jede Änderung widerruft laufende Konto-Sitzungen und ausstehende Bestätigungstoken. Konten bleiben für die Historie mit unveränderlicher Kennung erhalten; deaktivierte Namen werden nicht erneut vergeben. Ein gesperrtes Konto kann nur durch eine ausdrücklich gesetztes neues Kennwort und Aktivierung wieder verwendet werden.
5. Die Administration sieht Zeitpunkt (UTC), Bearbeiter, Rolle, Aktion und Zuordnung im Audit. Es enthält keine Kennwörter, Texte, Quellen, Sitzungs- oder Zugangstoken. Eine getrennte Review-Bestätigung ist weiterhin erforderlich; **selbst die Rolle Prüfung kann nicht veröffentlichen**.

## Sicherheitsgrenzen

- Die Konto- und Auditdatei `var/cms-editorial-access.json` ist private Sicherheitskonfiguration neben der gewählten Datenbank. Sie enthält passwortgehashte Konten, eine zufällige Credential-Version, installationsgebundene Identität, Rate-Limits und minimales Audit. Schreibvorgänge sind gesperrt und atomar; die Datei wird mit privaten Rechten erstellt. Niemals unter `public/` ablegen oder in ein öffentliches Repository kopieren.
- JSON, SQLite und MariaDB verwenden denselben privaten Kontenbereich pro tatsächlicher Installation. Eine fremde Konto-Datei, ein fremdes Cookie, ungültige Daten oder ein unpassender Site-Adapter gestatten keinen Zugriff. Erfordert die Website eigene CMS15-Konten, hat deren Adapter Vorrang und die neutrale Zusatzverwaltung darf nicht parallel eingerichtet werden.
- Alle Änderungen benötigen die bestehende sichere Sitzung und CSRF; Login wechselt die Sitzungskennung. Konten- und installationsweite Fehlversuchsbegrenzung gilt auch für unbekannte Kontennamen; Fehler enthalten keine Angaben zur Existenz eines Kontos. Nach einer Stunde Inaktivität endet die Redaktionssitzung. Eine Änderung des Owner-Kennworts widerruft zusätzlich alle Zusatzsitzungen.
- Native Entwurfsschreibvorgänge prüfen Rolle und Credential-Version unter Kontosperre erneut. Die Arbeitsfassung entsteht ausschließlich durch das bisherige CMS-19-Protokoll. Ein Auditfehler nach der nativen Speicherung zeigt den bereits gespeicherten Entwurf als Fehler an und verhindert eine zweite Annahme. Der Owner kann ihn anhand der Fassungshistorie prüfen.
- Der Auditumfang ist begrenzt; eine Reserve pro aktivem Konto sichert auch bei vollem Audit die Möglichkeit einer protokollierten Kontosperre. Bei fehlgeschlagener Datenträgerspeicherung muss die Administration die Installation extern sichern; vorübergehende Deaktivierung durch sichere Verlagerung der privaten Konto-Datei außerhalb der Webroot unterbricht alle neutralen Zusatzanmeldungen. Nie löschen, um Audit oder Kennungen zurückzusetzen.
- Sicherheitsdaten sind absichtlich kein öffentlicher Inhalts- oder Demoexport; separat im geschützten Installationsbackup aufbewahren. Nicht mit fremden Instanzen austauschen. Eine geprüfte Sicherungs-/Migrationsfunktion für Konten und Audit bleibt ein eigener Arbeitsschritt.

## Abgrenzung und Migration

Dies ist eine erste, begrenzte **CMS-15-Teilstufe**, keine umfassende Mehrmandantenfähigkeit. Noch fehlen die Einbindung der normalen Inhaltseditoren, die echte Rolle mit Freigabe-/Rücknahmerecht und die vollständige Protokollierung solcher Veröffentlichungen; ebenso die Migration vorhandener Site-Konten, sichere Einladungs-/Resetprozesse und ein übergreifendes Mandantenmodell. Die TODO-Gesamtanforderung bleibt deshalb offen.

Die neutralen Primitiven liegen in `app/editorial-access.php`. Site-Daten, Account-Realm und Häufigkeiten historischer Konten dürfen nicht kopiert werden. Künftige Migration muss die vorhandenen Site-Accounts und deren Credential-Versionen/Audit nachweislich binden und erhalten, zunächst in einer getrennten Kopie prüfen, anschließend bewusst umschalten; kein stiller Parallelbetrieb oder Überschreiben des alten Stores. Die vorhandenen `hybridCmsSiteProposalContext`- und `hybridCmsSiteProposalAudit`-Hooks bleiben gültig.

## Abnahme

`python3 tests/cms15-roles-http.py json` bzw. `sqlite` (MariaDB nur in der isolierten CI). Testet Aktivierung und Verwaltung über HTTP, Passwort-Hashes, CSRF, Login-/Logout, per-Konto und globale Fehlversuchsbegrenzung, Owner/Redaktion/Prüfung, keine Veröffentlichung oder allgemeine Administration, unveränderte native Entwürfe, accountgebundene Leserechte, Widerruf, Inaktivität, Kopie eines fremden Cookies und Konto-Stores, Vorrang eines vorhandenen Site-Adapters, Audit ohne Geheimnisse sowie die Sperrreserve. Nur künstliche Testkonten, keine Änderung an produktiven Installationen.
