#!/usr/bin/env python3
"""Synthetic guard logs for the bot classifier: labels, leakage, scope and the shadow test.

    python3 scripts/gen-clf-fixture.py --out /tmp/clf-fixture [--scale 1.0] [--seed 1] [--days 7]

Writes OUT/logs/guard-YYYYMMDD.jsonl (rows with the keys guard/guard.php gv_log_row() writes, plus outcome lines),
OUT/rules.json (access rules), OUT/lists/ (a manual IP block list), OUT/ground-truth.txt, OUT/analyzer.json (an
analyzer config that points at all of it) and OUT/truth.csv (identity, true class, scenario), which only the tests read.

The traffic is INVENTED. It exists to check that the pipeline does what it says; no number measured on it says anything
about a real site. Scenarios:

  customer       people on home networks: solve the check once, browse, call AJAX, some buy
  customer_vpn   people behind a VPN on the same hosting networks the bots use, some with the slow bot's User-Agent
  customer_nat   many people behind three mobile addresses
  onepage        a scraper with thousands of addresses, one page each, stopped by an enforced CAPTCHA rule nobody solves
  captcha_net    browser-like clients of one network sent to a CAPTCHA they never solve, several pages each
  blocklist      addresses on a manual IP block list (403 before the guard scores anything)
  block_rule     a crawler stopped by an enforced block rule (only logged, and served, on the first days)
  slow_hp        a slow crawler that passes the JS check; part of it follows the honeypot link
  slow_quiet     the same kind of crawler with another User-Agent and network that nothing ever catches
  hp             a fast crawler that follows the honeypot link
  fake_crawler   claims to be a search engine and is refuted
  feed_only      customers hit only by a monitored IP list and a monitored rule (never a bot label)

Standard library only.
"""
import argparse
import datetime
import hashlib
import json
import os
import random
import time

CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/%d.0.0.0 Safari/537.36'
ANDROID = 'Mozilla/5.0 (Linux; Android %d; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/%d.0.0.0 Mobile Safari/537.36'
IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS %d_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/%d.1 Mobile/15E148 Safari/604.1'
OLD_CHROME = CHROME % 119                      # the one-page scraper's (a few real people still run it)
SLOW_UA = CHROME % 141                         # a current browser: some VPN customers send exactly this one


