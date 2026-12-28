<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'format.php';

const SPLIT_RENDERED_FUNCTIONAL_BLOCKS = ['faq', 'opening-hours', 'person', 'source-note', 'cta', 'teaser', 'related', 'content-list', 'gallery'];

function splitRenderInline(string $text): string
{
    $parts = preg_split(
        '~(`[^`\r\n]+`|\*\*[^*\r\n]+\*\*|\[[^\]\r\n]+\]\((?:https?://|mailto:|index\\.php\\?|media:)[^\\s)]+\))~u',
        $text,
        -1,
        PREG_SPLIT_DELIM_CAPTURE
    );
    if ($parts === false) {
        return h($text);
    }
    return implode('', array_map(static function (string $part): string {
        if (preg_match('~\]\(media:[^)]*\)\z~', $part) === 1) {
            return h($part);
        }
        return renderInlinePart($part);
    }, $parts));
}

/**
 * Split instances use immutable native media IDs in addition to legacy numeric references.
 * Reinterpret only complete image blocks that the classic grammar classified as invalid.
 * All other document syntax, especially fenced code and classic rendering, stays unchanged.
 */
function splitDocumentBlocks(string $text, bool $allowToolLinks = false): array
{
    return array_map(static function (array $block): array {
        if ($block['kind'] !== 'invalid-image') {
            return $block;
        }
        $line = $block['text'];
        if (preg_match('~\A!\[([^\]\r\n]{0,400})\]\(media:([a-fA-F0-9]{32})\)\z~uD', $line, $match) === 1) {
            return [
                'kind' => 'media-image',
                'media_id' => strtolower($match[2]),
                'decorative' => false,
                'alt' => $match[1],
            ];
        }
        if (preg_match('~\A!\{decorative\}\(media:([a-fA-F0-9]{32})\)\z~D', $line, $match) === 1) {
            return [
                'kind' => 'media-image',
                'media_id' => strtolower($match[1]),
                'decorative' => true,
                'alt' => '',
            ];
        }
        return $block;
    }, documentBlocks($text, $allowToolLinks));
}

/** Contextual alt text in a native image block is escaped by the ordinary media renderer. */
function splitNativeMediaAlt(array $media, array $block): array
{
    if (is_string($block['media_id'] ?? null) && is_string($block['alt'] ?? null) && trim($block['alt']) !== '') {
        $media['alt_text'] = $block['alt'];
    }
    return $media;
}

/** Keep explicit editorial captions attached to their approved image, without moving
 * material across a heading. A lone image at a section end can share its immediately
 * preceding narrative paragraph; all image-to-image ordering stays intact. */
function splitAtlasReadingBlocks(array $blocks, array $inlineMedia): array
{
    $result = [];
    $count = count($blocks);
    for ($i = 0; $i < $count; $i++) {
        $block = $blocks[$i];
        $media = match ($block['kind']) {
            'image' => $inlineMedia['local:' . $block['src']] ?? null,
            'media-image' => $inlineMedia[(string) $block['media_id']] ?? null,
            default => null,
        };
        $informative = $block['kind'] === 'image' ? ($block['purpose'] ?? '') !== 'decorative'
            : !($block['decorative'] ?? false);
        if (!is_array($media) || !($media['atlas_reading_image'] ?? false)
            || ($media['atlas_cover_shown'] ?? false) || !$informative) {
            $result[] = $block;
            continue;
        }
        $block['atlas_caption'] = '';
        if (($blocks[$i + 1]['kind'] ?? '') === 'p') {
            $lines = explode("\n", $blocks[$i + 1]['text'], 2);
            $caption = trim($lines[0]);
            // Only explicit, short caption lines are reparented. Longer prose and links remain in the text.
            if (mb_strlen($caption, 'UTF-8') <= 220
                && preg_match('/\A(?:Abb(?:ildung)?\.?\s+\d+\b|Bildunterschrift\s*:|(?:Bild|Foto|Aufnahme)\s*:|[^.\n]{1,60}(?:foto|aufnahme)\.\s*(?:Foto|Quelle|Urheber)\s*:)/iu', $caption) === 1
                && !str_contains($caption, '[') && !str_contains($caption, '`')) {
                $block['atlas_caption'] = $caption;
                if (isset($lines[1]) && trim($lines[1]) !== '') {
                    $blocks[$i + 1]['text'] = $lines[1];
                } else {
                    $i++;
                }
            }
        }
        $prev = count($result) - 1;
        $next = $blocks[$i + 1] ?? [];
        // Float beside the preceding paragraph only when no substantial following
        // paragraph exists; this is a local layout change, not a change to the stored narrative.
        if ($prev >= 0 && $result[$prev]['kind'] === 'p' && empty($result[$prev]['atlas_illustrated'])
            && mb_strlen($result[$prev]['text'], 'UTF-8') >= 220
            && (($next['kind'] ?? '') !== 'p' || mb_strlen($next['text'], 'UTF-8') < 160)) {
            $paragraph = array_pop($result);
            $paragraph['atlas_illustrated'] = true;
            $result[] = $block;
            $result[] = $paragraph;
        } else {
            $result[] = $block;
        }
    }
    return $result;
}

