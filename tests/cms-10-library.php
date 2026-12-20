<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/library.php';

use function HybridCms\Library\isLearningChapter;
use function HybridCms\Library\parseLearningChapter;
use function HybridCms\Library\renderLearningChapter;

function assertCms10(bool $condition, string $message): void
{
    if (!$condition) {
        throw new LogicException($message);
    }
}

$body = <<<'TEXT'
:::cms10
# Einführung
Die Bäume wachsen im Wald.
## Vertiefung
```text
:::lernbaustein
```
:::lernbaustein
Titel: Übung <script>
Lernziel: Bäume bestimmen
Dauer: 10
Mikroaufgabe: Ein Blatt untersuchen
Quelle: https://example.org/quelle
Weiterlink: #abschnitt-2
:::
TEXT;

assertCms10(isLearningChapter($body) && !isLearningChapter('Bisheriger Klartext'), 'Formatkennung.');
$chapter = parseLearningChapter($body);
assertCms10(count($chapter['units']) === 1 && str_contains($chapter['body'], ':::lernbaustein'),
    'Codeblöcke dürfen keine Lernbausteine erzeugen.');
$html = renderLearningChapter($body);
assertCms10(str_contains($html, 'href="#abschnitt-2"') && str_contains($html, 'id="abschnitt-2"')
    && str_contains($html, '10 Minuten') && str_contains($html, 'Bäume bestimmen')
    && str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'),
    'Inhaltsverzeichnis, Lernfelder oder HTML-Escaping.');
$singleHeading = str_replace("## Vertiefung\n", '', str_replace('#abschnitt-2', '#abschnitt-1', $body));
$singleHtml = renderLearningChapter($singleHeading);
assertCms10(str_contains($singleHtml, 'In diesem Kapitel')
    && str_contains($singleHtml, 'href="#abschnitt-1"') && str_contains($singleHtml, 'id="abschnitt-1"'),
    'Ein Kapitel mit einer Überschrift benötigt ein Inhaltsverzeichnis.');
assertCms10(tableOfContents("# Überschrift\nText", 'structured') === '',
    'Das bisherige Inhaltsverzeichnis anderer Inhalte muss unverändert bleiben.');

foreach ([
    str_replace('Dauer: 10', 'Dauer: 0', $body),
    str_replace('Quelle: https://example.org/quelle', 'Quelle: javascript:alert(1)', $body),
    str_replace('https://example.org/quelle', 'https://user:secret@example.org/', $body),
    str_replace('Weiterlink: #abschnitt-2', 'Weiterlink: #abschnitt-3', $body),
    substr($body, 0, -3),
] as $invalid) {
    try {
        parseLearningChapter($invalid);
        throw new LogicException('Ungültiger Lernbaustein wurde angenommen.');
    } catch (InvalidArgumentException) {
    }
}

$second = "\n:::lernbaustein\nTitel: Zweite Übung\nLernziel: Prüfen\nDauer: 1\n"
    . "Mikroaufgabe: Prüfen\nQuelle: https://example.org/\n"
    . "Weiterlink: structured.php?slug=kapitel-zwei\n:::";
assertCms10(count(parseLearningChapter($body . $second)['units']) === 2, 'Mehrere Lernbausteine.');
echo "CMS-10 parser passed\n";
