<?php
declare(strict_types=1);

namespace HybridCms\CanonicalEditorialMedia;

require_once __DIR__.'/canonical-editorial-store.php';
require_once __DIR__.'/canonical-editorial-media.php';

use HybridCms\CanonicalEditorialStore\Store;
use LogicException;

/**
 * Read-only picture proof from one validated canonical snapshot and immutable
 * manifest. Not a native mediaState shim, storage writer or production router.
 * The private root is supplied by trusted server configuration, never HTTP.
 */
final class VerifiedPictures
{
    private array $items=[];
    private array $files=[];
    private string $root;
    private const BYTE_LIMIT=8*1024*1024;
    private const MIME=['image/jpeg','image/png','image/webp'];
    private const VARIANTS=['original','thumbnail','medium','large'];

    public function __construct(Store $store,string $privateRoot,?int $asOf=null,array $expectedMediaSnapshot=[])
    {
        $asOf??=time();
        if(is_link($privateRoot)||!is_dir($privateRoot)||realpath($privateRoot)!==$privateRoot){
            throw new LogicException('Canonical picture root is not a regular private directory.');
        }
        $this->root=$privateRoot;
        $state=$store->backup();
        foreach($expectedMediaSnapshot as $key=>$expected){
            if(!in_array($key,FIELDS,true)||!array_key_exists($key,$state)||$state[$key]!==$expected){
                throw new LogicException('Canonical picture snapshot mismatch.');
            }
        }
        if(!present($state))throw new LogicException('Canonical picture boundary absent.');
        // Store validates ownership, current pointer and exact native revision.
        $native=nativeMedia($state);
        foreach($native['items'] as $item){
            if(in_array($item['mimeType'],self::MIME,true)&&publicEligible($item,$asOf)){
                $this->items[$item['id']]=$item;
            }
        }
        foreach($state['media_files'] as $file){
            if(isset($this->items[$file['media_id']]))$this->files[$file['path']]=$file;
        }
    }

    /** Return a sanitized picture or null. No native fallback, filename or raw bytes. */
    public function picture(int $id,string $variant):?array
    {
        $item=$this->items[$id]??null;
        if($item===null||!in_array($variant,self::VARIANTS,true))return null;
        $path=$variant==='original'?$item['path']:($item['variants'][$variant]['path']??null);
        $file=is_string($path)?($this->files[$path]??null):null;
        if($file===null||$file['media_id']!==$id||$file['size']>min(self::BYTE_LIMIT,\HybridCms\Media\MAX_UPLOAD_BYTES))return null;
        $bytes=$this->verifiedBytes($path,$file);
        if($bytes===null)return null;
        $info=@getimagesizefromstring($bytes);
        if(!is_array($info)||($info['mime']??null)!==$item['mimeType'])return null;
        if($variant!=='original'&&($info[0]!==$item['variants'][$variant]['width']||
            $info[1]!==$item['variants'][$variant]['height']))return null;
        try{
            // Reuse MIME, dimensions, EXIF orientation, memory and metadata stripping.
            // Deliberately bypass the native derived cache: no unverified cached bytes.
            $public=\HybridCms\Media\publicImageBytes($bytes,$item['mimeType']);
        }catch(\Throwable){return null;}
        return ['mimeType'=>$item['mimeType'],'bytes'=>$public,'id'=>$id,'version'=>$item['version'],
            'variant'=>$variant,'creator'=>$item['creator'],'license'=>$item['license'],'altText'=>$item['altText']];
    }

    /** Lazy display-only descriptor. Native templates may emit any standard
     * variant, so all four must pass before exposing this image identity.
     * No raw/private paths, original filenames or historical metadata.
     */
    public function descriptor(int $id):?array
    {
        $item=$this->items[$id]??null;
        if($item===null)return null;
        foreach(self::VARIANTS as $variant){
            if($this->picture($id,$variant)===null)return null;
        }
        $out=array_intersect_key($item,array_flip(['id','mimeType','title','description','altText','creator','license']));
        $out['variants']=[];
        foreach($item['variants'] as $name=>$variant)$out['variants'][$name]=array_intersect_key($variant,array_flip(['name','width','height']));
        return $out;
    }

    private function verifiedBytes(string $relative,array $file):?string
    {
        \HybridCms\Media\safeRelativePath($relative);
        $parts=explode('/',$relative);
        $current=$this->root;
        foreach($parts as $part){
            $current.=DIRECTORY_SEPARATOR.$part;
            clearstatcache(true,$current);
            if(is_link($current)||realpath($current)!==$current)return null;
        }
        $before=@lstat($current);
        if(!is_array($before)||($before['mode']&0170000)!==0100000||$before['size']!==$file['size']
            ||$before['nlink']!==1)return null;
        $stream=@fopen($current,'rb');
        if($stream===false)return null;
        try{
            $opened=fstat($stream);
            if(!is_array($opened)||$opened['dev']!==$before['dev']||$opened['ino']!==$before['ino']
                ||$opened['size']!==$file['size']||($opened['mode']&0170000)!==0100000||$opened['nlink']!==1)return null;
            $bytes=stream_get_contents($stream,$file['size']+1);
            $after=fstat($stream);
            if(!is_string($bytes)||strlen($bytes)!==$file['size']||!is_array($after)
                ||$after['size']!==$file['size']||$after['mtime']!==$opened['mtime']||$after['ctime']!==$opened['ctime']
                ||!hash_equals($file['sha256'],hash('sha256',$bytes)))return null;
            // Recheck the pathname after the read; never serve a swapped/symlinked path.
            clearstatcache(true,$current);
            $last=@lstat($current);
            if(!is_array($last)||is_link($current)||realpath($current)!==$current
                ||$last['dev']!==$opened['dev']||$last['ino']!==$opened['ino'])return null;
            return $bytes;
        }finally{fclose($stream);}
    }
}
