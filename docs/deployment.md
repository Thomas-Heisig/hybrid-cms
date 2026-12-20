# Deployment und Live-Stand

## Bestätigter Stand · 20. Dezember 2026

| Ziel | Bestätigt | Nicht daraus ableitbar |
| --- | --- | --- |
| [Öffentliche GitHub-Pages-Demo](https://thomas-heisig.github.io/hybrid-cms/) | Der [Designstand `93f8c19`](https://github.com/Thomas-Heisig/hybrid-cms/commit/93f8c19d7434518cdba05d07fc9cfbea8ae08a54) wurde mit [Pages-Lauf 50627943546](https://github.com/Thomas-Heisig/hybrid-cms/actions/runs/50627943546) gebaut und veröffentlicht. Das neue öffentliche Layout nutzt `assets/public.css`. Der nachfolgende [Bereinigungsstand `f515bdb`](https://github.com/Thomas-Heisig/hybrid-cms/commit/f515bdb195f9c5e69b8597e2e2bdc3c1b1dd66ad) hat nur versehentlich eingecheckte Cache-Dateien entfernt; auch sein [Pages-Lauf](https://github.com/Thomas-Heisig/hybrid-cms/actions/runs/50628085065) war erfolgreich. | GitHub Pages führt kein PHP aus. Redaktion, Anmeldung, Speicher und konfigurierbare Prüfungen sind dort nicht verfügbar. |
| Eigene PHP-Installationen | Für die aktuelle Hybrid-CMS-Fassung wurde auf keiner externen PHP-Zielsite ein Release-Nachweis erbracht. | Eine erreichbare Website, ein korrekter Seitentitel oder ein grüner GitHub-Lauf beweist keine Übernahme dieser Fassung. |

Aktuelle Läufe: [Static CMS demo](https://github.com/Thomas-Heisig/hybrid-cms/actions/workflows/pages-demo.yml). Das ist die laufende Quelle für spätere Deployments; die obige Tabelle dokumentiert den geprüften Ausgangsstand.

## Ergänzende Prüfungen

- [CMS-08: öffentliche Katalogfilter](https://thomas-heisig.github.io/hybrid-cms/inhalte.html) sind seit [Pages-Lauf 50629658452](https://github.com/Thomas-Heisig/hybrid-cms/actions/runs/50629658452) in der Demo verfügbar. Die Demo zeigt nur Typfilter; Themenfilter und Kartenkonfiguration gehören zur PHP-Site. Suche, Rechner, PHP-Verwaltung und Erweiterungszustand werden nicht exportiert.
- [CMS-07 wurde lesend an vier echten Websites erprobt](https://github.com/Thomas-Heisig/hybrid-cms/actions/runs/50630093501). Zwei Identitätsprüfungen waren erfolgreich. Ein Release-Nachweis für eine echte PHP-Zielinstallation steht weiterhin aus.

## Was geändert wurde

- Die Redaktion hat eine eigene Seitenleiste, eine Übersicht mit Kennzahlen und getrennte Arbeitsbereiche. **Website prüfen** ist Teil der Redaktion; die Prüfung startet weder Veröffentlichung noch Deployment.
- Die öffentliche Ansicht verwendet eine separate Gestaltung mit Startseite, Inhalts- und Themenkarten. Der statische Export zeigt nur fiktive veröffentlichte Inhalte. Er entfernt die Links zur Redaktion und exportiert ausschließlich die geprüften HTML- und CSS-Dateien sowie den Lizenzhinweis.
- Die Wege zu [Entwürfen und Veröffentlichungen](help/README.md), [Sicherung und Speicherwechsel](features/cms-06/cms-06-readme.md) und [Release-Prüfung](features/cms-07/cms-07-betrieb-readme.md) sind getrennt dokumentiert.

## Eine eigene PHP-Installation aktualisieren

1. Zielsite und aktuell installierte Fassung eindeutig bestimmen. Daten, Konfiguration, CMS-17-Definitionen, Erweiterungszustand und separate Dateien vorher sichern und die Wiederherstellung an einem getrennten Ziel testen.
2. Programmstand und ggf. erforderliche Migrationen zunächst an einer Testinstanz prüfen, siehe [Upgrade-Hinweise](../README.md#bestehende-installationen-aktualisieren). Nur `public/` darf öffentlich auslieferbar sein; reale Daten und Backups gehören nicht in GitHub oder in das Pages-Artefakt.
3. Nach dem Deployment öffentlich Startseite und Detailseite prüfen und die [CMS-07-Prüfung für genau diese Site](features/cms-07/cms-07-betrieb-readme.md) ausführen. Für einen konkreten Release-Nachweis muss die konfigurierte Kennung mit der ausgelieferten Kennung übereinstimmen.
4. In der Testinstanz auch Katalog, Suche und bei aktiviertem CMS-17 eine bekannte Beispielberechnung prüfen. CMS-07 ersetzt diese Funktionsprüfungen nicht. [Automatische Git-Updates](features/update/update-readme.md) sind geplant, nicht verfügbar.
