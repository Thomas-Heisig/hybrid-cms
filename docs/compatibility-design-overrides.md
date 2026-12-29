# Explicit design overrides for operator-pinned compatibility pages

The unchanged selected default keeps the registered original page output. Effective non-default settings switch to the CMS shell, without changing source templates or content data. Homepage settings are scoped to the registered index route; native content continues to use the normal theme engine.

The optional private trusted-presentation manifest can register home_design_targets and design_grid_classes. Targets use only unique elements identified by tag, a class token or ID, optionally restricted to an ancestor ID. PHP/HTML/CSS/XPath from content is never executed. New text is inserted as text; image overrides are resolved via the existing public media policy. Hidden sections and original content remain intact in storage. Non-unique or missing targets are skipped. The grid classes mark existing visual card grids only; never calculator layouts or form controls.

A fixed scoped stylesheet loaded after the pinned compatibility bridge applies validated appearance choices. This is not a free-form template builder: site operators must explicitly map legacy components. Unmapped fields and theme-specific native components are not substituted. Reset removes the overrides and returns to the original output.

## Kanonische öffentliche Adresse

Bei einer Betreiber-gepinnten Kompatibilitätsvorlage setzt Hybrid CMS die kanonische Adresse aus `public_base_url` und dem registrierten HTML-Pfad. Für `index.html` entspricht sie der Basisadresse; andere registrierte Seiten behalten ihren stabilen HTML-Pfad. Der ursprüngliche Inhalt, die Vorlagenpins und die Formularfelder bleiben unverändert. Auch die native Gestaltung übernimmt diesen kanonischen Kopf. Unveröffentlichte beziehungsweise Theme-Vorschauen erhalten keine Canonical-Adresse und werden mit `noindex, nofollow` versehen; Host-Header, Abfrageparameter und Vorschau-Signaturen sind nie Teil der kanonischen URL.