class Gen(object):
    def __init__(self, seed, days, now=None):
        self.rnd = random.Random(seed)
        self.now = int(now or time.time())
        self.days = int(days)
        self.start = self.now - self.days * 86400 + 3600
        self.rows = []                          # (ts, json line)
        self.truth = {}                         # identity -> (class, scenario)

    def uas(self):
        r = self.rnd
        return r.choice([CHROME % r.choice((140, 141, 142, 143)), ANDROID % (r.choice((13, 14, 15)), r.choice((141, 142, 143))),
                         IPHONE % (r.choice((17, 18)), r.choice((17, 18))), CHROME % 142])

    def when(self, first_day=0.0, last_day=None):
        """A moment between the two day offsets of the window, more often in the daytime."""
        last_day = self.days if last_day is None else last_day
        for _ in range(8):
            ts = self.start + self.rnd.uniform(first_day, last_day) * 86400
            ts = min(ts, self.now - 7200)
            hour = (ts % 86400) / 3600.0
            if 6 <= hour <= 22 or self.rnd.random() < 0.25:
                return ts
        return ts

    def row(self, ts, ip, ua, path, **kw):
        rid = '%012x' % self.rnd.getrandbits(48)
        q = kw.pop('q', '')
        outcome = kw.pop('outcome', None)
        act = kw.pop('act', 'allow')
        rec = {'v': 5, 'rid': rid, 'ts': round(ts, 3), 'ip': ip, 'ua': ua, 'uah': hashlib.md5(ua.encode('utf-8')).hexdigest()[:12],
               'm': kw.pop('m', 'GET'), 'p': path, 'q': q, 'aj': 0, 'nav': 1, 'gate': 1, 'tok': 'm', 'dev': '', 'sf': 'document',
               'al': 1, 'hc': 11, 'sc': 0, 'esc': 0, 'rs': [], 'cd': 1, 'cdh': 1, 'cdd': 1, 'ciu': 1, 'ci': 1, 'rd': 0, 'hp': 0,
               'bot': '', 'ref': '', 'botv': '', 'rep': 0, 'ml': -1, 'clf': -1, 'hold': 0, 'ovr': '', 'act': act, 'sh': 0, 'ms': 1.2}
        rec.update(kw)
        self.rows.append((ts, json.dumps(rec, separators=(',', ':'))))
        if act in ('allow', 'allow_bot', 'exempt') or rec['sh'] == 1:
            st, size = outcome or (200, int(self.rnd.gauss(48000, 9000)) if rec['aj'] == 0 else int(abs(self.rnd.gauss(900, 300))))
            self.rows.append((ts + 0.2, json.dumps({'o': 1, 'rid': rid, 'ts': round(ts + 0.2, 3), 'st': st, 'by': max(0, size), 'dur': 40}, separators=(',', ':'))))

    def solve(self, ts, ip, ua, path, dev, **kw):
        """The check page, then the handshake that issues a token."""
        self.row(ts, ip, ua, path, act='challenge', **kw)
        kw = dict(kw, rs=[])
        self.row(ts + 2.5, ip, ua, path, act='token_issued', m='POST', tok='v', dev=dev, nav=0, aj=1, sf='empty', **kw)
        return ts + 3.5

    def dev(self):
        return '%016x' % self.rnd.getrandbits(64)

    # ------------------------------------------------------------------------------------------------- people

    def shopper(self, ip, ua, scenario, dev=None, sessions=None, buys=None, extra_rs=None, asn=0):
        r = self.rnd
        dev = dev or self.dev()
        self.truth[dev] = ('human', scenario)
        sessions = sessions or r.choice((1, 1, 2, 2, 3, 4))
        buys = (r.random() < 0.07) if buys is None else buys
        kw = {'asn': asn} if asn else {}
        solved = False
        t0s = sorted(self.when() for _ in range(sessions))
        for k, t in enumerate(t0s):
            pages = r.choice((1, 2, 2, 3, 4, 5, 6, 7, 8, 10, 12, 16, 24))
            if not solved:
                t = self.solve(t, ip, ua, '/category/%d' % r.randrange(40), dev, **kw)
                solved = True
            path = '/category/%d' % r.randrange(40)
            for i in range(pages):
                rs = list(extra_rs or [])
                sh_rs = rs
                status = None
                if r.random() < 0.004:
                    status = (404, 4000)
                self.row(t, ip, ua, path, tok='v', dev=dev, rs=sh_rs, outcome=status, **kw)
                for _ in range(r.choice((0, 1, 1, 2, 3))):
                    self.row(t + r.uniform(0.3, 2.5), ip, ua, '/index.php', q='route=common/cart/info', aj=1, nav=0, sf='empty',
                             tok='v', dev=dev, **kw)
                t += min(400.0, r.lognormvariate(2.9, 0.9))
                if r.random() < 0.5:
                    path = '/product/%d' % r.randrange(3000)
                elif r.random() < 0.6:
                    path = '/category/%d' % r.randrange(40)        # back to a listing: people revisit
            if buys and k == len(t0s) - 1:
                for route in ('checkout/cart', 'checkout/checkout', 'checkout/confirm', 'checkout/success'):
                    self.row(t, ip, ua, '/index.php', q='route=' + route, tok='v', dev=dev, **kw)
                    t += r.uniform(10, 60)
        return dev

    def customers(self, n):
        for _ in range(n):
            ip = '5.%d.%d.%d' % (self.rnd.randint(1, 250), self.rnd.randint(0, 255), self.rnd.randint(1, 254))
            self.shopper(ip, self.uas(), 'customer', asn=self.rnd.choice((44244, 197207, 58224, 16322)))

    def vpn(self, n, hosting):
        for i in range(n):
            net, asn = self.rnd.choice(hosting)
            ip = '%s.%d' % (net, self.rnd.randint(1, 254))
            self.shopper(ip, SLOW_UA if i % 4 == 0 else self.uas(), 'customer_vpn', asn=asn)

    def nat(self, n):
        for i in range(n):
            self.shopper('151.232.10.%d' % (1 + i % 3), ANDROID % (14, 142) if i % 2 else self.uas(), 'customer_nat', asn=197207)

    def old_browser(self, n):
        """Real people with the scraper's User-Agent: they get the CAPTCHA and solve it."""
        r = self.rnd
        for _ in range(n):
            ip = '5.%d.%d.%d' % (r.randint(1, 250), r.randint(0, 255), r.randint(1, 254))
            dev = self.dev()
            self.truth[dev] = ('human', 'customer')
            t = self.when()
            path = '/product/%d' % r.randrange(3000)
            self.row(t, ip, OLD_CHROME, path, act='challenge', rs=['RULE:r-old-capt'], cap='show')
            self.row(t + 9, ip, OLD_CHROME, path, act='token_issued', m='POST', tok='v', dev=dev, nav=0, aj=1, cap='ok', ct=8)
            t += 10
            for i in range(r.choice((2, 5, 9))):
                self.row(t, ip, OLD_CHROME, '/product/%d' % r.randrange(3000), tok='v', tl='c', dev=dev, rs=['RULE:r-old-capt'])
                t += r.lognormvariate(2.9, 0.8)

    def watched(self, n):
        """Customers that only a monitored list or a monitored rule matched."""
        for i in range(n):
            ip = '5.%d.%d.%d' % (self.rnd.randint(1, 250), self.rnd.randint(0, 255), self.rnd.randint(1, 254))
            self.shopper(ip, self.uas(), 'feed_only', extra_rs=['SH_IPL_BLOCK:watch'] if i % 2 else ['SH_RULE:r-mon'])

    # ------------------------------------------------------------------------------------------------- bots

    def onepage(self, n):
        r = self.rnd
        for _ in range(n):
            ip = '%d.%d.%d.%d' % (r.choice((23, 45, 103, 185)), r.randint(0, 255), r.randint(0, 255), r.randint(1, 254))
            self.truth[ip] = ('bot', 'onepage')
            self.row(self.when(), ip, OLD_CHROME, '/product/%d' % r.randrange(3000), act='challenge', rs=['RULE:r-old-capt'], cap='show')

    def captcha_net(self, n, asn=64510):
        r = self.rnd
        for i in range(n):
            ip = '91.99.%d.%d' % (i % 30, r.randint(1, 254))
            ua = CHROME % r.choice((136, 137))
            self.truth[ip] = ('bot', 'captcha_net')
            t = self.when()
            path = '/product/%d' % r.randrange(3000)
            for _ in range(r.randint(3, 14)):
                self.row(t, ip, ua, path, act='challenge', rs=['RULE:r-net-capt'], cap='show', asn=asn)
                t += r.uniform(3, 20)
                if r.random() < 0.7:
                    path = '/product/%d' % r.randrange(3000)

    def blocklist(self, n):
        r = self.rnd
        ips = []
        for i in range(n):
            ip = '%s.%d' % ('193.32.162' if i % 2 else '80.66.83', 1 + i)
            ips.append(ip)
            self.truth[ip] = ('bot', 'blocklist')
            ua = r.choice((CHROME % 120, 'python-requests/2.31.0', CHROME % 131, 'Go-http-client/1.1'))
            for _s in range(r.choice((1, 2))):
                t = self.when()
                for _ in range(r.randint(6, 40)):
                    # An enforced block list answers 403 before anything is scored: the row has the list reason and nothing else.
                    self.row(t, ip, ua, '/product/%d' % r.randrange(3000), act='403', rs=['IPL_BLOCK:mybots'],
                             al=0 if ua.startswith(('python', 'Go-')) else 1, hc=4 if ua.startswith(('python', 'Go-')) else 9)
                    t += r.uniform(0.3, 4)
        return ips

    def block_rule(self, n, enforced_from_day=3.0):
        r = self.rnd
        cut = self.start + enforced_from_day * 86400
        for i in range(n):
            ip = '146.70.%d.%d' % (i % 40, r.randint(1, 254))
            ua = CHROME % 125 + ' DataHarvester/%d' % (i % 3)
            self.truth[ip] = ('bot', 'block_rule')
            for _s in range(r.choice((1, 2, 3))):
                t = self.when()
                for _ in range(r.randint(6, 25)):
                    path = '/product/%d' % r.randrange(3000)
                    if t >= cut:
                        self.row(t, ip, ua, path, act='403', rs=['RULE:r-harvest'], asn=64520)
                    else:
                        self.row(t, ip, ua, path, rs=['SH_RULE:r-harvest'], asn=64520)
                    t += r.uniform(1, 6)

    def slow(self, n, scenario, ua, nets, hp_share=0.0, xhr_share=0.0, first_day=0.0):
        """Passes the JS check, then walks products at a human pace, with no listing page and no basket."""
        r = self.rnd
        out = []
        for i in range(n):
            net, asn = nets[i % len(nets)]
            ip = '%s.%d' % (net, r.randint(1, 254))
            dev = self.dev()
            out.append(dev)
            self.truth[dev] = ('bot', scenario)
            solved = False
            page = r.randrange(200000)                  # a crawl of the whole catalogue: every page is a new one
            for t in sorted(self.when(first_day) for _ in range(r.choice((2, 3, 4)))):
                if not solved:
                    t = self.solve(t, ip, ua, '/product/%d' % page, dev, asn=asn)
                    solved = True
                for _ in range(r.randint(5, 18)):
                    page = (page + 1) % 200000
                    self.row(t, ip, ua, '/product/%d' % page, tok='v', dev=dev, asn=asn,
                             outcome=(404, 3500) if r.random() < 0.05 else None)
                    if r.random() < xhr_share:
                        self.row(t + 1, ip, ua, '/index.php', q='route=common/cart/info', aj=1, nav=0, sf='empty', tok='v', dev=dev, asn=asn)
                    t += r.uniform(18, 42)
                if r.random() < hp_share:
                    self.row(t, ip, ua, '/trap-link', act='404_hp', hp=1, tok='v', dev=dev, asn=asn)
        return out

    def honeypot(self, n):
        r = self.rnd
        for i in range(n):
            ip = '%d.%d.%d.%d' % (r.choice((62, 89, 109)), r.randint(0, 255), r.randint(0, 255), r.randint(1, 254))
            ua = r.choice((CHROME % 118, CHROME % 128, 'curl/8.5.0'))
            dev = self.dev()
            self.truth[dev] = ('bot', 'hp')
            t = self.solve(self.when(), ip, ua, '/', dev)
            for _ in range(r.randint(6, 30)):
                self.row(t, ip, ua, '/product/%d' % r.randrange(3000), tok='v', dev=dev, al=0 if r.random() < 0.5 else 1,
                         outcome=(404, 3500) if r.random() < 0.15 else None)
                t += r.uniform(0.2, 2.0)
            self.row(t, ip, ua, '/trap-link', act='404_hp', hp=1, tok='v', dev=dev)

    def fake_crawler(self, n):
        r = self.rnd
        for i in range(n):
            ip = '176.%d.%d.%d' % (r.randint(0, 255), r.randint(0, 255), r.randint(1, 254))
            self.truth[ip] = ('bot', 'fake_crawler')
            t = self.when()
            for _ in range(r.randint(5, 25)):
                self.row(t, ip, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', '/product/%d' % r.randrange(3000),
                         rs=['BOT_FAKE'], botv='bad', bot='googlebot', sc=35, sf='', hc=5, al=0)
                t += r.uniform(0.5, 5)

    # ------------------------------------------------------------------------------------------------- output

    def write(self, out):
        logs = os.path.join(out, 'logs')
        lists = os.path.join(out, 'lists')
        for d in (logs, lists, os.path.join(out, 'model')):
            os.makedirs(d, exist_ok=True)
        self.rows.sort(key=lambda pair: pair[0])
        handles = {}
        for ts, line in self.rows:
            day = datetime.date.fromtimestamp(ts).strftime('%Y%m%d')
            if day not in handles:
                handles[day] = open(os.path.join(logs, 'guard-%s.jsonl' % day), 'w')
            handles[day].write(line + '\n')
        for h in handles.values():
            h.close()

        def rule(rid, action, mode, **cond):
            base = {'id': rid, 'name': rid, 'enabled': True, 'mode': mode, 'action': action, 'priority': 100, 'skip_verified_bots': True,
                    'ua': None, 'path': None, 'country': None, 'asn': None, 'expires_at': 0, 'pow_bits': 0, 'note': '', 'created_by': 'test',
                    'created_at': 0, 'updated_at': 0}
            base.update(cond)
            return base

        rules = [
            rule('r-old-capt', 'captcha', 'enforce', ua={'op': 'include', 'type': 'contains', 'values': ['Chrome/119.']}),
            rule('r-net-capt', 'captcha', 'enforce', asn={'op': 'include', 'type': 'number', 'values': ['64510']}),
            rule('r-harvest', 'block', 'enforce', ua={'op': 'include', 'type': 'contains', 'values': ['DataHarvester']}),
            rule('r-mon', 'block', 'monitor', ua={'op': 'include', 'type': 'contains', 'values': ['Mobile']}),
        ]
        with open(os.path.join(out, 'rules.json'), 'w') as fh:
            json.dump({'v': 1, 'rules': rules}, fh)
        with open(os.path.join(lists, 'lists.json'), 'w') as fh:
            json.dump({'v': 1, 'lists': [{'id': 'mybots', 'name': 'My bots', 'type': 'block', 'idx': 1, 'mode': 'enforce', 'enabled': True},
                                         {'id': 'watch', 'name': 'Watch', 'type': 'block', 'idx': 2, 'mode': 'monitor', 'enabled': True}]}, fh)
        with open(os.path.join(lists, 'mybots.txt'), 'w') as fh:
            fh.write(''.join('%s\n' % i for i, (_c, s) in sorted(self.truth.items()) if s == 'blocklist'))
        with open(os.path.join(out, 'analyzer.json'), 'w') as fh:
            json.dump({'log_dir': os.path.abspath(logs), 'window_days': self.days + 1,
                       'model_path': os.path.abspath(os.path.join(out, 'model', 'model.joblib')),
                       'clf_path': os.path.abspath(os.path.join(out, 'model', 'clf.joblib')),
                       'ground_truth_path': os.path.abspath(os.path.join(out, 'ground-truth.txt')),
                       'snapshot_path': os.path.abspath(os.path.join(out, 'model', 'snapshot.json')),
                       'redis': {'port': 1, 'prefix': 'fixture:'}}, fh, indent=1)
        with open(os.path.join(out, 'truth.csv'), 'w') as fh:
            fh.write('identity,class,scenario\n')
            for ident, (cls, scenario) in sorted(self.truth.items()):
                fh.write('%s,%s,%s\n' % (ident, cls, scenario))


