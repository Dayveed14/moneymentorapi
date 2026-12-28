"""
MoneyMentor security tests: tokens, data isolation between users, admin enforcement,
input validation (junk sent to every endpoint), rate limits, logging and alerts.

Run against a LOCAL TEST COPY only, never production: it creates users, revokes tokens and
clears rate limits. See tests/README.md.
"""
import base64, glob, hashlib, hmac, json, os, re, subprocess, time, urllib.error, urllib.request, uuid

from common import API, ADMIN_EMAIL, ADMIN_PASSWORD, APP_SECRET, API_ROOT, MAIL_LOG, PHP_LOG, call, ok, results, section, sql

UA = {'User-Agent': 'Mozilla/5.0 security-test'}


def login(email, password):
    c, r = call('login.php', {'email': email, 'password': password})
    assert c == 200, f'login failed for {email}: {c} {r}'
    return r['token']


def new_user(prefix):
    email = f'{prefix}{uuid.uuid4().hex[:8]}@test.local'
    c, r = call('signup.php', {'firstName': prefix.title(), 'lastName': 'Test', 'email': email,
                               'password': 'StrongPass123', 'confirmPassword': 'StrongPass123'})
    assert c in (200, 201), f'signup failed: {c} {r}'
    return email, login(email, 'StrongPass123'), int(sql(f"SELECT id FROM users WHERE email='{email}'"))


def b64(d):
    return base64.urlsafe_b64encode(json.dumps(d, separators=(',', ':')).encode()).rstrip(b'=').decode()


def forge(payload, secret=APP_SECRET):
    head = b64({'alg': 'HS256', 'typ': 'JWT'}); body = b64(payload)
    sig = base64.urlsafe_b64encode(hmac.new(secret.encode(), f'{head}.{body}'.encode(), hashlib.sha256).digest()).rstrip(b'=').decode()
    return f'{head}.{body}.{sig}'


def decode(token):
    p = token.split('.')[1]
    return json.loads(base64.urlsafe_b64decode(p + '=' * (-len(p) % 4)))


sql('DELETE FROM rate_limits')
A_email, A, A_id = new_user('alice')
B_email, B, B_id = new_user('bob')
ADM = login(ADMIN_EMAIL, ADMIN_PASSWORD)

# ---------------------------------------------------------------------------
section('Tokens: signature, expiry, tampering, role from database')
claims = decode(A)
ok(claims['exp'] - claims['iat'] == 7 * 86400, 'tokens expire after 7 days')
ok(len(claims.get('jti', '')) == 32, 'each token has its own random id (for logout)')
ok(call('me.php', token=forge({**claims, 'exp': int(time.time()) - 10}))[0] == 401, 'expired token rejected')
ok(call('me.php', token=forge({**claims, 'sub': B_id}, secret='x' * 64))[0] == 401, 'token signed with another key rejected')
head, body, sig = A.split('.')
ok(call('me.php', token=f'{head}.{b64({**claims, "sub": B_id})}.{sig}')[0] == 401, 'changing the user id in a token breaks it')
ok(call('me.php', token=f'{b64({"alg": "none", "typ": "JWT"})}.{body}.')[0] == 401, '"alg: none" token rejected')
ok(call('me.php', token='garbage')[0] == 401 and call('me.php', token='a.b.c')[0] == 401, 'malformed tokens rejected')
# A validly signed token that claims admin: the server must use the role stored in the database
fake_admin = forge({**claims, 'role': 'admin'})
ok(call('me.php', token=fake_admin)[1].get('user', {}).get('role') == 'user', 'role comes from the database, not the token')
ok(call('admin_stats.php', token=fake_admin)[0] == 403, 'token claiming admin still blocked from admin')
hashes = sql(f"SELECT password FROM users WHERE id IN ({A_id},{B_id})").split('\n')
ok(all(h.startswith('$2y$') and len(h) == 60 for h in hashes), 'passwords stored as bcrypt hashes')
ok('StrongPass123' not in sql('SELECT GROUP_CONCAT(password) FROM users'), 'no plain-text passwords in the database')

section('Logout really revokes tokens')
t1 = login(A_email, 'StrongPass123'); t2 = login(A_email, 'StrongPass123')
ok(call('logout.php', {}, t1)[0] == 200, 'log out')
ok(call('me.php', token=t1)[0] == 401, 'logged-out token stops working at once')
ok(call('me.php', token=t2)[0] == 200, 'other devices stay logged in')
ok(sql(f"SELECT COUNT(*) FROM revoked_tokens WHERE jti='{decode(t1)['jti']}'") == '1', 'only the token id is stored')
ok(call('logout.php', {'all': True}, t2)[0] == 200, 'log out of all devices')
ok(call('me.php', token=t2)[0] == 401 and call('me.php', token=A)[0] == 401, 'every token for the account stops working')
A = login(A_email, 'StrongPass123')
ok(call('me.php', token=A)[0] == 200, 'logging in again works')
ok(call('logout.php', {})[0] == 401, 'logout needs a login')

