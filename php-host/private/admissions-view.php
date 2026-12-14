<?php
declare(strict_types=1);
// Render only within the authenticated application, never as a standalone endpoint.
if (empty($authenticated)) { http_response_code(403); exit; }
$installed = admissionsInstalled();
$categories = admissionCategories();
$filterCategory = is_string($_GET['category'] ?? '') ? ($_GET['category'] ?? '') : '';
$filterStatus = is_string($_GET['status'] ?? '') ? ($_GET['status'] ?? '') : '';
$search = is_string($_GET['search'] ?? '') ? trim($_GET['search'] ?? '') : '';
$page = max(1,(int)($_GET['page'] ?? 1));
$where = []; $args = [];
if (isset($categories[$filterCategory])) { $where[]='category=?'; $args[]=$filterCategory; }
if (in_array($filterStatus,['draft','approved','retired'],true)) { $where[]='status=?'; $args[]=$filterStatus; }
if ($filterStatus === 'expired') { $where[]="valid_until < ? AND status <> 'retired'"; $args[]=admissionToday(); }
if ($search !== '') { $where[]='(title LIKE ? OR programme LIKE ? OR academic_year LIKE ? OR intake LIKE ?)'; for($i=0;$i<4;$i++) $args[]='%'.$search.'%'; }
$sources=[]; $total=0;
if ($installed) {
    $sql = $where ? ' WHERE '.implode(' AND ',$where) : '';
    $total=(int)query('SELECT COUNT(*) FROM admission_sources'.$sql,$args)->fetchColumn();
    $page=min($page,max(1,(int)ceil($total/10)));
    $sources=query('SELECT * FROM admission_sources'.$sql.' ORDER BY id DESC LIMIT 10 OFFSET '.(($page-1)*10),$args)->fetchAll();
}
function sourceForm(array $s, bool $new, array $categories): void { ?>
<form method="post" <?= $new ? 'enctype="multipart/form-data"' : '' ?>><?= formToken() ?>
<input type="hidden" name="action" value="<?= $new ? 'upload_source' : 'save_source' ?>">
<?php if (!$new): ?><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="revision" value="<?= (int)$s['revision'] ?>"><?php endif ?>
<label>1. ตั้งชื่อคำตอบ<input name="title" required maxlength="200" value="<?= e($s['title']??'') ?>" placeholder="เช่น ทุนสำหรับนักศึกษาใหม่"></label>
<label>2. ข้อความที่จะส่งกลับทางอีเมล<textarea name="answer" maxlength="12000" rows="5" placeholder="พิมพ์คำตอบที่ใช้ส่งอีเมลได้"><?= e($s['answer']??'') ?></textarea></label>
<label>3. คำที่มักอยู่ในคำถาม<input name="keywords" maxlength="2000" value="<?= e($s['keywords']??'') ?>" placeholder="เช่น ทุนการศึกษา, scholarship"></label>
<p class="muted source-tip">ใช้คำเฉพาะ คั่นด้วยจุลภาค เช่น “ทุนการศึกษา, scholarship”</p>
<label>หมวด<select name="category" required><?php foreach($categories as $key=>$label): ?><option value="<?= e($key) ?>" <?= ($s['category']??'general')===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach ?></select></label>
<details class="advanced" <?= !$new && (!empty($s['programme'])||!empty($s['academic_year'])||!empty($s['intake'])) ? 'open' : '' ?>><summary>รายละเอียดเพิ่มเติม / PDF (ไม่บังคับ)</summary>

<div class="source-grid"><label>หลักสูตรเฉพาะ (เว้นว่าง = ใช้ได้ทุกหลักสูตร)<input name="programme" maxlength="200" value="<?= e($s['programme']??'') ?>" placeholder="เช่น บัญชีบัณฑิต"></label>
<label>ปีการศึกษา<input name="academic_year" maxlength="20" value="<?= e($s['academic_year']??'') ?>" placeholder="เช่น 2570"></label><label>รอบรับสมัคร<input name="intake" maxlength="100" value="<?= e($s['intake']??'') ?>" placeholder="เช่น รอบรับตรง 1"></label></div>
<p class="muted">ระบุหลักสูตรเพื่อให้ใช้ตอบเฉพาะคำถามที่ตรงกัน</p>
<label>ลิงก์ประกาศต้นทาง (ถ้ามี)<input type="url" name="source_url" maxlength="1500" value="<?= e($s['source_url']??'') ?>" placeholder="https://..."></label>
<div class="source-grid"><label>เริ่มใช้ข้อมูลวันที่ (ค.ศ.)<input type="date" name="valid_from" value="<?= e($s['valid_from']??'') ?>"></label><label>เลิกใช้ข้อมูลหลังวันที่ (ค.ศ.)<input type="date" name="valid_until" value="<?= e($s['valid_until']??'') ?>"></label></div>
<?php if($new): ?><label>แนบ PDF อ้างอิง (สูงสุด 5 MB ตามขีดจำกัดเว็บ)<input type="file" name="pdf" accept="application/pdf,.pdf"></label><?php endif ?>
<label>ข้อความอ้างอิงจากประกาศ (ไม่ใช่คำตอบ)<textarea name="extracted_text" maxlength="150000" rows="5"><?= e($s['extracted_text']??'') ?></textarea></label>
<p class="muted">เก็บไว้ตรวจสอบ ไม่ส่งต่อให้ผู้ถาม</p>
</details>
<?php if(!$new): ?><label>สถานะ<select name="status"><option value="draft" <?= $s['status']==='draft'?'selected':'' ?>>ร่าง — ยังไม่ใช้ตอบ</option><option value="approved" <?= $s['status']==='approved'?'selected':'' ?>>อนุมัติ — ใช้ได้ในช่วงวันที่กำหนด</option><option value="retired" <?= $s['status']==='retired'?'selected':'' ?>>เลิกใช้</option></select></label>
<label><input type="checkbox" name="reviewed"> ตรวจคำตอบแล้ว (ต้องยืนยันทุกครั้งที่อนุมัติ)</label><?php endif ?>
<?php if($new): ?>
<div class="source-save"><label class="check-row"><input type="checkbox" name="reviewed"> ฉันตรวจคำตอบและคำค้นแล้ว และอนุญาตให้ระบบใช้ข้อความนี้ตอบอีเมล</label>
<div class="actions"><button class="primary" name="save_mode" value="ready">บันทึกให้ใช้ตอบ</button><button class="button" name="save_mode" value="draft">เก็บร่างไว้ก่อน</button></div>
<p class="muted">บันทึกแล้วไม่ส่งทันที ระบบใช้ตามโหมดที่ตั้งไว้</p></div>
<?php else: ?><button class="primary">บันทึกคำตอบ</button><?php endif ?></form>
<?php } ?>
<style>.source-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:15px}select{width:100%;font:inherit;border:1px solid #bfcbd8;border-radius:7px;padding:10px;margin:6px 0 15px;background:white}input[type=file]{background:#f3f6fa}.doc-count{font-size:13px;color:#6b7e8e}.source-filter{display:flex;flex-wrap:wrap;gap:12px;align-items:end}.source-filter label{flex:1;min-width:min(100%,160px)}.source-filter button{margin-bottom:15px}.source-add>summary{cursor:pointer;font-weight:700;color:#312e81}.source-tip{margin:-.25rem 0 1rem}.source-save{margin-top:1rem;padding:.85rem 1rem;border:1px solid #c7d2fe;border-radius:12px;background:#f5f7ff}.source-save p{margin:.5rem 0 0}.source-add form{margin-top:1rem}.source-add textarea{margin-bottom:.6rem}##desk-main :where(.reply-toolbar){box-sizing:border-box}
#desk-main:has(.reply-workbench)>.simple-intro{display:none}
#desk-main .reply-workbench{margin:0 0 14px;border:1px solid #d6e2ee;border-radius:12px;background:#fff}
#desk-main .reply-toolbar{padding:11px 13px;display:flex;align-items:center;gap:8px 14px;flex-wrap:wrap}
#desk-main .reply-filter{display:grid;grid-template-columns:auto minmax(0,1fr);gap:8px 10px;align-items:center;margin:0;max-width:100%}
#desk-main .reply-filter>label{margin:0;font-weight:700;color:#153456}
#desk-main .reply-filter-controls{display:grid;grid-template-columns:minmax(0,1fr) 44px;gap:6px;align-items:center;min-width:0}
#desk-main .reply-filter select,#desk-main .reply-control{box-sizing:border-box;min-height:44px;margin:0;border-radius:8px;font:inherit}
#desk-main .reply-filter select{min-width:0;width:clamp(120px,18vw,230px);max-width:100%;padding:7px 20px 7px 10px}
#desk-main .reply-control{display:inline-flex;align-items:center;justify-content:center;padding:6px 12px;text-decoration:none;white-space:normal;line-height:1.25;font-weight:700;text-align:center}
#desk-main .reply-icon{width:44px;padding:0}
#desk-main .reply-control:focus-visible,#desk-main .reply-cards summary:focus-visible{outline:2px solid #2866ad;outline-offset:2px}
#desk-main .reply-compose-toggle{margin-inline-start:auto}
#desk-main .reply-category-buttons{display:flex;gap:6px;flex-wrap:wrap}
#desk-main .reply-category-buttons .reply-control{background:#fff;color:#224d77;border:1px solid #d7e3ef;font-size:.93rem}
#desk-main .reply-category-buttons .reply-control:hover{background:#e9f3ff}
#desk-main .reply-editor-panel,#desk-main .reply-composer{padding:clamp(13px,3vw,22px)}
#desk-main .reply-editor-panel{border-top:1px solid #d8e4f0;background:white;border-radius:0 0 12px 12px}
#desk-main .reply-editor-panel form,#desk-main .reply-composer form{max-width:820px}
#desk-main .reply-editor-head{position:static;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 12px;margin:0 0 13px;background:transparent;border:0;padding:0}
#desk-main .reply-editor-head h2,#desk-main .reply-editor-panel .reply-editor-head h2{margin:0;color:#153456;font-size:1.15rem}
#desk-main .reply-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:12px;margin:12px 0}
#desk-main .reply-cards .reply-card{box-sizing:border-box;min-width:0;max-width:none;margin:0;padding:0;border:1px solid #d8e4f0;border-radius:11px;background:#fff;box-shadow:none}
#desk-main .reply-cards .reply-card:hover{border-color:#a8c3e6}
#desk-main .reply-cards .reply-card[open]{grid-column:1/-1}
#desk-main .reply-card>summary{display:block;cursor:pointer;list-style:none;min-height:124px;padding:14px 15px;color:#193553}
#desk-main .reply-card>summary::-webkit-details-marker{display:none}
#desk-main .reply-card-top{display:flex;align-items:flex-start;justify-content:space-between;gap:8px}
#desk-main .reply-card-title{min-width:0;overflow-wrap:anywhere;font-weight:750;line-height:1.28}
#desk-main .reply-card-badge{flex:none;max-width:50%;border-radius:20px;padding:3px 8px;font-size:.76rem;font-weight:700;background:#eef1f6;color:#405773;text-align:center}
#desk-main .reply-card-badge[data-tone=approved]{background:#e6f4ed;color:#185b3d}
#desk-main .reply-card-badge[data-tone=expired],#desk-main .reply-card-badge[data-tone=future]{background:#fff1d9;color:#764712}
#desk-main .reply-card-preview{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;overflow:hidden;overflow-wrap:anywhere;color:#475f79;line-height:1.4;margin-top:8px;font-weight:400}
#desk-main .reply-card-foot{display:flex;justify-content:space-between;gap:8px;align-items:center;margin-top:10px;font-size:.82rem;line-height:1.25;color:#385c86}
#desk-main .reply-card-foot span:first-child{min-width:0;overflow-wrap:anywhere}
#desk-main .reply-card-edit{flex:none;font-weight:700;color:#1d5397}
#desk-main .reply-card[open] .reply-card-edit{text-decoration:underline}
#desk-main .reply-card-body{padding:14px 15px;border-top:1px solid #e1eaf4}
#desk-main .reply-card-body form{max-width:820px}
#desk-main .reply-empty{padding:14px 16px;color:#4b617a;margin-bottom:12px}
@media(max-width:620px){
 #desk-main .reply-toolbar{padding:9px;gap:7px}
 #desk-main .reply-filter{width:100%}
 #desk-main .reply-filter select{width:100%}
 #desk-main .reply-compose-toggle{margin-inline-start:auto}
}
#desk-main .reply-search-form{display:grid;grid-template-columns:minmax(0,1fr) minmax(9rem,12rem) auto;gap:8px;align-items:center;margin:0 0 12px}
#desk-main .reply-search-form input,#desk-main .reply-search-form select,#desk-main .reply-search-form button{box-sizing:border-box;min-width:0;min-height:44px;margin:0;border-radius:8px;font:inherit}
#desk-main .reply-search-form input,#desk-main .reply-search-form select{width:100%;padding:7px 11px;border:1px solid #c7d8ea;background:#fff}
#desk-main .reply-search-form select{padding-inline-end:26px}
#desk-main .reply-search-form button{padding:7px 14px;font-weight:700}
#desk-main .reply-search-form input:focus-visible,#desk-main .reply-search-form select:focus-visible,#desk-main .reply-search-form button:focus-visible{outline:2px solid #2866ad;outline-offset:1px}
@media(max-width:560px){
 #desk-main .reply-search-form{grid-template-columns:minmax(0,1fr) auto}
 #desk-main .reply-search-form input[type=search]{grid-column:1/-1}
}
</style>

<?php if(!$installed): ?><section class="error">ยังไม่มีตารางข้อมูลรับสมัคร ให้นำเข้าไฟล์ <strong>migration-002-admissions.sql</strong> ในฐานข้อมูลของแอปนี้ก่อน ข้อมูลอีเมลและฐานคำตอบเดิมยังใช้งานได้</section>
<?php else: ?>
<?php
$hasCategoryTools=function_exists('replyCategoryForm') && function_exists('replyCategorySettings');
$editCategory=isset($categories[$filterCategory]);
$categorySettings=$hasCategoryTools?replyCategorySettings():[];
$categoryRule=$editCategory?($categorySettings[$filterCategory]['mode']??'legacy'):'legacy';
$answerAction=$_POST['action']??'';
$failedUpload=$error!=='' && $answerAction==='upload_source';
$showCompose=$failedUpload || ($_GET['compose']??'')==='1';
$viewParams=array_filter(['view'=>'admissions','category'=>$editCategory?$filterCategory:'','status'=>$filterStatus,'search'=>$search,'page'=>$page>1?$page:''],static fn($v)=>$v!=='');
$composeUrl='?'.http_build_query($viewParams+['compose'=>'1']).'';
$closeComposeUrl='?'.http_build_query($viewParams);
?>
<div class="reply-workbench">
<div class="reply-toolbar">
<form method="get" class="reply-filter" aria-label="เลือกหมวดคำตอบ"><input type="hidden" name="view" value="admissions">
<label for="reply-category">หมวดคำตอบ</label>
<div class="reply-filter-controls">
<select name="category" id="reply-category"><option value="">ทุกหมวด</option>
<?php foreach($categories as $key=>$label): ?><option value="<?= e($key) ?>" <?= $filterCategory===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach ?>
</select><button type="submit" class="button reply-control reply-icon" aria-label="ดูหมวด" title="ดูหมวด"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 4 4"/></svg></button></div></form>
<?php if($hasCategoryTools): ?>
<div class="reply-category-buttons">
<a class="button reply-control" href="<?= e($closeComposeUrl.'&category_panel=add') ?>">+ เพิ่มหมวด</a>
<?php if($editCategory): ?><a class="button reply-control" href="<?= e($closeComposeUrl.'&category_panel=edit') ?>">ตั้งค่าหมวด</a><?php endif ?>
</div>
<?php endif ?>
<?php if($showCompose): ?><a class="button reply-control reply-compose-toggle" href="<?= e($closeComposeUrl) ?>">กลับไปดูคำตอบ</a>
<?php else: ?><a class="button primary reply-control reply-compose-toggle" href="<?= e($composeUrl) ?>">+ เพิ่มคำตอบ</a><?php endif ?>
</div>
<?php if($hasCategoryTools): ?>
<?php
$panel=$_GET['category_panel']??'';
if($error!=='' && $answerAction==='reply_category' && empty($_POST['category_id'])) $panel='add';
elseif($error!=='' && in_array($answerAction,['reply_category','delete_reply_category'],true)) $panel='edit';
?>
<?php if($panel==='add'||($panel==='edit'&&$editCategory)): ?>
<div id="category-editor" class="reply-editor-panel" tabindex="-1">
<header class="reply-editor-head"><h2><?= $panel==='add'?'เพิ่มหมวด':'ตั้งค่าหมวด' ?></h2><a class="button reply-control" href="<?= e($closeComposeUrl) ?>">ปิด</a></header>
<?php if($panel==='add'): replyCategoryForm('','','legacy'); else: ?>
<?php replyCategoryForm($filterCategory,$categories[$filterCategory],$categoryRule); ?>
<?php if($filterCategory!=='general'):
$hasAnswers=(bool)query('SELECT 1 FROM admission_sources WHERE category=? LIMIT 1',[$filterCategory])->fetchColumn();
if($hasAnswers): ?><p class="helper">ย้ายคำตอบออกทั้งหมดก่อนลบหมวด รวมถึงคำตอบที่เลิกใช้</p>
<?php else: ?><form method="post" class="category-delete"><?= formToken() ?><input type="hidden" name="action" value="delete_reply_category"><input type="hidden" name="category_id" value="<?= e($filterCategory) ?>">
<label class="check-row"><input type="checkbox" name="delete_confirmed" required> ยืนยันลบหมวดว่าง «<?= e($categories[$filterCategory]) ?>»</label><button class="danger-button">ลบหมวดนี้</button></form><?php endif; endif; ?>
<?php endif ?></div>
<?php endif ?>
<?php endif ?>
</div>
<?php if($showCompose || !$hasCategoryTools): ?>
<section class="panel reply-composer" id="new-answer" aria-labelledby="new-answer-title" tabindex="-1">
<header class="reply-editor-head"><h2 id="new-answer-title">เพิ่มคำตอบใหม่</h2></header>
<?php sourceForm($failedUpload?$_POST:['category'=>$editCategory?$filterCategory:'general'],true,$categories); ?>
<?php if(!is_dir(__DIR__.'/uploads') || !is_writable(__DIR__.'/uploads')): ?><details class="advanced"><summary>สถานะการแนบ PDF</summary><p class="helper">ยังแนบ PDF ไม่ได้ แต่พิมพ์คำตอบแล้วบันทึกได้ตามปกติ</p></details><?php endif ?>
</section>
<?php elseif(!$sources): ?><p class="panel reply-empty">ยังไม่พบคำตอบ<?= $editCategory?'ในหมวดนี้':'' ?> กด «เพิ่มคำตอบ» เพื่อเริ่มครับ</p><?php endif ?>
<form method="get" class="reply-search-form" role="search" aria-label="ค้นหาและกรองคำตอบ">
<input type="hidden" name="view" value="admissions">
<input type="hidden" name="category" value="<?= e($editCategory?$filterCategory:'') ?>">
<input type="search" name="search" aria-label="ค้นหาคำตอบ" placeholder="ค้นหาคำตอบ…" value="<?= e($search) ?>" maxlength="200">
<select name="status" aria-label="กรองตามสถานะ">
<option value="">ทุกสถานะ</option>
<?php foreach(['draft'=>'ร่าง','approved'=>'อนุมัติ','expired'=>'หมดอายุ','retired'=>'เลิกใช้'] as $key=>$label): ?><option value="<?= e($key) ?>" <?= $filterStatus===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach ?>
</select>
<button type="submit" class="button">ค้นหา</button>
</form>
<div class="reply-cards">
<?php foreach($sources as $s):
$tone=$s['status'];
$status=['draft'=>'ร่าง','approved'=>'อนุมัติ','retired'=>'เลิกใช้'][$tone]??$tone;
if($s['valid_until'] && $s['valid_until']<admissionToday() && $tone!=='retired') {$status='หมดอายุ';$tone='expired';}
elseif($tone==='approved' && $s['valid_from'] && $s['valid_from']>admissionToday()) {$status='รอวันเริ่ม';$tone='future';}
$failedEdit=$error!=='' && ($_POST['action']??'')==='save_source' && (int)($_POST['id']??0)===(int)$s['id'];
$preview=trim(preg_replace('/\s+/u',' ',(string)($s['answer']??''))??'');
if(mb_strlen($preview)>170) $preview=mb_substr($preview,0,169).'…';
?>
<details class="source-list reply-card" <?= $failedEdit?'open':'' ?>>
<summary>
<span class="reply-card-top"><span class="reply-card-title"><?= e($s['title']) ?></span><span class="reply-card-badge" data-tone="<?= e($tone) ?>"><?= e($status) ?></span></span>
<span class="reply-card-preview"><?= e($preview!==''?$preview:'ยังไม่มีข้อความตอบกลับ') ?></span>
<span class="reply-card-foot"><span><?= e($categories[$s['category']]??$s['category']) ?></span><span class="reply-card-edit">ดู / แก้ไข</span></span>
</summary>
<div class="reply-card-body">
<?php if($s['filename']): ?><p><a class="button" href="?action=source_file&amp;id=<?= (int)$s['id'] ?>">ดาวน์โหลด PDF</a> <span class="muted"><?= e($s['original_name']) ?></span></p><?php endif ?>
<?php sourceForm($failedEdit?array_replace($s,$_POST):$s,false,$categories) ?>
</div></details><?php endforeach ?>
</div>
<div class="actions"><?php if($page>1): ?><a class="button" href="?<?= e(http_build_query(['view'=>'admissions','category'=>$filterCategory,'status'=>$filterStatus,'search'=>$search,'page'=>$page-1])) ?>">ก่อนหน้า</a><?php endif ?><?php if($page*10<$total): ?><a class="button" href="?<?= e(http_build_query(['view'=>'admissions','category'=>$filterCategory,'status'=>$filterStatus,'search'=>$search,'page'=>$page+1])) ?>">ถัดไป</a><?php endif ?></div>
<?php endif ?>
