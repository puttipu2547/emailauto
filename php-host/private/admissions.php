<?php
declare(strict_types=1);

function admissionCategories(): array {
    $categories = ['general'=>'ข้อมูลทั่วไป','programmes'=>'หลักสูตร','eligibility'=>'คุณสมบัติ',
            'fees'=>'ค่าใช้จ่ายและทุน','schedule'=>'ขั้นตอนและกำหนดการ','documents'=>'เอกสารสมัคร','faq'=>'คำถามและการส่งต่อ'];
    if (function_exists('replyCategorySettings')) foreach (replyCategorySettings() as $id=>$rule) {
        if (!empty($rule['deleted']) && $id!=='general') {unset($categories[$id]);continue;}
        if (preg_match('/^[a-z0-9_]{1,32}$/D',$id) && is_string($rule['name']??null) && $rule['name']!=='') $categories[$id]=$rule['name'];
    }
    return $categories;
}
function admissionToday(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d');
}
function admissionsInstalled(): bool {
    try { query('SELECT id FROM admission_sources LIMIT 1'); return true; }
    catch (PDOException $e) {
        if ($e->getCode() === '42S02') return false;
        throw $e;
    }
}
function activeKnowledge(): array {
    $kb = query('SELECT * FROM knowledge WHERE approved=1')->fetchAll();
    if (!admissionsInstalled()) return $kb;
    $today = admissionToday();
    foreach (query("SELECT * FROM admission_sources WHERE status='approved' AND (valid_from IS NULL OR valid_from<=?) AND (valid_until IS NULL OR valid_until>=?)", [$today,$today])->fetchAll() as $s) {
        $context = array_filter([$s['programme'] !== '' ? 'หลักสูตร: '.$s['programme'] : '',
            $s['academic_year'] !== '' ? 'ปีการศึกษา: '.$s['academic_year'] : '',
            $s['intake'] !== '' ? 'รอบ: '.$s['intake'] : '']);
        $kb[] = ['title'=>$s['title'].' (ฉบับ '.$s['revision'].')', 'keywords'=>$s['keywords'],
            'answer'=>($context ? implode(' · ',$context)."\n\n" : '').$s['answer'].($s['source_url'] !== '' ? "\nอ้างอิง: ".$s['source_url'] : ''),
            'approved'=>1, 'source_programme'=>$s['programme'],'source_category'=>$s['category'],'gemini_answer'=>$s['answer']];
    }
    return $kb;
}
function refreshPendingSuggestions(): void {
    $kb = activeKnowledge();
    foreach (query("SELECT * FROM messages WHERE mailbox=? AND status IN ('review','ready') AND reason NOT LIKE 'Gemini: %'", [setting('mailbox')])->fetchAll() as $m) {
        [$r,$why,$status] = suggestion($m['subject'].' '.$m['preview'], json_decode($m['headers_json'],true), $kb, $m['mailbox']);
        query('UPDATE messages SET reply=?,reason=?,status=? WHERE id=?', [$r,$why,$status,$m['id']]);
    }
}
function sourceFields(array $input): array {
    $limits = ['title'=>200,'programme'=>200,'academic_year'=>20,'intake'=>100,'source_url'=>1500,'extracted_text'=>150000,'answer'=>12000,'keywords'=>2000];
    $out = [];
    foreach ($limits as $key=>$limit) {
        if (!is_string($input[$key] ?? '')) throw new RuntimeException('ข้อมูลแบบฟอร์มไม่ถูกต้อง');
        $out[$key] = trim($input[$key] ?? '');
        if (!preg_match('//u',$out[$key]) || preg_match_all('/./us',$out[$key]) > $limit) throw new RuntimeException('ข้อมูลยาวเกินกำหนด: '.$key);
    }
    $out['category'] = $input['category'] ?? '';
    if (!is_string($out['category']) || !isset(admissionCategories()[$out['category']]) || $out['title'] === '') throw new RuntimeException('กรุณากรอกหัวข้อและเลือกหมวด');
    if ($out['source_url'] !== '' && (!filter_var($out['source_url'],FILTER_VALIDATE_URL) || !str_starts_with($out['source_url'],'https://'))) throw new RuntimeException('ลิงก์อ้างอิงต้องเป็น https:// ที่ถูกต้อง');
    foreach (['valid_from','valid_until'] as $name) {
        $value = $input[$name] ?? '';
        if (!is_string($value)) throw new RuntimeException('วันที่ไม่ถูกต้อง');
        $date = $value !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d',$value) : false;
        if ($value !== '' && (!$date || $date->format('Y-m-d') !== $value)) throw new RuntimeException('วันที่ไม่ถูกต้อง');
        $out[$name] = $value === '' ? null : $value;
    }
    if ($out['valid_from'] && $out['valid_until'] && $out['valid_from'] > $out['valid_until']) throw new RuntimeException('วันเริ่มต้องไม่เกินวันสิ้นสุด');
    $out['status'] = $input['status'] ?? 'draft';
    if (!in_array($out['status'],['draft','approved','retired'],true)) throw new RuntimeException('สถานะไม่ถูกต้อง');
    if ($out['status'] === 'approved') {
        if ($out['answer'] === '' || $out['keywords'] === '') throw new RuntimeException('ก่อนอนุมัติ ต้องตรวจและกรอกคำตอบกับคำค้นให้ครบ');
        if (!isset($input['reviewed'])) throw new RuntimeException('กรุณายืนยันว่าตรวจข้อความและแหล่งข้อมูลของฉบับนี้แล้ว');
        if ($out['valid_until'] && $out['valid_until'] < admissionToday()) throw new RuntimeException('ข้อมูลหมดอายุแล้ว กรุณาตรวจวันสิ้นสุด');
    }
    return $out;
}
function extractPdf(string $path): array {
    if (!is_file($path) || filesize($path) > 5*1024*1024 || filesize($path) < 5 || file_get_contents($path,false,null,0,5) !== '%PDF-') throw new RuntimeException('รองรับ PDF ไม่เกิน 5 MB เท่านั้น');
    if (!(new finfo(FILEINFO_MIME_TYPE))->file($path) || (new finfo(FILEINFO_MIME_TYPE))->file($path) !== 'application/pdf') throw new RuntimeException('ชนิดไฟล์ไม่ใช่ PDF');
    $autoload = __DIR__.'/vendor/autoload.php';
    if (!is_file($autoload)) return ['', 'ยังไม่มีไลบรารีอ่าน PDF: เก็บไฟล์แล้ว ให้กรอกข้อความจากประกาศเอง'];
    try {
        require_once $autoload;
        $parserConfig = new \Smalot\PdfParser\Config();
        $parserConfig->setRetainImageContent(false);
        $parserConfig->setDecodeMemoryLimit(10*1024*1024);
        $parserConfig->setMaxNestingDepth(100);
        $pdf = (new \Smalot\PdfParser\Parser([], $parserConfig))->parseFile($path);
        $pages = $pdf->getPages();
        if (count($pages) > 60) return ['', 'PDF เกิน 60 หน้า กรุณาแยกไฟล์หรือกรอกข้อความที่ต้องใช้เอง'];
        $text = '';
        foreach ($pages as $page) {
            $text .= $page->getText()."\n\n";
            if (strlen($text) > 450000) return ['', 'ข้อความยาวเกินกำหนด กรุณาแบ่งเอกสารหรือกรอกเฉพาะส่วนที่ใช้'];
        }
        $text = trim(str_replace("\0",'', $text));
        if ($text === '') return ['', 'ไม่พบข้อความ อาจเป็นไฟล์สแกน: กรุณากรอกข้อความเอง รุ่นนี้ไม่มี OCR'];
        if (!preg_match('//u',$text)) return ['', 'รูปแบบข้อความอ่านไม่ได้ กรุณาคัดลอกจากประกาศเอง'];
        if (preg_match_all('/./us',$text) > 150000) return ['', 'ข้อความเกิน 150,000 ตัวอักษร กรุณาแยกเอกสารหรือกรอกเฉพาะส่วนที่ใช้'];
        return [$text, 'อ่านข้อความจาก PDF แล้ว ต้องตรวจลำดับบรรทัด ตัวเลข และภาษาไทยก่อนใช้'];
    } catch (Throwable) {
        return ['', 'อ่าน PDF ไม่สำเร็จ อาจมีรหัสผ่านหรือรูปแบบไม่รองรับ: เก็บต้นฉบับไว้แล้ว ให้กรอกข้อความเอง'];
    }
}
function uploadSource(array $input, array $files): int {
    if(function_exists('requireStorage')) requireStorage(0,true);
    $input['status'] = ($input['save_mode'] ?? '') === 'ready' ? 'approved' : 'draft';
    $s = sourceFields($input); $file = $files['pdf'] ?? null;
    $stored = null; $original = null; $size = 0; $sha = null; $note = 'กรอกข้อความโดยเจ้าหน้าที่';
    $directory = __DIR__.'/uploads';
    $transaction = false;
    try {
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (!is_int($file['error']) || $file['error'] !== UPLOAD_ERR_OK || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('อัปโหลดไม่สำเร็จ ตรวจขนาดไฟล์และลองใหม่');
            [$text,$note] = extractPdf($file['tmp_name']);
            requireStorage((int)filesize($file['tmp_name']),true);
            $existing=query('SELECT id FROM admission_sources WHERE file_sha256=? LIMIT 1',[hash_file('sha256',$file['tmp_name'])])->fetchColumn();
            if($existing) throw new RuntimeException('PDF นี้มีในรายการ #'.$existing.' แล้ว ใช้ข้อความหรือลิงก์อ้างอิงแทนการอัปโหลดไฟล์ซ้ำ');
            if ($s['extracted_text'] === '') $s['extracted_text'] = $text;
            if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) throw new RuntimeException('สร้างที่เก็บเอกสารไม่ได้ กรุณาตรวจสิทธิ์โฟลเดอร์ uploads');
            $stored = bin2hex(random_bytes(24)).'.pdf';
            $original = preg_replace('/[\x00-\x1f\x7f]/','',basename(str_replace('\\','/',(string)$file['name'])));
            $original = substr($original,0,240);
            // Replace potentially truncated UTF-8 filenames with a neutral label.
            if (!preg_match('//u',$original)) $original = 'document.pdf';
            $size = filesize($file['tmp_name']); $sha = hash_file('sha256',$file['tmp_name']);
            if (!move_uploaded_file($file['tmp_name'],$directory.'/'.$stored)) throw new RuntimeException('บันทึกไฟล์ไม่ได้ ตรวจสิทธิ์ uploads');
            chmod($directory.'/'.$stored,0600);
        }
        if ($s['extracted_text'] === '' && $s['answer'] === '' && $stored === null) throw new RuntimeException('กรอกข้อความตอบอีเมล หรือใส่ข้อมูลอ้างอิงก่อนบันทึก');
        if ($s['status'] === 'approved') { db()->beginTransaction(); $transaction = true; }
        query('INSERT INTO admission_sources(title,category,programme,academic_year,intake,source_url,valid_from,valid_until,extracted_text,answer,keywords,status,approved_at,filename,original_name,file_bytes,file_sha256,extraction_note) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$s['title'],$s['category'],$s['programme'],$s['academic_year'],$s['intake'],$s['source_url'],$s['valid_from'],$s['valid_until'],$s['extracted_text'],$s['answer'],$s['keywords'],$s['status'],$s['status']==='approved'?gmdate('Y-m-d H:i:s'):null,$stored,$original,$size,$sha,$note]);
        $id = (int)db()->lastInsertId();
        if ($transaction) { refreshPendingSuggestions(); db()->commit(); $transaction = false; }
        return $id;
    } catch (Throwable $e) {
        if ($transaction && db()->inTransaction()) db()->rollBack();
        if ($stored !== null && is_file($directory.'/'.$stored)) unlink($directory.'/'.$stored);
        throw $e;
    }
}
function saveSource(array $input): void {
    $s = sourceFields($input); $id = (int)($input['id'] ?? 0); $revision = (int)($input['revision'] ?? 0);
    db()->beginTransaction();
    try {
        $result = query('UPDATE admission_sources SET title=?,category=?,programme=?,academic_year=?,intake=?,source_url=?,valid_from=?,valid_until=?,extracted_text=?,answer=?,keywords=?,status=?,approved_at=?,revision=revision+1 WHERE id=? AND revision=?',
            [$s['title'],$s['category'],$s['programme'],$s['academic_year'],$s['intake'],$s['source_url'],$s['valid_from'],$s['valid_until'],$s['extracted_text'],$s['answer'],$s['keywords'],$s['status'],$s['status']==='approved'?gmdate('Y-m-d H:i:s'):null,$id,$revision]);
        if ($result->rowCount() !== 1) throw new RuntimeException('ข้อมูลถูกแก้ไขจากอีกหน้าต่าง กรุณาโหลดรายการใหม่ก่อนบันทึก');
        refreshPendingSuggestions(); db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
}
function sourceDownload(int $id): never {
    $s = query('SELECT filename FROM admission_sources WHERE id=?',[$id])->fetch();
    if (!$s || !preg_match('/^[a-f0-9]{48}\.pdf$/',$s['filename'] ?? '')) { http_response_code(404); exit; }
    $path = __DIR__.'/uploads/'.$s['filename'];
    if (!is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="admissions-document-'.$id.'.pdf"');
    header('Content-Length: '.filesize($path));
    readfile($path); exit;
}
