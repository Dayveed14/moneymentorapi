"""Shared helpers for the test suites. Settings come from environment variables (see tests/README.md)."""
import json, os, shlex, subprocess, urllib.error, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
API_ROOT = os.path.join(HERE, '..', 'public', 'api')               # where the endpoint files live
API = os.environ.get('TEST_API_URL', 'http://127.0.0.1:8099/api/')  # the running test copy
ADMIN_EMAIL = os.environ.get('TEST_ADMIN_EMAIL', 'admin@test.local')
ADMIN_PASSWORD = os.environ.get('TEST_ADMIN_PASSWORD', 'AdminPass12345')
MAIL_LOG = os.environ.get('TEST_MAIL_LOG', os.path.join(HERE, '..', 'storage', 'mail.log'))
PHP_LOG = os.environ.get('TEST_PHP_LOG', '/tmp/api.log')           # XAMPP: C:\xampp\php\logs\php_error_log
# Command that runs one SQL statement against the TEST database and prints tab-separated rows
MYSQL = os.environ.get('TEST_MYSQL', 'mysql -N mm_test')           # XAMPP: C:\xampp\mysql\bin\mysql.exe -N -u root mm_test


def _env_value(key):
    path = os.path.join(HERE, '..', '.env')
    for line in open(path, encoding='utf-8'):
        if line.startswith(key + '='):
            return line.split('=', 1)[1].strip().strip('"')
    return ''


APP_SECRET = os.environ.get('TEST_APP_SECRET') or _env_value('APP_SECRET')

if 'moneymentorng.com' in API or 'onrender.com' in API:
    raise SystemExit('These tests change data and must never run against the live site. Point TEST_API_URL at a local test copy.')

results = {'p': 0, 'f': 0, 'fails': []}


def call(path, data=None, token=None, headers=None, method=None, raw=False, raw_body=False):
    """Returns (status, json) or, with raw=True, (status, text, headers)."""
    h = {'Content-Type': 'application/json', 'User-Agent': 'Mozilla/5.0 (MoneyMentor tests)'}
    h.update(headers or {})
    if token:
        h['Authorization'] = 'Bearer ' + token
    body = None
    if data is not None:
        body = data.encode() if raw_body else json.dumps(data).encode()
    req = urllib.request.Request(API + path, data=body, headers=h, method=method or ('POST' if data is not None else 'GET'))
    try:
        r = urllib.request.urlopen(req, timeout=90)
        code, text, hd = r.status, r.read().decode('utf-8', 'replace'), dict(r.headers)
    except urllib.error.HTTPError as e:
        code, text, hd = e.code, e.read().decode('utf-8', 'replace'), dict(e.headers)
    except Exception:
        code, text, hd = 0, '', {}
    if raw:
        return code, text, hd
    try:
        return code, json.loads(text)
    except Exception:
        return code, {'raw': text[:300]}


def ok(cond, msg):
    results['p' if cond else 'f'] += 1
    if not cond:
        results['fails'].append(msg)
    print(('PASS ' if cond else 'FAIL ') + msg, flush=True)


def section(title):
    print(f'\n== {title}', flush=True)


def sql(query):
    out = subprocess.run(shlex.split(MYSQL, posix=os.name != 'nt') + ['-e', query], capture_output=True, text=True)
    return out.stdout.strip()
