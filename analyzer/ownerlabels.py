"""The classifier label source 'owner_rule': what the shop owner's own blocks say about an identity.

A bot label comes from an identity that matched
  * an ENFORCED access rule whose action is block, or
  * an enforced entry of a manual IP block list (lists/lists.json, type block; a list a feed keeps is never used), or
  * an enforced CAPTCHA rule that hardly anybody solves (under CAPTCHA_MAX_SOLVE_RATE of at least CAPTCHA_MIN_SHOWN clients it
    was shown to in the window),
and that never solved a CAPTCHA and never used the basket or checkout. Monitored rules and lists (SH_RULE:, SH_IPL_) never
count. Operator labels win over it (labels.bot_label_source).

The same matches, and membership of a suspicious group (one User-Agent on one network or in one foreign country that walks the
catalogue from many addresses and hardly ever reaches the basket: the Traffic page's rule, panel/insights.php gp_group_sus,
counted over the training window), keep an identity from being labelled HUMAN because it solved the JS check.

Everything here is collected in one streaming pass over the window's rows (Facts.add_row), before the labels are derived.
The rules are read as they are now (guard/rules.json): a rule deleted or turned into another action since its hit no longer
counts.
"""

import json
import os

from analyzer import geo as geo_mod
from analyzer import iplist as iplist_mod
from analyzer import labels as labels_mod
from analyzer import wouldact as wouldact_mod

CAPTCHA_MAX_SOLVE_RATE = 0.05
CAPTCHA_MIN_SHOWN = 20          # fewer clients shown a rule's CAPTCHA: its solve rate says nothing, the rule gives no label
FEED_PREFIX = 'feed-'           # panel/feeds.php gp_feed_list_id()

# panel/insights.php: GP_GROUPS_SUS_ADDRESSES, _SHARE, _NEW, _BUYERS
SUS_ADDRESSES = 50
SUS_SHARE = 0.9
SUS_NEW = 0.8
SUS_BUYERS = 0.01
SET_CAP = 20000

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
    __slots__ = ('ips', 'visits', 'shop', 'pages', 'shoppers', 'good', 'nets')

    def __init__(self):
        self.ips, self.pages, self.shoppers, self.nets = set(), set(), set(), {}
        self.visits = self.shop = self.good = 0

    def suspicious(self):
        return (self.good == 0 and len(self.ips) >= SUS_ADDRESSES and self.shop >= SUS_SHARE * self.visits and self.shop > 0
                and len(self.pages) >= SUS_NEW * min(self.shop, SET_CAP) and len(self.shoppers) < SUS_BUYERS * len(self.ips))


class Facts(object):
    """What the whole window says that one identity's rows cannot: which clients solved a CAPTCHA or used the basket, how
    often each CAPTCHA rule was solved, and which groups are suspicious."""

    def __init__(self, rule_actions=None, lists_dir=None, asn_path=None, country_path=None, sections=('product', 'category')):
        self.actions = wouldact_mod.load_rule_actions() if rule_actions is None else dict(rule_actions)
        self.lists = manual_block_lists(lists_dir)
        self.sections = tuple(sections)
        self.solved, self.basket, self.shown = set(), set(), {}
        self.groups = {}
        self.low_solve, self.sus_net, self.sus_cc = set(), set(), set()
        self.main_cc = ''
        self._cc_shoppers = {}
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

    def add_row(self, row):
        """One row of the window, WITH its query (before labels.mark_purchase drops it)."""
        client = client_of(row)
        if row.get('cap') == 'ok' or row.get('tl') == 'c':
            self.solved.add(client)
        basket = uses_basket(row)
        if basket:
            self.basket.add(client)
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
        if basket and cc:
            seen = self._cc_shoppers.setdefault(cc, set())
            if len(seen) < SET_CAP:
                seen.add(ip)
        section, page = _page(str(row.get('p') or ''), str(row.get('q') or ''), self.sections)
        keys = ([(uah, 'n', asn)] if asn else []) + ([(uah, 'c', cc)] if cc else [])
        for key in keys:
            g = self.groups.get(key)
            if g is None:
                g = self.groups[key] = _Group()
            if len(g.ips) < SET_CAP:
                g.ips.add(ip)
            g.visits += 1
            if section:
                g.shop += 1
                if len(g.pages) < SET_CAP:
                    g.pages.add(hash(page))
            if basket and len(g.shoppers) < SET_CAP:
                g.shoppers.add(ip)
            if str(row.get('botv') or '') == 'ok' or row.get('act') == 'allow_bot':
                g.good += 1
            if key[1] == 'c' and asn:
                g.nets[asn] = g.nets.get(asn, 0) + 1

    def finish(self):
        self.low_solve = set(rid for rid, shown in self.shown.items()
                             if len(shown) >= CAPTCHA_MIN_SHOWN and float(len(shown & self.solved)) / len(shown) < CAPTCHA_MAX_SOLVE_RATE)
        if self._cc_shoppers:
            self.main_cc = max(sorted(self._cc_shoppers), key=lambda c: len(self._cc_shoppers[c]))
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
        """Solved a CAPTCHA, or used the basket or checkout: by its own rows or by its address and User-Agent."""
        for row in rows:
            if row.get('cap') == 'ok' or row.get('tl') == 'c' or uses_basket(row):
                return True
            client = client_of(row)
            if client in self.solved or client in self.basket:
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
        """What labels.bot_label_source needs to know about one identity: {'matches', 'owner_bot', 'no_human'}."""
        matches = self.matches(rows)
        trusted = any(str(r.get('ovr') or '') == 'allow' or 'STAFF' in (r.get('rs') or ()) for r in rows)
        return {'matches': matches,
                'owner_bot': bool(matches) and not trusted and not self.engaged(rows),
                'no_human': bool(matches) or self.suspicious(rows)}
