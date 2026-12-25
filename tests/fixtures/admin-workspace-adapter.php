<?php
declare(strict_types=1);
namespace HybridCms\Site\AdminWorkspace;
/** Deployment-only synthetic adapter. Never install this in a real CMS. */
function section(array $query, mixed $action): string
{
    return match (true) {
        $action==='invalid-adapter-result'=>'unexpected-section',
        $action==='save'=>'inhalte',
        ($query['bereich']??null)==='legacy'=>'betrieb',
        default=>'uebersicht',
    };
}
