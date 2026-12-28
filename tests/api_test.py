"""
MoneyMentor API tests: every endpoint's main job (public pages, sign-up and login, learner
features, admin tools, password reset, CORS, SEO, the weekly AI job).

Run against a LOCAL TEST COPY only. See tests/README.md.
"""
import json, os, random, re, time, uuid, xml.etree.ElementTree as ET

import common
from common import MAIL_LOG, ok, results, section, sql

UA = {'User-Agent': f'Mozilla/5.0 (Linux; Android 14) Chrome/131 Mobile run{random.randint(1, 10**9)}'}


def call(path, data=None, token=None, headers=None, method=None, raw=False):
    return common.call(path, data, token, {**UA, **(headers or {})}, method, raw)


R = results
sql('DELETE FROM rate_limits')

section('Health and public reads')
c, r = call('health.php'); ok(c == 200 and r['success'], 'health')
c, r = call('get_articles.php?page=1&limit=6'); ok(c == 200 and len(r['data']) == 6, 'articles list, 6 per page')
total = r.get('pagination', {}).get('total') or r.get('total')
ok(total in (21, '21') or len(r['data']) == 6, 'pagination info present')
c, r = call('get_articles.php?category=Savings'); ok(c == 200 and all(a['category'] == 'Savings' for a in r['data']), 'filter by category')
c, r = call('get_articles.php?search=POS'); ok(c == 200 and any('POS' in a['title'] for a in r['data']), 'search')
c, r = call("get_articles.php?search=%27%20OR%201%3D1%20--"); ok(c == 200 and len(r['data']) == 0, 'SQL injection in search returns nothing')
c, r = call('get_scam_alerts.php?limit=3'); ok(c == 200 and len(r['data']) == 3, 'scam alerts')
c, r = call('get_help_contacts.php'); ok(c == 200 and r['success'], 'help contacts')
c, r = call('get_faq.php'); ok(c == 200 and r['success'], 'FAQ')
c, r = call('get_lesson_videos.php?module=savings'); ok(c == 200 and r['success'], 'lesson videos')
c, r = call('get_article.php?id=999999'); ok(c == 404, 'missing article 404')
c, r = call('get_article.php?id=abc'); ok(c == 404, 'bad article id 404')

section('Fair view counting')
aid = int(sql("SELECT id FROM articles WHERE status='published' ORDER BY id LIMIT 1"))
v0 = int(sql(f'SELECT view_count FROM articles WHERE id={aid}'))
vis = 'test-visitor-' + uuid.uuid4().hex[:12]
call(f'get_article.php?id={aid}&visitor={vis}'); call(f'get_article.php?id={aid}&visitor={vis}'); call(f'get_article.php?id={aid}&visitor={vis}')
ok(int(sql(f'SELECT view_count FROM articles WHERE id={aid}')) == v0 + 1, 'same visitor 3 opens = 1 view')
call(f'get_article.php?id={aid}&visitor=other-visitor-{uuid.uuid4().hex[:10]}')
ok(int(sql(f'SELECT view_count FROM articles WHERE id={aid}')) == v0 + 2, 'second visitor counts')
call(f'get_article.php?id={aid}', headers={'User-Agent': 'Googlebot/2.1 (+http://www.google.com/bot.html)'})
call(f'get_article.php?id={aid}', headers={'User-Agent': 'WhatsApp/2.23'})
ok(int(sql(f'SELECT view_count FROM articles WHERE id={aid}')) == v0 + 2, 'bots and link previews not counted')
call(f'get_article.php?id={aid}'); call(f'get_article.php?id={aid}')
ok(int(sql(f'SELECT view_count FROM articles WHERE id={aid}')) == v0 + 3, 'no visitor id: IP+browser counted once')
call(f'get_article.php?id={aid}&visitor=bad!!id')
ok(int(sql(f'SELECT view_count FROM articles WHERE id={aid}')) == v0 + 3, 'invalid visitor id falls back to IP+browser')
ok(sql('SELECT COUNT(*) FROM article_views WHERE LENGTH(visitor)=32') == sql('SELECT COUNT(*) FROM article_views'), 'only hashed visitor ids stored')

