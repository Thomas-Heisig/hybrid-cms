<?php
declare(strict_types=1);
require_once __DIR__.'/split-mail-accounts.php';

/** This is public brand/contact text, never a transport credential. A signature is separate from authentication. */
function splitMailSignatureDefaults(): array
{
    return ['schema_version'=>1,'site_id'=>splitSiteConfig()['site_id'],'enabled'=>false,'format'=>'plain',
        'closing'=>'Viele Grüße','name'=>'','organization'=>splitSiteConfig()['site_name'],'email'=>'','website'=>splitSiteConfig()['public_base_url']??''];
}
function splitMailSignatureValidate(array $input): array
{
    $defaults=splitMailSignatureDefaults();
    if(array_diff(array_keys($input),array_keys($defaults))!==[]||($input['schema_version']??null)!==1
        ||($input['site_id']??null)!==$defaults['site_id']||!is_bool($input['enabled']??null)
        ||!in_array($input['format']??null,['plain','paper'],true))throw new InvalidArgumentException('Ungültige E-Mail-Signatur.');
    foreach(['closing','name','organization','email','website'] as $field){
        if(!is_string($input[$field]??null)||strlen($input[$field])>1000||!mb_check_encoding($input[$field],'UTF-8')
            ||preg_match('/[\x00-\x1f\x7f]/',$input[$field])||mb_strlen($input[$field],'UTF-8')>250)throw new InvalidArgumentException('Ungültiges Signaturfeld.');
        $input[$field]=trim($input[$field]);
    }
    if($input['email']!=='')splitMailAddress($input['email']);
    if($input['website']!==''&&($defaults['website']===''||rtrim($input['website'],'/')!==rtrim($defaults['website'],'/')))throw new InvalidArgumentException('Die Signatur-Website muss der kanonischen HTTPS-Adresse entsprechen.');
    if($input['enabled']&&$input['name']===''&&$input['organization']===''&&$input['email']===''&&$input['website']==='')throw new InvalidArgumentException('Bitte eine Signatur angeben.');
    return $input;
}
function splitMailSignatureSettings(): array
{
    $path=splitMailAccountId()===SPLIT_MAIL_PRIMARY_ACCOUNT?splitSiteConfigFile('mail-signature.json'):splitMailAccountState(splitRuntimeRoot()).'/mail-signature.json';
    if(!file_exists($path)&&!is_link($path))return splitMailSignatureDefaults();
    if(is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>4096)throw new SplitRuntimeException('Signatur-Konfiguration nicht lesbar.');
    $data=json_decode((string)file_get_contents($path,false,null,0,4097),true,8,JSON_THROW_ON_ERROR);
    if(!is_array($data))throw new InvalidArgumentException('Ungültige Signatur.');
    return splitMailSignatureValidate($data);
}
function splitMailSignatureSave(array $input,string $actorId): void
{
    $site=splitSiteConfig()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actorId);
    $data=splitMailSignatureValidate(['schema_version'=>1,'site_id'=>$site,'enabled'=>($input['enabled']??null)==='1','format'=>$input['format']??null,
        'closing'=>$input['closing']??null,'name'=>$input['name']??null,'organization'=>$input['organization']??null,
        'email'=>$input['email']??null,'website'=>$input['website']??null]);
    $path=splitMailAccountId()===SPLIT_MAIL_PRIMARY_ACCOUNT?splitSiteConfigFile('mail-signature.json'):splitMailAccountState(splitRuntimeRoot()).'/mail-signature.json';$now=gmdate('Y-m-d\TH:i:s\Z');
    if(splitMailAccountId()!==SPLIT_MAIL_PRIMARY_ACCOUNT){
        splitMailWithConfigLock(static function()use($path,$data,$cms,$site,$actorId,$now):void{
            splitIncomingAtomicSecret($path,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
            splitRecordAudit($cms,$site,$actorId,'mail.signature_updated','mail_signature',splitMailAccountId(),splitMailAccountAudit(['enabled'=>$data['enabled'],'format'=>$data['format']]),$now);
        });return;
    }
    splitAtomicSiteConfigUpdate($path,'mail-signature',static fn()=>json_encode($data,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n",
        static fn()=>splitRecordAudit($cms,$site,$actorId,'mail.signature_updated','mail_signature','site',['enabled'=>$data['enabled'],'format'=>$data['format']],$now));
}
function splitMailSignatureText(array $settings): string
{
    $identity=implode(' • ',array_filter([$settings['name'],$settings['organization']],static fn($value)=>$value!==''));
    return implode("\n",array_filter([$settings['closing'],$identity,$settings['email'],$settings['website']],static fn($value)=>$value!==''));
}
function splitMailPaperHtml(array $draft): string
{
    // All content is plain text from the same reviewed draft; no raw HTML, scripts, remote assets or tracking.
    $escape=static fn(string $text):string=>nl2br(htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),false);
    $message=(string)($draft['message_body']??$draft['body']);
    $signature=(string)($draft['signature_text']??'');$quote=(string)($draft['quoted_body']??'');
    return '<!doctype html><html lang="de"><body style="margin:0;background:#f5f0e7;color:#232c25;font-family:Georgia,serif">'
        .'<div style="max-width:680px;margin:0 auto;padding:24px;background:#fff;border-top:5px solid #21472d;line-height:1.65;font-size:16px">'
        .'<div style="overflow-wrap:anywhere">'.$escape($message).'</div>'
        .($signature===''?'':'<div style="margin-top:24px;padding-top:14px;border-top:1px solid #d5c9b3;color:#21472d;font-size:14px">'.$escape($signature).'</div>')
        .($quote===''?'':'<div style="margin-top:24px;padding-left:14px;border-left:3px solid #d5c9b3;color:#475148;font-size:14px">'.$escape($quote).'</div>')
        .'</div></body></html>';
}
function splitMailComposePreview(array $draft): string
{
    $escape=static fn(string $text):string=>h($text);
    if(($draft['format']??'plain')!=='paper')return '<div class="cms-mail-message">'.$escape($draft['body']).'</div>';
    return '<div class="cms-mail-paper-preview" aria-label="Vorschau des editorialen Briefs"><div class="cms-mail-paper-body">'.$escape($draft['message_body']).'</div>'
        .($draft['signature_text']===''?'':'<div class="cms-mail-paper-signature">'.$escape($draft['signature_text']).'</div>')
        .($draft['quoted_body']===''?'':'<blockquote class="cms-mail-paper-quote">'.$escape($draft['quoted_body']).'</blockquote>').'</div>';
}