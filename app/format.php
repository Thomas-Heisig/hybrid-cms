<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/** Deliberately small document syntax. Raw HTML is always escaped. */
function inline_text(string $text): string
{
    $parts = preg_split('~(`[^`\r\n]+`|\*\*[^*\r\n]+\*\*|\[[^\]\r\n]+\]\((?:https?://|mailto:|index\\.php\\?)[^\\s)]+\))~u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) { return h($text); }
    $html = '';
    foreach ($parts as $part) {
        if (str_starts_with($part, '`') && str_ends_with($part, '`') && strlen($part) > 2) {
            $html .= '<code>' . h(substr($part,1,-1)) . '</code>';
        } elseif (str_starts_with($part,'**') && str_ends_with($part,'**') && strlen($part) > 4) {
            $html .= '<strong>' . h(substr($part,2,-2)) . '</strong>';
        } elseif (preg_match('~^\\[([^\\]]+)\\]\\(([^\\s)]+)\\)$~u', $part, $match)) {
            $url=$match[2];
            $valid = preg_match('~^index\\.php\\?[a-zA-Z0-9_=&%+.-]+$~D',$url) ||
                (filter_var($url,FILTER_VALIDATE_URL) && in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true) && parse_url($url,PHP_URL_USER)===null) ||
                (str_starts_with($url,'mailto:') && filter_var(substr($url,7),FILTER_VALIDATE_EMAIL));
            $html .= $valid ? '<a href="' . h($url) . '">' . h($match[1]) . '</a>' : h($part);
        } else { $html .= h($part); }
    }
    return $html;
}

/** The editor accepts only standalone, explicitly typed, same-site raster images. */
function document_image_block(string $line): ?array
{
    $line = trim($line);
    if (!str_starts_with($line, '![') && !str_starts_with($line, '!{decorative}')) { return null; }
    $path = '(assets/images/[a-zA-Z0-9][a-zA-Z0-9_-]{0,100}\.(?:avif|gif|jpe?g|png|webp))';
    if (preg_match('~\A!\[([^\]\r\n]{0,400})\]\(' . $path . '\)\z~uD', $line, $match)) {
        return ['kind'=>'image','purpose'=>'informative','alt'=>$match[1],'src'=>$match[2]];
    }
    if (preg_match('~\A!\{decorative\}\(' . $path . '\)\z~D', $line, $match)) {
        return ['kind'=>'image','purpose'=>'decorative','alt'=>'','src'=>$match[1]];
    }
    return ['kind'=>'invalid-image','text'=>$line];
}

function document_blocks(string $text): array
{
    $lines=explode("\n",str_replace(["\r\n","\r"],"\n",$text));
    $blocks=[]; $paragraph=[]; $list=[]; $listTag=''; $code=[]; $inCode=false; $heading=0;
    $flushParagraph=static function() use (&$blocks,&$paragraph): void {
        if ($paragraph) { $blocks[]=['kind'=>'p','text'=>implode("\n",$paragraph)]; $paragraph=[]; }
    };
    $flushList=static function() use (&$blocks,&$list,&$listTag): void {
        if ($list) { $blocks[]=['kind'=>$listTag,'items'=>$list]; $list=[]; $listTag=''; }
    };
    foreach ($lines as $line) {
        if (str_starts_with(trim($line),'```')) {
            $flushParagraph(); $flushList();
            if ($inCode) { $blocks[]=['kind'=>'code','text'=>implode("\n",$code)]; $code=[]; }
            $inCode=!$inCode; continue;
        }
        if ($inCode) { $code[]=$line; continue; }
        $image = document_image_block($line);
        if ($image !== null) {
            $flushParagraph(); $flushList(); $blocks[]=$image; continue;
        }
        if (preg_match('/^(#{1,3})[ \\t]+(.+)$/u',$line,$m)) {
            $flushParagraph(); $flushList(); $heading++;
            $blocks[]=['kind'=>'heading','level'=>min(4,strlen($m[1])+1),'text'=>$m[2],'anchor'=>'abschnitt-' . $heading]; continue;
        }
        if (preg_match('/^\\s*(?:([-*])|([0-9]+)\\.)[ \\t]+(.+)$/u',$line,$m)) {
            $flushParagraph(); $tag=$m[1] !== '' ? 'ul' : 'ol';
            if ($listTag !== '' && $listTag !== $tag) { $flushList(); }
            $listTag=$tag; $list[]=$m[3]; continue;
        }
        if (str_starts_with($line,'> ')) {
            $flushParagraph(); $flushList(); $blocks[]=['kind'=>'quote','text'=>substr($line,2)]; continue;
        }
        if (trim($line)==='') { $flushParagraph(); $flushList(); continue; }
        $flushList(); $paragraph[]=$line;
    }
    $flushParagraph(); $flushList();
    if ($inCode) { $blocks[]=['kind'=>'code','text'=>implode("\n",$code)]; }
    return $blocks;
}

function render_body(string $text, string $format='plain'): string
{
    if ($format !== 'structured') { return '<p>' . nl2br(h($text),false) . '</p>'; }
    $html='';
    foreach (document_blocks($text) as $block) {
        $kind=$block['kind'];
        if ($kind==='image') {
            $html.='<p><img src="' . h($block['src']) . '" alt="' . h($block['alt']) .
                '" data-a11y-purpose="' . h($block['purpose']) . '"></p>';
        } elseif ($kind==='invalid-image') {
            $html.='<p>' . h($block['text']) . '</p>';
        } elseif ($kind==='heading') {
            $tag='h' . $block['level'];
            $html.='<' . $tag . ' id="' . $block['anchor'] . '">' . inline_text($block['text']) . '</' . $tag . '>';
        } elseif ($kind==='code') { $html.='<pre><code>' . h($block['text']) . '</code></pre>'; }
        elseif ($kind==='ul' || $kind==='ol') {
            $html.='<' . $kind . '>';
            foreach ($block['items'] as $item) { $html.='<li>' . inline_text($item) . '</li>'; }
            $html.='</' . $kind . '>';
        } elseif ($kind==='quote') { $html.='<blockquote><p>' . inline_text($block['text']) . '</p></blockquote>'; }
        else { $html.='<p>' . nl2br(inline_text($block['text']),false) . '</p>'; }
    }
    return $html;
}

function table_of_contents(string $text, string $format, string $label='In diesem Beitrag'): string
{
    if ($format!=='structured') { return ''; }
    $headings=array_filter(document_blocks($text),static fn(array $b): bool=>$b['kind']==='heading');
    if (count($headings)<2) { return ''; }
    $html='<nav class="contents-nav" aria-label="Inhaltsverzeichnis"><strong>'.h($label).'</strong><ol>';
    foreach ($headings as $b) { $html.='<li><a href="#' . $b['anchor'] . '">' . h($b['text']) . '</a></li>'; }
    return $html . '</ol></nav>';
}