# ---------------------------------------------------------------------------
section("Data isolation: one user can't reach another's money data")
call('expenses.php', {'action': 'add', 'amount': 15000, 'category': 'Rent', 'type': 'need', 'note': 'alice-secret-note', 'spent_on': time.strftime('%Y-%m-%d')}, A)
a_exp = int(sql(f'SELECT MAX(id) FROM expenses WHERE user_id={A_id}'))
call('budget.php', {'income': 777777, 'items': [{'name': 'alice-budget-item', 'amount': 1000, 'type': 'need'}]}, A)
call('progress.php', {'module': 'savings', 'lesson': 'why-save', 'completed': True}, A)
call('quiz_attempt.php', {'module': 'savings', 'score': 5, 'total': 5}, A)
aid = int(sql("SELECT id FROM articles WHERE status='published' LIMIT 1"))
call('saved_articles.php', {'article_id': aid, 'saved': True}, A)
call('questions.php', {'topic': 'savings', 'question': 'alice-private-question about my savings plan?'}, A)
call('assessment.php', {'score': 9, 'total': 10, 'level': 'Confident', 'topic_scores': {'security': 3}, 'goals': ['saving'], 'path': {'modules': ['savings'], 'key_lessons': []}}, A)

month = time.strftime('%Y-%m')
reads = {
    'expenses.php?month=' + month: 'alice-secret-note',
    'budget.php': 'alice-budget-item',
    'progress.php': 'why-save',
    'saved_articles.php': f'"id":{aid}',
    'questions.php': 'alice-private-question',
    'assessment.php': '"score":9',
}
for path, marker in reads.items():
    for extra in ['', f'&user_id={A_id}', f'&uid={A_id}', f'&id={A_id}']:
        p = path + (extra if '?' in path else extra.replace('&', '?', 1))
        c, r = call(p, token=B)
        if marker in json.dumps(r):
            ok(False, f'LEAK: bob sees alice data via {p}')
            break
    else:
        ok(True, f"bob can't read alice's data via {path.split('?')[0]} (also with user_id/uid/id params)")
c, r = call('expenses.php', {'action': 'delete', 'id': a_exp}, B)
ok(sql(f'SELECT COUNT(*) FROM expenses WHERE id={a_exp}') == '1', "bob can't delete alice's expense by id")
call('budget.php', {'income': 1, 'items': [], 'user_id': A_id}, B)
ok(sql(f'SELECT data FROM budgets WHERE user_id={A_id}').find('777777') >= 0, "bob can't overwrite alice's budget with user_id")
call('progress.php', {'module': 'savings', 'lesson': 'why-save', 'completed': False, 'user_id': A_id}, B)
ok(sql(f"SELECT COUNT(*) FROM lesson_progress WHERE user_id={A_id}") == '1', "bob can't change alice's progress")
call('saved_articles.php', {'article_id': aid, 'saved': False, 'user_id': A_id}, B)
ok(sql(f'SELECT COUNT(*) FROM saved_articles WHERE user_id={A_id}') == '1', "bob can't unsave alice's article")
call('profile.php', {'action': 'update_name', 'name': 'Hacked', 'user_id': A_id, 'id': A_id}, B)
ok(sql(f'SELECT name FROM users WHERE id={A_id}') != 'Hacked', "bob can't rename alice")
ok(call(f'admin_user.php?id={A_id}', token=B)[0] == 403, "bob can't open alice's learner profile")

# ---------------------------------------------------------------------------
section('Admin endpoints are enforced by the server')
admin_files = sorted(os.path.basename(f) for f in glob.glob(os.path.join(API_ROOT, 'admin_*.php'))) + ['add_article.php', 'update_article.php']
# 405 (wrong method) is also a refusal; each endpoint must refuse its real method with 401/403
for f in admin_files:
    seen = []
    for method_body in (None, {'action': 'delete', 'id': 1}):
        ca, _ = call(f, method_body)
        cu, _ = call(f, method_body, B)
        seen.append((ca, cu))
    refused = all(ca in (401, 405) and cu in (403, 405) for ca, cu in seen)
    checked = any(ca == 401 and cu == 403 for ca, cu in seen)
    ok(refused and checked, f'{f}: anonymous and normal users refused ({seen})')
