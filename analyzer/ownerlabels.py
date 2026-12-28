"""The classifier label source 'owner_rule': what the shop owner's own blocks say about an identity.

A bot label comes from an identity that matched
  * an ENFORCED access rule whose action is block, or
  * an enforced entry of a manual IP block list (lists/lists.json, type block; a list a feed keeps is never used), or
  * an enforced CAPTCHA rule that hardly anybody solves (under CAPTCHA_MAX_SOLVE_RATE of at least CAPTCHA_MIN_SHOWN clients it
    was shown to in the window),
and that never solved a CAPTCHA. Basket and checkout requests clear nobody (2026.12.32): any bot can send them. Monitored rules
and lists (SH_RULE:, SH_IPL_) never count. Operator labels win over it (labels.bot_label_source). An identity that matched a
block and also placed an order (labels.purchased) is evidence both ways: it gets no label (unless it flooded the basket).

The same matches, membership of a suspicious group (one User-Agent on one network or in one foreign country that opens
far more different pages than the shop's other visitors do in as many page views, or that hardly ever passes the check: the
Groups page's rule, panel/insights.php gp_group_sus, counted over the training window) and
a basket flood (panel/insights.php gp_basket_flood: FLOOD_MINUTE "add to basket" requests within a minute, or FLOOD_TEN_MINUTES
within ten, from one address and User-Agent) keep an identity from being labelled HUMAN, for a solved JS check and for a
purchase alike.

Everything here is collected in one streaming pass over the window's rows (Facts.add_row), before the labels are derived.
The rules are read as they are now (guard/rules.json): a rule deleted or turned into another action since its hit no longer
counts.
"""

import ipaddress
import json
import math
import os
import re
import zlib

from analyzer import confirm as confirm_mod
from analyzer import geo as geo_mod
from analyzer import iplist as iplist_mod
from analyzer import labels as labels_mod
from analyzer import wouldact as wouldact_mod

CAPTCHA_MAX_SOLVE_RATE = 0.05
CAPTCHA_MIN_SHOWN = 20          # fewer clients shown a rule's CAPTCHA: its solve rate says nothing, the rule gives no label
AUTOPILOT_RULE = 'rule:ap-'     # panel/autopilot.php gp_ap_rule_make()
FEED_PREFIX = 'feed-'           # panel/feeds.php gp_feed_list_id()

# panel/insights.php: GP_GROUPS_SUS_ADDRESSES, _SHARE, _REPEATS, _CHANCE, _CHANCE_ODD, _PASSED, _FEW, GP_BASE_VISITORS, _VIEWS, _PER_VISITOR
# and GP_FLOOD_MINUTE, _TEN_MINUTES
SUS_ADDRESSES = 50
SUS_SHARE = 0.9
SUS_REPEATS = 0.5
SUS_CHANCE = 0.001
SUS_CHANCE_ODD = 0.005
SUS_PASSED = 0.2
SUS_FEW = 0.5
BASE_VISITORS = 50
BASE_VIEWS = 200
BASE_PER_VISITOR = 30
MAX_CLIENTS = 200000            # visitors remembered for the groups
FLOOD_MINUTE = 15
FLOOD_TEN_MINUTES = 40
SET_CAP = 20000

_CART_ADD_ROUTE = re.compile(r'(^|/)(cart|basket)[/.|]add$', re.I)
_AD = re.compile(r'(^|&)(fbclid|gclid|igshid|igsh|yclid|ttclid|msclkid|utm_[a-z]+)=')      # panel/insights.php GP_V_AD
_CART_ADD_PATH = re.compile(r'/(cart|basket)/add(/|$)', re.I)

SHOP_ROUTES = ('checkout', 'newcheckout', 'payment')


def manual_block_lists(lists_dir=None):
    """The ids of the IP block lists an operator keeps by hand. Never raises."""
    lists_dir = lists_dir or iplist_mod.default_dir()
    feeds = set()
    try:
        with open(os.path.join(lists_dir, 'feeds.json'), 'r') as handle:
            for feed in (json.load(handle).get('feeds') or []):
                if isinstance(feed, dict) and feed.get('id'):
                    feeds.add(FEED_PREFIX + str(feed['id']))
    except Exception:
        pass
    return set(item['id'] for item in iplist_mod.read_meta(lists_dir)
               if item['type'] == 'block' and item['id'] not in feeds and not item['id'].startswith(FEED_PREFIX))


