# Admissions Desk — ต้นแบบระบบอีเมลฝ่ายรับสมัคร

**รุ่น PHP ล่าสุด:** หน้าจอใหม่และปุ่มเลือก ทำเอง / สร้างร่าง / ส่งจริง อยู่ใน `php-host/` ดู [README_FIRST_TH.md](php-host/README_FIRST_TH.md) สำหรับติดตั้งหรืออัปเดต โดยไม่ทับ config.php/.user.ini เดิม

**ชุด PHP 8.4 สำหรับ aaPanel:** อยู่ใน `php-host/` ดู [INSTALL_TH.md](php-host/INSTALL_TH.md) สำหรับ `https://allaround.online/email` พร้อม MySQL และ Cron ชุดนี้แยกจากโปรแกรม Python ด้านล่าง

**ทดลองกับ Gmail ส่วนตัว:** ทำตาม [GMAIL_SETUP.md](GMAIL_SETUP.md) ไฟล์ `.env` ในเครื่องตั้งผู้ให้บริการเป็น Google แล้ว ให้กรอก Client ID และ Client secret ของคุณก่อนเชื่อมต่อ หากมี `.env` อยู่แล้วไม่ต้องคัดลอกตัวอย่างทับ

## เปิดใช้งาน

ใช้ Python 3.10 ขึ้นไป ไม่ต้องติดตั้งแพ็กเกจเพิ่ม

```powershell
Copy-Item .env.example .env
python app.py
```

เปิด http://localhost:8765 แล้วเพิ่มฐานคำตอบ เชื่อมบัญชีองค์กร และกดโหลดอีเมล รุ่นนี้อ่านสูงสุด 20 ฉบับเมื่อกดปุ่ม เตรียมคำตอบจากคำค้นในฐานที่อนุมัติ แล้วให้เจ้าหน้าที่กดบันทึก Draft ตรวจและส่งผ่าน Outlook/Gmail ไม่มีการส่งอีเมลอัตโนมัติหรือใช้ AI ภายนอก ข้อมูลหลักสูตรและค่าใช้จ่ายเริ่มว่างทั้งหมด

## Microsoft 365: สิ่งที่ส่งให้ฝ่าย IT

1. ลงทะเบียนแอปใน Microsoft Entra ID สำหรับองค์กรเดียว (single tenant)
2. เพิ่มแพลตฟอร์ม Web และ Redirect URI `http://localhost:8765/callback`
3. เพิ่ม Microsoft Graph **Delegated** permission `Mail.ReadWrite` และอนุมัติตามนโยบายองค์กร ไม่ต้องใช้ Mail.Send
4. สร้าง Client secret แล้วกรอก `.env`: `MAIL_PROVIDER=microsoft`, `CLIENT_ID`, `CLIENT_SECRET`, `TENANT_ID` (tenant GUID หรือ verified domain)
5. เปิดโปรแกรมใหม่ กดเชื่อมต่อ แล้วเข้าสู่ระบบด้วยบัญชีรับสมัครจริง

ใช้ Graph `/me` จึงรองรับกล่องของบัญชีที่ลงชื่อเข้าใช้เท่านั้น Shared mailbox เช่น admissions ที่ไม่มีบัญชีเข้าสู่ระบบ ต้องพัฒนาการเลือก mailbox และสิทธิ์ Mail.ReadWrite.Shared เพิ่ม ยังไม่รองรับในต้นแบบ

เอกสาร: https://learn.microsoft.com/en-us/graph/api/message-createreply?view=graph-rest-1.0

## Google Workspace: สิ่งที่ส่งให้ฝ่าย IT

1. สร้าง Google Cloud project และเปิด Gmail API
2. ตั้ง OAuth consent screen เป็น Internal สำหรับองค์กร (ถ้าองค์กรรองรับ) และอนุญาตแอปตามนโยบาย Workspace
3. สร้าง OAuth client ชนิด Web application และ Redirect URI `http://localhost:8765/callback`
4. เพิ่ม scopes `https://www.googleapis.com/auth/gmail.readonly` และ `https://www.googleapis.com/auth/gmail.compose`
5. กรอก `.env`: `MAIL_PROVIDER=google`, `CLIENT_ID`, `CLIENT_SECRET` แล้วเปิดโปรแกรมใหม่