ok(sql('SELECT COUNT(*) FROM users WHERE id=1') == '1', 'nothing was deleted by those attempts')

# ---------------------------------------------------------------------------
section('Junk input to every endpoint: never a crash (500) or a PHP warning')
open(PHP_LOG, 'a').close()
log_start = os.path.getsize(PHP_LOG)
SKIP = {'logout.php'}  # would revoke the tokens used here; tested above
files = sorted(os.path.basename(f) for f in glob.glob(os.path.join(API_ROOT, '*.php')))
huge = 'A' * 200_000
fields = ['action', 'id', 'email', 'password', 'name', 'firstName', 'lastName', 'title', 'summary', 'body', 'category',
          'message', 'subject', 'question', 'topic', 'amount', 'income', 'items', 'module', 'lesson', 'score', 'total',
          'article_id', 'token', 'description', 'channel', 'url', 'answer', 'reply', 'status', 'level', 'goals', 'path',
          'spent_on', 'type', 'note', 'current_password', 'new_password', 'confirmPassword', 'query', 'count', 'saved', 'completed']
variants = [
    {},
    {k: ['array', 'instead'] for k in fields},
    {k: {'nested': {'object': 1}} for k in fields},
    {k: huge for k in fields},
    {k: -1 for k in fields},
    {k: 1e308 for k in fields},
    {k: None for k in fields},
    {k: True for k in fields},
    {k: "' OR 1=1 -- <script>alert(1)</script>\u0000\U0001F4B0" for k in fields},
    {'id': 999999999, 'article_id': 999999999, 'amount': '12abc', 'spent_on': '2026-02-31', 'email': 'a@b', 'income': 'NaN'},
]
crashes = []
total = 0
for f in files:
    if f in SKIP:
        continue
    src = open(os.path.join(API_ROOT, f)).read()
    actions = sorted(set(re.findall(r"\$action\s*===\s*'([a-z_]+)'", src))) or [None]
    for token in (None, B, ADM):
        for v in variants:
            for act in actions:
                body = dict(v)
                if act:
                    body['action'] = act
                for b in (body, '{not json'):
                    total += 1
                    c, r = call(f + '?id=abc&page=-5&limit=99999&month=bad&search[]=x', b, token, raw_body=isinstance(b, str))
                    if c >= 500 and not (f == 'health.php' and c == 503):
                        crashes.append(f'{f} action={act} status={c}')
                    if c == 0:
                        crashes.append(f'{f} action={act} no response')
        # GET with junk query string too
        total += 1
        c, r = call(f + '?id[]=1&page=abc&limit=-1&q=' + '%00' * 5 + '&month=9999-99', None, token)
        if c >= 500 and not (f == 'health.php' and c == 503):
            crashes.append(f'{f} GET status={c}')
ok(not crashes, f'{total} junk requests to {len(files) - len(SKIP)} endpoints: no server errors' + ('' if not crashes else f' ({len(crashes)} failed: {crashes[:5]})'))
with open(PHP_LOG) as fh:
    fh.seek(log_start)
    new_log = fh.read()
warnings = sorted(set(w for w in re.findall(r'PHP (?:Warning|Notice|Deprecated|Fatal error|Parse error):\s+([^\n]{0,160})', new_log)
                      if 'exceeds the limit of' not in w))  # PHP refusing an oversized body at the door is correct
ok(not warnings, 'no PHP warnings or notices while handling junk' + ('' if not warnings else f': {warnings[:4]}'))
ok(sql(f"SELECT COUNT(*) FROM users WHERE email LIKE '%script%'") == '0', 'junk created no accounts')
ok(sql("SELECT COUNT(*) FROM articles WHERE title LIKE '%<script>%'") == '0', 'junk created no articles')
ok(sql("SELECT COUNT(*) FROM expenses WHERE amount <= 0 OR amount > 1e12") == '0', 'no invalid expense amounts saved')

# ---------------------------------------------------------------------------
section('Rate limits: faked IPs and flooding')
# In production Cloudflare adds CF-Connecting-IP with the visitor's real address, and a visitor
# can't change it. An attacker can still send any X-Forwarded-For, so vary that on every request.
def as_visitor(fake):
    return {'CF-Connecting-IP': '203.0.113.7', 'X-Forwarded-For': fake}
sql('DELETE FROM rate_limits')
codes = [call('report_scam.php', {'channel': 'sms', 'scammer_contact': '0800', 'description': f'Fake prize message number {i} asking for a fee.', 'lost_money': False},
              headers=as_visitor(f'10.{i}.{i}.{i}'))[0] for i in range(8)]