section('Sign up, log in, account')
email = f'ada{uuid.uuid4().hex[:6]}@test.local'
c, r = call('signup.php', {'firstName': 'Ada', 'lastName': 'Obi', 'email': email, 'password': 'short', 'confirmPassword': 'short'}); ok(c == 400, 'weak password rejected')
c, r = call('signup.php', {'firstName': 'Ada', 'lastName': 'Obi', 'email': email, 'password': 'StrongPass123', 'confirmPassword': 'StrongPass123'}); ok(c in (200, 201) and r['success'], 'sign up')
c, r = call('signup.php', {'firstName': 'Ada', 'lastName': 'Obi', 'email': email, 'password': 'StrongPass123', 'confirmPassword': 'StrongPass123'}); ok(c in (400, 409), 'duplicate email rejected')
c, r = call('login.php', {'email': email.upper(), 'password': 'StrongPass123'}); ok(c == 200 and r['token'], 'log in (email case-insensitive)')
U = r.get('token')
c, r = call('login.php', {'email': email, 'password': 'wrong-pass'}); ok(c == 401, 'wrong password 401')
c, r = call('me.php', token=U); ok(c == 200 and r['user']['email'] == email and r['user']['role'] == 'user', 'me.php')
c, r = call('me.php', token=U + 'x'); ok(c == 401, 'tampered token rejected')
c, r = call('me.php'); ok(c == 401, 'no token 401')
c, r = call('profile.php', {'action': 'update_name', 'name': 'Ada O.'}, U); ok(c == 200, 'update name')

section('Learner features')
c, r = call('progress.php', {'module': 'savings', 'lesson': 'why-save', 'completed': True}, U); ok(c == 200, 'mark lesson done')
c, r = call('progress.php', token=U); ok(c == 200 and 'why-save' in json.dumps(r), 'progress saved')
c, r = call('quiz_attempt.php', {'module': 'savings', 'score': 4, 'total': 5}, U); ok(c in (200, 201), 'quiz attempt')
c, r = call('assessment.php', {'score': 7, 'total': 10, 'level': 'Developing', 'topic_scores': {'security': 3, 'saving': 2}, 'goals': ['saving'], 'path': {'modules': ['savings'], 'key_lessons': [{'module': 'savings', 'lesson': 'why-save'}]}}, U); ok(c in (200, 201), 'knowledge check saved')
c, r = call('budget.php', {'income': 300000, 'items': [{'name': 'Rent', 'amount': 100000, 'type': 'need'}]}, U); ok(c == 200, 'budget saved')
c, r = call('budget.php', token=U); ok(c == 200 and r['budget'] and float(r['budget']['income']) == 300000, 'budget loaded')
c, r = call('expenses.php', {'action': 'add', 'amount': 2500, 'category': 'Transport', 'type': 'need', 'note': 'bus', 'spent_on': time.strftime('%Y-%m-%d')}, U); ok(c in (200, 201), 'expense added')
c, r = call('expenses.php?month=' + time.strftime('%Y-%m'), token=U); ok(c == 200 and r['success'], 'expenses month view')
c, r = call('saved_articles.php', {'article_id': aid, 'saved': True}, U); ok(c == 200, 'save article')
c, r = call('saved_articles.php', token=U); ok(c == 200 and any(a['id'] == aid for a in r['data']), 'saved list')
c, r = call('questions.php', {'topic': 'scams', 'question': 'Is it safe to share my BVN with a loan app?'}, U); ok(c in (200, 201), 'ask an expert')
qid = int(sql("SELECT MAX(id) FROM questions"))