/** Render only the currently listed publication projection.
 * A per-render cap bounds DB and media review work; no recursive body rendering.
 */
/** Only same-site explicit relatedTo relationships, not private draft titles or arbitrary graph queries. */
function splitRelatedBlockPages(string $source,int $limit):array
{
    if(count(splitPublishedPages(contentIds:[$source]))!==1)return [];
    $db=splitContentDatabase();$site=splitSiteConfig()['site_id'];
    $q=$db->prepare("SELECT CASE WHEN from_content_id=? THEN to_content_id ELSE from_content_id END AS other_id,
        MIN(sort_order) AS priority FROM content_relations WHERE site_id=? AND relation_type='relatedTo'
        AND (from_content_id=? OR to_content_id=?) AND from_content_id<>to_content_id
        GROUP BY other_id ORDER BY priority,other_id LIMIT 48");
    $q->execute([$source,$site,$source,$source]);$ids=array_values(array_filter($q->fetchAll(PDO::FETCH_COLUMN),static fn($id)=>\HybridCms\PageBlocks\contentId($id)));
    if(!$ids)return [];
    $pages=array_column(splitPublishedPages(contentIds:$ids),null,'content_id');
    $ordered=[];foreach($ids as $id){if(isset($pages[$id]))$ordered[]=$pages[$id];if(count($ordered)>=$limit)break;}
    return $ordered;
}

/** Gallery receives the existing inline projection. No direct media lookup or external URLs. */
function splitRenderGalleryBlock(array $fields,array $inlineMedia):string
{
    $fields=\HybridCms\PageBlocks\contentBlockValues('gallery',$fields);
    if($fields===null)return '';
    $items='';
    foreach($fields['ids'] as $id){
        $media=$inlineMedia[$id]??null;
        if(!is_array($media)||($media['media_id']??null)!==$id||!is_string($media['inline_url']??null))continue;
        $public='media.php?id='.$id.'&file='.($media['file_id']??'');
        $preview=preg_match('~\Aadmin-media\.php\?asset='.preg_quote($id,'~').'&file=[0-9]{1,2}\z~D',$media['inline_url'])===1;
        if(!hash_equals($public,$media['inline_url'])&&!$preview)continue;
        if(trim((string)($media['alt_text']??''))===''&&trim((string)($media['title']??''))==='')continue;
        // The resolver supplies only current-version, rights-cleared public references.
        $caption=is_string($media['title']??null)?$media['title']:'';
        $items.='<li>'.splitRenderPublicMedia($media,$media['inline_url'],compactCredit:true,readingImage:true,inlineCaption:$caption).'</li>';
    }
    if($items==='')return '';
    return '<section class="cms-content-block cms-content-block--gallery"><h2>'.h($fields['title']).'</h2><ul class="cms-content-gallery">'.$items.'</ul></section>';
}
function splitRenderContentBlock(string $name,array $fields,int $headingLevel=2):string
{
    if(!function_exists('splitPublishedPages'))return '';
    $validated=\HybridCms\PageBlocks\contentBlockValues($name,$fields);
    if($validated===null)return '';
    $fields=$validated;
    if($name==='cta'){
        $pages=splitPublishedPages(contentIds:[$fields['content_id']]);
        if(count($pages)!==1)return '';
        $url='index.php?seite='.rawurlencode($pages[0]['slug']);
        return '<p class="cms-content-cta"><a class="cms-content-cta-link" href="'.h($url).'">'.h($fields['label']).'</a></p>';
    }
    $autoRelated=$name==='related'&&($fields['mode']??null)==='auto';
    $pages=$name==='content-list'
        ? splitPublishedPages(limit:$fields['limit'],type:$fields['type'],sort:$fields['sort'])
        : ($autoRelated?splitRelatedBlockPages($fields['source_id'],$fields['limit']):splitPublishedPages(contentIds:$fields['ids']));
    if($name!=='content-list'&&!$autoRelated){
        $byId=array_column($pages,null,'content_id');$pages=[];
        foreach($fields['ids'] as $id)if(isset($byId[$id]))$pages[]=$byId[$id];
    }
    if(!$pages)return '';
    $heading=in_array($headingLevel,[2,3],true)?$headingLevel:2;
    $html='<section class="cms-content-block cms-content-block--'.h($name).'"><h'.$heading.'>'.h($fields['title']).'</h'.$heading.'><ul class="cms-content-cards">';
    foreach($pages as $page){
        $url='index.php?seite='.rawurlencode($page['slug']);
        $html.='<li class="cms-content-card">';
        foreach($page['public_media']??[] as $media){
            if(($media['usage_role']??null)==='cover'){
                $html.=splitRenderPublicMedia($media,compactCredit:true,previewHref:$url);break;
            }
        }
        $html.='<div class="cms-content-card-text"><h'.($heading+1).'><a href="'.h($url).'">'.h($page['title']).'</a></h'.($heading+1).'>';
        if(is_string($page['summary']??null)&&trim($page['summary'])!=='')$html.='<p>'.h($page['summary']).'</p>';
        $html.='</div></li>';
    }
    return $html.'</ul></section>';
}

function splitRenderStructuredBody(string $text, array $inlineMedia = []): string
{
    $html = '';
    $contentBlocks=0;
    foreach (splitAtlasReadingBlocks(splitDocumentBlocks($text, false), $inlineMedia) as $block) {
        switch ($block['kind']) {
            case 'heading':
                $tag = 'h' . $block['level'];
                $html .= '<' . $tag . ' id="' . h($block['anchor']) . '">'
                    . splitRenderInline($block['text']) . '</' . $tag . '>';
                break;
            case 'ul':
            case 'ol':
                $tag = $block['kind'];
                $html .= '<' . $tag . '>';
                foreach ($block['items'] as $item) {
                    $html .= '<li>' . splitRenderInline($item) . '</li>';
                }
                $html .= '</' . $tag . '>';
                break;
            case 'quote':
                $html .= '<blockquote><p>' . splitRenderInline($block['text']) . '</p></blockquote>';
                break;
            case 'code':
                $html .= '<pre><code>' . h($block['text']) . '</code></pre>';
                break;
            case 'image':
                $media = $inlineMedia['local:' . $block['src']] ?? null;
                if (is_array($media) && ($media['atlas_cover_shown'] ?? false)) {
                    $html .= '<p class="atlas-inline-cover-reference"><a href="#atlas-title-image">Abbildung siehe Titelbild</a></p>';
                    break;
                }
                $html .= is_array($media)
                    ? splitRenderPublicMedia($media, $media['inline_url'], $block['purpose'] === 'decorative', readingImage: ($media['atlas_reading_image'] ?? false), inlineCaption: $block['atlas_caption'] ?? null)
                    : '<p>Bildverweis noch nicht freigegeben.</p>';
                break;
            case 'media-image':
                $media = $inlineMedia[(string) $block['media_id']] ?? null;
                if (is_array($media) && ($media['atlas_cover_shown'] ?? false)) {
                    $html .= '<p class="atlas-inline-cover-reference"><a href="#atlas-title-image">Abbildung siehe Titelbild</a></p>';
                    break;
                }
                $html .= is_array($media)
                    ? splitRenderPublicMedia(splitNativeMediaAlt($media, $block), $media['inline_url'], $block['decorative'], readingImage: ($media['atlas_reading_image'] ?? false), inlineCaption: $block['atlas_caption'] ?? null)
                    : '<p>Bildverweis noch nicht freigegeben.</p>';
                break;
            case 'functional-block':
                if($block['name']==='gallery'){
                    if(++$contentBlocks<=8)$html.=splitRenderGalleryBlock($block['fields'],$inlineMedia);
                    break;
                }
                if(in_array($block['name'],['cta','teaser','related','content-list'],true)){
                    if(++$contentBlocks<=8)$html.=splitRenderContentBlock($block['name'],$block['fields']);
                    break;
                }
                if (in_array($block['name'], SPLIT_RENDERED_FUNCTIONAL_BLOCKS, true)) {
                    $html .= \HybridCms\PageBlocks\render($block['name'], $block['fields'], splitRenderInline(...), 2);
                    break;
                }
                $html .= '<p>Dieser Funktionsblock ist noch nicht verfügbar.</p>';
                break;
            case 'invalid-functional-block':
                $html .= '<p>Dieser Funktionsblock ist noch nicht verfügbar.</p>';
                break;
            default:
                $html .= '<p>' . nl2br(splitRenderInline($block['text']), false) . '</p>';
                break;
        }
    }
    return $html;
}