ok(429 in codes, f'scam reports: a new fake X-Forwarded-For each time is still limited ({codes})')
sql('DELETE FROM rate_limits')
codes = [call('contact.php', {'name': 'Spam', 'email': f's{i}@test.local', 'subject': 'Hi', 'message': 'Spam message number ' + str(i)},
              headers=as_visitor(f'172.16.0.{i}'))[0] for i in range(8)]
ok(429 in codes, 'contact form: faked IPs still limited')
sql('DELETE FROM rate_limits')
codes = [call('signup.php', {'firstName': 'S', 'lastName': 'P', 'email': f'spam{i}{uuid.uuid4().hex[:4]}@test.local', 'password': 'StrongPass123', 'confirmPassword': 'StrongPass123'},
              headers=as_visitor(f'192.168.9.{i}'))[0] for i in range(12)]
ok(429 in codes, 'sign-ups: faked IPs still limited')
sql('DELETE FROM rate_limits')
codes = [call('admin_ai_articles.php', {'action': 'new_photo', 'id': 999999999}, ADM)[0] for _ in range(32)]
ok(codes.count(429) >= 1, 'AI and photo requests: 30 an hour per admin')
sql('DELETE FROM rate_limits')
codes = [call('admin_newsletter.php', {'action': 'test', 'subject': 'Test issue', 'body': 'Test body text'}, ADM)[0] for _ in range(22)]
ok(429 in codes, 'newsletter test emails: 20 an hour')
src = open(os.path.join(API_ROOT, 'admin_newsletter.php')).read()
ok("enforce_rate_limit('newsletter:'" in src and src.index("enforce_rate_limit('newsletter:'") < src.index('mail_subscribers('), 'newsletter sends to subscribers: 5 an hour (checked before sending)')
sql('DELETE FROM rate_limits')
C_email, C, C_id = new_user('carol')
lessons = ['why-save', 'set-goals', 'emergency-fund']
codes = [call('progress.php', {'module': 'savings', 'lesson': lessons[i % 3], 'completed': i % 2 == 0}, C)[0] for i in range(305)]
ok(codes.count(429) >= 1 and codes[:300].count(200) == 300, 'one account: 300 changes an hour, then slowed down')
sql('DELETE FROM rate_limits')

# ---------------------------------------------------------------------------
section('Logging and alerts')
c, b, h = call('health.php', raw=True)
rid = h.get('X-Request-Id', '')
ok(re.fullmatch(r'[0-9a-f]{12}', rid or '') is not None, 'every response has a request id')
c, r = call('health.php?deep=1')
ok('checks' in r and r['checks']['database'] == 'ok' and 'schema' in r['checks'], 'deep health check reports each part')
ok(not any(s in json.dumps(r) for s in ['test-gemini-key', 'cron-secret', APP_SECRET]), 'health check never shows secret values')
# Simulate the database going down: wrong password in .env for one request
env_path = os.path.join(os.path.dirname(API_ROOT), '..', '.env')
original = open(env_path).read()
for f in glob.glob('/tmp/mm_alert_*'):
    os.remove(f)
open(MAIL_LOG, 'a').close(); mail_start = os.path.getsize(MAIL_LOG)
log_start = os.path.getsize(PHP_LOG)
try:
    open(env_path, 'w').write(re.sub(r'(?m)^DB_PASS=.*$', 'DB_PASS=wrong-on-purpose', original))
    time.sleep(0.3)
    c1, r1 = call('get_articles.php')
    c2, r2 = call('get_articles.php')
finally:
    open(env_path, 'w').write(original)
ok(c1 == 503 and 'temporarily unavailable' in r1.get('message', ''), 'database down: visitors get a friendly 503')
with open(PHP_LOG) as fh:
    fh.seek(log_start); lines = fh.read()
m = re.search(r'\[moneymentor\] (\{.*"level":"critical".*\})', lines)
ok(bool(m) and json.loads(m.group(1))['msg'].startswith('DB connection failed'), 'logged as one structured JSON line')
with open(MAIL_LOG) as fh:
    fh.seek(mail_start); mails = fh.read()
ok('cannot reach the database' in mails, 'admin alerted by email')
ok(mails.count('Subject: [MoneyMentor alert] The API cannot reach the database') == 1, 'only one alert email for repeated failures (throttled)')
ok('wrong-on-purpose' not in lines and 'wrong-on-purpose' not in mails, 'the password is not written to logs or alerts')
ok(call('health.php')[0] == 200, 'recovers as soon as the database is back')

print(f"\n{results['p']} passed, {results['f']} failed")
for f in results['fails']:
    print('  FAILED:', f)
raise SystemExit(1 if results['f'] else 0)
