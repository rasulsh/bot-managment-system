#!/usr/bin/env python3
"""The shared dataset of the panel redesign (docs/redesign/BRIEF.md section 6.3). Called by scripts/redesign-fixture.sh.

    redesign-fixture.py logs   --state normal|stress --out DIR          day files guard-YYYYMMDD.jsonl[.gz]
    redesign-fixture.py meta   --state normal|stress --root INSTALL     audit trail, job status, network names, labels, saved filters
    redesign-fixture.py models --root INSTALL                           adds the bot-model block to analyzer/snapshot.json
    redesign-fixture.py feed   --out DIR [--rps 3] [--seconds 600]      appends live rows to today's file
    redesign-fixture.py export --root INSTALL --out FILE                the same data as one JSON file (the prototypes)

Everything is invented: addresses are documentation and benchmark ranges (RFC 5737, 2544, 3849), networks documentation AS numbers
(RFC 5398). The random seed is fixed, so two runs differ only in their clock. Standard library only.
"""
import argparse
import datetime
import gzip
import json
import math
import os
import random
import sys
import time

NETS = {   # as: (country, kind, short name, organisation)
    64496: ('IR', 'mobile', 'Mobile A', 'Example Mobile Communications A'), 64497: ('IR', 'mobile', 'Mobile B', 'Example Mobile Communications B'),
    64498: ('IR', 'home', 'Home DSL', 'Example Telecom Home Internet'), 64499: ('DE', 'datacentre', 'Hosting X', 'Example Hosting GmbH'),
    64500: ('US', 'datacentre', 'Cloud Y', 'Example Cloud Inc.'), 64501: ('US', '', '', 'Example Search Company'),
    64502: ('TR', 'home', 'Fibre T', 'Example Fibre'), 64503: ('NL', 'datacentre', '', 'Example Very Long Network Organisation Name for Layout Testing Purposes B.V.')}
CHROME = ['Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/%d.0.0.0 Mobile Safari/537.36' % v for v in (141, 142, 143)]
DESK = ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/%d.0.0.0 Safari/537.36' % v for v in (141, 142, 143)] + [
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:145.0) Gecko/20100101 Firefox/145.0']
IPHONE = ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1']
INSTAGRAM = ('Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 390.0.0.28.85 '
             '(iPhone15,2; iOS 18_5; en_US)')
SCRAPER_UA = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36'
GOOGLE = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
FA = '/%D9%85%D8%AD%D8%B5%D9%88%D9%84/%DA%A9%D9%81%D8%B4-%D9%88%D8%B1%D8%B2%D8%B4%DB%8C'
RULE_IDS = ['r-scripts', 'r-headless', 'r-login', 'r-feed-hog', 'r-old-chrome', 'r-hosting', 'r-api', 'r-price']


def h(rnd, n=12):
    return '%0*x' % (n, rnd.getrandbits(4 * n))


def base(rnd, ts, ip, asn, ua, p, act='allow', **kw):
    r = {'v': 5, 'rid': h(rnd), 'ts': round(ts, 3), 'ip': ip, 'ua': ua, 'uah': '%012x' % (abs(hash_(ua)) % (1 << 48)), 'm': 'GET', 'p': p, 'q': '', 'aj': 0, 'nav': 1,
         'gate': 1, 'tok': 'v', 'dev': '', 'sf': 'navigate', 'al': 1, 'hc': 14, 'sc': 0, 'esc': 0, 'rs': [], 'cd': 1, 'cdh': 2, 'cdd': 3, 'ciu': 1, 'ci': 1, 'rd': 0, 'hp': 0,
         'bot': '', 'ref': '', 'botv': '', 'rep': 0, 'ml': -1, 'clf': -1, 'hold': 0, 'ovr': '', 'act': act, 'sh': 0, 'ms': round(0.4 + rnd.random() * 2.2, 2),
         'cc': NETS[asn][0], 'asn': asn}
    r.update(kw)
    return r


def hash_(s):
    v = 1469598103934665603
    for c in s.encode('utf-8', 'surrogatepass'):
        v = ((v ^ c) * 1099511628211) % (1 << 64)
    return v


