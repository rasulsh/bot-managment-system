"""The classifier label source 'owner_rule': what the shop owner's own blocks say about an identity.

A bot label comes from an identity that matched
  * an ENFORCED access rule whose action is block, or
  * an enforced entry of a manual IP block list (lists/lists.json, type block; a list a feed keeps is never used), or
  * an enforced CAPTCHA rule that hardly anybody solves (under CAPTCHA_MAX_SOLVE_RATE of at least CAPTCHA_MIN_SHOWN clients it
    was shown to in the window),
and that never solved a CAPTCHA. Basket and checkout requests clear nobody (2026.12.32): any bot can send them. Monitored rules
and lists (SH_RULE:, SH_IPL_) never count. Operator labels win over it (labels.bot_label_source). An identity that matched a
block and also placed an order (labels.purchased) is evidence both ways: it gets no label (unless it flooded the basket).

The same matches, membership of a suspicious group (one User-Agent on one network or in one foreign country that walks the
catalogue from many addresses: the Traffic page's rule, panel/insights.php gp_group_sus, counted over the training window) and
a basket flood (panel/insights.php gp_basket_flood: FLOOD_MINUTE "add to basket" requests within a minute, or FLOOD_TEN_MINUTES
within ten, from one address and User-Agent) keep an identity from being labelled HUMAN, for a solved JS check and for a
purchase alike.

Everything here is collected in one streaming pass over the window's rows (Facts.add_row), before the labels are derived.
The rules are read as they are now (guard/rules.json): a rule deleted or turned into another action since its hit no longer
counts.
"""

import ipaddress
import json
import os
import re

from analyzer import confirm as confirm_mod
from analyzer import geo as geo_mod
from analyzer import iplist as iplist_mod
from analyzer import labels as labels_mod
from analyzer import wouldact as wouldact_mod

CAPTCHA_MAX_SOLVE_RATE = 0.05
CAPTCHA_MIN_SHOWN = 20          # fewer clients shown a rule's CAPTCHA: its solve rate says nothing, the rule gives no label
AUTOPILOT_RULE = 'rule:ap-'     # panel/autopilot.php gp_ap_rule_make()
FEED_PREFIX = 'feed-'           # panel/feeds.php gp_feed_list_id()

# panel/insights.php: GP_GROUPS_SUS_ADDRESSES, _SHARE, _NEW and GP_FLOOD_MINUTE, _TEN_MINUTES
SUS_ADDRESSES = 50
SUS_SHARE = 0.9
SUS_NEW = 0.8
FLOOD_MINUTE = 15
FLOOD_TEN_MINUTES = 40
SET_CAP = 20000

_CART_ADD_ROUTE = re.compile(r'(^|/)(cart|basket)[/.|]add$', re.I)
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


class _Group(object):
    __slots__ = ('ips', 'visits', 'shop', 'pages', 'good', 'nets')

    def __init__(self):
        self.ips, self.pages, self.nets = set(), set(), {}
        self.visits = self.shop = self.good = 0

    def suspicious(self):
        return (self.good == 0 and len(self.ips) >= SUS_ADDRESSES and self.shop >= SUS_ADDRESSES and self.shop >= SUS_SHARE * self.visits
                and len(self.pages) >= SUS_NEW * min(self.shop, SET_CAP))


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
                 main_country='', one_ua=None):
        self.actions = wouldact_mod.load_rule_actions() if rule_actions is None else dict(rule_actions)
        self.one_ua = wouldact_mod.one_ua_rules() if one_ua is None else set(one_ua)      # rules that name one exact User-Agent
        self.lists = manual_block_lists(lists_dir)
        self.sections = tuple(sections)
        self.solved, self.shown = set(), {}
        self.marks = confirm_mod.Marks()                                   # set_marks(): the shop's verified payments
        self.flooders, self._adds = set(), {}
        self.groups = {}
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
        basket = uses_basket(row)
        if cart_add(row) and (client in self._adds or len(self._adds) < SET_CAP):
            times = self._adds.setdefault(client, [])
            if len(times) < SET_CAP:
                times.append(labels_mod._ts(row))
        rs = row.get('rs')
        if rs and row.get('cap') == 'show':
            for reason in rs:
                if isinstance(reason, str) and reason.startswith('RULE:') and self.actions.get(reason[5:]) == 'captcha':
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
        keys = ([(uah, 'n', asn)] if asn else []) + ([(uah, 'c', cc)] if cc else [])
        for key in keys:
            g = self.groups.get(key)
            if g is None:
                g = self.groups[key] = _Group()
            if len(g.ips) < SET_CAP:
                g.ips.add(ip)
            if section or not basket:       # basket and checkout pages are left out of the share of catalogue pages
                g.visits += 1
            if section:
                g.shop += 1
                if len(g.pages) < SET_CAP:
                    g.pages.add(hash(page))
            if str(row.get('botv') or '') == 'ok' or row.get('act') == 'allow_bot':
                g.good += 1
            if key[1] == 'c' and asn:
                g.nets[asn] = g.nets.get(asn, 0) + 1

    def finish(self):
        self.marks.finish()
        self.low_solve = set(rid for rid, shown in self.shown.items()
                             if len(shown) >= CAPTCHA_MIN_SHOWN and float(len(shown & self.solved)) / len(shown) < CAPTCHA_MAX_SOLVE_RATE)
        self.flooders = set(client for client, times in self._adds.items() if basket_flood(times))
        self._adds = {}
        if not self.main_set:
            self.main_cc = automatic_main_country(self._cc_days)
        self._cc_days = {}
        for (uah, kind, where), g in self.groups.items():
            if not g.suspicious():
                continue
            if kind == 'n':
                self.sus_net.add((uah, where))
            elif where != self.main_cc and len(g.nets) >= 2 and max(g.nets.values()) < SUS_SHARE * sum(g.nets.values()):
                self.sus_cc.add((uah, where))
        self.groups = {}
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
                    if action == 'block' or (action == 'captcha' and rid in self.low_solve):
                        out.add('rule:' + rid)
                elif reason.startswith('IPL_BLOCK:') and reason[10:] in self.lists:
                    out.add('list:' + reason[10:])
        return sorted(out)

    def engaged(self, rows):
        """Solved a CAPTCHA: by its own rows or by its address and User-Agent. Nothing a bot can simply request counts."""
        return any(row.get('cap') == 'ok' or row.get('tl') == 'c' or client_of(row) in self.solved for row in rows)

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
