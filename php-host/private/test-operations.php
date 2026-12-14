<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/operations.php';
$testDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$testDb->exec("CREATE TABLE settings(name TEXT PRIMARY KEY,value TEXT); CREATE TABLE messages(id INTEGER PRIMARY KEY,mailbox TEXT,status TEXT,sender TEXT,subject TEXT,preview TEXT,headers_json TEXT,reply TEXT,reason TEXT,created_at TEXT); CREATE TABLE login_attempts(started INTEGER); CREATE TABLE mail_workflow(message_id INTEGER PRIMARY KEY,attachments_json TEXT,case_state TEXT,category TEXT);");
function db():PDO{global $testDb;return $testDb;}
function query(string $sql,array $args=[]):PDOStatement {
    if(str_contains($sql,'information_schema.TABLES')){$sql='SELECT 1000';$args=[];}
    $s=db()->prepare($sql);$s->execute($args);return $s;
}
function setting(string $n,string $default=''):string{$v=query('SELECT value FROM settings WHERE name=?',[$n])->fetchColumn();return $v===false?$default:$v;}
function put(string $n,string $v):void{query('INSERT INTO settings VALUES(?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',[$n,$v]);}
function automationInstalled():bool{return true;}
function config():array{return ['base_url'=>'https://example.com/email'];}
function encrypted(string $s):string{return 'fixture:'.$s;}
function decrypted(string $s):string{return substr($s,8);}
function check(bool $v,string $label):void{if(!$v){fwrite(STDERR,"FAIL $label\n");exit(1);}echo "PASS $label\n";}
$old=gmdate('Y-m-d H:i:s',time()-31*86400);$fresh=gmdate('Y-m-d H:i:s');
foreach([[1,$old,'sent'],[2,$fresh,'ready'],[3,$old,'uncertain']] as [$id,$date,$status]) {
 query('INSERT INTO messages VALUES(?,?,?,?,?,?,?,?,?,?)',[$id,'test@example.com',$status,'sender','subject','body','{}','reply','reason',$date]);
 query('INSERT INTO mail_workflow VALUES(?,?,?,?)',[$id,'["private.pdf"]','new','enquiry']);
}
check(maintainStorage(false)===2,'dry run counts old messages');
check(query('SELECT preview FROM messages WHERE id=1')->fetchColumn()==='body','dry run changes nothing');
check(maintainStorage(true)===2,'old content cleaned without Gmail');
check(query('SELECT preview FROM messages WHERE id=2')->fetchColumn()==='body','fresh content retained');
check(query('SELECT status FROM messages WHERE id=3')->fetchColumn()==='uncertain','uncertain delivery guard retained');
check(query('SELECT COUNT(*) FROM messages')->fetchColumn()===3,'message deduplication rows retained');
check(query('SELECT attachments_json FROM mail_workflow WHERE message_id=1')->fetchColumn()==='[]','old attachment names cleared');
check(maintainStorage(true)===0,'retention idempotent');
$ok=['documents'=>0,'database'=>0,'free'=>2*1024*1024*1024];
check(storagePressure($ok)===[],'healthy usage allowed');
check(count(storagePressure($ok,201*1024*1024))===1,'document cap rejects excess');
check(count(storagePressure(array_replace($ok,['database'=>256*1024*1024])))===1,'DB cap stops intake');
check(count(storagePressure(array_replace($ok,['free'=>null])))===1,'unknown free disk fails closed');
check(count(storagePressure(array_replace($ok,['free'=>100])))===1,'low disk stops intake');
saveNotificationConfig(['line_token'=>'test-token','line_recipient'=>'U'.str_repeat('a',32),'line_enabled'=>'1']);
check(!str_contains(json_encode(notificationConfig()),'fixture:fixture:'),'token stored once');
put('mailbox','test@example.com');$calls=[];
$transport=function($token,$body,$key)use(&$calls){$calls[]=[$token,$body,$key];};
runNotifications($transport);check(count($calls)===1,'one digest sent');
check(!str_contains(json_encode($calls),'private.pdf')&&!str_contains(json_encode($calls),'sender'),'no student contents in LINE digest');
runNotifications($transport);check(count($calls)===1,'identical digest suppressed');
put('line_last','');put('line_pending','');$failKeys=[];
runNotifications(function($t,$b,$k)use(&$failKeys){$failKeys[]=$k;throw new RuntimeException('offline');});
$pending=json_decode(setting('line_pending'),true);$pending['next']=0;put('line_pending',json_encode($pending));
runNotifications(function($t,$b,$k)use(&$failKeys){$failKeys[]=$k;});
check(count($failKeys)===2&&$failKeys[0]===$failKeys[1],'retry reuses same key');
check(setting('line_pending')==='','successful retry clears pending');
saveNotificationConfig(['line_recipient'=>'U'.str_repeat('a',32)]);$n=count($calls);runNotifications($transport);
check(count($calls)===$n,'disabled notification sends nothing');
echo "Offline operations tests passed. No real LINE/Gmail or production DB contacted.\n";
