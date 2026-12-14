# ติดตั้ง PHP 8.4 บน aaPanel — allaround.online/email

**เริ่มจาก README_FIRST_TH.md สำหรับรุ่นหน้าใหม่และ 3 โหมด รวมการส่งจริง** คู่มือนี้ใช้เตรียม PHP/MySQL/OAuth เดิม สำหรับติดตั้งใหม่ให้นำเข้า schema.sql ตามด้วย migration-002-admissions.sql และ migration-003-automation.sql แล้วเปิดโหมดจากหน้าเว็บ ค่า auto_draft เดิมไม่ใช้ในรุ่นใหม่

รุ่นหน้าอัปโหลดข้อมูลรับสมัคร: ดู **UPDATE_UPLOAD_TH.md** สำหรับรายการไฟล์และการนำเข้า `migration-002-admissions.sql` เพิ่มเติม ติดตั้งใหม่ให้นำเข้าทั้ง schema.sql และ migration นี้ สำหรับเครื่องเดิมให้นำเข้าเฉพาะ migration และเก็บ config.php/.user.ini เดิม

นี่คือชุด PHP แยกจากต้นแบบ Python ใช้ Gmail OAuth, MySQL และ Cron โดยไม่ต้องเปิด CMD บนคอม มี login ผู้ดูแลหนึ่งบัญชี ตั้งค่าเริ่มต้นให้เจ้าหน้าที่กดสร้าง Draft เอง และมีตัวเลือกสร้าง Draft อัตโนมัติจากฐานที่อนุมัติ ยังไม่มีการส่งอีเมลอัตโนมัติ

## 1. ตรวจโฮสต์

- เว็บไซต์ allaround.online ใช้ PHP 8.4 และเปิด HTTPS พร้อมใบรับรองถูกต้อง
- เปิด extensions `curl`, `pdo_mysql`, `openssl`, `session` สำหรับ PHP ของเว็บและ CLI
- มี MySQL/MariaDB ใช้ InnoDB และสิทธิ์ SELECT, INSERT, UPDATE, DELETE; ตอนนำเข้า schema ต้องสร้างตารางได้
- aaPanel → Databases สร้างฐาน `admissions_email` และบัญชีผู้ใช้เฉพาะ เก็บชื่อจริง/รหัสผ่านไปกรอก config
- สำรองเว็บไซต์เดิม ถ้ามีโฟลเดอร์ /email อยู่แล้ว อย่าทับทันที

## 2. วางไฟล์

สมมติ Document root ของเว็บคือ `/www/wwwroot/allaround.online` ให้ตรวจใน Website → Site directory ก่อน หากต่างออกไปให้ใช้ path จริง

