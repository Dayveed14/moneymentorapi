"""
AI article tests (Gemini, with Claude as the fallback) and the weekly job, using the stand-in
services in tests/mock instead of the real ones. Temporarily edits .env and puts it back.
Run against a LOCAL TEST COPY only. See tests/README.md.
"""
import json, os, time

from common import HERE, MAIL_LOG, call, ok, results, sql

ENV = os.path.join(HERE, '..', '.env')
MOCK = os.path.join(HERE, 'mock') + os.sep
R = results
ORIGINAL_ENV = open(ENV).read()


def setenv(k, v):
    lines = [l for l in open(ENV).read().splitlines() if not l.startswith(k + '=')] + [f'{k}={v}']
    open(ENV, 'w').write('\n'.join(lines) + '\n')


def last():
    return json.load(open(MOCK + 'last_gemini.json'))


try:
    c,a=call('login.php',{'email':'admin@test.local','password':'AdminPass12345'}); A=a['token']
    c,r=call('admin_ai_articles.php',None,A); ok(r.get('ai_enabled') and r.get('ai_provider')=='gemini','status: AI on, provider gemini')
    c,r=call('admin_ai_articles.php',{'action':'ideas'},A); ok(c==200 and len(r['ideas'])==3,'ideas via Gemini')
    q=last(); gc=q['generationConfig']
    ok('responseJsonSchema' in gc and 'ideas' in gc['responseJsonSchema']['properties'] and 'Do not invent' in q['systemInstruction']['parts'][0]['text'] and 'Avoid these existing articles' in q['contents'][0]['parts'][0]['text'],'request: JSON schema, system prompt, existing titles')
    c,r=call('admin_ai_articles.php',{'action':'draft','topic':'Saving for rent paid yearly','category':'Savings'},A)
    ok(c==201 and r.get('article_id'),'draft created: '+str(r.get('message')))
    aid=r.get('article_id')
    row=sql(f"SELECT status, ai_generated, image_path<>'', title, review_notes FROM articles WHERE id={aid}").split('\t')
    ok(row[0]=='draft' and row[1]=='1' and row[2]=='1' and row[3].startswith('Gemini guide') and 'rates' in row[4],'saved as draft with photo + review notes; thought parts ignored')
    ok('Savings' in last()['generationConfig']['responseJsonSchema']['properties']['category']['enum'],'category enum sent')

    # Fallback 1: API rejects responseJsonSchema -> responseFormat
    open(MOCK+'reject_jsonschema','w').close(); open(MOCK+'requests.log','w').close()
    c,r=call('admin_ai_articles.php',{'action':'draft','topic':'Fallback topic'},A)
    log=open(MOCK+'requests.log').read()
    ok(c==201 and 'responseFormat' in log,'falls back to responseFormat when responseJsonSchema is rejected')
    os.remove(MOCK+'reject_jsonschema')

    # Bad key
    setenv('GEMINI_API_KEY','wrong')
    c,r=call('admin_ai_articles.php',{'action':'draft','topic':'x'},A); ok(c==502 and 'API key not valid' in r['message'],'bad Gemini key: clear error -> '+r['message'])
    setenv('GEMINI_API_KEY','')
    c,r=call('admin_ai_articles.php',None,A); ok(r['ai_enabled'] is False,'no key: AI off')
    c,r=call('admin_ai_articles.php',{'action':'ideas'},A); ok(c in (400,503) and 'GEMINI_API_KEY' in r['message'],'no key message names GEMINI_API_KEY')
    setenv('GEMINI_API_KEY','test-gemini-key')

    # Weekly cron
    sql("DELETE FROM app_meta WHERE name='cron_drafts_last'")
    before=int(sql("SELECT COUNT(*) FROM articles WHERE ai_generated=1"))
    c,r=call('cron_draft_articles.php?key=wrong'); ok(c==404,'cron wrong key hidden')
    t=time.time(); c,r=call('cron_draft_articles.php?count=1',headers={'X-Cron-Key':'cron-secret-1234567890'}); ok(c==202 and r.get('started'),'cron accepted via header, answers at once (%.1fs)'%(time.time()-t))
    time.sleep(3)
    after=int(sql("SELECT COUNT(*) FROM articles WHERE ai_generated=1")); ok(after==before+1,'draft written in background')
    c,r=call('cron_draft_articles.php?key=cron-secret-1234567890'); ok(c==200 and r.get('skipped'),'second call same week skipped: '+r.get('message',''))
    c,r=call('cron_draft_articles.php?key=cron-secret-1234567890&force=1'); ok(c==202,'force=1 runs anyway'); time.sleep(3)
    ok(int(sql("SELECT COUNT(*) FROM articles WHERE ai_generated=1"))==after+1,'forced draft written')
    log=open(MAIL_LOG).read(); ok('editarticle/' in log,'admins emailed review links')
    # failure resets the lock
    sql("DELETE FROM app_meta WHERE name='cron_drafts_last'"); setenv('GEMINI_API_KEY','wrong')
    c,r=call('cron_draft_articles.php?key=cron-secret-1234567890'); time.sleep(2)
    ok(c==202 and sql("SELECT COUNT(*) FROM app_meta WHERE name='cron_drafts_last'")=='0','failed run clears lock so next week retries')
    setenv('GEMINI_API_KEY','test-gemini-key')

    # Claude still works when Gemini key empty
    setenv('GEMINI_API_KEY',''); setenv('ANTHROPIC_API_KEY','test-claude-key'); setenv('ANTHROPIC_API_BASE','http://127.0.0.1:8097')
    c,r=call('admin_ai_articles.php',None,A); ok(r['ai_provider']=='claude','provider switches to claude')
    c,r=call('admin_ai_articles.php',{'action':'ideas'},A); ok(c==200 and len(r['ideas'])==3,'Claude path still works')
    setenv('GEMINI_API_KEY','test-gemini-key')

finally:
    open(ENV, 'w').write(ORIGINAL_ENV)
    if os.path.exists(MOCK + 'reject_jsonschema'):
        os.remove(MOCK + 'reject_jsonschema')

print(f"\n{R['p']} passed, {R['f']} failed")
for f in R['fails']:
    print('  FAILED:', f)
raise SystemExit(1 if R['f'] else 0)
