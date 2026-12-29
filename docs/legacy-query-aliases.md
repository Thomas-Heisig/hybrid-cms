# Historische Abfrageadressen bei CMS-Migrationen

Die bisherige Weiterleitungsverwaltung (`content_redirects`) bleibt die einzige Quelle für registrierte alte Adressen. Jeder Eintrag wird einer Inhalts-ID derselben Installation zugeordnet. Ein historischer Query-Link wird **nur** dann umgeleitet, wenn es genau eine aktive Zuordnung zu einem aktuell veröffentlichten, gelisteten und nicht gelöschten Inhalt mit eindeutiger kanonischer Adresse gibt.

Unterstützte exakte Identitäten für lokale Adressen sind:

- `/index.php?id=123`, `/?p=123`, `/?page_id=123` (auch der jeweils bewusst eingetragene Index-/Root-Pfad);
- `/index.php?view=themen&thema=handwerk` bzw. `view` oder `archiv`, jeweils mit einem optionalen `thema` (ASCII-Kurzname, keine beliebige Suchabfrage);
- `/bibliothek.php?kapitel=materialkunde`, wenn die Anfrage durch den CMS-Router verarbeitet wird.

Die Reihenfolge eindeutiger Query-Parameter ist bedeutungslos. Andere Schlüssel, doppelte Schlüssel, Arrays, kodierte Parameter, fremde URLs und frei eingegebene Suchtexte werden nicht akzeptiert. Native Links mit `seite`, `ansicht`, Sprache, Vorschau oder weiteren Parametern werden nicht von dieser Aliasregel übernommen. Dynamische Altseiten, Suchfunktionen und reale physische Erweiterungen behalten ihren eigenen Adapter bzw. ihre eigene Route.

Registrierte Aliase werden vor der gewöhnlichen und der gepinnten Legacy-Startseite geprüft. Nicht registrierte oder inaktive Aliase lösen keinen Redirect aus; die bisherige native bzw. projektspezifische Verarbeitung bleibt erhalten. Der Redirect verwendet ausschließlich die validierte HTTPS-Basis der Installation, sofern diese gesetzt wurde, sonst den lokalen CMS-Mount. Die eingehenden Host- und Forwarded-Header werden nicht verwendet. Alte Importzeilen bleiben erhalten; ungültige Zuordnungen können im Linkaudit festgestellt und in der Redaktion korrigiert werden. Es werden keine neuen Ziel-URLs oder öffentlich sichtbaren Inhalte automatisch erzeugt.

Regression: `php tests/redirect-admin.php` in der materialisierten Split-Distribution prüft die HTTP-Routen, Host-Manipulation, Mehrdeutigkeit, Nichtveröffentlichung, Mandantentrennung, Native-/Kompatibilitäts-Rendering und den geschützten Verwaltungsweg.
