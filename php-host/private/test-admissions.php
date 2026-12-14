<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
// Isolated in-memory DB: this test never loads config.php or contacts Gmail/MySQL.
if (!extension_loaded('pdo_sqlite')) { fwrite(STDERR,"Test requires CLI pdo_sqlite, not needed in production.\n"); exit(1); }
require __DIR__.'/admissions.php';
$testDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function db(): PDO { global $testDb; return $testDb; }
function query(string $sql,array $args=[]): PDOStatement { $s=db()->prepare($sql); $s->execute($args); return $s; }
function setting(string $key): string { return 'test@example.com'; }
function check(bool $value,string $label): void { if(!$value){fwrite(STDERR,"FAIL $label\n");exit(1);} echo "PASS $label\n"; }
function rejects(callable $fn,string $label): void { try{$fn();check(false,$label);}catch(RuntimeException){check(true,$label);} }
$sql=file_get_contents(__DIR__.'/migration-002-admissions.sql');
// SQLite fixture covers application queries, not MySQL migration syntax.
$sql=preg_replace('/--[^\n]*\n/','',$sql);
$sql=preg_replace('/id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY/','id INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
$sql=str_replace(['INT UNSIGNED','MEDIUMTEXT','DATETIME'],['INTEGER','TEXT','TEXT'],$sql);
$sql=str_replace(' ON UPDATE CURRENT_TIMESTAMP','',$sql);
$sql=preg_replace('/,\s*KEY source_status \(status\)/','',$sql);
$sql=preg_replace('/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',');',$sql);
db()->exec($sql);
db()->exec('CREATE TABLE knowledge(id INTEGER PRIMARY KEY,title TEXT,keywords TEXT,answer TEXT,approved INTEGER)');
db()->exec('CREATE TABLE messages(id INTEGER PRIMARY KEY,mailbox TEXT,status TEXT,subject TEXT,preview TEXT,headers_json TEXT,reply TEXT,reason TEXT)');
$form=['title'=>'เอกสารสมัคร','category'=>'documents','extracted_text'=>'ข้อความทดสอบ','keywords'=>'เอกสาร','answer'=>'คำตอบทดสอบ'];
check(sourceFields($form)['status']==='draft','new text defaults to draft');
rejects(fn()=>sourceFields($form+['status'=>'approved']),'approval requires explicit review');
check(sourceFields($form+['status'=>'approved','reviewed'=>'on'])['status']==='approved','reviewed answer can be approved');
rejects(fn()=>sourceFields(array_replace($form,['status'=>'approved','reviewed'=>'on','answer'=>''])),'empty answer cannot be approved');
rejects(fn()=>sourceFields($form+['valid_from'=>'2026-02-30']),'invalid calendar date rejected');
rejects(fn()=>sourceFields($form+['valid_from'=>'2030-01-01','valid_until'=>'2029-01-01']),'reversed dates rejected');
rejects(fn()=>sourceFields($form+['source_url'=>'javascript:alert(1)']),'unsafe reference URL rejected');
$id=uploadSource($form,[]);
check(query('SELECT status FROM admission_sources WHERE id=?',[$id])->fetchColumn()==='draft','text intake persists only as draft');
saveSource($form+['id'=>$id,'revision'=>1,'status'=>'approved','reviewed'=>'on']);
check(count(activeKnowledge())===1,'approved current source reaches answer engine');
rejects(fn()=>saveSource($form+['id'=>$id,'revision'=>1,'status'=>'retired']),'stale edit cannot overwrite newer approval');
query("UPDATE admission_sources SET valid_until='2000-01-01' WHERE id=?",[$id]);
check(count(activeKnowledge())===0,'expired source excluded from answer engine');
query("UPDATE admission_sources SET valid_until=NULL,valid_from='2999-01-01' WHERE id=?",[$id]);
check(count(activeKnowledge())===0,'future source excluded before start date');
query("UPDATE admission_sources SET valid_from=NULL,status='retired' WHERE id=?",[$id]);
check(count(activeKnowledge())===0,'retired source excluded');
function suggestion(string $text,array $headers,array $kb,string $mailbox): array {
    return ['','not matched','review'];
}
$quick=['title'=>'ทุนการศึกษา','category'=>'general','keywords'=>'ทุนการศึกษา,scholarship','answer'=>'โปรดดูประกาศทุนล่าสุด'];
$draftId=uploadSource($quick,[]);
check(query('SELECT status FROM admission_sources WHERE id=?',[$draftId])->fetchColumn()==='draft','reply draft needs no PDF or reference text');
rejects(fn()=>uploadSource($quick+['save_mode'=>'ready'],[]),'one-screen publication requires explicit review');
rejects(fn()=>uploadSource(array_replace($quick,['save_mode'=>'ready','reviewed'=>'1','keywords'=>'']),[]),'publication requires keywords');
$quickId=uploadSource($quick+['save_mode'=>'ready','reviewed'=>'1'],[]);
$quickRow=query('SELECT status,approved_at,extracted_text FROM admission_sources WHERE id=?',[$quickId])->fetch();
check($quickRow['status']==='approved' && $quickRow['approved_at']!==null && $quickRow['extracted_text']==='','reviewed answer published without PDF or second form');
check(count(activeKnowledge())===1,'only published reply is visible to matcher');
rejects(fn()=>uploadSource(['title'=>'empty','category'=>'general'],[]),'empty entry still rejected');
query('UPDATE admission_sources SET title=? WHERE id=?',['<script>alert(1)</script>',$id]);
// Real text PDF fixture with a complete cross-reference table.
$stream='BT /F1 12 Tf 72 720 Td (Admissions test tuition 12345) Tj ET';
$objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
 '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
 '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',"<< /Length ".strlen($stream)." >>\nstream\n$stream\nendstream"];
$pdf="%PDF-1.4\n"; $offsets=[0];
foreach($objects as $i=>$obj){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n$obj\nendobj\n";}
$xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";
for($i=1;$i<=5;$i++)$pdf.=sprintf("%010d 00000 n \n",$offsets[$i]);
$pdf.="trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
$tmp=tempnam(sys_get_temp_dir(),'admission-test-');
try {
 file_put_contents($tmp,$pdf); [$text,$note]=extractPdf($tmp);
 check(str_contains($text,'Admissions test tuition 12345'),'real PDF extraction preserves test text and numbers');
 file_put_contents($tmp,'<?php echo "not PDF";'); rejects(fn()=>extractPdf($tmp),'non-PDF upload rejected');
} finally {unlink($tmp);}
// Render the actual authenticated view and verify stored HTML stays escaped.
function e(mixed $s): string { return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function formToken(): string { return '<input type="hidden" name="csrf" value="test">'; }
query('UPDATE admission_sources SET title=? WHERE id=?',['<script>alert(1)</script>',$id]);
$authenticated=true; $error=''; $_GET=[]; $_POST=[];
ob_start(); require __DIR__.'/admissions-view.php'; $html=ob_get_clean();
check(str_contains($html,'name="pdf"') && str_contains($html,'multipart/form-data'),'upload form rendered with multipart encoding');
check(str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html,'<script>alert(1)</script>'),'document title escaped in rendered view');
check(str_contains($html,'name="reviewed"') && str_contains($html,'value="retired"'),'review confirmation and retire action rendered');
check(str_contains($html,'name="save_mode" value="ready"') && str_contains($html,'name="save_mode" value="draft"'),'new form renders both intentional save actions');
echo "Application checks passed with SQLite fixture. Host MySQL/upload permissions still require installation checks.\n";
