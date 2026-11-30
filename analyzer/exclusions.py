"""Monitoring exclusions: what the dashboard snapshot leaves out (panel: Settings -> Monitoring).

The same definition as panel/monitor.php (gp_monitor_row_categories), tested against the same rows. A row falls in up to five categories:
  panel    its path is the admin panel's URL prefix (written by the panel into <log_dir>/.panel-prefix)
  exempt   act exempt (payment callbacks, APIs: the guard let them through untouched)
  allow    the request's address was in an allow list: IPL_ALLOW:<id> (an ENFORCED list) or, when ids are picked, those lists whether
           monitor or enforced (SH_IPL_ALLOW:<id> too)
  server   the client address is one of the server's own addresses (found by PHP, see gv_server_addresses) or the operator's extra ones
  crawler  a verified crawler (botv ok, or act allow_bot)
The selected categories are hidden from the snapshot's numbers; the snapshot says how many rows were hidden, so nothing is lost silently.
Nothing here changes a decision, a log row or a verdict.
"""

import ipaddress

CATEGORIES = ('panel', 'exempt', 'allow', 'server', 'crawler')

# Mirror of gv_monitor_defaults() in guard/guard.php (analyzer/selftest.py compares the two).
DEFAULTS = {'hide_panel': True, 'hide_exempt': False, 'hide_allow': True, 'allow_lists': [], 'hide_server': True,
            'server_ips': [], 'hide_crawlers': False, 'logs_default': False}

SELECT_KEYS = (('hide_panel', 'panel'), ('hide_exempt', 'exempt'), ('hide_allow', 'allow'), ('hide_server', 'server'), ('hide_crawlers', 'crawler'))


def _networks(items):
    out = []
    for item in items or []:
        try:
            out.append(ipaddress.ip_network(str(item), strict=False))
        except ValueError:
            continue
    return out


class Exclusions(object):
    """The selection, prepared once. `Exclusions.disabled()` hides nothing."""

    def __init__(self, monitor=None, prefix='', server_addresses=None):
        cfg = dict(DEFAULTS)
        for key, default in DEFAULTS.items():
            if monitor and key in monitor:
                value = monitor[key]
                if isinstance(default, bool):
                    cfg[key] = value if isinstance(value, bool) else str(value).lower() in ('1', 'true', 'yes', 'on')
                elif isinstance(value, list):
                    cfg[key] = [str(v) for v in value]
        self.select = tuple(cat for key, cat in SELECT_KEYS if cfg[key])
        self.prefix = str(prefix or '').strip().rstrip('/')
        self.lists = tuple(cfg['allow_lists'])
        self.exact = set()
        self.ranges = []
        for text in list(cfg['server_ips']) + list(server_addresses or []):
            text = str(text).strip()
            if not text:
                continue
            if '/' in text:
                self.ranges.extend(_networks([text]))
            else:
                try:
                    self.exact.add(ipaddress.ip_address(text))
                except ValueError:
                    continue
        self.fingerprint_text = '|'.join([','.join(self.select), self.prefix, ','.join(sorted(self.lists)),
                                          ','.join(sorted(str(a) for a in self.exact)), ','.join(sorted(str(n) for n in self.ranges))])

    @classmethod
    def disabled(cls):
        return cls({'hide_panel': False, 'hide_exempt': False, 'hide_allow': False, 'hide_server': False, 'hide_crawlers': False})

    def fingerprint(self):
        """A short stamp of the selection: a closed day's summary written under another selection is rebuilt (analyzer/ingest.py)."""
        import zlib
        return '%08x' % (zlib.crc32(self.fingerprint_text.encode('utf-8')) & 0xffffffff)

    def categories(self, row):
        """Every category the row falls in, whether or not it is selected. Pure."""
        out = []
        path = str(row.get('p') or '')
        if self.prefix and (path == self.prefix or path.startswith(self.prefix + '/')):
            out.append('panel')
        if str(row.get('act') or '') == 'exempt':
            out.append('exempt')
        for reason in (row.get('rs') or []):
            if not isinstance(reason, str):
                continue
            if reason.startswith('IPL_ALLOW:') or reason.startswith('SH_IPL_ALLOW:'):
                ident = reason.split(':', 1)[1]
                enforced = reason.startswith('IPL_')
                if (ident in self.lists) if self.lists else enforced:
                    out.append('allow')
                    break
        ip = str(row.get('ip') or '')
        if ip and (self.exact or self.ranges):
            try:
                addr = ipaddress.ip_address(ip)
            except ValueError:
                addr = None
            if addr is not None and (addr in self.exact or any(addr in net for net in self.ranges if net.version == addr.version)):
                out.append('server')
        if str(row.get('botv') or '') == 'ok' or str(row.get('act') or '') == 'allow_bot':
            out.append('crawler')
        return out

    def hidden(self, row):
        """The first SELECTED category the row falls in, or '' when it is shown. Pure."""
        if not self.select:
            return ''
        for cat in self.categories(row):
            if cat in self.select:
                return cat
        return ''


def split(rows, excl):
    """(visible rows list, {category: count} of the hidden ones). Streams `rows`. Pure."""
    visible, hidden = [], {}
    if not excl.select:
        return list(rows), hidden
    for row in rows:
        why = excl.hidden(row)
        if why:
            hidden[why] = hidden.get(why, 0) + 1
        else:
            visible.append(row)
    return visible, hidden


def from_config(cfg):
    """The Exclusions the analyzer config asks for (cfg['monitor_settings'], cfg['server_addresses'], cfg['panel_prefix'] from the PHP dump)."""
    return Exclusions(cfg.get('monitor_settings') or {}, cfg.get('panel_prefix') or '', cfg.get('server_addresses') or [])