class World:
    """The visitors, the same in every run."""

    def __init__(self, seed=20):
        rnd = self.rnd = random.Random(seed)
        self.shoppers = []
        for i in range(6000):
            asn = rnd.choices([64496, 64497, 64498, 64502], [42, 30, 22, 6])[0]
            ip = '198.18.%d.%d' % (rnd.randint(0, 40) if asn == 64496 else rnd.randint(41, 90) if asn == 64497 else rnd.randint(91, 200) if asn == 64498 else rnd.randint(201, 210), rnd.randint(1, 254))
            self.shoppers.append((ip, asn, rnd.choice(CHROME + IPHONE if asn in (64496, 64497) else DESK + CHROME), h(rnd, 16)))
        # the hard case: one scraper behind 180 mobile addresses, a few requests each, one browser name, a new device id per address
        self.ring = [('198.18.%d.%d' % (rnd.randint(0, 40), rnd.randint(1, 254)), 64496, SCRAPER_UA, h(rnd, 16)) for _ in range(180)]
        self.scripts = [('203.0.113.%d' % i, 64499, 'python-requests/2.32.3' if i % 2 else 'curl/8.9.1') for i in range(10, 34)]
        self.cloud = [('198.51.100.%d' % i, 64500, 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/140.0.0.0 Safari/537.36') for i in range(5, 25)]
        self.victim = ('198.18.7.77', 64497, INSTAGRAM, 'a1b2c3d4e5f60718')     # a customer from the Instagram browser stopped by a rule at the checkout


def rows_at(w, rnd, ts, n_ring):
    """The rows of one visit at time ts (1 to 6 of them)."""
    x = rnd.random()
    pid = lambda: '/product/%d' % rnd.randint(1000, 4200)
    if x < 0.62:                                      # a shopper
        ip, asn, ua, dev = rnd.choice(w.shoppers)
        out, t = [], ts
        for k in range(rnd.choice([1, 2, 2, 3, 4, 5])):
            p, q = rnd.choice([('/', ''), (pid(), ''), (pid(), ''), ('/category/%d' % rnd.randint(1, 60), 'page=%d' % rnd.randint(1, 5)), (FA, ''), ('/search', 'q=%DA%A9%D9%81%D8%B4'),
                               ('/index.php', 'route=checkout/cart'), ('/index.php', 'route=product/product&product_id=%d' % rnd.randint(1, 900))])
            out.append(base(rnd, t, ip, asn, ua, p, q=q, dev=dev, cd=k + 1, cdh=k + 2, ref='shop.example' if k else rnd.choice(['', 'www.google.com', 'instagram.com'])))
            t += rnd.uniform(4, 60)
        if rnd.random() < 0.05:                       # the first visit: check page, solved, then in
            f = dict(out[0]); f.update(act='challenge', tok='m', dev='', rid=h(rnd), ts=round(ts - 4, 3), sc=0)
            g = dict(out[0]); g.update(act='token_issued', tok='m', rid=h(rnd), ts=round(ts - 2, 3), m='POST')
            out = [f, g] + out
        return out
    if x < 0.62 + n_ring:                             # the mobile scraper ring: 1 or 2 product pages, sequential ids
        ip, asn, ua, dev = rnd.choice(w.ring)
        pno = 1000 + int(ts / 7) % 3200
        return [base(rnd, ts + i * 3, ip, asn, ua, '/product/%d' % (pno + i), dev=dev, sc=15, esc=25, rs=['NO_SF', 'SH_RULE:r-old-chrome'], sf='', hc=9, sh=0, clf=rnd.randint(62, 91), rep=10) for i in range(rnd.choice([1, 1, 2]))]
    if x < 0.80:                                      # scripts at a hoster
        ip, asn, ua = rnd.choice(w.scripts)
        q = rnd.random()
        kw = dict(tok='m', sc=65, esc=65, al=0, sf='', hc=4, nav=0, rd=0)
        if q < 0.6:
            return [base(rnd, ts, ip, asn, ua, pid(), '403', rs=['UA_SCRIPT', 'NO_AL', 'NO_SF', 'RULE:r-scripts'], **kw)]
        if q < 0.8:
            return [base(rnd, ts, ip, asn, ua, '/feed/products.xml', '429', rs=['UA_SCRIPT', 'NO_AL'], ci=140, **kw)]
        return [base(rnd, ts, ip, asn, ua, '/wp-login.php', '403', rs=['UA_SCRIPT', 'IPL_BLOCK:hosting-ranges'], **kw)]
    if x < 0.86:                                      # headless browsers in a cloud: CAPTCHA
        ip, asn, ua = rnd.choice(w.cloud)
        return [base(rnd, ts, ip, asn, ua, pid(), 'challenge', tok='m', sc=30, esc=48, rs=['RULE:r-headless', 'SH_IPL_BLOCK:cloud-ranges'], cap=rnd.choice(['show', 'show', 'wrong']), hs=70, hf='wnp', clf=88)]
    if x < 0.94:
        ok = rnd.random() < 0.9
        return [base(rnd, ts, '192.0.2.%d' % rnd.randint(1, 60) if ok else '203.0.113.%d' % rnd.randint(200, 230), 64501 if ok else 64503, GOOGLE, pid(), 'allow_bot' if ok else '403', tok='m', bot='googlebot',
                     botv='ok' if ok else 'bad', sc=0 if ok else 35, esc=0 if ok else 60, rs=[] if ok else ['BOT_FAKE'], sf='')]
    if x < 0.97:
        ip = '192.0.2.%d' % rnd.randint(200, 206)
        return [base(rnd, ts, ip, 64498, 'PaymentGateway/2.1', '/payment/callback', 'exempt', m='POST', tok='m', sf='', nav=0)]
    if x < 0.975:                                     # the real customer the login rule hits
        ip, asn, ua, dev = w.victim
        return [base(rnd, ts, ip, asn, ua, '/index.php', '403', q='route=checkout/checkout', dev=dev, rs=['RULE:r-price'], cd=9, cdh=12)]
    ip, asn, ua, dev = rnd.choice(w.shoppers)
    return [base(rnd, ts, ip, asn, ua, pid(), 'challenge', tok='m', dev='', rs=['NO_SF'], sc=15, esc=15)]


def nasty(rnd, ts):
    """Rows that break layouts: length, scripts, direction, types."""
    k = rnd.randrange(12)
    ip6 = '2001:db8:85a3:8d3:1319:8a2e:370:%x' % rnd.randint(0x1000, 0xffff)
    r = base(rnd, ts, ip6 if k % 2 else '198.18.250.%d' % rnd.randint(1, 60), 64503, DESK[0], '/product/%d' % rnd.randint(1, 99), dev=h(rnd, 32))
    if k == 0: r.update(ua=('Mozilla/5.0 ' + 'VeryLongUnbrokenUserAgentToken' * 20)[:512])
    elif k == 1: r.update(p='/' + 'a-very-long-path-segment/' * 80, q='x=' + 'y' * 1900, act='403', rs=['UA_SCRIPT'])      # 2 000 characters: longer than the guard writes
    elif k == 2: r.update(ua='<script>window.__xss=1</script><img src=x onerror="window.__xss=2">', p='/"><svg onload=window.__xss=3>', q="a='\"><b>bold</b>&amp;", ref='"><script>window.__xss=4</script>')
    elif k == 3: r.update(p='/محصول/کفش-ورزشی-مردانه-size-42/جدید', q='q=سلام&page=2', ua='مرورگر آزمایشی/1.0 (نسخه ۱۲)')
    elif k == 4: r.update(p='/%D9%85%D8%AD%D8%B5%D9%88%D9%84/' + '%DA%A9%D9%81%D8%B4' * 12)
    elif k == 5: r.update(p='/🔥/sale-😀😀😀/%F0%9F%9B%92', ua='🤖 Robot/1.0 👾')
    elif k == 6: r.update(p='/a\u202etxt.exe', ua='evil\u202egnp.exe')
    elif k == 7: r.update(sc=999999999, esc=2147483647, ms=98765.4, hc=0, cd=1000000, ci=99999999, clf=100, rep=100, act='403', rs=['UA_EMPTY', 'NO_AL', 'NO_SF', 'FEW_HDR', 'HP_HIST', 'BOT_FAKE', 'DEV_HOUR', 'DEV_DAY', 'RULE:r-long-name', 'SH_IPL_BLOCK:cloud-ranges'], ua='')
    elif k == 8: r.update(sc=-15, esc=-1, ms=-1, cc='', asn=0, dev=None, ref=None)
    elif k == 9:
        for key in ('cc', 'asn', 'sc', 'esc', 'ms', 'ref', 'hc', 'sf', 'uah'): r.pop(key, None)
    elif k == 10: r.update(act='429', rs=['UNKNOWN_CODE_FROM_A_NEWER_VERSION_%d' % rnd.randint(1, 9), 'RULE:gone-rule'], cc='XX')
    else: r.update(ua=None, p='', q=None, rs=None, tok='')
    return r


def cmd_logs(a):
    os.makedirs(a.out, exist_ok=True)
    w, rnd, now = World(), random.Random(7), time.time()
    days, total = (8, 46000) if a.state == 'normal' else (7, 290000)
    total = int(os.environ.get('FX_ROWS') or total)                # FX_ROWS=2200000: the large dataset of the page timings
    today = datetime.date.fromtimestamp(now)
    files = {}
    start = now - (days - 1) * 86400
    made, t, mean = 0, start, 2.15
    step = (now - start) / (total / mean)
    while t < now - 1:
        hour = datetime.datetime.fromtimestamp(t).hour
        speed = 0.35 + 0.65 * max(0, math.sin((hour - 5) / 24 * 2 * math.pi) * 0.5 + 0.6) if now - t > 7200 else 1.0
        ring = 0.05 if now - t > 3 * 86400 else 0.11                 # the ring started three days ago
        batch = rows_at(w, rnd, t, ring)
        if a.state == 'stress' and rnd.random() < 0.05: batch.append(nasty(rnd, t))
        for r in batch:
            if r['ts'] > now: continue
            r['ts'] = max(r['ts'], start)
            files.setdefault(datetime.date.fromtimestamp(r['ts']).strftime('%Y%m%d'), []).append(r)
            made += 1
        t += rnd.expovariate(1.0) * step / speed
    for day, rows in files.items():
        rows.sort(key=lambda r: r['ts'])
        lines = []
        for r in rows:
            lines.append(json.dumps(r, separators=(',', ':'), ensure_ascii=False))
            if r['act'] in ('allow', 'allow_bot', 'exempt') and r['rid'][0] != '0':
                lines.append(json.dumps({'o': 1, 'rid': r['rid'], 'ts': round(r['ts'] + 0.2, 3), 'st': rnd.choice([200, 200, 200, 200, 200, 301, 404, 500]), 'by': rnd.randint(900, 90000), 'dur': round(rnd.uniform(20, 900), 1)}, separators=(',', ':')))
        if a.state == 'stress': lines.insert(len(lines) // 2, '{"v":5,"rid":"broken-line","ts":')
        path = os.path.join(a.out, 'guard-%s.jsonl' % day)
        data = '\n'.join(lines) + '\n'
        if day == today.strftime('%Y%m%d'):
            open(path, 'w', encoding='utf-8').write(data)
        else:
            with gzip.open(path + '.gz', 'wt', compresslevel=5, encoding='utf-8') as fh: fh.write(data)
    open(os.path.join(a.out, '.panel-prefix'), 'w').write('/panel/\n')
    print('log rows: %d in %d days' % (made, len(files)))


def cmd_feed(a):
    w, rnd, end = World(), random.Random(), time.time() + a.seconds
    while time.time() < end:
        now = time.time()
        with open(os.path.join(a.out, 'guard-%s.jsonl' % datetime.date.today().strftime('%Y%m%d')), 'a', encoding='utf-8') as fh:
            for r in rows_at(w, rnd, now, 0.11)[:2]:
                r['ts'] = round(now, 3); fh.write(json.dumps(r, separators=(',', ':'), ensure_ascii=False) + '\n')
        time.sleep(1.0 / a.rps)


def cmd_meta(a):
    now, rnd, stress = int(time.time()), random.Random(3), a.state == 'stress'
    j = lambda *p: os.path.join(a.root, *p)
    os.makedirs(j('data', 'panel'), exist_ok=True); os.makedirs(j('geo'), exist_ok=True)
    json.dump({'names': {str(k): v[3] for k, v in NETS.items()}}, open(j('geo', 'asn-names.json'), 'w'))
    open(j('geo', 'asn-kinds.txt'), 'w').write('# AS number,kind,short name\n' + ''.join('%d,%s,%s\n' % (k, v[1], v[2]) for k, v in NETS.items() if v[1]))
    acts = [('rule_update', 'r-old-chrome', {'mode': 'monitor', 'name': 'Old Chrome on mobile'}, {'mode': 'enforce', 'name': 'Old Chrome on mobile'}), ('config', 'limits.ip', 600, 450),
            ('override_set', 'deny:198.18.7.77', None, {'ttl': 3600}), ('login_ok', '', None, None), ('login_fail', '', None, None), ('iplist', 'hosting-ranges', {'entries': 12}, {'entries': 14}),
            ('killswitch', 'guard.off', False, True), ('killswitch', 'guard.off', True, False), ('config', 'exempt_paths', ['/payment/callback'], ['/payment/callback', '/cron'])]
    n = 5000 if stress else 45
    rows = []
    for i in range(n):
        ev, key, old, new = acts[i % len(acts)] if i % len(acts) not in (6, 7) or i > n - (60 if stress else 20) and i < n - 8 else acts[1]
        rows.append({'ts': now - (n - i) * (8 * 86400 // n) - 5, 'event': ev, 'actor': rnd.choice(['admin', 'admin', 'sara', 'night-shift']), 'ip': '192.0.2.10', 'key': key, 'old': old, 'new': new})
    if stress:
        for i in range(12):
            rows.append({'ts': now - 4000 + i, 'event': 'config', 'actor': 'مدیر-<b>admin</b>', 'ip': '2001:db8:85a3:8d3:1319:8a2e:370:7348', 'key': 'exempt_paths', 'old': ['/a' * 200], 'new': {'x': '<script>window.__xss=9</script>' + 'y' * 300}})
        rows.sort(key=lambda r: r['ts'])
    with open(j('data', 'panel', 'audit.jsonl'), 'a', encoding='utf-8') as fh:
        for r in rows: fh.write(json.dumps(r, ensure_ascii=False) + '\n')
    # job status: one job failed, one is late, one gave a warning
    def st(mode, **kw):
        b = {'v': 1, 'mode': mode, 'status': 'ok', 'last_start': now - 40, 'last_end': now - 30, 'last_success': now - 30, 'last_failure': 0, 'last_exit': 0, 'duration': 8, 'skipped': 0, 'runs': 412, 'failures': 0,
             'last_error': '', 'warnings': [], 'result_json': '', 'python': '/usr/bin/python3'}
        b.update(kw); json.dump(b, open(j('analyzer', '.jobstatus-%s.json' % mode), 'w'))
    for m in ('worker', 'snapshot', 'logrotate', 'verify'): st(m)
    st('train-clf', last_end=now - 86400, last_success=now - 86400)
    st('train', status='warning', last_success=now - 86400, warnings=['model training produced no candidate: skipped: 12 clean sessions is below ml_min_train=200'], result_json='{"ml_trained": false, "ml_samples": 12}')
    st('nightly', **({'last_success': now - 3 * 86400, 'last_end': now - 3 * 86400} if stress else {'last_end': now - 30000, 'last_success': now - 30000}))
    st('geo', status='failed', last_exit=1, last_failure=now - 5400, last_success=now - 40 * 86400, failures=3,
       last_error=('Traceback (most recent call last):\n' + '  File "/very/long/path/' + 'segment/' * 30 + 'geo.py", line 1\n' if stress else '') + 'ValueError: the country table has no range for the check address')
    w = World()
    with open(j('analyzer', 'ground-truth.txt'), 'w') as fh:
        for i, v in enumerate(w.ring[:60 if stress else 9]): fh.write('# panel: 2026-12-2%d UTC admin\n%s,1\n' % (i % 2, v[0]))
        for v in w.shoppers[:40 if stress else 4]: fh.write('# panel: 2026-12-20 UTC sara\n%s,0\n' % v[3])
    names = ['Blocked today', 'Product pages, mobile A', 'Checkout blocked', 'Fake crawlers', 'CAPTCHA shown'] + (['Filter %d with a long name that keeps going and going' % i for i in range(23)] + ['فیلتر فارسی و English', '<b>bold</b> & "quoted"'] if stress else [])
    qs = ['act=403', 'path=%2Fproduct%2F&act=allow', 'path=checkout&act=403', 'bot=googlebot', 'act=challenge']
    json.dump({'v': 1, 'items': [{'id': '%012x' % (i + 1), 'page': 'live' if i % 6 == 5 else 'logs', 'name': nm[:60], 'q': qs[i % 5], 'ts': now - i * 999} for i, nm in enumerate(names)]},
              open(j('data', 'panel', 'filters-admin.json'), 'w'), ensure_ascii=False)


def cmd_models(a):
    p = os.path.join(a.root, 'analyzer', 'snapshot.json')
    snap, now = json.load(open(p)), int(time.time())
    def gate(n, ok, v, need, d=''): return {'name': n, 'ok': ok, 'value': v, 'need': need, 'detail': d}
    def entry(rec, tp, fn, ok):
        return {'exists': True, 'loadable': True, 'stale': False, 'error': '', 'feature_count': 17, 'mtime': now - 600, 'eligible': ok, 'not_eligible': [] if ok else ['test_recall 0.102 (needs >= 0.30)'],
                'metrics': {'eval_version': 2, 'precision': 1.0, 'recall': rec, 'ids_train': 1873, 'ids_val': 936, 'ids_test': 937,
                            'test': {'precision': 1.0, 'recall': rec, 'confusion': {'tn': 888, 'fp': 0, 'fn': fn, 'tp': tp}, 'human_ids': 888, 'human_fpr_upper': 0.0034, 'fpr_meaningful': True}},
                'gates': [gate('human_ids', True, 3550, '>= 300'), gate('bot_ids', True, 196, '>= 50'), gate('test_precision', True, 1, '>= 0.98'), gate('test_recall', ok, round(rec, 3), '>= 0.30', '%d of 49 bot identities caught' % tp),
                          gate('replay_human_ids_stricter', ok, 0 if ok else 2, '<= 0', '%d of 40000 human-labelled decisions stricter' % (0 if ok else 82))]}
    snap['models'] = {'ml': {'live': None, 'candidate': None}, 'clf': {'live': entry(30 / 49, 30, 19, True), 'candidate': entry(5 / 49, 5, 44, False)}}
    json.dump(snap, open(p, 'w'))


def cmd_export(a):
    """One JSON file for the prototypes: the newest rows, per-hour counts, visitors, rules, lists, decisions, jobs, history."""
    j = lambda *p: os.path.join(a.root, *p)
    rows, outc = [], {}
    logs = sorted(f for f in os.listdir(j('logs')) if f.startswith('guard-2'))
    for f in logs[-2:]:
        with (gzip.open if f.endswith('.gz') else open)(j('logs', f), 'rt', encoding='utf-8') as fh:
            for line in fh:
                try: r = json.loads(line)
                except ValueError: continue
                if r.get('o'): outc[r['rid']] = r.get('st')
                else: rows.append(r)
    for r in rows: r['st'] = outc.get(r.get('rid'))
    keep = rows[-a.rows:]
    w = World()
    want = set(v[0] for v in w.ring[:4]) | {w.victim[0], w.scripts[0][0]}
    seen = {id(r) for r in keep}
    keep = [r for r in rows if r.get('ip') in want and id(r) not in seen][-150:] + keep
    seen = {id(r) for r in keep}
    snap = json.load(open(j('analyzer', 'snapshot.json')))
    load = lambda *p: json.load(open(j(*p))) if os.path.exists(j(*p)) else None
    audit = [json.loads(x) for x in open(j('data', 'panel', 'audit.jsonl'), encoding='utf-8')][-60:]
    jobs = [load('analyzer', f) for f in sorted(os.listdir(j('analyzer'))) if f.startswith('.jobstatus-')]
    for r in keep:                                    # fields a prototype has no use for
        for k in ('v', 'uah', 'aj', 'nav', 'gate', 'ciu', 'hold'): r.pop(k, None)
    out = {'generated_at': int(time.time()), 'networks': {str(k): {'cc': v[0], 'kind': v[1], 'name': v[2] or v[3]} for k, v in NETS.items()}, 'rows': keep,
           'kpi': snap.get('kpi'), 'top': snap.get('top'), 'hours': [{k: b.get(k) for k in ('t', 'n', 'o') if k in b} | {k: v for k, v in b.items() if isinstance(v, (int, float))} for b in ((snap.get('dash') or {}).get('d7') or (snap.get('dash') or {}).get('days7') or [])],
           'rules': (load('guard', 'rules.json') or {}).get('rules'), 'lists': (load('lists', 'lists.json') or {}).get('lists'), 'lists_status': load('lists', 'lists-status.json'), 'rule_hits_24h': snap.get('rules'),
           'readiness': (snap.get('dash') or {}).get('readiness'), 'jobs': jobs, 'history': audit, 'saved_filters': (load('data', 'panel', 'filters-admin.json') or {}).get('items'), 'models': snap.get('models')}
    json.dump(out, open(a.out, 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
    print('%s: %d rows, %d bytes; snapshot dash keys %s' % (a.out, len(keep), os.path.getsize(a.out), list((snap.get('dash') or {}).keys())))


if __name__ == '__main__':
    ap = argparse.ArgumentParser()
    ap.add_argument('cmd', choices=['logs', 'meta', 'models', 'feed', 'export'])
    ap.add_argument('--state', default='normal', choices=['normal', 'stress'])
    ap.add_argument('--out'); ap.add_argument('--root')
    ap.add_argument('--rps', type=float, default=3); ap.add_argument('--seconds', type=int, default=600); ap.add_argument('--rows', type=int, default=400)
    args = ap.parse_args()
    sys.exit(globals()['cmd_' + args.cmd](args))