สิทธิ์ gmail.compose ครอบคลุมการส่งได้ด้วย แม้โค้ดรุ่นนี้เรียกเฉพาะการสร้าง Draft การอนุมัติ/verification ขึ้นอยู่กับชนิดแอปและนโยบายองค์กร Google Groups หรือ Collaborative Inbox ไม่ใช่กล่อง Gmail ที่ต้นแบบรองรับ

เอกสาร: https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.drafts/create

## ขอบเขตและการจัดเก็บ

- เว็บผูกกับ loopback เท่านั้น สำหรับเจ้าหน้าที่คนเดียวบนเครื่องนี้ มี OAuth state, PKCE และตรวจ Origin/CSRF สำหรับคำสั่งเขียน
- Token และอีเมลที่โหลดอยู่ในหน่วยความจำ ปิดโปรแกรมแล้วหาย ไม่เก็บรหัสผ่านอีเมล
- `.env` เก็บ secret ในเครื่อง ห้ามแชร์หรือ commit ใช้สิทธิ์ไฟล์ของ Windows จำกัดผู้เข้าถึง
- ฐานคำตอบอยู่ที่ `data/knowledge.json` ไม่ควรใส่ข้อมูลส่วนตัวผู้สมัคร
- ไม่อ่านไฟล์แนบ การจับคู่ใช้หัวข้อและข้อความ preview จึงต้องตรวจบริบทเองก่อนสร้างร่าง
- หัวข้อสถานะผู้สมัคร/การเงิน และอีเมลอัตโนมัติที่ตรวจพบจะไม่สร้างคำแนะนำ แต่เจ้าหน้าที่ยังเขียนร่างเองได้
- ป้องกันสร้าง Draft ซ้ำเฉพาะเซสชันนี้ หาก API ขัดข้องระหว่างเขียน ให้ตรวจ Draft ในผู้ให้บริการก่อน ปิดเปิดใหม่แล้วอาจสร้างซ้ำได้
- ตัดการเชื่อมต่อเป็นการล้าง Token ในเครื่อง หากต้องถอนสิทธิ์ ให้ทำผ่านหน้าแอปที่เชื่อมต่อของผู้ให้บริการด้วย

## แบบระบบสำหรับใช้งานจริงต่อไป

`Mailbox → OAuth connector → Queue → แยกประเภท → ฐานคำตอบที่อนุมัติ → ตรวจเงื่อนไข → Draft/เจ้าหน้าที่ → Audit log`

ก่อนเปิดตอบอัตโนมัติจริง ต้องเพิ่มฐานข้อมูลพร้อม unique key (provider + mailbox + message ID), worker พร้อม retry/backoff และจัดการผลเขียนที่ไม่แน่นอน, webhook หรือ delta sync, บันทึก audit/เวอร์ชันคำตอบ, SSO และสิทธิ์เจ้าหน้าที่, secret vault และเข้ารหัส token, ระยะเก็บและลบข้อมูล, เงื่อนไขหยุดตอบวน/ตอบตัวเอง และการอนุมัติเปิดส่งโดยผู้ดูแล ระบบสำหรับหลายคนต้องมี backend ที่ยืนยันตัวตนและ HTTPS ไม่ควรนำ local server นี้ออกอินเทอร์เน็ตโดยตรง

เมื่อต้องการ AI ให้จำกัดแหล่งอ้างอิงไว้ที่ข้อมูลรับสมัครที่อนุมัติ ตรวจข้อมูลส่วนบุคคลและข้อความสั่งงานที่แฝงในอีเมล และส่งเรื่องให้เจ้าหน้าที่เมื่อไม่พบคำตอบที่ชัดเจน

## ตรวจสอบโค้ด

```powershell
python -m unittest -v
```

การทดสอบไม่เชื่อมอีเมลจริง ต้องตรวจ OAuth, สิทธิ์ และการสร้าง Draft ด้วยบัญชีทดสอบขององค์กรก่อนใช้กับผู้สมัคร
# emailauto
