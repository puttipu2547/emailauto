"""Local admissions mail workbench. Python standard library only."""
import base64
import hashlib
import json
import os
import secrets
import time
import urllib.parse as url
import urllib.request as req
from email.message import EmailMessage
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

ROOT = Path(__file__).parent
if (ROOT / '.env').exists():
    for line in (ROOT / '.env').read_text(encoding='utf-8-sig').splitlines():
        if '=' in line and not line.strip().startswith('#'):
            k, v = line.split('=', 1)
            os.environ.setdefault(k.strip(), v.strip())
PROVIDER = os.getenv('MAIL_PROVIDER', 'microsoft')
REDIRECT = 'http://localhost:8765/callback'
ORIGIN = 'http://localhost:8765'
TOKEN = {}
PENDING = {}
MESSAGES = {}
CREATED = set()
CSRF = secrets.token_urlsafe(32)
DATA = ROOT / 'data'
KB_PATH = DATA / 'knowledge.json'


def knowledge():
    return json.loads(KB_PATH.read_text(encoding='utf-8')) if KB_PATH.exists() else []


def endpoints():
    if PROVIDER == 'google':
        return ('https://accounts.google.com/o/oauth2/v2/auth', 'https://oauth2.googleapis.com/token',
                'https://www.googleapis.com/auth/gmail.readonly https://www.googleapis.com/auth/gmail.compose')
    tenant = os.getenv('TENANT_ID', '')
    if not tenant or any(c not in 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789.-' for c in tenant):
        raise ValueError('กรุณากำหนด TENANT_ID ขององค์กรใน .env')
    base = f'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/'
    return base + 'authorize', base + 'token', 'offline_access https://graph.microsoft.com/Mail.ReadWrite'


def remote(address, body=None, method=None, form=False, auth=True):
    headers = {}
    if auth:
        if not TOKEN:
            raise ValueError('กรุณาเชื่อมบัญชีอีเมลก่อน')
        if TOKEN.get('expires_at', 0) < time.time() + 60:
            refresh = TOKEN.get('refresh_token')
            if not refresh:
                raise ValueError('เซสชันหมดอายุ กรุณาเชื่อมบัญชีใหม่')
            update_token(remote(endpoints()[1], {'client_id': os.getenv('CLIENT_ID', ''),
                'client_secret': os.getenv('CLIENT_SECRET', ''), 'grant_type': 'refresh_token',
                'refresh_token': refresh}, form=True, auth=False))
        headers['Authorization'] = 'Bearer ' + TOKEN['access_token']
    payload = None
    if body is not None:
        headers['Content-Type'] = 'application/x-www-form-urlencoded' if form else 'application/json'
        payload = (url.urlencode(body) if form else json.dumps(body)).encode()
    with req.urlopen(req.Request(address, data=payload, headers=headers, method=method), timeout=25) as result:
        return json.load(result)


def update_token(value):
    TOKEN.update(value)
    TOKEN['expires_at'] = time.time() + int(value.get('expires_in', 3600))


def inbox():
    if PROVIDER == 'google':
        base = 'https://gmail.googleapis.com/gmail/v1/users/me/messages'
        listing = remote(base + '?maxResults=20&q=in:inbox')
        rows = []
        for item in listing.get('messages', []):
            msg = remote(base + '/' + item['id'] + '?format=metadata&metadataHeaders=From&metadataHeaders=Subject&metadataHeaders=Message-ID&metadataHeaders=Auto-Submitted&metadataHeaders=Precedence&metadataHeaders=Reply-To')
            h = {x['name'].lower(): x['value'] for x in msg['payload']['headers']}
            rows.append({'id': msg['id'], 'thread': msg['threadId'], 'from': h.get('from', ''),
                         'subject': h.get('subject', ''), 'preview': msg.get('snippet', ''), 'headers': h})
    else:
        result = remote('https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages?$top=20&$select=id,subject,from,bodyPreview,internetMessageHeaders&$orderby=receivedDateTime%20desc')
        rows = [{'id': m['id'], 'subject': m.get('subject', ''),
                 'from': m.get('from', {}).get('emailAddress', {}).get('address', ''),
                 'preview': m.get('bodyPreview', ''),
                 'headers': {h['name'].lower(): h['value'] for h in m.get('internetMessageHeaders', [])}}
                for m in result.get('value', [])]
    MESSAGES.clear()
    MESSAGES.update({m['id']: m for m in rows})
    return rows


def suggest(message):
    h = message.get('headers', {})
    if h.get('auto-submitted', 'no').lower() != 'no' or h.get('precedence', '').lower() in ('bulk', 'list', 'junk'):
        return {'text': '', 'reason': 'อีเมลอัตโนมัติหรือจดหมายกลุ่ม: ส่งให้เจ้าหน้าที่ตรวจ', 'matched': False}
    text = (message['subject'] + ' ' + message['preview']).lower()
    if any(word in text for word in ['สถานะ', 'เลขบัตร', 'ผลการสมัคร', 'ชำระเงิน', 'status', 'payment']):
        return {'text': '', 'reason': 'เกี่ยวกับข้อมูลผู้สมัครหรือการเงิน: ส่งให้เจ้าหน้าที่ตรวจ', 'matched': False}
    hits = [k for k in knowledge() if k.get('approved') and any(w.strip().lower() in text for w in k['keywords'].split(',') if w.strip())]
    if len(hits) != 1:
        return {'text': '', 'reason': 'ไม่พบคำตอบที่อนุมัติ หรือพบหลายหัวข้อ: เจ้าหน้าที่ต้องตรวจ', 'matched': False}
    return {'text': 'เรียน ผู้ติดต่อ\n\nขอบคุณที่สนใจสมัครเข้าศึกษา\n\n' + hits[0]['answer'] + '\n\nขอแสดงความนับถือ\nฝ่ายรับสมัครนักศึกษา',
            'reason': 'ใช้คำตอบที่อนุมัติ: ' + hits[0]['title'], 'matched': True}


def draft(message, text):
    key = PROVIDER + ':' + message['id']
    if key in CREATED:
        raise ValueError('สร้างร่างสำหรับอีเมลนี้แล้วในเซสชันนี้')
    # Reserve before a network write: ambiguous failures require inspection, not retries.
    CREATED.add(key)
    if PROVIDER == 'google':
        h = message['headers']
        mail = EmailMessage()
        mail['To'] = h.get('reply-to') or message['from']
        mail['Subject'] = message['subject'] if message['subject'].lower().startswith('re:') else 'Re: ' + message['subject']
        if h.get('message-id'):
            mail['In-Reply-To'] = h['message-id']
            mail['References'] = h['message-id']
        mail.set_content(text)
        raw = base64.urlsafe_b64encode(mail.as_bytes()).decode()
        remote('https://gmail.googleapis.com/gmail/v1/users/me/drafts', {'message': {'raw': raw, 'threadId': message['thread']}})
    else:
        mid = url.quote(message['id'], safe='')
        remote('https://graph.microsoft.com/v1.0/me/messages/' + mid + '/createReply', {'comment': text})


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass  # OAuth codes and mail contents must not enter access logs.

    def respond(self, obj, status=200, html=False):
        body = obj.encode('utf-8') if html else json.dumps(obj, ensure_ascii=False).encode('utf-8')
        self.send_response(status)
        self.send_header('Content-Type', 'text/html; charset=utf-8' if html else 'application/json; charset=utf-8')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('X-Content-Type-Options', 'nosniff')
        self.send_header('X-Frame-Options', 'DENY')
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.headers.get('Host') not in ('localhost:8765', '127.0.0.1:8765'):
            return self.respond({'error': 'Invalid host'}, 403)
        path = url.urlsplit(self.path)
        try:
            if path.path == '/':
                return self.respond((ROOT / 'index.html').read_text(encoding='utf-8').replace('__CSRF__', CSRF), html=True)
            if path.path == '/api/state':
                return self.respond({'provider': PROVIDER, 'connected': bool(TOKEN), 'knowledge': knowledge()})
            if path.path == '/callback':
                q = url.parse_qs(path.query)
                state = q.get('state', [''])[0]
                pending = PENDING.pop(state, None)
                if not pending or time.time() - pending['at'] > 600:
                    raise ValueError('OAuth state ไม่ถูกต้องหรือหมดอายุ')
                if q.get('error'):
                    raise ValueError('การเชื่อมต่อถูกปฏิเสธหรือยกเลิก ตรวจสิทธิ์แอปและรายชื่อ Test users สำหรับ Gmail ทดสอบ')
                values = {'client_id': os.getenv('CLIENT_ID', ''), 'client_secret': os.getenv('CLIENT_SECRET', ''),
                          'code': q['code'][0], 'redirect_uri': REDIRECT, 'grant_type': 'authorization_code', 'code_verifier': pending['verifier']}
                update_token(remote(endpoints()[1], values, form=True, auth=False))
                self.send_response(303)
                self.send_header('Location', '/')
                self.end_headers()
                return
            self.respond({'error': 'Not found'}, 404)
        except Exception as e:
            self.respond({'error': str(e)}, 400)

    def do_POST(self):
        if self.headers.get('Host') not in ('localhost:8765', '127.0.0.1:8765') or self.headers.get('Origin') != ORIGIN or self.headers.get('X-CSRF-Token') != CSRF:
            return self.respond({'error': 'Invalid request origin'}, 403)
        try:
            length = int(self.headers.get('Content-Length', '0'))
            if length > 100000:
                raise ValueError('ข้อมูลใหญ่เกินไป')
            data = json.loads(self.rfile.read(length) or '{}')
            if self.path == '/api/connect':
                if not os.getenv('CLIENT_ID'):
                    raise ValueError('กรุณากรอก CLIENT_ID ใน .env แล้วเปิดระบบใหม่')
                if not os.getenv('CLIENT_SECRET'):
                    raise ValueError('กรุณากรอก CLIENT_SECRET ของ OAuth Web application ใน .env แล้วเปิดระบบใหม่')
                auth, _, scope = endpoints()
                state, verifier = secrets.token_urlsafe(32), secrets.token_urlsafe(64)
                PENDING.clear()
                PENDING[state] = {'verifier': verifier, 'at': time.time()}
                challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip('=')
                params = {'client_id': os.getenv('CLIENT_ID'), 'redirect_uri': REDIRECT, 'response_type': 'code',
                          'scope': scope, 'state': state, 'code_challenge': challenge, 'code_challenge_method': 'S256',
                          'prompt': 'select_account'}
                if PROVIDER == 'google':
                    params['access_type'] = 'offline'
                return self.respond({'url': auth + '?' + url.urlencode(params)})
            if self.path == '/api/disconnect':
                TOKEN.clear()
                MESSAGES.clear()
                return self.respond({'ok': True})
            if self.path == '/api/inbox':
                return self.respond({'messages': inbox()})
            if self.path == '/api/suggest':
                return self.respond(suggest(MESSAGES[data['id']]))
            if self.path == '/api/draft':
                text = data.get('text', '').strip()
                if not text:
                    raise ValueError('กรุณาใส่ข้อความตอบกลับ')
                draft(MESSAGES[data['id']], text)
                return self.respond({'ok': True})
            if self.path == '/api/knowledge':
                rows = data['knowledge']
                if not isinstance(rows, list) or len(rows) > 100:
                    raise ValueError('รูปแบบฐานคำตอบไม่ถูกต้อง')
                for r in rows:
                    if any(not isinstance(r.get(k), str) or not r[k].strip() for k in ('title', 'keywords', 'answer')) or not isinstance(r.get('approved'), bool):
                        raise ValueError('กรุณากรอกชื่อหัวข้อ คำค้น และคำตอบให้ครบ')
                DATA.mkdir(exist_ok=True)
                temp = KB_PATH.with_suffix('.tmp')
                temp.write_text(json.dumps(rows, ensure_ascii=False, indent=2), encoding='utf-8')
                temp.replace(KB_PATH)
                return self.respond({'ok': True})
            self.respond({'error': 'Not found'}, 404)
        except Exception as e:
            self.respond({'error': str(e)}, 400)


if __name__ == '__main__':
    if PROVIDER not in ('microsoft', 'google'):
        raise SystemExit('MAIL_PROVIDER must be microsoft or google')
    print('Admissions Desk: http://localhost:8765 (Ctrl+C to stop)')
    HTTPServer(('127.0.0.1', 8765), Handler).serve_forever()
