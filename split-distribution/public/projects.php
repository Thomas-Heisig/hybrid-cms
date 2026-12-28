<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-project-catalog.php';
try {
    splitSecurityHeaders();header('Referrer-Policy: no-referrer');header('Cache-Control: no-store');
    if (!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true)) {header('Allow: GET, HEAD');http_response_code(405);exit;}
    if (!splitProjectRegistryPresent()) {http_response_code(404);exit('Nicht verfügbar.');}
    $cards=splitProjectPublicCards(splitProjectRegistry(),splitProjectCatalogState());
    if ($cards===[]) {http_response_code(404);exit('Nicht verfügbar.');}
    $site=splitSiteInstance();splitHtmlStart($site,'Projekte');
    echo '<h1>Projekte</h1><p>Eigenständige Anwendungen und Werkzeuge.</p><div class="portfolio-grid">';
    foreach($cards as $card) {
        echo '<article class="portfolio-card"><h2>'.h($card['title']).'</h2>';
        if($card['category']!=='')echo '<p>'.h($card['category']).'</p>';
        if($card['summary']!=='')echo '<p>'.h($card['summary']).'</p>';
        echo '<p><a href="'.h($card['launch_url']).'" rel="noopener noreferrer" target="_blank">Anwendung öffnen</a></p></article>';
    }
    echo '</div>';splitHtmlEnd();
} catch(Throwable $error) {error_log('Project catalog: '.get_class($error));http_response_code(404);exit('Nicht verfügbar.');}
