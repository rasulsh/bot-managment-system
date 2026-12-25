"""Confirmed customers: the lines gv_confirm_customer() writes (guard/confirm.php, docs/16-ORDER-CONFIRMATION.md).

The shop calls it after the payment gateway has verified a payment on the server, so it is the one sign of a customer that no request
can produce. A line is {"o":1,"paid":1,"ts":…,"of":<request id>,"who":browser|server|staff} with, for who = browser only, the visitor's
"ip", "dev" (the guard's device id, '' when the request carried no token), "ua" and "uah".

WHICH VISITOR a browser mark is (panel/confirm.php mirrors this exactly):
  * the holder of the mark's device id;
  * the same address and User-Agent, on requests WITHOUT a device id, within ADDRESS_WINDOW_S of the mark;
  * a mark without a device id (a gateway that returns the customer by a cross-site POST) also takes the device id that address and
    User-Agent used in the BEFORE_S before it, when there is exactly one.
Two different device ids are never joined: many people share one address and one browser version.
Server and staff marks name no visitor. Order confirmation is "connected" when the window holds at least one browser mark.
"""

from __future__ import print_function

import json

from analyzer import logs as logs_mod

ADDRESS_WINDOW_S = 86400
BEFORE_S = 3600
MAX_MARKS = 50000


def is_mark(row):
    return isinstance(row, dict) and row.get('o') == 1 and row.get('paid') == 1


def read_marks(log_dir, window_days, today=None):
    """The mark lines of the last window_days of the log. Only lines that contain the key are parsed."""
    if today is None:
        today = logs_mod.day_of()
    out = []
    for offset in range(int(window_days)):
        day = today - logs_mod.datetime.timedelta(days=offset)
        for path, gz in logs_mod.day_files(log_dir, day):
            try:
                with logs_mod._open_text(path, gz) as handle:
                    for line in handle:
                        if '"paid":1' not in line:
                            continue
                        try:
                            row = json.loads(line)
                        except ValueError:
                            continue
                        if is_mark(row) and len(out) < MAX_MARKS:
                            out.append(row)
            except Exception:
                continue                  # a file that cannot be read gives no marks, as it gives no rows
    return out


def _text(row, key):
    value = row.get(key)
    return value if isinstance(value, str) else ''


def _ts(row):
    try:
        return float(row.get('ts') or 0)
    except (TypeError, ValueError):
        return 0.0


class Marks(object):
    """The window's marks. add_row() sees every decision row once, finish() closes, confirmed(rows) answers for one identity."""

    def __init__(self, marks=()):
        self.counts = {'browser': 0, 'server': 0, 'staff': 0}
        self._marks = []                  # browser marks: [ts, (ip, uah), dev, devices seen before it]
        for row in marks:
            who = _text(row, 'who')
            if who not in self.counts:
                continue
            self.counts[who] += 1
            if who == 'browser' and _ts(row) > 0:
                self._marks.append([_ts(row), (_text(row, 'ip'), _text(row, 'uah')), _text(row, 'dev'), set()])
        self._open = {}                   # (ip, uah) -> the marks without a device id
        for mark in self._marks:
            if not mark[2] and mark[1][0]:
                self._open.setdefault(mark[1], []).append(mark)
        self.devices, self.addresses = set(), {}
        self.finish()

    @property
    def connected(self):
        return self.counts['browser'] > 0

    def add_row(self, row):
        if not self._open:
            return
        dev = _text(row, 'dev')
        if not dev:
            return
        waiting = self._open.get((_text(row, 'ip'), _text(row, 'uah')))
        if waiting:
            ts = _ts(row)
            for mark in waiting:
                if mark[0] - BEFORE_S <= ts <= mark[0]:
                    mark[3].add(dev)

    def finish(self):
        self.devices, self.addresses = set(), {}
        for ts, client, dev, seen in self._marks:
            if not dev and len(seen) == 1:
                dev = next(iter(seen))
            if dev:
                self.devices.add(dev)
            if client[0]:
                self.addresses.setdefault(client, []).append(ts)

    def confirmed(self, rows):
        """Whether one identity's rows are a confirmed customer's."""
        for row in rows:
            dev = _text(row, 'dev')
            if dev:
                if dev in self.devices:
                    return True
                continue
            times = self.addresses.get((_text(row, 'ip'), _text(row, 'uah')))
            if times:
                ts = _ts(row)
                if any(abs(ts - t) <= ADDRESS_WINDOW_S for t in times):
                    return True
        return False
