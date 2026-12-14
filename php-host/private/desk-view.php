<?php
declare(strict_types=1);
if (!isset($authenticated)) { http_response_code(404); exit; }
$base=config()['base_url'];
$view=is_string($_GET['view']??null) ? $_GET['view'] : 'inbox';
$names=['inbox'=>'กล่องอีเมล','admissions'=>'คำตอบสำเร็จรูป','settings'=>'ตั้งค่า','answers'=>'คำตอบเดิม','send_preview'=>'ตรวจคำตอบก่อนส่ง'];
if (!isset($names[$view])) $view='inbox';
$autoInstalled=$authenticated ? automationInstalled() : false;
$auto=$authenticated ? automationState() : ['mode'=>'manual'];
$modeTitles=['manual'=>'คุณเลือกตอบเอง','draft'=>'ระบบเตรียมร่าง ไม่ส่งแทนคุณ','send'=>'ระบบส่งคำตอบจริงอัตโนมัติ'];
$modeDescriptions=['manual'=>'ระบบยังตรวจอีเมลเข้า แต่จะไม่สร้างร่างหรือส่งให้เอง','draft'=>'ระบบสร้างร่างจากคำตอบที่อนุมัติ คุณเปิด Gmail เพื่อตรวจและกดส่ง','send'=>'สำหรับอีเมลใหม่หลังเปิดโหมดนี้ ระบบส่งได้เมื่อมีคำตอบที่อนุมัติแล้ว'];
$mode=in_array($auto['mode'],array_keys($modeTitles),true)?$auto['mode']:'manual';
$stats=['review'=>0,'ready'=>0,'drafted'=>0,'sent'=>0,'uncertain'=>0,'creating'=>0,'sending'=>0];
$hasSources=false; $approvedCount=0; $attempts=[]; $pendingCount=0;
if($authenticated) {
    try {
        foreach(query('SELECT status,COUNT(*) AS n FROM messages WHERE mailbox=? GROUP BY status',[$mailbox])->fetchAll() as $row) $stats[$row['status']]=(int)$row['n'];
        $hasSources=admissionsInstalled(); $approvedCount=count(activeKnowledge());
        $pendingCount=$autoInstalled ? (int)query("SELECT COUNT(*) FROM messages m LEFT JOIN mail_workflow w ON w.message_id=m.id WHERE m.mailbox=? AND COALESCE(w.case_state,'new')<>'done' AND (m.status IN ('ready','review','drafted') OR (w.category='documents' AND m.status='sent'))",[$mailbox])->fetchColumn() : $stats['review']+$stats['ready']+$stats['drafted'];
        if($autoInstalled) $attempts=query('SELECT * FROM delivery_attempts WHERE mailbox=? ORDER BY id DESC LIMIT 8',[$mailbox])->fetchAll();
    } catch(Throwable) { $error='อ่านสถานะบางส่วนไม่ได้ กรุณารัน check.php เพื่อตรวจตารางของแอป'; }
}
function deskIcon(string $name): string {
    $paths=['home'=>'M3 10l9-7 9 7v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V10zm6 11v-8h6v8',
        'mail'=>'M3 5h18v14H3zM3 6l9 7 9-7','book'=>'M4 3h12l4 4v14H4zM15 3v5h5M8 12h8M8 16h6',
        'settings'=>'M4 7h16M4 17h16M8 4v6M16 14v6','arrow'=>'M5 12h14M14 7l5 5-5 5','check'=>'M5 12l4 4L19 6',
        'clock'=>'M12 8v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0','stop'=>'M6 6h12v12H6z'];
    return '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.($paths[$name]??$paths['mail']).'"/></svg>';
}
function actionButton(string $action,string $label,string $class=''): void { ?>
<form method="post"><?= formToken() ?><input type="hidden" name="action" value="<?= e($action) ?>"><button class="<?= e($class) ?>"><?= e($label) ?></button></form>
<?php }
function replyCategoryForm(string $id,string $name,string $mode): void { ?>
<form method="post"><?= formToken() ?><input type="hidden" name="action" value="reply_category"><input type="hidden" name="category_id" value="<?= e($id) ?>">
<label>ชื่อหมวด<input name="category_name" required maxlength="70" value="<?= e($name) ?>" placeholder="เช่น วีซ่า หรือ ทุนการศึกษา"></label>
<label>วิธีตอบ<select name="category_mode">
<?php foreach(['legacy'=>'ใช้ระบบเดิม (ไม่เรียก Gemini)','review'=>'Gemini ร่างให้ฉันตรวจ','auto'=>'Gemini ส่งอัตโนมัติ'] as $value=>$label): ?>
<option value="<?= e($value) ?>" <?= $mode===$value?'selected':'' ?>><?= e($label) ?></option><?php endforeach ?>
</select></label>
<label class="check-row"><input type="checkbox" name="category_public" <?= $mode!=='legacy'?'checked':'' ?>> คำตอบหมวดนี้เป็นข้อมูลทั่วไปที่อนุญาตให้แชร์กับ Gemini</label>
<label class="check-row"><input type="checkbox" name="category_send"> ยืนยันอนุญาตส่งอัตโนมัติในหมวดนี้ (ต้องติ๊กเมื่อเลือกโหมดส่ง)</label>
<p class="helper">การเปลี่ยนวิธีตอบมีผลกับอีเมลใหม่ โหมด Gemini ส่งเองต้องเปิดปุ่มตอบอัตโนมัติที่กล่องอีเมลด้วย</p>
<button class="primary">บันทึกหมวด</button></form>
<?php }
?>
<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($names[$view]) ?> · Email Desk</title><link rel="stylesheet" href="<?= e($base) ?>/assets/desk.css?v=5"><style>
.desk-next{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:1rem;margin:0 0 1rem;padding:1.25rem;border:1px solid #c7d2fe;border-radius:16px;background:#eef2ff;color:#172554}
.desk-next h2{margin:.2rem 0 .35rem;font-size:1.42rem;line-height:1.3}.desk-next p{margin:0;line-height:1.55}.desk-next .eyebrow{color:#3730a3}
.desk-next .primary:hover,.desk-next .primary:focus-visible{color:white}.desk-next .primary{text-align:center}
.desk-jump{display:flex;flex-wrap:wrap;gap:.5rem;margin:0 0 1rem}.desk-jump a{color:#3730a3}.desk-settings-anchor{scroll-margin-top:5rem}
.desk-help summary{font-weight:700;cursor:pointer;color:#172554}.desk-help li{margin:.45rem 0}.desk-help ol{padding-inline-start:1.4rem}
.desk-live-hint{margin:0 0 .85rem}
.desk-auto{margin-bottom:1rem;border-inline-start:4px solid #64748b}.desk-auto.is-live{border-inline-start-color:#b45309}.desk-auto h2{margin:.4rem 0;font-size:1.6rem;line-height:1.3}.desk-auto p{margin:.35rem 0}.desk-auto .desk-auto-note{color:#475569}.desk-auto summary{display:inline-flex;align-items:center;cursor:pointer}.desk-auto summary::-webkit-details-marker{display:none}.desk-auto details[open] summary{margin-bottom:.7rem}.desk-auto details form{padding:.75rem;border-radius:10px;border:1px solid #dbe3ef;background:#f8fafc}.desk-auto .danger-button{font-weight:700}.desk-settings-anchor .mode-option strong{font-size:1rem}
.desk-tab-help{margin:.7rem 0 1rem}.desk-skip{position:absolute;left:.75rem;top:.75rem;z-index:99;transform:translateY(-170%);padding:.55rem .8rem;background:white;color:#172554;border-radius:8px}.desk-skip:focus{transform:none}
@media(max-width:600px){.desk-next{grid-template-columns:1fr;padding:1rem}.desk-next .primary{justify-self:start}.desk-jump a{white-space:normal}.desk-settings-anchor{scroll-margin-top:1rem}}

/* Email Desk work area; no third-party assets. */
.desk-ui{--bg:#f5f8fc;--surface:#fff;--ink:#182c45;--muted:#4c6178;--line:#dce6f0;--teal:#2260ca;--teal-dark:#174da9;--teal-light:#e9f2ff;--desk-blue:#1d56bc;--desk-ink:#172b46;--desk-muted:#4e647e;--desk-radius:12px;background:var(--bg);color:var(--desk-ink)}
.desk-ui .sidebar{background:#edf3fa;border-color:#dbe6f4}
.desk-ui .brand-icon{background:#234f9d;color:#fff}
.desk-ui .nav-label,.desk-ui .brand-sub{color:#536b86}
.desk-ui .nav-item{color:#324e6b;min-height:44px}
.desk-ui .nav-item.active{background:#d9e9ff;color:#19448f;font-weight:700}
.desk-ui .topbar{background:#fff;border-color:#e3ebf5;box-shadow:none}
.desk-ui .workspace{max-width:1230px}
.desk-ui .page-heading h1{color:var(--desk-ink);line-height:1.2;letter-spacing:0}
.desk-ui .eyebrow{color:#335d99;letter-spacing:.08em}
.desk-ui .muted,.desk-ui .helper{color:var(--desk-muted)}
.desk-ui .panel,.desk-ui .stat-card,.desk-ui .mail-card,.desk-ui .workspace details:not(.mail-card):not(.advanced):not(.panel){border:1px solid var(--line);border-radius:var(--desk-radius);box-shadow:none}
.desk-ui .button,.desk-ui button:not(.text-button){border-radius:8px;min-height:42px}
.desk-ui .primary,.desk-ui .button.primary,.desk-ui .desk-auto summary.primary{background:var(--desk-blue);border-color:var(--desk-blue);color:white}
.desk-ui .primary:hover,.desk-ui .primary:focus-visible{background:#17458e;color:white}
.desk-ui .danger-button,.desk-ui .stop-button{background:#fff4f2;border-color:#efbeb9;color:#a12924}
.desk-ui :where(a,button,summary,input,select,textarea):focus-visible{outline:3px solid #4786dc;outline-offset:3px}
.desk-ui :where(input:not([type=checkbox]):not([type=radio]),select,textarea){border-color:#c8d8ea}
.desk-ui textarea{line-height:1.62;resize:vertical}
.desk-ui .desk-home-grid{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,1fr);gap:16px;align-items:stretch;margin-bottom:16px}
.desk-ui .desk-home-grid>section{margin:0;min-width:0}
.desk-ui .desk-auto{border-inline-start:4px solid #8099b4;padding:clamp(17px,2.5vw,26px)}
.desk-ui .desk-auto.is-live{border-inline-start-color:#2b8059;background:#fcfffd}
.desk-ui .desk-auto.is-live>.tag{background:#e3f4ea;color:#1e6848}
.desk-ui .desk-auto-note{font-size:.9rem}
.desk-ui .desk-auto details{margin:.85rem 0 .65rem}
.desk-ui .desk-next{background:#f0f6ff;border-color:#d7e7fb;border-radius:var(--desk-radius);display:flex;flex-direction:column;align-items:flex-start;justify-content:center;padding:clamp(17px,2.5vw,26px)}
.desk-ui .stats-grid{gap:12px;margin-bottom:18px}
.desk-ui .stat-card{padding:14px 16px}.desk-ui .stat-card .stat-label{font-weight:650;color:var(--desk-ink)}
.desk-ui .inbox-toolbar{border-bottom:1px solid #dbe6f4;padding-bottom:10px}
.desk-ui .tabs{display:flex;flex-wrap:wrap;gap:5px;background:#edf3fb;border-radius:8px}
.desk-ui .tabs a.selected{color:#19448f;background:#fff}
.desk-ui .mail-card summary{padding:16px 18px}.desk-ui .mail-card[open] summary{background:#f0f6ff}
.desk-ui .mail-title strong{overflow-wrap:anywhere;white-space:normal}
.desk-ui .source-add{max-width:820px}.desk-ui .source-add>summary{display:inline-flex;cursor:pointer;align-items:center;min-height:44px;padding:0 16px;border-radius:8px;background:var(--desk-blue);color:#fff}
.desk-ui .source-add[open]>summary{background:#e9f2ff;color:#19448f}
.desk-ui .source-save{background:#f0f6ff;border-color:#d5e5fa}
.desk-ui .source-list{max-width:1000px}
.desk-ui .source-list>summary{padding-block:.15rem;font-weight:650;color:var(--desk-ink);cursor:pointer}
.desk-ui .source-list .badge{margin-inline-start:.45rem}
@media(max-width:780px){.desk-ui .desk-home-grid{grid-template-columns:1fr;gap:12px}.desk-ui .topbar{position:static}.desk-ui .sidebar nav{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));overflow:visible;gap:4px}.desk-ui .nav-item{margin:0}.desk-ui .workspace{padding-inline:14px}.desk-ui .top-actions{flex-wrap:wrap;justify-content:flex-end}.desk-ui .page-heading{gap:12px;flex-wrap:wrap}}
@media(max-width:400px){.desk-ui .mail-card summary{padding:12px}.desk-ui .source-save .actions{align-items:stretch}.desk-ui .source-save .actions button{flex:1 1 100%}.desk-ui .topbar{flex-wrap:wrap}}


/* Renovation: inbox-first, only two daily destinations. */
.desk-ui .workbar{background:#153456;color:#fff}
.desk-ui .workbar-inner{max-width:1176px;margin:auto;padding:12px clamp(16px,3vw,28px);display:flex;align-items:center;gap:26px}
.desk-ui .workbrand{display:inline-flex;align-items:center;gap:10px;color:#fff;font-size:1.08rem;font-weight:750;white-space:nowrap;text-decoration:none}
.desk-ui .workbrand .brand-icon{display:grid;place-items:center;margin:0;width:34px;height:34px;background:#2f6095;color:white;border-radius:10px}
.desk-ui .worknav{display:flex;gap:6px;flex:1}
.desk-ui .worknav a,.desk-ui .work-settings{display:inline-flex;align-items:center;gap:7px;min-height:44px;padding:0 11px;color:#e7f1fe;text-decoration:none;border-radius:8px;white-space:nowrap}
.desk-ui .workbar a:hover,.desk-ui .worknav a[aria-current=page],.desk-ui .work-settings[aria-current=page]{background:#284e77;color:white}
.desk-ui .renovated{margin:0}
.desk-ui .renovated .workspace{max-width:1176px;padding:22px clamp(16px,3vw,28px) 36px}
.desk-ui .simple-heading{margin:0 0 16px;font-size:clamp(1.6rem,3.5vw,2.05rem);letter-spacing:0;line-height:1.25}
.desk-ui .simple-intro{margin:-9px 0 18px;color:#51637b}
.desk-ui .quick-auto{background:#fff;border:1px solid #d8e4f0;border-radius:12px;padding:13px 16px;margin:0 0 21px;display:grid;grid-template-columns:1fr auto;gap:6px 18px;align-items:center}
.desk-ui .quick-auto.is-live{background:#f2fbf6;border-color:#cce9d7}
.desk-ui .auto-title{font-weight:750;display:flex;align-items:center;gap:9px;color:#162e47}
.desk-ui .auto-dot{flex:none;width:10px;height:10px;border-radius:50%;background:#73849a}
.desk-ui .is-live .auto-dot{background:#21734c}
.desk-ui .auto-copy{margin:2px 0 0;color:#49607a;font-size:.91rem}
.desk-ui .workspace details.auto-confirm{background:transparent;border:0;padding:0;margin:0;justify-self:end}
.desk-ui details.auto-confirm[open]{grid-column:1/-1;justify-self:stretch}.desk-ui .auto-confirm>summary{width:max-content;margin-left:auto}
.desk-ui .auto-confirm>summary::-webkit-details-marker,.desk-ui .more-mail>summary::-webkit-details-marker{display:none}
.desk-ui .confirm-body{grid-column:1/-1;padding:12px 0 2px;border-top:1px solid #d8e4f0;margin-top:6px}
.desk-ui .confirm-body p{margin:0 0 8px}
.desk-ui .quick-auto .button,.desk-ui .quick-auto button,.desk-ui .case-footer button{min-height:44px}
.desk-ui .quick-setup{display:grid;place-items:center;min-height:260px;text-align:center;padding:24px}
.desk-ui .quick-setup h2{margin:7px 0}
.desk-ui .quick-setup p{margin:0 0 14px}
.desk-ui .mail-workspace{display:grid;grid-template-columns:minmax(245px,.76fr) minmax(0,1.6fr);min-height:472px;border:1px solid #d6e2ee;border-radius:15px;background:#fff;overflow:clip}
.desk-ui .mail-workspace>div{min-width:0}
.desk-ui .mail-list-pane{border-right:1px solid #dce6ef;background:#f7faff}
.desk-ui .list-tools{padding:13px 14px;display:flex;align-items:center;flex-wrap:wrap;gap:4px;border-bottom:1px solid #dce6ef;background:#fff}
.desk-ui .list-tools a,.desk-ui .list-tools summary{display:inline-flex;min-height:40px;align-items:center;padding:0 8px;border-radius:7px;color:#294966;font-size:.92rem;font-weight:650;text-decoration:none;white-space:nowrap}
.desk-ui .list-tools a[aria-current=page]{background:#e3efff;color:#153f74}
.desk-ui .workspace details.more-mail{padding:0;margin:0;border:0;background:transparent;position:relative}
.desk-ui .more-mail>summary{cursor:pointer;list-style:none}
.desk-ui .more-mail>div{position:absolute;z-index:2;top:100%;right:0;min-width:160px;padding:4px;background:#fff;border:1px solid #cedff1;border-radius:9px;box-shadow:0 10px 26px #17355320}
.desk-ui .more-mail>div>a{display:flex}
.desk-ui .mail-row{display:flex;flex-direction:column;gap:3px;min-height:74px;padding:11px 14px;border-bottom:1px solid #e1eaf3;border-left:3px solid transparent;color:#153456;text-decoration:none;overflow-wrap:anywhere}
.desk-ui .mail-row:hover,.desk-ui .mail-row[aria-current=true]{background:#e7f1fe;border-left-color:#2863aa;color:#10345c}
.desk-ui .row-from,.desk-ui .row-state,.desk-ui .read-from{color:#52657e;font-size:.86rem}
.desk-ui .row-state{color:#536477}
.desk-ui .mail-reading{padding:clamp(16px,3vw,30px)}
.desk-ui .mail-reading h2{font-size:clamp(1.22rem,2.5vw,1.62rem);overflow-wrap:anywhere;margin:0 0 8px}
.desk-ui .mail-reading .message-section{margin:16px 0 19px}
.desk-ui .mail-reading .reply-editor{margin:0}
.desk-ui .mail-reading .preview,.desk-ui .mail-reading .reply-preview{overflow-wrap:anywhere}
.desk-ui .mail-reading .reply-editor label{font-weight:700}
.desk-ui .mail-reading .case-footer{margin-top:20px;display:flex;align-items:flex-start;gap:10px;flex-wrap:wrap}
.desk-ui .workspace details.mail-meta{margin:0;padding:9px 12px;font-size:.9rem;border-radius:8px}
.desk-ui .mail-meta>summary{cursor:pointer}
.desk-ui .read-placeholder{display:grid;place-content:center;justify-items:center;min-height:400px;text-align:center;color:#49607a}
.desk-ui .read-placeholder .empty-icon{color:#2b65a5}
.desk-ui .read-placeholder h2{color:#1b3959;margin:10px 0 4px}
.desk-ui .read-placeholder p,.desk-ui .list-empty{margin:0}
.desk-ui .list-empty,.desk-ui .list-pagination{padding:15px;color:#49607a}
.desk-ui .list-pagination{display:flex;gap:11px;align-items:center;flex-wrap:wrap;font-size:.9rem}
.desk-ui .mobile-return{display:none}
.desk-ui .small-notice{margin:0 0 12px}
.desk-ui .settings-extra{margin-top:22px;padding:14px}
.desk-ui .settings-extra>summary{cursor:pointer;font-weight:700}
.desk-ui .settings-extra form{margin-top:8px}
.desk-ui .renovated .settings-legacy{margin-top:18px}
@media(max-width:720px){
 .desk-ui .workbar-inner{display:grid;grid-template-columns:1fr auto;gap:7px 10px}
 .desk-ui .worknav{grid-row:2;grid-column:1/-1}
 .desk-ui .work-settings{grid-row:1;grid-column:2}
 .desk-ui .renovated .workspace{padding-top:18px}
 .desk-ui .quick-auto{gap:9px}
 .desk-ui .auto-copy{font-size:.84rem}
 .desk-ui .mail-workspace{display:block;min-height:0;overflow:visible}
 .desk-ui .mail-list-pane{border:0;border-radius:15px}
 .desk-ui .mail-workspace:not(.is-reading) .mail-reading,.desk-ui .mail-workspace.is-reading .mail-list-pane{display:none}
 .desk-ui .mobile-return{display:inline-flex;margin:0 0 13px;color:#15538e}
}
@media(max-width:370px){.desk-ui .quick-auto{grid-template-columns:1fr}.desk-ui .auto-confirm>summary{justify-self:start}}
.settings-hub{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px;margin:0 0 15px}
.desk-ui .settings-hub a{display:flex;align-items:center;min-height:47px;padding:5px 12px;border-radius:9px;border:1px solid #d8e4f0;background:#fff;color:#214363;font-weight:650;text-decoration:none}
.desk-ui .settings-hub a:hover,.desk-ui .settings-hub a[aria-current=page]{background:#e4efff;border-color:#bcd3ef;color:#153f74}
.desk-ui .settings-groups [data-setting]{display:none}.desk-ui #desk-line>section:first-of-type{display:none}
.desk-ui .settings-groups [data-setting].setting-active{display:block}

.desk-ui a:focus-visible,.desk-ui button:focus-visible,.desk-ui summary:focus-visible{outline:2px solid #216cc6;outline-offset:2px}
@media(max-width:600px){.desk-ui .settings-hub{grid-template-columns:repeat(2,minmax(0,1fr))}}
/* The workspace's generic disclosure card must not style inline controls. */
#desk-main .list-tools{gap:4px;padding:8px 10px;min-height:61px}
#desk-main .list-tools>details.more-mail{border:0;border-radius:0;background:transparent;box-shadow:none;padding:0;margin:0 0 0 auto}
#desk-main .list-tools>details.more-mail>summary{position:static;margin:0;padding:0 8px;min-height:44px;line-height:1.2}
#desk-main .list-tools>a{min-height:44px;line-height:1.2}
#desk-main .list-tools>a,#desk-main .list-tools>details.more-mail>summary{font-size:14px;flex:0 0 auto;width:auto;min-width:0;max-width:none;letter-spacing:normal}
#desk-main .list-tools>details.more-mail[open]>summary,
#desk-main .list-tools>details.more-mail.has-active>summary,
#desk-main .list-tools>details.more-mail>summary:hover{background:#e3efff;color:#153f74}
#desk-main .list-tools>details.more-mail>div{min-width:max-content;z-index:4}
#desk-main .quick-auto>details.auto-confirm{border:0;border-radius:0;background:transparent;box-shadow:none;padding:0;margin:0}
@media(max-width:370px){#desk-main .list-tools{gap:2px;padding-inline:7px}#desk-main .list-tools>a,#desk-main .list-tools>details.more-mail>summary{padding-inline:6px}}
.desk-ui #desk-main .answer-category{display:flex;align-items:center;flex-wrap:wrap;gap:8px 13px;margin:0 0 16px;padding:10px 12px;background:#fff;border:1px solid #d8e4f0;border-radius:12px}
.desk-ui #desk-main .answer-category-picker{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin:0}
.desk-ui #desk-main .answer-category-picker label{display:flex;align-items:center;gap:8px;margin:0}
.desk-ui #desk-main .answer-category-picker select{width:auto;max-width:min(240px,58vw);margin:0}
.desk-ui #desk-main .answer-category details>summary,.desk-ui #desk-main .settings-optional>summary{color:#1d4b80;font-size:.93rem;font-weight:700;padding:8px 3px}
.desk-ui #desk-main .answer-category details[open]{flex-basis:100%;padding:10px 0 4px;border-top:1px solid #d8e4f0}
.desk-ui #desk-main .answer-category details form{max-width:620px}
.desk-ui #desk-main .category-delete{margin-top:14px;padding-top:14px;border-top:1px solid #d8e4f0}
.desk-ui #desk-main .settings-optional{margin:0 0 15px}
.desk-ui #desk-main .answer-category select,.desk-ui #desk-main .answer-category button{min-height:42px}
.desk-ui #desk-main .settings-layout{display:grid;grid-template-columns:minmax(12rem,15rem) minmax(0,1fr);gap:clamp(16px,2.4vw,32px);align-items:start}
.desk-ui #desk-main .settings-sidebar{min-width:0;padding:10px;background:#fff;border:1px solid #d8e4f0;border-radius:12px}
.desk-ui #desk-main .settings-sidebar .settings-hub{grid-template-columns:minmax(0,1fr);gap:4px;margin:0}
.desk-ui #desk-main .settings-sidebar .settings-hub a{min-width:0;min-height:44px;border-color:transparent;padding:7px 11px;white-space:normal;overflow-wrap:anywhere}
.desk-ui #desk-main .settings-sidebar .settings-hub a[aria-current=page]{border-color:#bcd3ef;background:#e4efff;color:#153f74;font-weight:750}
.desk-ui #desk-main .settings-sidebar .settings-optional{margin:7px 0 0;padding:5px 0 0;border-top:1px solid #d8e4f0}
.desk-ui #desk-main .settings-sidebar .settings-optional>summary{padding:10px 11px;cursor:pointer}
.desk-ui #desk-main .settings-sidebar a:focus-visible,.desk-ui #desk-main .settings-optional>summary:focus-visible{outline:2px solid #2e66ab;outline-offset:1px}
.desk-ui #desk-main .settings-groups{min-width:0}
.desk-ui #desk-main .settings-intro-card{margin:0}
.desk-ui #desk-main .settings-intro-card[hidden]{display:none}
@media(max-width:760px){
 .desk-ui #desk-main .settings-layout{grid-template-columns:minmax(0,1fr);gap:14px}
 .desk-ui #desk-main .settings-sidebar .settings-hub{grid-template-columns:repeat(2,minmax(0,1fr))}
}
</style></head><body class="desk-ui"><!--email_off-->
<?php if(!$authenticated): ?>
<main class="login-shell"><div class="login-brand"><span class="brand-icon"><?= deskIcon('mail') ?></span><strong>Email Desk</strong></div><section class="login-card"><span class="eyebrow">สำหรับเจ้าหน้าที่รับสมัคร</span><h1>ยินดีต้อนรับกลับมา</h1><p class="muted">เข้าสู่ระบบเพื่อดูแลคำถามและการสมัครของนักศึกษา</p><?php if($error): ?><p class="alert danger" role="alert"><?= e($error) ?></p><?php endif ?><form method="post"><?= formToken() ?><input type="hidden" name="action" value="login"><label>รหัสผ่านผู้ดูแล<input type="password" name="password" required autocomplete="current-password" autofocus></label><button class="primary full">เข้าสู่ระบบ <?= deskIcon('arrow') ?></button></form><p class="small muted">ใช้รหัสผ่านของระบบรับสมัครที่คุณตั้งไว้</p></section></main>
<?php else: ?>

<a class="desk-skip" href="#desk-main">ข้ามไปเนื้อหาหลัก</a>
<header class="workbar"><div class="workbar-inner">
  <a class="workbrand" href="<?= e($base) ?>/"><span class="brand-icon"><?= deskIcon('mail') ?></span>Email Desk</a>
  <nav class="worknav" aria-label="เมนูหลัก">
    <a href="<?= e($base) ?>/" <?= in_array($view,['inbox','send_preview'],true)?'aria-current="page"':'' ?>><?= deskIcon('mail') ?> กล่องอีเมล</a>
    <a href="?view=admissions" <?= in_array($view,['admissions','answers'],true)?'aria-current="page"':'' ?>><?= deskIcon('book') ?> คำตอบสำเร็จรูป</a>
  </nav>
  <a class="work-settings" href="?view=settings" <?= $view==='settings'?'aria-current="page"':'' ?>><?= deskIcon('settings') ?> ตั้งค่า</a>
</div></header>
<div class="app-shell renovated"><main class="workspace" id="desk-main" tabindex="-1">
<h1 class="simple-heading"><?= e($names[$view]) ?></h1>
<?php if($view==='admissions'): ?><p class="simple-intro">เพิ่มคำตอบและเลือกวิธีตอบของแต่ละหมวดได้ที่หน้านี้</p><?php endif ?>
<?php if($error): ?><div class="alert danger" role="alert"><?= e($error) ?></div><?php endif ?>
<?php if($notice): ?><div class="alert success" role="status"><?= e($notice) ?></div><?php endif ?>
<?php if($view==='settings'): ?>
<?php
$settingOptions=['gmail'=>'บัญชี Gmail','mode'=>'วิธีตอบอีเมล','line'=>'แจ้งเตือน LINE','receipt'=>'ข้อความรับเอกสาร','sync'=>'สถานะการตรวจอีเมล','tools'=>'เครื่องมืออื่น','gemini'=>'Gemini'];
$settingsSection=is_string($_GET['section']??null)?$_GET['section']:(!$mailbox?'gmail':'');
if(!isset($settingOptions[$settingsSection])) $settingsSection='';
?>
<p class="simple-intro">เลือกเฉพาะเรื่องที่ต้องการเปลี่ยน</p>
<?php $quickSettings=['gmail','gemini','line']; ?>
<div class="settings-layout" data-default-section="<?= $mailbox?'' : 'gmail' ?>">
<aside class="settings-sidebar" aria-label="เมนูตั้งค่า">
<nav class="settings-hub" aria-label="การตั้งค่าที่ใช้บ่อย"><?php foreach($quickSettings as $key): ?><a href="?view=settings&amp;section=<?= $key ?>" data-desk-section="<?= $key ?>" <?= $settingsSection===$key?'aria-current="page"':'' ?>><?= e($settingOptions[$key]) ?></a><?php endforeach ?></nav>
<details class="advanced settings-optional" <?= $settingsSection!==''&&!in_array($settingsSection,$quickSettings,true)?'open':'' ?>><summary>การตั้งค่าอื่น</summary>
<nav class="settings-hub" aria-label="การตั้งค่าอื่น"><?php foreach(array_diff_key($settingOptions,array_flip($quickSettings)) as $key=>$label): ?><a href="?view=settings&amp;section=<?= $key ?>" data-desk-section="<?= $key ?>" <?= $settingsSection===$key?'aria-current="page"':'' ?>><?= e($label) ?></a><?php endforeach ?></nav></details>
</aside>
<div class="settings-groups">
<section class="panel settings-intro-card" <?= $settingsSection!==''?'hidden':'' ?>><h2>เลือกหัวข้อตั้งค่า</h2><p class="muted">เลือกเมนูเพื่อดูหรือเปลี่ยนการตั้งค่าในหัวข้อนั้น</p></section>
<?php $receipt=receiptTemplate(); ?>
<section class="panel desk-settings-anchor<?= $settingsSection==='mode'?' setting-active':'' ?>" id="desk-mode" data-setting><div class="section-heading"><div><h2>วิธีตอบของระบบเดิม</h2><p class="muted">ถ้าใช้ Gemini ให้ตั้งวิธีตอบที่หน้าคำตอบสำเร็จรูป ถ้าเพิ่งเริ่มใช้ เลือก “เตรียมร่างให้ตรวจ” เพื่อให้คุณเป็นคนกดส่งเอง</p></div><span class="tag <?= $mode==='send'?'warning-tag':'' ?>">ปัจจุบัน: <?= e($modeTitles[$mode]) ?></span></div><form method="post"><?= formToken() ?><input type="hidden" name="action" value="automation"><div class="mode-options"><?php foreach(['manual'=>['01','เลือกตอบเอง','ระบบอ่านอีเมล คุณเลือกเองว่าจะทำร่างหรือส่ง'], 'draft'=>['02','เตรียมร่างให้ตรวจ','ระบบสร้างร่างจากคำตอบที่อนุมัติ แต่จะไม่กดส่งให้ คุณตรวจและส่งใน Gmail'], 'send'=>['03','ให้ระบบส่งจริง','ระบบส่งอีเมลจริงจากคำตอบที่อนุมัติ ถ้าไม่แน่ใจจะพักให้คุณตรวจ']] as $key=>$card): ?><label class="mode-option"><input type="radio" name="mode" value="<?= e($key) ?>" <?= $mode===$key?'checked':'' ?>><span class="option-number"><?= $card[0] ?></span><strong><?= e($card[1]) ?></strong><span><?= e($card[2]) ?></span></label><?php endforeach ?></div><p class="helper">เมื่อเปิดหรือเปลี่ยนโหมด ระบบเลือกเฉพาะอีเมลใหม่หลังเวลานั้น ไม่ส่งย้อนหลังและไม่ส่งฉบับร่างเก่าค้างไว้ จำกัดส่งอัตโนมัติ 10 ครั้ง/ชั่วโมง และ 50 ครั้ง/24 ชั่วโมง</p><label class="check-row"><input type="checkbox" name="confirmed"> เฉพาะเมื่อเลือก “ให้ระบบส่งจริง”: ฉันตรวจคำตอบแล้วและเข้าใจว่าระบบจะส่งอีเมลจริงได้ ทั้งตอนตรวจเบื้องหลังและตอนกดตรวจเอง</label><div class="actions"><button class="primary">บันทึกวิธีตอบ</button></div></form></section>
<section class="panel desk-settings-anchor<?= $settingsSection==='gmail'?' setting-active':'' ?>" id="desk-gmail" data-setting><h2>บัญชี Gmail</h2><p class="account-name"><?= e($mailbox?:'ยังไม่เชื่อมบัญชี') ?></p><p class="muted">ใช้บัญชีที่ต้องการรับคำถามและใบสมัคร</p><div class="actions"><?php actionButton('connect',$mailbox?'เชื่อมใหม่ / เปลี่ยนบัญชี':'เชื่อม Gmail','primary'); ?><a class="button" href="https://mail.google.com/" target="_blank" rel="noopener noreferrer">เปิด Gmail</a></div><details class="advanced"><summary>ตัวเลือกการเชื่อมต่อ</summary><p class="helper">ตัดการเชื่อมต่อเฉพาะแอปนี้ ไม่ถอนสิทธิ์ที่ Google และไม่ลบอีเมล การเชื่อมใหม่จะปิดอัตโนมัติให้ตรวจโหมดอีกครั้ง</p><?php actionButton('disconnect','ตัดการเชื่อมต่อ','danger-button') ?></details></section>
<section class="panel desk-settings-anchor<?= $settingsSection==='sync'?' setting-active':'' ?>" id="desk-sync" data-setting><h2>ตรวจอีเมลสำเร็จล่าสุด</h2><p class="account-name"><?= e(thaiTime($last)) ?></p><p class="muted">เวลาไทย · การเลือกวิธีตอบไม่เปลี่ยนตารางตรวจอีเมลเบื้องหลัง</p><details class="advanced"><summary>การตรวจเบื้องหลังใน aaPanel</summary><p>ตรวจงานเดิมใน Cron ของ aaPanel ก่อนสร้างงานใหม่ คำสั่งที่ใช้:</p><code class="code-block">/www/server/php/84/bin/php /www/server/email-private/cron.php</code><p class="helper">ถ้ามีงานนี้อยู่แล้วใช้ตัวเดิม ไม่เพิ่มงานซ้ำ บันทึกการตรวจด้วยมือกับ Cron ใช้เวลาสำเร็จล่าสุดร่วมกัน</p></details><?php if($lastError): ?><p class="alert danger"><?= e($lastError) ?></p><?php endif ?></section>
<section class="panel desk-settings-anchor<?= $settingsSection==='receipt'?' setting-active':'' ?>" id="desk-receipt" data-setting><div class="section-heading"><div><h2>ข้อความตอบรับใบสมัคร / เอกสาร</h2><p class="muted">ยืนยันรับอีเมลเท่านั้น การตรวจเอกสารและผลสมัครยังให้เจ้าหน้าที่ดำเนินการ</p></div><span class="tag"><?= $receipt['approved']?'อนุมัติแล้ว':'ยังไม่อนุมัติ' ?></span></div><form method="post"><?= formToken() ?><input type="hidden" name="action" value="receipt_template"><label>ข้อความตอบรับ<textarea name="receipt_text" rows="8" maxlength="6000"><?= e($receipt['text']) ?></textarea></label><p class="helper">{reference} จะถูกแทนด้วยเลขรับเรื่อง เช่น AD-00000001 ไฟล์แนบยังเก็บและเปิดตรวจใน Gmail</p><label class="check-row"><input type="checkbox" name="approved" <?= $receipt['approved']?'checked':'' ?>> อนุมัติให้ใช้ข้อความนี้ในโหมดร่างหรือส่งอัตโนมัติ</label><label class="check-row"><input type="checkbox" name="reviewed"> ฉันตรวจข้อความรับเรื่องฉบับนี้แล้ว</label><button class="primary">บันทึกข้อความรับเรื่อง</button></form></section>
<div data-setting id="desk-log" class="settings-legacy <?= $settingsSection==='tools'?' setting-active':'' ?>"><details class="panel"><summary>พื้นที่เก็บข้อมูล</summary><?php $s=null;try{$s=storageSnapshot();}catch(Throwable){} ?><section class="panel"><h2>พื้นที่ของแอปอีเมล</h2><?php if($s): ?><dl class="status-list"><dt>PDF ประกาศ</dt><dd><?= number_format($s['documents']/1048576,1) ?> / 200 MB</dd><dt>ฐานข้อมูลแอป (โดยประมาณ)</dt><dd><?= number_format($s['database']/1048576,1) ?> / 256 MB</dd><dt>พื้นที่ว่างดิสก์ที่เก็บแอป</dt><dd><?= $s['free']===null?'อ่านไม่ได้':number_format($s['free']/1073741824,2).' GB' ?></dd><dt>ล้างเนื้อหาล่าสุด</dt><dd><?= e(thaiTime(setting('maintenance_last'))) ?></dd></dl><?php foreach(storagePressure($s) as $problem): ?><p class="alert warning"><?= e($problem) ?></p><?php endforeach ?><?php else: ?><p class="alert warning">อ่านพื้นที่ไม่ได้ กรุณาตรวจสิทธิ์อ่านสถานะฐานข้อมูลและดิสก์</p><?php endif ?><p class="helper">ล้างสำเนาเนื้อหาอีเมลครบ 30 วัน ครั้งละไม่เกิน 500 รายการ ไม่ลบต้นฉบับ Gmail / PDF ประกาศ เก็บรหัสกันซ้ำต่อ ฐานข้อมูลอาจใช้พื้นที่เดิมไว้ใช้ซ้ำ ตัวเลขนี้ไม่รวม Log, Backup, เว็บไซต์อื่น หรือพื้นที่ Gmail เมื่อชนเพดานจะพักการนำเข้า ไม่ลบข้อมูลเองเพื่อเปิดพื้นที่</p></section></details><details class="panel"><summary>บันทึกการส่งล่าสุด</summary><?php if(!$attempts): ?><p class="muted">ยังไม่มีการส่งผ่านระบบ</p><?php endif ?><?php foreach($attempts as $a): ?><div class="activity-row"><span><?= e(referenceCode((int)$a['message_id'])) ?></span><span><?= e(['sent'=>'ส่งสำเร็จ','sending'=>'รอตรวจผล','uncertain'=>'ผลไม่แน่นอน','cancelled'=>'ยกเลิกก่อนส่ง'][$a['outcome']]??$a['outcome']) ?></span><small><?= e(thaiTime((int)$a['created_epoch'])) ?></small></div><?php endforeach ?><p class="helper">รายการที่ผลไม่แน่นอนต้องตรวจใน Sent ของ Gmail ระบบไม่ลองส่งซ้ำเอง การหยุดอัตโนมัติหยุดงานถัดไป แต่เรียกคืนคำขอที่ Gmail รับไปแล้วไม่ได้</p></details></div>
<div class="desk-settings-anchor<?= $settingsSection==='line'?' setting-active':'' ?>" id="desk-line" data-setting><p class="helper">ปิดเฉพาะ LINE: เอาติ๊กเปิดแจ้งเตือนออก แล้วกด “บันทึกการแจ้งเตือน” การตรวจอีเมลและวิธีตอบจะใช้ค่าที่ตั้งไว้เหมือนเดิม</p><?php require __DIR__.'/operations-view.php'; ?></div>
<details class="panel settings-extra<?= $settingsSection==='tools'?' setting-active':'' ?>" id="desk-tools" data-setting open><summary>เครื่องมือและบัญชี</summary><p><a href="?view=answers">ดูคำตอบจากเวอร์ชันเดิม</a></p>
<p class="helper">ปกติระบบตรวจอีเมลตามรอบ ไม่ต้องกดเอง การตรวจตอนเปิดตอบอัตโนมัติอาจส่งคำตอบจริง</p>
<?php actionButton('sync',$mode==='send'?'ตรวจอีเมลและอนุญาตให้ระบบตอบ':'ตรวจอีเมลตอนนี้','button'); actionButton('logout','ออกจากระบบ','button'); ?>
</details>
<?php $gemini=geminiSettings();$geminiReady=geminiActive($gemini,$mailbox); ?>
<section class="panel desk-settings-anchor<?= $settingsSection==='gemini'?' setting-active':'' ?>" id="desk-gemini" data-setting>
<h2>Gemini ช่วยร่างอีเมล</h2>
<p class="muted"><?= $geminiReady?'เปิดใช้งานสำหรับ Gmail บัญชีนี้':'ยังไม่เปิดใช้งานสำหรับ Gmail บัญชีนี้' ?> · <?= e(setting('gemini_health','ยังไม่เคยสร้างร่าง')) ?></p>
<form method="post"><?= formToken() ?><input type="hidden" name="action" value="gemini_settings">
<label>Gemini API key<input type="password" name="gemini_key" maxlength="200" autocomplete="new-password" placeholder="<?= $gemini['key']!==''?'เก็บคีย์แล้ว เว้นว่างเพื่อใช้คีย์เดิม':'วาง API key ของคุณที่นี่' ?>"></label>
<label class="check-row"><input type="checkbox" name="gemini_enabled" <?= $geminiReady?'checked':'' ?>> เปิด Gemini สำหรับอีเมลใหม่</label>
<label class="check-row"><input type="checkbox" name="gemini_consent"> ฉันอนุญาตให้ส่งข้อความคำถามทั่วไปและคำตอบอ้างอิงของหมวดที่เลือกไปให้ Google Gemini</label>
<p class="helper">ไม่ส่งไฟล์แนบ ที่อยู่ผู้ส่ง หรือข้อมูลจากส่วนหัว ระบบช่วยคัดข้อมูลที่อาจเป็นเรื่องส่วนตัว แต่ตรวจจับได้ไม่ครบ ห้ามเปิดกับกล่องที่มีเนื้อหาลับหรือข้อมูลส่วนบุคคลโดยไม่มีนโยบายองค์กรรองรับ</p>
<details class="advanced"><summary>ตั้งค่าโมเดล</summary><label>รหัสโมเดล<input name="gemini_model" required maxlength="88" value="<?= e($gemini['model']) ?>"></label></details>
<div class="actions"><button class="primary">บันทึก Gemini</button><?php if($gemini['key']!==''): ?><button name="gemini_remove" value="1">ปิดและลบคีย์</button><?php endif ?></div>
</form>
<?php if($gemini['key']!==''): ?><form method="post" action="?view=settings&amp;section=gemini#desk-gemini"><?= formToken() ?><input type="hidden" name="action" value="gemini_probe"><button class="button">ทดสอบด้วยข้อมูลสมมติ</button></form><?php endif ?>
</section>
</div>
</div>
<?php elseif($view==='admissions'): ?>
<?php require __DIR__.'/admissions-view.php'; ?>
<?php elseif($view==='answers'): ?>
<div class="info-bar">คำตอบเดิมยังถูกนำมาใช้หากอนุมัติอยู่ หากย้ายข้อมูลไปหน้ารับสมัครแล้ว ให้ยกเลิกอนุมัติหัวข้อเดิมที่ซ้ำ <a href="?view=admissions">ไปข้อมูลรับสมัคร →</a></div>
<?php $kb[]=['id'=>0,'title'=>'','keywords'=>'','answer'=>'','approved'=>0]; foreach($kb as $k): ?><details class="panel"><summary><?= e($k['title']?:'+ เพิ่มคำตอบแบบง่าย') ?> <span class="tag"><?= $k['approved']?'อนุมัติ':'ร่าง' ?></span></summary><form method="post"><?= formToken() ?><input type="hidden" name="action" value="knowledge"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><label>หัวข้อ<input name="title" required maxlength="150" value="<?= e($k['title']) ?>"></label><label>คำค้น (คั่นด้วยจุลภาค)<input name="keywords" required value="<?= e($k['keywords']) ?>"></label><label>คำตอบ<textarea name="answer" required><?= e($k['answer']) ?></textarea></label><label class="check-row"><input type="checkbox" name="approved" <?= $k['approved']?'checked':'' ?>> อนุมัติให้ใช้ตอบ</label><button class="primary">บันทึกคำตอบ</button></form></details><?php endforeach ?>
<?php elseif($view==='send_preview'): ?>
<?php $pending=$_SESSION['send_preview']??[]; $m=$pending?query('SELECT * FROM messages WHERE id=? AND mailbox=?',[$pending['id'],$mailbox])->fetch():false; ?>
<?php if(!$m || time()-($pending['at']??0)>600): ?><section class="panel empty-state">รายการตรวจส่งหมดอายุแล้ว <a href="?view=inbox">กลับไปเลือกอีเมล</a></section><?php else: $h=json_decode($m['headers_json'],true); ?>
<section class="panel send-review"><span class="tag warning-tag">ขั้นตอนนี้ส่งอีเมลจริง</span>+'subject'+]?:+'ไม่มีหัวข้อ'+) ?></h2>'subject']) ?></h2><dl class="status-list"><dt>ผู้ส่ง</dt><dd><?= e($mailbox) ?></dd><dt>ผู้รับคำตอบ</dt><dd><?= e($h['reply-to']??$h['from']??$m['sender']) ?></dd><dt>เลขรับเรื่อง</dt><dd><?= e(referenceCode((int)$m['id'])) ?></dd></dl><div class="reply-preview"><?= e($pending['text']) ?></div><form method="post"><?= formToken() ?><input type="hidden" name="action" value="send_confirm"><label class="check-row"><input type="checkbox" name="confirmed" required> ตรวจผู้รับและข้อความแล้ว ยืนยันให้ส่งอีเมลนี้จริง</label><div class="actions"><button class="primary">ยืนยันส่งคำตอบ</button><a class="button" href="?view=inbox&amp;filter=all&amp;mail=<?= (int)$m['id'] ?>#mail-reading">กลับไปแก้ไข</a></div></form></section><?php endif ?>
<?php else: ?>
<?php
$filter=is_string($_GET['filter']??'')?($_GET['filter']??'pending'):'pending';
$filters=['pending'=>'รอดูแล','all'=>'ทั้งหมด','drafts'=>'ร่างใน Gmail','sent'=>'ส่งแล้ว','uncertain'=>'ต้องตรวจผลใน Gmail']; if(!isset($filters[$filter]))$filter='pending';
$join=$autoInstalled?' LEFT JOIN mail_workflow w ON w.message_id=m.id ':'';
$select=$autoInstalled?"m.*,w.category,w.case_state,w.attachments_json":"m.*,'enquiry' AS category,'new' AS case_state,'[]' AS attachments_json";
$conditions=['m.mailbox=?'];
if($filter==='drafts')$conditions[]="m.status='drafted'";
elseif($filter==='sent')$conditions[]="m.status='sent'";
elseif($filter==='uncertain')$conditions[]="m.status IN ('uncertain','sending','creating')";
elseif($filter==='pending')$conditions[]=$autoInstalled?"COALESCE(w.case_state,'new')<>'done' AND (m.status IN ('ready','review','drafted') OR (w.category='documents' AND m.status='sent'))":"m.status IN ('ready','review','drafted')";
$where=implode(' AND ',$conditions); $total=(int)query('SELECT COUNT(*) FROM messages m'.$join.' WHERE '.$where,[$mailbox])->fetchColumn();
$page=max(1,min((int)($_GET['page']??1),max(1,(int)ceil($total/20))));
$inbox=query('SELECT '.$select.' FROM messages m'.$join.' WHERE '.$where.' ORDER BY m.id DESC LIMIT 20 OFFSET '.(($page-1)*20),[$mailbox])->fetchAll();
?>

<?php
$mayEnable=false;
if($mailbox && $autoInstalled && $mode!=='send') {
    try { $mayEnable=$approvedCount>0 || !empty(receiptTemplate()['approved']); } catch(Throwable) {}
}
?>
<?php if(!$mailbox): ?>
<div class="panel quick-setup"><div><span class="empty-icon"><?= deskIcon('mail') ?></span><h2>เชื่อม Gmail เพื่อเริ่มใช้งาน</h2><p>เลือกบัญชีที่รับอีเมลจากนักศึกษา ระบบจะแสดงงานที่ต้องดูแลที่นี่</p><a class="button primary" href="?view=settings&amp;section=gmail#desk-gmail">ไปเชื่อม Gmail</a></div></div>
<?php else: ?>
<div class="quick-auto <?= $mode==='send'?'is-live':'' ?>">
<div><div class="auto-title"><span class="auto-dot"></span> ตอบอัตโนมัติ: <?= $mode==='send'?'เปิด':'ปิด' ?></div>
<p class="auto-copy"><?= $mode==='send'?'ตอบเฉพาะอีเมลใหม่ที่ตรงกับคำตอบที่อนุมัติ':($mode==='draft'?'ระบบเตรียมร่างให้ แต่คุณต้องกดส่งเอง':(!$autoInstalled?'ยังเปิดไม่ได้ ระบบตั้งค่าไม่ครบ':($mayEnable?'ระบบจะไม่ส่งอีเมลแทนคุณ':'เพิ่มและอนุมัติคำตอบก่อนเปิดใช้งาน'))) ?></p></div>
<?php if($mode==='send'): actionButton('pause','ปิดตอบอัตโนมัติ','button');
elseif($mayEnable): ?>
<details class="auto-confirm"><summary class="button primary">เปิดตอบอัตโนมัติ</summary>
<form method="post" class="confirm-body"><?= formToken() ?><input type="hidden" name="action" value="automation"><input type="hidden" name="mode" value="send"><input type="hidden" name="from_inbox" value="1">
<p>ระบบส่งอีเมลจริงได้เฉพาะฉบับใหม่หลังเปิด ไม่ส่งย้อนหลัง</p>
<label class="check-row"><input type="checkbox" name="confirmed" required> ฉันตรวจคำตอบแล้วและอนุญาตให้ส่งอีเมลจริง</label>
<button class="primary">ยืนยันเปิดตอบอัตโนมัติ</button></form></details>
<?php elseif($mode!=='draft'): ?><a class="button" href="<?= $autoInstalled?'?view=admissions':'?view=settings&amp;section=sync#desk-sync' ?>"><?= $autoInstalled?'เพิ่มคำตอบ':'ดูการตั้งค่า' ?></a>
<?php else: ?><a class="button" href="?view=settings&amp;section=mode#desk-mode">เปลี่ยนวิธีตอบของระบบเดิม</a><?php endif ?>
</div>
<?php if($lastError): ?><div class="alert warning small-notice">ตรวจอีเมลไม่สำเร็จ <a href="?view=settings&amp;section=sync#desk-sync">ดูวิธีแก้</a></div><?php endif ?>
<?php if($stats['uncertain']+$stats['sending']+$stats['creating']>0 && $filter!=='uncertain'): ?><div class="alert warning small-notice">มีอีเมลที่ต้องตรวจผลใน Gmail <a href="?view=inbox&amp;filter=uncertain">ดูรายการ</a></div><?php endif ?>
<?php
$selectedId=filter_var($_GET['mail']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$m=null;
if($selectedId!==false) { foreach($inbox as $row) { if((int)$row['id']===$selectedId){$m=$row;break;} } }
$inboxLink='?view=inbox&filter='.$filter.($page>1?'&page='.$page:'');
$labels=['ready'=>'มีคำตอบให้ตรวจ','review'=>'รอคุณตรวจ','drafted'=>'ร่างอยู่ใน Gmail','sent'=>'ส่งแล้ว','uncertain'=>'ตรวจใน Gmail','sending'=>'ตรวจใน Gmail','creating'=>'ตรวจใน Gmail','skipped'=>'ระบบข้ามรายการนี้'];
?>
<div class="mail-workspace <?= $m?'is-reading':'' ?>">
<div class="mail-list-pane">
<nav class="list-tools" aria-label="รายการอีเมล">
<a href="?view=inbox" <?= $filter==='pending'?'aria-current="page"':'' ?>>รอดูแล<?= $pendingCount?' · '.$pendingCount:'' ?></a>
<a href="?view=inbox&amp;filter=all" <?= $filter==='all'?'aria-current="page"':'' ?>>ทั้งหมด</a>
<details class="more-mail<?= !in_array($filter,['pending','all'],true)?' has-active':'' ?>"><summary>เพิ่มเติม <span aria-hidden="true">▾</span></summary><div><?php foreach(['drafts','sent','uncertain'] as $key): ?><a href="?view=inbox&amp;filter=<?= $key ?>" <?= $filter===$key?'aria-current="page"':'' ?>><?= e($filters[$key]) ?></a><?php endforeach ?></div></details>
</nav>
<?php if(!in_array($filter,['pending','all'],true)): ?><p class="list-empty"><strong><?= e($filters[$filter]) ?></strong></p><?php endif ?>
<?php foreach($inbox as $row): $rowId=(int)$row['id']; ?>
<a class="mail-row" href="<?= e($inboxLink.'&mail='.$rowId.'#mail-reading') ?>" <?= $m&&(int)$m['id']===$rowId?'aria-current="true"':'' ?>>
  <strong><?= e($row['subject']?:'ไม่มีหัวข้อ') ?></strong><span class="row-from"><?= e($row['sender']) ?></span>
  <span class="row-state"><?= ($row['case_state']??'')==='done'?'ดำเนินการแล้ว':e($labels[$row['status']]??statusLabel($row['status'])) ?></span>
</a>
<?php endforeach ?>
<?php if(!$inbox): ?><p class="list-empty"><?= $filter==='pending'?'ไม่มีอีเมลที่ต้องดูแลตอนนี้':'ยังไม่มีอีเมลในรายการนี้' ?></p><?php endif ?>
<?php if($total>20): ?><nav class="list-pagination" aria-label="หน้าอีเมล"><span>หน้า <?= $page ?> จาก <?= (int)ceil($total/20) ?></span><?php if($page>1): ?><a href="?view=inbox&amp;filter=<?= e($filter) ?>&amp;page=<?= $page-1 ?>">ก่อนหน้า</a><?php endif ?><?php if($page*20<$total): ?><a href="?view=inbox&amp;filter=<?= e($filter) ?>&amp;page=<?= $page+1 ?>">ถัดไป</a><?php endif ?></nav><?php endif ?>
</div>
<div class="mail-reading" id="mail-reading" tabindex="-1">
<?php if(!$m): ?>
<div class="read-placeholder"><span class="empty-icon"><?= deskIcon($inbox?'mail':'check') ?></span><h2><?= $inbox?'เลือกอีเมลเพื่ออ่าน':($filter==='pending'?'ไม่มีงานค้าง':'ยังไม่มีอีเมลในรายการนี้') ?></h2><p><?= $inbox?'ข้อความและคำตอบจะแสดงตรงนี้':($filter==='pending'?'อีเมลที่ต้องดูแลจะมาแสดงที่นี่':'กลับไปดูรายการอีเมลอื่นได้') ?></p></div>
<?php else:
$isDocs=($m['category']??'')==='documents';
$files=json_decode($m['attachments_json']??'[]',true)?:[];
$reply=$m['reply'];
if($isDocs && in_array($m['status'],['review','ready'],true)) $reply=receiptAnswer((int)$m['id']);
if(isset($_SESSION['send_preview']) && (int)$_SESSION['send_preview']['id']===(int)$m['id'] && time()-$_SESSION['send_preview']['at']<600) $reply=$_SESSION['send_preview']['text'];
?>
<a class="mobile-return" href="<?= e($inboxLink) ?>">← กลับไปที่รายการอีเมล</a>
+'subject'+]?:+'ไม่มีหัวข้อ'+) ?></h2>'subject']?:'ไม่มีหัวข้อ') ?></h2><div class="read-from">จาก <?= e($m['sender']) ?></div>
<div class="message-section"><span class="eyebrow">ข้อความที่ได้รับ</span><p class="preview"><?= e($m['preview']) ?></p><?php if($files): ?><div class="attachment-box"><strong>ไฟล์แนบ <?= count($files) ?> รายการ</strong><?php foreach($files as $filename): ?><span><?= e($filename) ?></span><?php endforeach ?><small>เปิดและตรวจไฟล์แนบใน Gmail</small></div><?php endif ?></div>
<?php if(in_array($m['status'],['ready','review','skipped'],true)): ?>
<form method="post" class="reply-editor"><?= formToken() ?><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
<label><?= $isDocs?'ข้อความยืนยันว่าได้รับเอกสาร':'คำตอบที่จะส่ง' ?><textarea name="reply" required maxlength="15000" rows="5" placeholder="พิมพ์คำตอบที่นี่"><?= e($reply) ?></textarea></label>
<?php if($isDocs): ?><p class="helper">ข้อความนี้ไม่ใช่ผลการสมัคร</p><?php endif ?>
<div class="actions">
<?php if($m['status']!=='skipped'&&$autoInstalled): ?><button class="primary" name="action" value="preview_send">ตรวจคำตอบก่อนส่ง <?= deskIcon('arrow') ?></button><?php endif ?>
<button class="<?= $m['status']==='skipped'||!$autoInstalled?'primary':'' ?>" name="action" value="draft">เก็บเป็นร่างใน Gmail</button></div></form>
<?php elseif(in_array($m['status'],['uncertain','creating','sending'],true)): ?><p class="alert warning">ตรวจใน Gmail ก่อนส่งซ้ำ ระบบไม่ลองส่งซ้ำเอง</p>
<?php elseif($m['status']==='drafted'): ?><p class="alert">มีร่างแล้ว เปิด Gmail เพื่อตรวจและกดส่ง</p><div class="reply-preview"><?= e($reply) ?></div>
<?php elseif($m['status']==='sent'): ?><p class="tag green-tag">ส่งคำตอบแล้ว</p><div class="reply-preview"><?= e($reply) ?></div>
<?php else: ?><div class="reply-preview"><?= e($reply) ?></div><?php endif ?>
<div class="case-footer">
<?php if(in_array($m['status'],['drafted','uncertain','creating','sending'],true)||$files): ?><a class="button" href="https://mail.google.com/" target="_blank" rel="noopener noreferrer">เปิด Gmail</a><?php endif ?>
<details class="mail-meta"><summary>ตัวเลือกอีเมล</summary>
<p class="small muted"><?= e(referenceCode((int)$m['id'])) ?><?php if($m['reason']): ?> · <?= e($m['reason']) ?><?php endif ?></p>
<?php if(!in_array($m['status'],['drafted','uncertain','creating','sending'],true)&&!$files): ?><a href="https://mail.google.com/" target="_blank" rel="noopener noreferrer">เปิด Gmail</a><?php endif ?>
<?php if($autoInstalled && !empty($m['case_state'])): ?><form method="post" class="case-state-form"><?= formToken() ?><input type="hidden" name="action" value="case_state"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><label for="case-<?= (int)$m['id'] ?>" class="sr-only">สถานะงาน</label><select id="case-<?= (int)$m['id'] ?>" name="case_state"><?php foreach(['new'=>'ยังต้องดูแล','waiting'=>'รอผู้สมัครตอบ','done'=>'ดำเนินการแล้ว'] as $key=>$label): ?><option value="<?= e($key) ?>" <?= $m['case_state']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach ?></select><button>บันทึกสถานะ</button></form><?php endif ?>
</details></div>
<?php endif ?>
</div></div>
<?php endif ?>
<?php endif ?>
</main></div>
<?php endif ?><!--/email_off--><?php if($view==='settings' && $authenticated): ?><script>(() => {
  const layout = document.querySelector('.settings-layout');
  if (!layout) return;
  const menu = layout.querySelector('.settings-sidebar');
  const links = [...menu.querySelectorAll('a[data-desk-section]')];
  const panels = [...layout.querySelectorAll('[data-setting]')];
  const blank = layout.querySelector('.settings-intro-card');
  const optional = menu.querySelector('.settings-optional');
  const valid = new Set(links.map(link => link.dataset.deskSection));
  function show(section) {
    if (!valid.has(section)) section = '';
    for (const link of links) {
      if (link.dataset.deskSection === section) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
    }
    for (const panel of panels) {
      panel.classList.toggle('setting-active', !!section && (panel.id === 'desk-' + section || (section === 'tools' && panel.id === 'desk-log')));
    }
    blank.hidden = !!section;
    if (optional.querySelector('[aria-current="page"]')) optional.open = true;
  }
  menu.addEventListener('click', event => {
    const link = event.target.closest('a[data-desk-section]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    try {
      if (location.href !== link.href) history.pushState(null, '', link.href);
    } catch (_) {
      return;
    }
    event.preventDefault();
    show(link.dataset.deskSection);
  });
  window.addEventListener('popstate', () => {
    const url = new URL(location.href);
    show(url.searchParams.get('section') ?? layout.dataset.defaultSection);
  });
})();</script><?php endif ?></body></html>