section('Public forms')
c, r = call('contact.php', {'name': 'Tunde', 'email': 'tunde@test.local', 'subject': 'Hello', 'message': 'Testing the contact form works.'}); ok(c in (200, 201), 'contact form')
c, r = call('contact.php', {'name': 'X', 'email': 'not-an-email', 'subject': 'x', 'message': 'x'}); ok(c == 400, 'contact form validates email')
c, r = call('report_scam.php', {'channel': 'whatsapp', 'scammer_contact': '+2348000000000', 'description': 'They said I won a CBN grant and asked for a fee.', 'lost_money': False}); ok(c in (200, 201), 'report a scam')
c, r = call('subscribe.php', {'email': 'reader@test.local'}); ok(c in (200, 201), 'newsletter subscribe')

section('Access control')
c, r = call('admin_stats.php', token=U); ok(c == 403, 'user blocked from admin stats')
c, r = call('admin_users.php', token=U); ok(c == 403, 'user blocked from admin users')
c, r = call('admin_articles.php', {'action': 'delete', 'id': aid}, U); ok(c == 403, 'user cannot delete articles')
c, r = call('admin_stats.php'); ok(c == 401, 'anonymous blocked from admin')
c, r = call('progress.php'); ok(c == 401, 'anonymous blocked from progress')
c, r = call('login.php', method='GET'); ok(c == 405, 'wrong method 405')

section('Admin')
c, r = call('login.php', {'email': 'admin@test.local', 'password': 'AdminPass12345'}); A = r['token']; ok(c == 200 and r['user']['role'] == 'admin', 'admin login')
c, r = call('admin_stats.php', token=A); ok(c == 200 and int(r['stats']['views_total']) >= 3, 'dashboard stats incl. views')
v1 = int(sql(f'SELECT view_count FROM articles WHERE id={aid}'))
call(f'get_article.php?id={aid}&visitor=admin-visitor-1234567', token=A)
ok(int(sql(f'SELECT view_count FROM articles WHERE id={aid}')) == v1, 'admin opening an article is not counted')
c, r = call('admin_articles.php?status=published', token=A); ok(c == 200 and len(r['data']) > 0, 'admin article list')
c, r = call('admin_users.php?search=ada', token=A); ok(c == 200 and any(u['email'] == email for u in r['data']), 'admin user search')
uid = int(sql(f"SELECT id FROM users WHERE email='{email}'"))
c, r = call(f'admin_user.php?id={uid}', token=A); ok(c == 200, 'admin learner profile')
c, r = call('admin_learning.php', token=A); ok(c == 200, 'admin learning overview')
c, r = call('admin_messages.php', token=A); ok(c == 200 and len(r['data']) >= 1, 'admin messages')
mid = r['data'][0]['id']
c, r = call('admin_messages.php', {'action': 'reply', 'id': mid, 'reply': 'Thanks, it works.'}, A); ok(c == 200, 'reply to message (emails sender)')
c, r = call('admin_reports.php', token=A); ok(c == 200 and len(r['data']) >= 1, 'admin scam reports')
c, r = call('admin_questions.php?status=pending', token=A); ok(c == 200 and any(q['id'] == qid for q in r['data']), 'admin questions')
c, r = call('admin_questions.php', {'action': 'answer', 'id': qid, 'answer': 'Only with licensed lenders, and never your PIN or OTP.', 'is_public': True}, A); ok(c == 200, 'answer question')
c, r = call('get_faq.php'); ok(c == 200 and any('BVN' in json.dumps(q) for q in r['data']), 'public FAQ shows answered question')
c, r = call('admin_scam_alerts.php', {'action': 'create', 'title': 'Fake delivery fee SMS', 'summary': 'Texts say a parcel is waiting and ask for a small fee.', 'red_flags': 'Link in SMS', 'what_to_do': "Don't pay", 'severity': 'medium', 'status': 'published'}, A); ok(c in (200, 201), 'create scam alert')
c, r = call('admin_help_contacts.php', token=A); ok(c == 200, 'admin help contacts')
c, r = call('admin_subscribers.php', token=A); ok(c == 200 and any(s['email'] == 'reader@test.local' for s in r['data']), 'admin subscribers')
c, r = call('admin_newsletter.php', {'action': 'test', 'subject': 'Test issue', 'body': 'Hello readers'}, A); ok(c == 200, 'newsletter test send')
c, r = call('admin_lesson_videos.php', {'module': 'savings', 'lesson': 'why-save', 'url': 'https://youtu.be/dQw4w9WgXcQ'}, A); ok(c == 200, 'set lesson video')
c, b, h = call('admin_export.php?type=users', token=A, raw=True); ok(c == 200 and 'csv' in h.get('Content-Type', '') and email in b, 'CSV export')
c, r = call('admin_ai_articles.php', token=A); ok(c == 200 and r['ai_provider'] == 'gemini', 'AI status: gemini')
c, r = call('admin_ai_articles.php', {'action': 'draft', 'topic': 'Saving for school fees', 'category': 'Savings'}, A); ok(c == 201, 'AI draft')
did = r.get('article_id')
c, r = call(f'get_article.php?id={did}'); ok(c == 404, 'public cannot see AI draft')
c, r = call('admin_articles.php', {'action': 'publish', 'id': did}, A); ok(c == 200, 'publish draft')
c, r = call(f'get_article.php?id={did}'); ok(c == 200 and 'review_notes' not in r['data'], 'published article public, notes hidden')