| ไฟล์ในชุดติดตั้ง | วางบนเซิร์ฟเวอร์ |
|---|---|
| public/index.php | /www/wwwroot/allaround.online/email/index.php |
| private/* | /www/server/email-private/ |

**ห้ามนำโฟลเดอร์ private, config.php, schema.sql หรือ ZIP ทั้งชุดไปแตกใต้เว็บไซต์** เพราะอาจเปิดเผย credentials โดยเฉพาะกรณี PHP handler ตั้งค่าผิด

ไฟล์เว็บ index.php กำหนด private path เป็น `/www/server/email-private/lib.php` หากเลือกตำแหน่งอื่นต้องแก้ require ในไฟล์นี้

ใช้ File manager กำหนดสิทธิ์: private directory 750 และไฟล์ config.php 640 โดยให้ PHP-FPM user ของเว็บอ่านได้ (aaPanel มักใช้ www แต่ต้องตรวจเครื่องจริง) ไม่ให้ PHP เขียน config และไม่ใช้ 777 ถ้าเปิด open_basedir ให้เพิ่ม private path ในรายการที่อนุญาตของเว็บไซต์นี้

ใน phpMyAdmin เลือกฐานที่สร้าง แล้ว Import `private/schema.sql`

## 3. ตั้งค่าระบบ

คัดลอก `config.example.php` เป็น `config.php` ใน private directory แล้วแก้:

- base_url: `https://allaround.online/email` ไม่มี slash ท้าย
- db_dsn, db_user, db_password ให้ตรงฐานจริง
- admin_password_hash: ค่า hash รหัสผ่านหน้าเว็บ (คนละอย่างกับรหัสผ่าน Gmail)
- encryption_key: ใส่ข้อความลับที่ตั้งเองได้ ไม่ต้องแปลง Base64 ระบบใช้ PBKDF2-SHA256 และ salt สุ่มเพื่อแปลงเป็นกุญแจเข้ารหัส token ควรใช้วลียาวที่คนอื่นเดายาก เก็บสำรองไว้ ถ้าเปลี่ยนภายหลังต้องเชื่อม Gmail ใหม่ กุญแจ Base64 เดิมยังใช้ได้
- google_client_id และ google_client_secret: ของ OAuth Web client ของคุณ
- auto_draft: เริ่มด้วย `false`

ตั้งข้อความลับของคุณเองใน config.php ได้เลย (อย่าใช้ข้อความตัวอย่างนี้จริง):

```php
'encryption_key' => 'ใส่ข้อความลับที่คุณตั้งเองตรงนี้',
```

คงค่านี้ไว้หลังเชื่อม Gmail แล้ว ไม่ต้องพิมพ์ทุกครั้ง หากข้อความมี single quote หรือ backslash ต้อง escape ตามรูปแบบสตริง PHP ส่วน admin_password_hash ยังต้องใช้ hash ตามขั้นตอนด้านล่าง

หากต้องการกุญแจสุ่มแทนข้อความที่ตั้งเอง ยังใช้ Terminal ของ aaPanel สร้างได้:

```sh
/www/server/php/84/bin/php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

สร้าง password hash โดยอ่านรหัสผ่านจาก input (ไม่ใส่รหัสผ่านเป็น command argument หรือส่งในแชต):

```sh
read -r -s -p 'Admin password: ' admissions_password
printf '\n'
printf '%s' "$admissions_password" | /www/server/php/84/bin/php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'
unset admissions_password
```

นำค่า hash ทั้งบรรทัดใส่ single quotes ของ admin_password_hash ใน config.php

## 4. เปลี่ยน Google OAuth callback

Google Cloud → Google Auth Platform → Clients → เลือก OAuth client ชนิด Web application เดิม → เพิ่ม Authorized redirect URI ให้ตรงทุกตัวอักษร:

```text
https://allaround.online/email/?action=callback
```

เก็บ callback localhost เดิมไว้ได้ ตั้ง Audience เป็น External / Testing และเพิ่ม Gmail ทดสอบใน Test users ใน Data Access ต้องมี `gmail.readonly` และ `gmail.compose` ตามคู่มือ Gmail เดิม

**โหมด Testing ของ Google ไม่ใช่การเชื่อมถาวร:** refresh token ของ External app ใน Testing ที่ขอสิทธิ์ Gmail โดยทั่วไปหมดอายุใน 7 วัน จึงต้องเชื่อมใหม่ สำหรับใช้งานต่อเนื่องจริงต้องวางแผนสถานะ Publishing/verification และนโยบายสิทธิ์กับ Google ไม่ใช่แค่ตั้ง Cron สำเร็จแล้วจบ

ระบบขอ offline access และ consent เพื่อรับ refresh token ซึ่งใช้ต่ออายุ access token บนเซิร์ฟเวอร์ การ revoke หรือข้อจำกัดบัญชียังทำให้หยุดได้

## 5. ตรวจและเปิดหน้าเว็บ

```sh
/www/server/php/84/bin/php -l /www/wwwroot/allaround.online/email/index.php
/www/server/php/84/bin/php /www/server/email-private/test.php
/www/server/php/84/bin/php /www/server/email-private/check.php
```

เปิด `https://allaround.online/email/` เข้าสู่ระบบด้วยรหัสผ่านผู้ดูแลที่ตั้งไว้ → เชื่อม Gmail → อนุญาตสิทธิ์ แล้วกลับมาหน้าเว็บ

หากเว็บเดิมมี rewrite เช่น WordPress หรือ framework ให้ตรวจว่า /email/index.php ประมวลผลด้วย PHP 8.4 และไม่ถูกส่งเข้า route ของเว็บเดิม รุ่นนี้ใช้ไฟล์ index.php กับ query string ไม่ต้องมี rewrite เพิ่ม

## 6. ทดสอบด้วยตนเองก่อนตั้ง Cron

1. เพิ่มฐานคำตอบหัวข้อ ทดสอบเอกสาร คำค้น ทดสอบเอกสาร คำตอบ “ได้รับคำถามทดสอบแล้ว” แล้วติ๊กอนุมัติ บันทึก
2. หลังเชื่อม Gmail ใช้อีกบัญชีส่งอีเมลหัวข้อ ทดสอบเอกสาร เข้ามา
3. กดตรวจอีเมลตอนนี้ → เลือกรายการ → ตรวจข้อความ → กดสร้าง Draft
4. เปิด Gmail ตรวจว่า Draft ตอบถูกผู้รับ อยู่ใน thread เดิม และเนื้อหาถูกต้อง
5. กดตรวจอีเมลซ้ำหรือรัน Cron ซ้ำ ต้องไม่สร้างร่างซ้ำสำหรับฉบับเดิม

ระบบตั้งใจเริ่มจากอีเมลเข้าใหม่หลังเชื่อมบัญชี ไม่ดึงจดหมายเก่าทั้งกล่อง รูปแบบนี้ช่วยไม่ให้สร้างคำตอบกับอีเมลเก่าโดยไม่ตั้งใจ

## 7. ตั้ง Cron ใน aaPanel

- Cron → Add task → Type: Shell Script
- ตั้งทุก 1 นาที
- คำสั่ง:

```sh
/www/server/php/84/bin/php /www/server/email-private/cron.php
```

ใช้ Execute เพื่อทดสอบครั้งแรก ดู log ต้องขึ้น `OK new=...` และเวลาตรวจล่าสุดในหน้าเว็บเปลี่ยน (แสดง UTC) การเปิดเว็บเป็นเพียงหน้าดูสถานะ ปิดเบราว์เซอร์ได้ Cron จะทำงานตามเวลาเซิร์ฟเวอร์

ถ้างานก่อนยังทำไม่เสร็จ รอบถัดไปจะขึ้น SKIP busy ด้วย database lock ไม่รันซ้อน หน้าเว็บที่กดตรวจหรือสร้าง Draft ก็ใช้ lock เดียวกัน

**สร้าง Draft อัตโนมัติ:** หลังทดสอบแล้ว เปลี่ยน `auto_draft` เป็น `true` ใน config.php ระบบสร้างครั้งละสูงสุด 5 ร่าง/รอบ เฉพาะคำตอบที่ตรงฐานอนุมัติหัวข้อเดียว รายการ ready ที่รออยู่จะถูกสร้างด้วย จึงควรตรวจรายการค้างก่อนเปิด ไม่มี endpoint ส่งอีเมลในชุดนี้

## การดูแลและข้อจำกัด

- Cron ไม่ใช่การรับทันที ความหน่วงอย่างน้อยตามรอบ รวมเวลางานและจำนวนอีเมลค้าง อ่านครั้งละไม่เกิน 30 ฉบับแล้วจำหน้าถัดไป มีช่วงเวลาสแกนคงที่และทับขอบเล็กน้อยเพื่อกันตกหล่น
- ดู last_success, last_error ในหน้าเว็บและ log ใน aaPanel ระบบนี้ยังไม่มีการแจ้งเตือนนอกระบบอัตโนมัติ ควรตั้งการเฝ้าดูภายหลังถ้าต้องการใช้งานจริง
- ใช้ Gmail inbox เท่านั้น อีเมลที่ถูกย้ายออกจาก inbox ก่อน Cron ตรวจอาจไม่ถูกอ่าน ไม่ประมวลผลไฟล์แนบ ใช้ subject และ preview จับคู่คำค้น ไม่ใช้ AI ภายนอก
- Token เข้ารหัส AES-256-GCM แต่ preview/คำตอบในฐานไม่ได้เข้ารหัสแยก จำกัดผู้เข้าถึง DB และ backup ให้เหมาะสม
- ล้าง sender/subject/preview/headers/reply หลัง 30 วันเมื่อ Cron ทำงาน เก็บ mailbox, Gmail ID และสถานะต่อเพื่อกันซ้ำ Backup เก่าต้องมีนโยบายลบแยก
- อีเมลอัตโนมัติหรือเกี่ยวกับสถานะ/การเงินจะพักให้ตรวจ กฎเป็น heuristic ไม่รับประกันจับได้ทั้งหมด เจ้าหน้าที่ยังเขียน Draft เองได้
- ถ้า Gmail สร้างร่างสำเร็จแต่เครือข่ายขาดก่อนตอบกลับ ระบบจะค้าง creating/uncertain และไม่ retry การเขียนเอง ให้ตรวจ Draft ใน Gmail แล้วให้ผู้ดูแลแก้สถานะตามผลจริง
- หาก Google ปฏิเสธ page token ระหว่างสแกน ให้ผู้ดูแลสำรอง DB และล้าง settings.page_token เป็นสตริงว่างเพื่อเริ่มหน้าปัจจุบันใหม่ Gmail ID ที่เก็บไว้จะกันซ้ำ
- ระบบสำหรับผู้ดูแลหนึ่งกลุ่ม ใช้รหัสผ่านร่วม ยังไม่มีบัญชีรายคน/SSO หรือประวัติผู้แก้ไขครบทุกเหตุการณ์
- การตัดการเชื่อมต่อในหน้าเว็บล้าง token บนเซิร์ฟเวอร์ แต่ไม่ถอนสิทธิ์ Google และไม่ลบร่างหรือประวัติที่สร้างแล้ว
- การทำงาน 24 ชั่วโมงขึ้นกับ uptime ของเซิร์ฟเวอร์, Cron, quota และสิทธิ์ OAuth รวมถึงการเฝ้าดูเมื่อผิดพลาด

เอกสาร Google:
- https://developers.google.com/identity/protocols/oauth2/web-server
- https://developers.google.com/identity/protocols/oauth2#expiration
- https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.drafts/create
- https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.messages.list
