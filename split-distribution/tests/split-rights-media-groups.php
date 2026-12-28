<?php
declare(strict_types=1);
require dirname(__DIR__).'/core/app/split-rights-requests.php';
require dirname(__DIR__).'/core/app/split-mail-compose.php';
function ensure(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
$a=str_repeat('a',32);$b=str_repeat('b',32);
ensure(splitRightsMediaIds(['linked_media_ids'=>[$a,$a],'linked_media_id'=>$b])===[$a,$b],'group normalization');
ensure(splitRightsRecipient(['contact_reference'=>'legacy@example.test'])==='legacy@example.test','legacy email');
ensure(splitRightsRecipient(['email_address'=>'owner@example.test','contact_reference'=>'address'])==='owner@example.test','new email');
foreach([fn()=>splitRightsEmail("a@example.test\r\nBcc: b@example.test"),fn()=>splitRightsEmail('a@example.test,b@example.test'),fn()=>splitRightsNormalizeMediaIds(array_fill(0,1001,$a))] as $reject){
    $rejected=false;try{$reject();}catch(InvalidArgumentException){$rejected=true;}ensure($rejected,'unsafe input accepted');
}
ensure(splitMailReplyAddress('Example <sender@example.test>')==='sender@example.test','reply address');
ensure(splitMailReplyAddress('a@example.test,b@example.test')==='','multi-recipient reply rejected');
echo "Rights group and composer validation passed.\n";