def client_of(row):
    """Address and User-Agent: what stays the same before and after a client is given a device id."""
    return '%s|%s' % (row.get('ip') or '', row.get('uah') or '')


def solved_codes(row):
    """The codes of the CAPTCHA types a row proves solved: what its pass holds (tt), and the type just solved. 'u' also for the built-in
    puzzle that this server gave in place of u ('ufs'), not for one the browser asked for ('ubs')."""
    out = set(c[0] for c in str(row.get('tt') or '').split(',') if len(c) == 1 or c[1:2] == 'f')
    if row.get('cap') == 'ok' and not str(row.get('cfb') or '').startswith('b') and row.get('cty') in wouldact_mod.CAPTCHA_CODES:
        out.add(wouldact_mod.CAPTCHA_CODES[row['cty']])
    return out


def asked_type(row, typed):
    """The code of the CAPTCHA type this client is asked for by name: by an enforced rule about it (typed: rule id -> code), or by a
    temporary decision (cta). '' = none."""
    if row.get('cta'):
        return str(row['cta'])
    for reason in row.get('rs') or ():
        if isinstance(reason, str) and reason.startswith('RULE:') and reason[5:] in typed:
            return typed[reason[5:]]
    return ''


def uses_basket(row):
    """Whether the request is the basket, the checkout or a payment page (by route, _route_ or path)."""
    p, q = str(row.get('p') or ''), str(row.get('q') or '')
    if not any(word in q or word in p for word in ('cart', 'checkout', 'payment')):
        return bool(row.get('cks') or row.get('buy'))       # a spooled row has its marks instead of its query
    for route in labels_mod.row_routes(row):
        segs = route.split('/')
        if segs[0] == 'cart' or (len(segs) >= 2 and (segs[0] in SHOP_ROUTES or segs[:2] == ['common', 'cart'] and segs[-1] == 'add')):
            return True
        if len(segs) == 1 and segs[0] == 'checkout':
            return True
    return bool(row.get('cks') or row.get('buy'))


def cart_add(row):
    """Whether the request puts something in the basket (panel/insights.php gp_cart_add)."""
    p, q = str(row.get('p') or ''), str(row.get('q') or '')
    low = (p + ' ' + q).lower()
    if 'cart' not in low and 'basket' not in low:
        return False
    if any(_CART_ADD_ROUTE.search(labels_mod.query_param(q, name).strip('/')) for name in ('route', '_route_')):
        return True
    return bool(_CART_ADD_PATH.search(labels_mod.unquote(p)))


def basket_flood(times):
    """Whether one visitor's "add to basket" requests at these unix times (any order) are a flood (gp_basket_flood)."""
    times = sorted(times)
    for count, span in ((FLOOD_MINUTE, 60), (FLOOD_TEN_MINUTES, 600)):
        for i in range(count - 1, len(times)):
            if times[i] - times[i - count + 1] <= span:
                return True
    return False


def _page(p, q, sections):
    """(section or '', page key) of one page request, like gp_page_section / gp_page_key."""
    have = {}
    for part in q.split('&'):
        name, eq, value = part.partition('=')
        if eq and value:
            have[name] = value
    route = have.get('route', '')
    path = p.strip('/').lower()
    section = ''
    for name in sections:
        sec = name.lower()
        if path == sec or path.startswith(sec + '/') or route.lower().startswith(sec + '/'):
            section = name
            break
    if route:
        if 'product_id' in have:
            return section, 'product_id=' + have['product_id']
        return section, '&'.join([route] + ['%s=%s' % (k, have[k]) for k in ('path', 'manufacturer_id', 'search', 'page') if k in have])
    return section, path + ''.join('&%s=%s' % (k, have[k]) for k in ('product_id', 'id', 'page') if k in have)


def expected_pages(freq, m):
    """How many different pages are expected among m page views drawn from these (gp_expected_pages). freq: {times opened: pages}."""
    n = sum(times * pages for times, pages in freq.items())
    if m >= n:
        return float(sum(freq.values()))
    out = 0.0
    for times, pages in freq.items():
        none = 1.0
        for i in range(times):
            none *= max(0, n - m - i) / float(n - i)
            if none <= 1e-12:
                break
        out += pages * (1 - none)
    return out