def build(out, scale=1.0, seed=1, days=7, now=None):
    """Write the fixture into `out` and return the Gen (tests use its truth). Every count scales with `scale`."""
    g = Gen(seed, days, now)

    def n(x):
        return max(3, int(round(x * scale)))

    hosting = [('45.86.%d' % i, 64600 + i % 4) for i in range(12)]
    g.customers(n(2400))
    g.vpn(n(220), hosting)
    g.nat(n(240))
    g.old_browser(n(30))
    g.watched(n(60))
    g.onepage(n(3000))
    g.captcha_net(n(40))
    g.blocklist(n(50))
    g.block_rule(n(45))
    labelled_slow = g.slow(n(36), 'slow_hp', SLOW_UA, [('45.86.1', 64601), ('45.86.2', 64602), ('45.86.3', 64603)], hp_share=0.35)
    g.slow(n(30), 'slow_hp', CHROME % 140, [('104.28.7', 64604), ('104.28.9', 64604)], hp_share=0.4, xhr_share=0.5)
    g.slow(n(80), 'slow_quiet', CHROME % 139, [('95.217.4', 64605), ('95.217.8', 64605), ('95.217.12', 64605)], first_day=2.0)
    g.honeypot(n(45))
    g.fake_crawler(n(12))
    g.write(out)
    with open(os.path.join(out, 'ground-truth.txt'), 'w') as fh:
        fh.write('# manual labels\n' + ''.join('%s,1\n' % d for d in labelled_slow[:3]))
    return g


def main():
    ap = argparse.ArgumentParser(description='Synthetic logs for the bot classifier.')
    ap.add_argument('--out', required=True)
    ap.add_argument('--scale', type=float, default=1.0)
    ap.add_argument('--seed', type=int, default=1)
    ap.add_argument('--days', type=int, default=7)
    args = ap.parse_args()
    g = build(args.out, args.scale, args.seed, args.days)
    decisions = sum(1 for _ts, line in g.rows if '"o":1' not in line)
    print('%d requests, %d identities (%d bot, %d human) in %s' % (
        decisions, len(g.truth), sum(1 for c, _s in g.truth.values() if c == 'bot'),
        sum(1 for c, _s in g.truth.values() if c == 'human'), args.out))


if __name__ == '__main__':
    main()