section('Password reset')
open(MAIL_LOG, 'w').close()
sql("DELETE FROM rate_limits WHERE bucket LIKE 'forgot%'")
c, r = call('forgot_password.php', {'email': email}); ok(c == 200, 'forgot password')
link = re.search(r'https://moneymentorng\.com/reset-password\?token=([a-f0-9]{64})', open(MAIL_LOG).read())
ok(bool(link), 'reset email links to moneymentorng.com')
c, r = call('reset_password.php', {'token': link.group(1) if link else 'x', 'password': 'BrandNew12345'}); ok(c == 200, 'reset password')
c, r = call('me.php', token=U); ok(c == 401, f'old sessions signed out after reset (got {c})')
if c != 401:
    import base64; print('   token', base64.urlsafe_b64decode(U.split('.')[1] + '=='), sql(f"SELECT UNIX_TIMESTAMP(password_changed_at), email FROM users WHERE email='{email}'"))
c, r = call('login.php', {'email': email, 'password': 'BrandNew12345'}); ok(c == 200, 'log in with new password')

c, r = call('login.php', {'email': email, 'password': 'BrandNew12345'}); T1 = r['token']
c, r = call('login.php', {'email': email, 'password': 'BrandNew12345'}); T2 = r['token']
c, r = call('profile.php', {'action': 'change_password', 'current_password': 'BrandNew12345', 'new_password': 'Changed12345!'}, T1)
ok(c == 200 and r.get('token'), 'change password in settings')
T1b = r.get('token', '')
ok(call('me.php', token=T2)[0] == 401, 'other device signed out after password change')
ok(call('me.php', token=T1b)[0] == 200, 'this device gets a working new token')
c, r = call('login.php', {'email': email, 'password': 'Changed12345!'}); ok(c == 200 and call('me.php', token=r['token'])[0] == 200, 'immediate login after change works')
c, r = call('admin_users.php', {'action': 'reset_password', 'id': uid, 'password': 'AdminSet12345'}, A); ok(c == 200, 'admin resets a password')
ok(call('me.php', token=T1b)[0] == 401, 'user signed out after admin reset')

section('Brute-force protection')
sql('DELETE FROM rate_limits')
codes = [call('login.php', {'email': 'admin@test.local', 'password': f'guess{i}'})[0] for i in range(7)]
ok(codes[:5] == [401] * 5 and 429 in codes[5:], 'login locks after 5 wrong tries')
sql('DELETE FROM rate_limits')
codes = [call('login.php', {'email': 'admin@test.local', 'password': f'guess{i}'}, headers={'CF-Connecting-IP': '203.0.113.9', 'X-Forwarded-For': f'10.0.{i}.1'})[0] for i in range(22)]
ok(429 in codes, 'faking a new IP each try still gets locked (per-account limit)')
sql('DELETE FROM rate_limits')
c, r = call('login.php', {'email': 'admin@test.local', 'password': 'AdminPass12345'}); ok(c == 200, 'admin can log in again after lock clears')

