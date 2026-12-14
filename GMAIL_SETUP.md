# ทดลองด้วย Gmail ส่วนตัว

เครื่องนี้ตั้ง MAIL_PROVIDER=google ไว้แล้วใน .env แต่ยังต้องสร้าง OAuth client ของคุณเอง

1. เปิด https://console.cloud.google.com/ แล้วสร้างหรือเลือก project ชื่อ Admissions Desk Test
2. ไป APIs & Services → Library ค้น Gmail API แล้วกด Enable
3. เปิด Google Auth Platform → Branding ตั้งชื่อแอป Admissions Desk Test ระบุอีเมล support และ contact ของคุณ
4. ใน Audience เลือก External ใช้สถานะ Testing และเพิ่ม Gmail ที่จะเชื่อมใน Test users
5. ใน Data Access เพิ่มสอง scopes นี้:
   - https://www.googleapis.com/auth/gmail.readonly
   - https://www.googleapis.com/auth/gmail.compose
6. ใน Clients สร้าง OAuth client ชนิด Web application ตั้งชื่อ Local Admissions Desk และเพิ่ม Authorized redirect URI ให้ตรงนี้ทุกตัวอักษร:

   http://localhost:8765/callback

7. คัดลอก Client ID และ Client secret ใส่ไฟล์ .env ในเครื่อง:

   ```ini
   MAIL_PROVIDER=google
   CLIENT_ID=ค่าที่ได้จาก Google
   CLIENT_SECRET=ค่าที่ได้จาก Google
   TENANT_ID=
   ```

   ใช้ OAuth client ไม่ใช่ API key ไม่ต้องใส่รหัสผ่าน Gmail และไม่ต้องส่ง Client secret ในแชต

8. เปิด PowerShell ในโฟลเดอร์นี้แล้วรัน `python app.py` เปิด http://localhost:8765 เลือก เชื่อมต่ออีเมล → เชื่อมต่อบัญชีอีเมล แล้วเลือก Gmail ที่เพิ่มเป็น Test user และตรวจสิทธิ์ก่อนอนุญาต

## ทดสอบครบหนึ่งรอบ

1. ในฐานคำตอบ เพิ่มหัวข้อ “ทดสอบเอกสาร” คำค้น “ทดสอบเอกสาร” คำตอบ “ได้รับคำถามทดสอบแล้ว เจ้าหน้าที่จะตรวจสอบเอกสารตามประกาศรับสมัคร” ติ๊กอนุมัติ แล้วกดบันทึก ข้อความนี้ใช้ทดสอบเท่านั้น
2. ใช้อีกบัญชีส่งอีเมลเข้ามาหาบัญชีที่เชื่อม หัวข้อ “ทดสอบเอกสาร”
3. กดโหลดอีเมลล่าสุด เลือกฉบับนั้น กดเตรียมคำตอบ แล้วตรวจข้อความ
4. กดบันทึกเป็น Draft แล้วเปิด Gmail ของบัญชีที่เชื่อม ดูใน Drafts/ฉบับร่าง ตรวจผู้รับและหัวข้อ การกดบันทึกในระบบนี้ยังไม่ส่งอีเมล

## เมื่อเชื่อมไม่ได้

- redirect_uri_mismatch: ตรวจ Web application และ callback URL ต้องตรงกับด้านบน รวม port และ path
- access_denied หรือแอปอยู่ระหว่างทดสอบ: ตรวจว่าเพิ่มบัญชี Gmail ใน Audience → Test users แล้ว และเลือกบัญชีนั้นตอนเชื่อม
- Gmail API disabled: เปิด Gmail API ใน project เดียวกับ OAuth client
- invalid_client: ตรวจ Client ID และ Client secret แล้วปิดเปิด app.py ใหม่หลังแก้ .env
- แอปทดสอบอาจแสดงสถานะยังไม่ผ่าน verification ตรวจว่าชื่อและ project เป็นแอปที่คุณสร้างเองก่อนให้สิทธิ์
- สิทธิ์ gmail.compose ครอบคลุมการส่งด้วย แต่ต้นแบบเรียกเฉพาะสร้าง Draft
- ปิดโปรแกรมแล้ว token หาย ต้องเชื่อมใหม่ ส่วนแอป External ในสถานะ Testing มีข้อจำกัดอายุ refresh token ของ Google

เอกสารอ้างอิง:
- https://developers.google.com/workspace/guides/configure-oauth-consent
- https://developers.google.com/workspace/guides/create-credentials
- https://developers.google.com/identity/protocols/oauth2/web-server