def repeats_chance(r, mean, own):
    """The chance of at most r repeats where mean are expected; own: the share of the baseline used (gp_repeats_chance)."""
    if mean <= 0:
        return 1.0
    own = max(0.001, own)
    k = mean / own
    log = -k * math.log(1 + own)
    total = math.exp(log)
    for i in range(1, r + 1):
        log += math.log((k + i - 1) / i * own / (1 + own))
        total += math.exp(log)
    return min(1.0, total)


def group_sign(g, base):
    """Why a group is suspicious: 'walk', 'check' or '' (gp_group_sus, 2026.12.38). g: {'good', 'ips', 'visits' (basket and checkout
    aside), 'shop', 'passed', 'failed', 'freq'}; base: baseline(), None when too few other visitors are known: then nothing is."""
    if g['good'] or g['ips'] < SUS_ADDRESSES or g['shop'] < SUS_ADDRESSES or g['shop'] < SUS_SHARE * g['visits']:
        return ''
    n = sum(times * pages for times, pages in g['freq'].items())
    if base is None or n < 1:
        return ''
    m = min(n, base['views'] // 2)
    own = m / float(base['views'])
    got, usual = expected_pages(g['freq'], m), expected_pages(base['freq'], m)
    r, mean = m - got, m - usual
    known = g['passed'] + g['failed']
    odd = g['shop'] / float(g['ips']) <= base['each'] / 2 or (2 * known >= g['ips'] and 2 * g['passed'] < known)
    if r <= SUS_REPEATS * mean and repeats_chance(int(math.ceil(r - 1e-6)), mean, own) <= (SUS_CHANCE_ODD if odd else SUS_CHANCE):
        return 'walk'
    return 'check' if got > SUS_FEW * usual and 2 * known >= g['ips'] and g['passed'] <= SUS_PASSED * known else ''


def _counts(values):
    out = {}
    for v in values:
        out[v] = out.get(v, 0) + 1
    return out


def baseline(people, skip):
    """How the shop's other visitors read: {'visitors', 'views', 'each', 'freq'}, or None when there are too few (gp_groups_baseline).
    people: (client, its group keys, its pages) of those who passed the check; skip: the groups that are judged. Nobody of those counts,
    and of any other group at most SUS_ADDRESSES visitors do, so no group moves the line it is measured by."""
    visitors, seen, of = 0, {}, {}
    for client, keys, pages in sorted(people, key=lambda x: (zlib.crc32(x[0].encode('utf-8', 'replace')), x[0])):
        if any(key in skip for key in keys):
            continue
        of[keys[0]] = of.get(keys[0], 0) + 1
        if of[keys[0]] > SUS_ADDRESSES:
            continue
        visitors += 1
        for page in pages:
            seen[page] = seen.get(page, 0) + 1
    views = sum(seen.values())
    if visitors < BASE_VISITORS or views < BASE_VIEWS:
        return None
    return {'visitors': visitors, 'views': views, 'each': views / float(visitors), 'freq': _counts(seen.values())}


class _Client(object):
    """One address and User-Agent over the window: a page it opened is one page view, however often the check or a reload repeats it."""
    __slots__ = ('uah', 'asn', 'cc', 'passed', 'asked', 'good', 'pages', 'plain')

    def __init__(self, uah):
        self.uah, self.asn, self.cc = uah, 0, ''
        self.passed = self.asked = self.good = False
        self.pages, self.plain = [], []           # crc32 of the product and category pages; plain: not opened from an advertisement

    def add(self, name, page, salt):
        """A heavy reader counts with BASE_PER_VISITOR pages, chosen by address and page and not by the order they were opened in."""
        pages = getattr(self, name)
        if page not in pages:
            pages.append(page)
            if len(pages) > 2 * BASE_PER_VISITOR:
                setattr(self, name, self.some(pages, salt))

    @staticmethod
    def some(pages, salt):
        if len(pages) <= BASE_PER_VISITOR:
            return pages
        return sorted(pages, key=lambda x: (zlib.crc32(('%s:%d' % (salt, x)).encode('utf-8', 'replace')), x))[:BASE_PER_VISITOR]

    def keys(self):
        return ([(self.uah, 'n', self.asn)] if self.asn else []) + ([(self.uah, 'c', self.cc)] if self.cc else [])


class _Group(object):
    __slots__ = ('ips', 'visits', 'shop', 'good', 'nets', 'passed', 'failed', 'seen')

    def __init__(self):
        self.nets, self.seen = {}, {}
        self.ips = self.visits = self.shop = self.good = self.passed = self.failed = 0


def small_network(ip):
    """The /24 of an IPv4 address or the /48 of an IPv6 one (an IPv4 address written as IPv6 is IPv4); None for no address."""
    try:
        addr = ipaddress.ip_address(ip)
    except ValueError:
        return None
    if addr.version == 6 and addr.ipv4_mapped is not None:
        addr = addr.ipv4_mapped
    return (addr.version, int(addr) >> (addr.max_prefixlen - (24 if addr.version == 4 else 48)))


def automatic_main_country(by_day):
    """The country that brings the most different small networks on a typical day, or ''. by_day: {day: {country: set of
    small_network}}, days counted from the epoch (UTC). Of the newest 8 days (the window's 7 x 24 h), the median (the lower one) of
    each country's daily counts, then their sum. A burst on one or two days moves no median, many addresses of one network are one, and
    neither the User-Agent nor the basket is looked at (2026.12.32). Mirrors panel/insights.php gp_main_country()."""
    if not by_day:
        return ''
    newest = max(by_day)
    days = [d for d in by_day if d >= newest - 7]
    best, main = None, ''
    for cc in sorted(set(c for d in days for c in by_day[d])):
        counts = sorted(len(by_day[d].get(cc, ())) for d in days)
        rank = (counts[(len(counts) - 1) // 2], sum(counts))
        if best is None or rank > best:
            best, main = rank, cc
    return main


class Facts(object):
    """What the whole window says that one identity's rows cannot: which clients solved a CAPTCHA or flooded the basket, how
    often each CAPTCHA rule was solved, and which groups are suspicious."""

    def __init__(self, rule_actions=None, lists_dir=None, asn_path=None, country_path=None, sections=('product', 'category'),
                 main_country='', one_ua=None, rule_types=None):
        self.actions = wouldact_mod.load_rule_actions() if rule_actions is None else dict(rule_actions)
        self.one_ua = wouldact_mod.one_ua_rules() if one_ua is None else set(one_ua)      # rules that name one exact User-Agent
        self.lists = manual_block_lists(lists_dir)
        self.sections = tuple(sections)
        self.solved, self.shown = set(), {}
        self.typed = wouldact_mod.typed_client_rules() if rule_types is None else dict(rule_types)   # rules about a client that name a CAPTCHA type
        self.types, self.asked = {}, {}                                    # client -> solved codes; client -> codes of the types it is asked for
        self.marks = confirm_mod.Marks()                                   # set_marks(): the shop's verified payments
        self.flooders, self._adds = set(), {}
        self.groups, self._clients = {}, {}
        self.low_solve, self.sus_net, self.sus_cc = set(), set(), set()
        self.main_cc, self.main_set = main_country, bool(main_country)     # set in the panel, else chosen by finish()
        self._cc_days = {}                                                 # day -> country -> small networks of served page views
        self._geo = {}
        self._asn = self._load(asn_path or os.path.join(geo_mod.default_dir(), 'asn.bin'))
        self._cc = self._load(country_path or os.path.join(geo_mod.default_dir(), 'country.bin'))

    @staticmethod
    def _load(path):
        try:
            with open(path, 'rb') as handle:
                return handle.read()
        except (IOError, OSError):
            return None

    def _lookup(self, row):
        """(asn, country) of a row: what the guard logged, else the compiled GeoIP files; 0 / '' when unknown."""
        asn, cc = row.get('asn') or 0, row.get('cc') or ''
        if asn and cc:
            return asn, cc
        ip = str(row.get('ip') or '')
        hit = self._geo.get(ip)
        if hit is None:
            hit = [0, '']
            for i, data in enumerate((self._asn, self._cc)):
                if data is not None and ip:
                    try:
                        hit[i] = geo_mod.lookup(data, ip) or hit[i]
                    except Exception:
                        pass
            if len(self._geo) < 200000:
                self._geo[ip] = hit
        return asn or hit[0], cc or hit[1]

    def set_marks(self, rows):
        """The window's mark lines (confirm.read_marks), before the first add_row."""
        self.marks = confirm_mod.Marks(rows)

    def add_row(self, row):
        """One row of the window, WITH its query (before labels.mark_purchase drops it)."""
        self.marks.add_row(row)
        client = client_of(row)
        if row.get('cap') == 'ok' or row.get('tl') == 'c':
            self.solved.add(client)
            self.types.setdefault(client, set()).update(solved_codes(row))
        asked = asked_type(row, self.typed)
        if asked:
            self.asked.setdefault(client, set()).add(asked)
        basket = uses_basket(row)
        if row.get('tok') == 'v' or row.get('act') == 'token_issued':       # who passed the check; the answer itself is no page view
            c = self._client(client, row)
            if c is not None:
                c.passed = True
        if cart_add(row) and (client in self._adds or len(self._adds) < SET_CAP):
            times = self._adds.setdefault(client, [])
            if len(times) < SET_CAP:
                times.append(labels_mod._ts(row))
        rs = row.get('rs')
        if rs and row.get('cap') == 'show':
            for reason in rs:
                if isinstance(reason, str) and reason.startswith('RULE:') and str(self.actions.get(reason[5:]) or '').startswith('captcha'):
                    self.shown.setdefault(reason[5:], set()).add(client)
        if int(row.get('aj') or 0) == 1 or row.get('m') not in (None, 'GET', 'HEAD') or int(row.get('hp') or 0) == 1:
            return
        asn, cc = self._lookup(row)
        if not asn and not cc:
            return
        ip, uah = str(row.get('ip') or ''), str(row.get('uah') or '')
        if cc and not self.main_set and labels_mod.row_served(row):
            net = small_network(ip)
            if net is not None:
                seen = self._cc_days.setdefault(int(labels_mod._ts(row) // 86400), {}).setdefault(cc, set())
                if len(seen) < SET_CAP:
                    seen.add(net)
        section, page = _page(str(row.get('p') or ''), str(row.get('q') or ''), self.sections)
        c = self._client(client, row)
        if c is not None:
            c.asn, c.cc = asn or c.asn, cc or c.cc
            if row.get('act') in ('challenge', 'mint_limited'):
                c.asked = True
            if str(row.get('botv') or '') == 'ok' or row.get('act') == 'allow_bot':
                c.good = True
            if section:
                no = zlib.crc32(page.encode('utf-8', 'replace'))
                c.add('pages', no, client)
                if not _AD.search(str(row.get('q') or '')):
                    c.add('plain', no, client)
        for key in ([(uah, 'n', asn)] if asn else []) + ([(uah, 'c', cc)] if cc else []):
            g = self.groups.get(key)
            if g is None:
                g = self.groups[key] = _Group()
            if section or not basket:       # basket and checkout pages are left out of the share of catalogue pages
                g.visits += 1
            if key[1] == 'c' and asn:
                g.nets[asn] = g.nets.get(asn, 0) + 1
            if section:
                g.shop += 1

    def _client(self, client, row):
        c = self._clients.get(client)
        if c is None and len(self._clients) < MAX_CLIENTS:
            c = self._clients[client] = _Client(str(row.get('uah') or ''))
        return c

    def _suspicious_groups(self):
        """(network groups, country groups) that gp_group_sus calls suspicious: every group is counted from its visitors."""
        people = []
        for client, c in self._clients.items():
            keys = c.keys()
            for key in keys:
                g = self.groups.get(key)
                if g is None:
                    continue
                g.ips += 1
                g.good += c.good
                g.passed += c.passed
                g.failed += c.asked and not c.passed
                for page in c.some(c.pages, client):
                    g.seen[page] = g.seen.get(page, 0) + 1
            if keys and c.passed and c.plain and not c.good and client not in self.flooders:
                people.append((client, keys, c.some(c.plain, client)))
        judged = {}
        for key, g in self.groups.items():
            kind, where = key[1:]
            if kind == 'c' and (where == self.main_cc or len(g.nets) < 2 or max(g.nets.values()) >= SUS_SHARE * sum(g.nets.values())):
                continue
            if not g.good and g.ips >= SUS_ADDRESSES and g.shop >= SUS_ADDRESSES and g.shop >= SUS_SHARE * g.visits:
                judged[key] = g
        base = baseline(people, judged) if judged else None
        sus = [key for key, g in judged.items() if group_sign({
            'good': g.good, 'ips': g.ips, 'visits': g.visits, 'shop': g.shop, 'passed': g.passed, 'failed': g.failed,
            'freq': _counts(g.seen.values())}, base)]
        return set((uah, w) for uah, kind, w in sus if kind == 'n'), set((uah, w) for uah, kind, w in sus if kind == 'c')

    def finish(self):
        self.marks.finish()
        # Once a rule or a temporary decision asks a client for one type, its solves of other types say nothing (2026.12.39): that is the bot
        # which learned them. A puzzle given because the browser said "it does not load" is no solve of the type either.
        self.solved = set(c for c in self.solved if c not in self.asked or self.asked[c] & self.types.get(c, set()))
        self.low_solve = set(rid for rid, shown in self.shown.items()
                             if len(shown) >= CAPTCHA_MIN_SHOWN and float(len(shown & self.solved)) / len(shown) < CAPTCHA_MAX_SOLVE_RATE)
        self.flooders = set(client for client, times in self._adds.items() if basket_flood(times))
        self._adds = {}
        if not self.main_set:
            self.main_cc = automatic_main_country(self._cc_days)
        self._cc_days = {}
        self.sus_net, self.sus_cc = self._suspicious_groups()
        self.groups, self._clients = {}, {}
        return self

    # ---------------------------------------------------------------------------------------------------- per identity

    def matches(self, rows):
        """The blocks of the owner that an identity's rows matched: sorted ['list:<id>', 'rule:<id>']."""
        out = set()
        for row in rows:
            for reason in row.get('rs') or ():
                if not isinstance(reason, str):
                    continue
                if reason.startswith('RULE:'):
                    rid = reason[5:]
                    action = self.actions.get(rid)
                    if action == 'block' or (str(action or '').startswith('captcha') and rid in self.low_solve):
                        out.add('rule:' + rid)
                elif reason.startswith('IPL_BLOCK:') and reason[10:] in self.lists:
                    out.add('list:' + reason[10:])
        return sorted(out)

    def engaged(self, rows):
        """Solved a CAPTCHA: by its own rows or by its address and User-Agent. Nothing a bot can simply request counts."""
        for row in rows:
            client = client_of(row)
            if client in self.solved or (client not in self.asked and (row.get('cap') == 'ok' or row.get('tl') == 'c')):
                return True
        return False

    def suspicious(self, rows):
        if not self.sus_net and not self.sus_cc:
            return False
        for row in rows:
            uah = str(row.get('uah') or '')
            asn, cc = self._lookup(row)
            if (uah, asn) in self.sus_net or (uah, cc) in self.sus_cc:
                return True
        return False

    def about(self, rows):
        """What labels.bot_label_source needs to know about one identity: {'matches', 'campaign' (the matched
        rules that name one exact User-Agent, for classifier.identity_links), 'owner_bot', 'no_human', 'flooder', 'connected' (the shop sends marks), 'confirmed' (and this identity is a confirmed customer)}."""
        flooder = any(client_of(r) in self.flooders for r in rows)
        matches = self.matches(rows)
        trusted = any(str(r.get('ovr') or '') == 'allow' or 'STAFF' in (r.get('rs') or ()) for r in rows)
        # A rule Autopilot made is not the owner's judgement: what it met becomes a label once it has held (labels.load_autopilot).
        owned = [m for m in matches if not m.startswith(AUTOPILOT_RULE)]
        return {'matches': matches,
                'campaign': [m for m in matches if m.startswith('rule:') and m[5:] in self.one_ua],
                'owner_bot': bool(owned) and not trusted and not self.engaged(rows),
                'no_human': bool(matches) or flooder or self.suspicious(rows),
                'flooder': flooder,
                'connected': self.marks.connected,
                'confirmed': self.marks.connected and self.marks.confirmed(rows)}