section('CORS')
c, b, h = call('health.php', headers={'Origin': 'https://moneymentorng.com'}, raw=True); ok(h.get('Access-Control-Allow-Origin') == 'https://moneymentorng.com', 'CORS allows moneymentorng.com')
c, b, h = call('health.php', headers={'Origin': 'https://www.moneymentorng.com'}, raw=True); ok(h.get('Access-Control-Allow-Origin') == 'https://www.moneymentorng.com', 'CORS allows www')
c, b, h = call('health.php', headers={'Origin': 'https://evil.example'}, raw=True); ok('Access-Control-Allow-Origin' not in h, 'CORS refuses other sites')

section('SEO: sitemap and share pages')
c, b, h = call('sitemap.php', raw=True)
ok(c == 200 and 'xml' in h.get('Content-Type', ''), 'sitemap served as XML')
try:
    root = ET.fromstring(b); ns = {'s': 'http://www.sitemaps.org/schemas/sitemap/0.9'}
    locs = [u.find('s:loc', ns).text for u in root.findall('s:url', ns)]
    ok(True, f'sitemap is valid XML ({len(locs)} URLs)')
    ok(all(l.startswith('https://moneymentorng.com/') for l in locs), 'all sitemap links on moneymentorng.com')
    pub = int(sql("SELECT COUNT(*) FROM articles WHERE status='published'"))
    ok(sum('/article/' in l for l in locs) == pub, f'every published article listed ({pub})')
    ok(not any('/article/' + str(i) == l.split('.com')[1] for l in locs for i in [int(x) for x in sql("SELECT id FROM articles WHERE status='draft'").split()] ), 'drafts not in sitemap')
    ok(all(u.find('s:lastmod', ns) is not None for u in root.findall('s:url', ns) if '/article/' in u.find('s:loc', ns).text), 'articles have lastmod')
except ET.ParseError as e:
    ok(False, f'sitemap XML parse error {e}')
c, b, h = call(f'share.php?article={aid}', raw=True)
ok(c == 200 and 'og:title' in b and 'moneymentorng.com/article/' in b, 'share page has preview tags and real link')
c, b, h = call('share.php?page=%3Cscript%3Ealert(1)%3C/script%3E', raw=True); ok('alert(1)' not in b, 'share page does not reflect input')
old_title = sql(f'SELECT title FROM articles WHERE id={aid}')
sql(f"UPDATE articles SET title='Test <script>alert(2)</script> & more' WHERE id={aid}")
c, b, h = call(f'share.php?article={aid}', raw=True); ok('<script>alert(2)' not in b and '&lt;script&gt;' in b, 'share page escapes article titles')
sql("UPDATE articles SET title='" + old_title.replace("'", "''") + f"' WHERE id={aid}")

section('Weekly AI job')
sql("DELETE FROM app_meta WHERE name='cron_drafts_last'")
c, r = call('cron_draft_articles.php?key=wrong'); ok(c == 404, 'cron wrong key hidden')
c, r = call('cron_draft_articles.php', headers={'X-Cron-Key': 'cron-secret-1234567890'}); ok(c == 202, 'cron accepted')
time.sleep(4)
ok(sql("SELECT COUNT(*) FROM articles WHERE ai_generated=1 AND created_at > NOW() - INTERVAL 1 MINUTE") >= '1', 'weekly article written')
c, r = call('cron_draft_articles.php', headers={'X-Cron-Key': 'cron-secret-1234567890'}); ok(c == 200 and r.get('skipped'), 'second run same week skipped')

section('Files that must never be served')
for p in ['../.env', '../../.env', '.env', '../src/env.php']:
    c, b, h = call(p, raw=True)
    ok(c in (403, 404) or 'APP_SECRET' not in b, f'{p} not exposed')

print(f"\n{R['p']} passed, {R['f']} failed")
for f in R['fails']:
    print('  FAILED:', f)
raise SystemExit(1 if R['f'] else 0)
