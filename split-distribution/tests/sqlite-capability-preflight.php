<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-sqlite-capabilities.php';
function requireCapability(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
// Use an actual PDO SQLite memory database; selectively deny a single feature
// to prove each independent error path without pretending it is an old library.
class RestrictedSqliteFixture extends PDO {
    public function __construct(private string $missing){parent::__construct('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        if (($this->missing==='json'&&str_contains($query,'json_type('))||($this->missing==='window'&&str_contains($query,'ROW_NUMBER()')))
            throw new PDOException('Fixture unavailable feature');
        return $fetchMode===null?parent::query($query):parent::query($query,$fetchMode,...$fetchModeArgs);
    }
    public function exec(string $statement): int|false {
        if($this->missing==='upsert'&&str_contains($statement,'ON CONFLICT'))throw new PDOException('Fixture unavailable feature');
        return parent::exec($statement);
    }
}
$normal=splitSqliteCapabilities();
requireCapability($normal['ready'],'Actual PDO SQLite runtime is not supported');
foreach(['json','upsert','window'] as $missing){
    $result=splitSqliteProbeMemory(new RestrictedSqliteFixture($missing));
    requireCapability(!$result[$missing]&&!$result['ready'],'Missing '.$missing.' did not reject readiness');
    foreach(array_diff(['json','upsert','window','foreign_keys'],[$missing]) as $other)
        requireCapability($result[$other],'Independent '.$other.' incorrectly failed for '.$missing);
}
$path=tempnam(sys_get_temp_dir(),'sqlite-probe-site-');
requireCapability(is_string($path),'Fixture path');
try{
    $disk=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $disk->exec('CREATE TABLE site_rows (value TEXT NOT NULL)');
    $disk->exec("INSERT INTO site_rows VALUES ('Private unchanged')");
    $before=hash_file('sha256',$path);
    requireCapability(!splitSqliteProbeMemory($disk)['ready'],'Disk-backed database accepted for probe');
    requireCapability(hash_file('sha256',$path)===$before&&$disk->query('SELECT value FROM site_rows')->fetchColumn()==='Private unchanged','Site database touched by probe');
    $memory=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $memory->exec('ATTACH DATABASE '.$memory->quote($path).' AS foreign_site');
    requireCapability(!splitSqliteProbeMemory($memory)['ready']&&hash_file('sha256',$path)===$before,'Attached database accepted or touched');
    $memory=$disk=null;
}finally{unlink($path);}
echo "SQLite preflight: actual supported runtime; independent missing JSON/UPSERT/window denial; disk and attached sites untouched.\n";
