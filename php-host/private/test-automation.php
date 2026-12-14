<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
// Isolated policy/transaction test. No real config, OAuth, Gmail or MySQL is used.
require __DIR__.'/automation.php';
$testDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$testDb->exec('CREATE TABLE settings(name TEXT PRIMARY KEY,value TEXT); CREATE TABLE messages(id INTEGER PRIMARY KEY,mailbox TEXT,gmail_id TEXT,thread_id TEXT,subject TEXT,preview TEXT,headers_json TEXT,status TEXT,reply TEXT,reason TEXT);');
foreach(['migration-003-automation.sql'] as $migration) {
    $sql=file_get_contents(__DIR__.'/'.$migration);
    $sql=preg_replace('/--[^\n]*\n/','',$sql);
    $sql=str_replace(['id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY','BIGINT UNSIGNED','BIGINT','TINYINT',' ON UPDATE CURRENT_TIMESTAMP'],['id INTEGER PRIMARY KEY AUTOINCREMENT','INTEGER','INTEGER','INTEGER',''],$sql);
    $sql=preg_replace('/,\s*KEY thread_guard \([^\n]+\)/','',$sql);
    $sql=str_replace('UNIQUE KEY one_reply_per_message','UNIQUE',$sql);
    $sql=preg_replace('/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',');',$sql); $testDb->exec($sql);
}
function db(): PDO {global $testDb;return $testDb;}
$pauseOnClaim=false;
function query(string $sql,array $args=[]): PDOStatement {
    global $pauseOnClaim;
    $s=db()->prepare($sql);$s->execute($args);
    if($pauseOnClaim&&str_contains($sql,"UPDATE messages SET status='sending'")){$pauseOnClaim=false;pauseAutomation();}
    return $s;
}
function setting(string $key,string $default=''): string {$v=query('SELECT value FROM settings WHERE name=?',[$key])->fetchColumn();return $v===false?$default:(string)$v;}
function put(string $key,string $value): void {query('INSERT INTO settings VALUES(?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',[$key,$value]);}
function activeKnowledge(): array {return [['approved'=>1]];}
function suggestion(string $text,array $headers,array $kb,string $mailbox): array {return ['approved reply','approved source','ready'];}
function mimeReply(array $m,string $text): string {return "To: test@example.com\r\n\r\n".$text;}
function b64(string $s): string {return rtrim(strtr(base64_encode($s),'+/','-_'),'=');}
function headers(array $gmail): array {return ['subject'=>'question'];}
function check(bool $v,string $label): void {if(!$v){fwrite(STDERR,"FAIL $label\n");exit(1);}echo "PASS $label\n";}
function rejects(callable $f,string $label): void {try{$f();check(false,$label);}catch(RuntimeException){check(true,$label);}}
function message(int $id,string $thread=''): void {
    query('INSERT INTO messages VALUES(?,?,?,?,?,?,?,?,?,?)',[$id,'mailbox@example.com','gmail-'.$id,$thread?:'thread-'.$id,'question','question','{}','ready','approved reply','source']);
    query('INSERT INTO mail_workflow(message_id,received_epoch,category,attachments_json,body_complete) VALUES(?,?,?,?,?)',[$id,time()+10,'enquiry','[]',1]);
}
put('mailbox','mailbox@example.com');
check(automationState()['mode']==='manual','new install defaults to manual');
put('token','dummy-test-token');message(1);
rejects(fn()=>setAutomation('send',false),'send activation requires confirmation');
setAutomation('send',true);
check(automationState()['floor']===1,'activation records old-message floor');
message(2);
$m=query('SELECT * FROM messages WHERE id=2')->fetch();$w=query('SELECT * FROM mail_workflow WHERE message_id=2')->fetch();
check(automaticCandidate($m,$w,automationState()),'new inbound after activation is eligible');
$old=$w;$old['received_epoch']=time()-600;
check(!automaticCandidate($m,$old,automationState()),'old email fetched late cannot auto-send');
$old=$m;$old['id']=1;
check(!automaticCandidate($old,$w,automationState()),'previously queued email cannot auto-send');
$held=$w;$held['case_state']='waiting';check(!automaticCandidate($m,$held,automationState()),'waiting case not auto-sent');
$held=$w;$held['body_complete']=0;check(answerForAutomation($m,$held)==='','incomplete message cannot auto-answer FAQ');
$calls=[];$transport=function(string $path,?array $body)use(&$calls):array{
    if(str_starts_with($path,'threads/')) {
        $thread=substr(explode('?',$path)[0],strlen('threads/'));
        $m=query('SELECT gmail_id FROM messages WHERE thread_id=? ORDER BY id DESC LIMIT 1',[$thread])->fetch();
        return ['messages'=>[['id'=>$m['gmail_id'],'internalDate'=>(string)(time()*1000)]]];
    }
    $calls[]=[$path,$body];return ['id'=>'sent-'.count($calls)];
};
sendReply(2,'stale answer',true,$transport);check(count($calls)===0,'changed approved answer invalidates stale send');
sendReply(2,'approved reply',true,$transport);
check(count($calls)===1&&$calls[0][0]==='messages/send','one real-send API call made to fake transport');
check(str_contains(base64_decode(strtr($calls[0][1]['raw'],'-_','+/')),'Auto-Submitted: auto-replied'),'automatic message marked as auto-replied');
check(query('SELECT status FROM messages WHERE id=2')->fetchColumn()==='sent','successful send persisted');
check(query('SELECT case_state FROM mail_workflow WHERE message_id=2')->fetchColumn()==='done','answered enquiry closes work item');
rejects(fn()=>sendReply(2,'approved reply',true,$transport),'duplicate send blocked');check(count($calls)===1,'duplicate never reaches transport');
message(3);$failures=0;$failure=function(string $path,?array $body)use(&$failures,$transport):array{if(str_starts_with($path,'threads/'))return $transport($path,$body);$failures++;throw new RuntimeException('timeout');};
rejects(fn()=>sendReply(3,'approved reply',true,$failure),'ambiguous transport failure reported');
check(query('SELECT outcome FROM delivery_attempts WHERE message_id=3')->fetchColumn()==='uncertain','ambiguous failure stored for reconciliation');
rejects(fn()=>sendReply(3,'approved reply',true,$failure),'uncertain send not retried');check($failures===1,'only one failed write attempt');
message(4);pauseAutomation();sendReply(4,'approved reply',true,$transport);check(count($calls)===1,'pause blocks new automatic writes');
setAutomation('send',true);message(5);$pauseOnClaim=true;sendReply(5,'approved reply',true,$transport);
check(query('SELECT outcome FROM delivery_attempts WHERE message_id=5')->fetchColumn()==='cancelled'&&count($calls)===1,'pause during claim prevents Gmail request');
setAutomation('send',true);message(6,'thread-2');sendReply(6,'approved reply',true,$transport);check(count($calls)===1,'thread cooldown stops auto-reply loop');
message(7);query("UPDATE mail_workflow SET category='documents' WHERE message_id=7");
$doc=query('SELECT * FROM mail_workflow WHERE message_id=7')->fetch();$m=query('SELECT * FROM messages WHERE id=7')->fetch();
check(answerForAutomation($m,$doc)==='','document acknowledgement requires approved template');
put('receipt_template',json_encode(['approved'=>true,'text'=>'Received {reference}; not acceptance']));
$answer=answerForAutomation($m,$doc);check(str_contains($answer,'AD-00000007'),'document acknowledgement includes reference');
sendReply(7,$answer,true,$transport);
check(query('SELECT case_state FROM mail_workflow WHERE message_id=7')->fetchColumn()==='new','acknowledgement leaves documents for staff review');
$n=(int)query('SELECT COUNT(*) FROM delivery_attempts')->fetchColumn();
for($i=$n;$i<10;$i++)query('INSERT INTO delivery_attempts(message_id,mailbox,gmail_id,thread_id,outcome,automatic,answer_sha256,created_epoch) VALUES(?,?,?,?,?,?,?,?)',[100+$i,'mailbox@example.com','seed-'.$i,'seed-thread-'.$i,'sent',1,'test',time()]);
message(8);$before=count($calls);sendReply(8,'approved reply',true,$transport);check(count($calls)===$before,'hourly attempt cap enforced');
$body=['mimeType'=>'text/plain','body'=>['data'=>b64('Full email body'),'size'=>15]];
check(inboundText($body,'snippet')===['Full email body',true],'full message used instead of snippet');
check(inboundText(['mimeType'=>'text/plain','body'=>['size'=>100]],'snippet')[1]===false,'missing body marked incomplete');
check(classifyInbound('question',['application.pdf'])==='documents','attachment routed to document handling');
$thread=['messages'=>[['id'=>$m['gmail_id']],['id'=>'staff-reply','internalDate'=>(string)(time()*1000+30000),'labelIds'=>['SENT']]]];
check(!threadAllowsAutomaticReply($thread,$m,$doc),'staff reply made in Gmail blocks automatic response');
$thread=['messages'=>[['id'=>$m['gmail_id']],['id'=>'student-followup','internalDate'=>(string)(time()*1000+30000)]]];
check(!threadAllowsAutomaticReply($thread,$m,$doc),'newer student followup blocks stale automatic reply');
// Exercise the batch worker with fake read/send and draft endpoints.
function accessToken(): string {return 'offline-test-only';}
function gmail(string $path,?array $body=null): array {global $transport;return $transport($path,$body);}
function refreshPendingSuggestions(): void {}
$draftCalls=[];
function createDraft(int $id,string $reply): void {global $draftCalls;$draftCalls[]=$id;query("UPDATE messages SET status='drafted' WHERE id=?",[$id]);}
db()->exec('DELETE FROM messages; DELETE FROM mail_workflow; DELETE FROM delivery_attempts;');
pauseAutomation();setAutomation('draft',true);message(10);message(11);$before=count($calls);runAutomation();
check($draftCalls===[10,11]&&count($calls)===$before,'draft mode batch creates drafts without sending');
pauseAutomation();message(12);runAutomation();check(count($draftCalls)===2,'paused batch performs no automatic action');
setAutomation('send',true);message(13);$before=count($calls);runAutomation();
check(count($calls)===$before+1 && query('SELECT status FROM messages WHERE id=13')->fetchColumn()==='sent','send mode batch uses only new inbound and persists result');
echo "Automation checks passed using fake transport only; no mail was sent.\n";
