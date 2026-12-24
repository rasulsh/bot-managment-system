#!/usr/bin/env python3
"""Attack on the shape puzzle with OpenCV, by an attacker who has the source code (all outlines, all parameters).

  python3 shapes_cv.py IMAGES_DIR OUTLINES.json [--limit N] [--jobs J]

It reads no ground truth to answer; truth.jsonl is used only to count. The puzzle of 2026.12.29 draws dark shapes on a light,
calm background, so the first thing such an attacker does is cut the shapes out by brightness and compare each filled area with
every outline ("segmentation", below). The edge-matching attack on cluttered pictures is kept as --mode edges; "best" runs both
and reports each. For each puzzle, segmentation reads the strip, cuts out the areas of the scene darker than the background,
and taps for every asked kind the area that matches it best. The edge matching:
  1. the strip cells are identified by oriented chamfer matching of all outlines over rotation and scale;
  2. candidate shape centres in the picture come from the matching response of all asked kinds, plus closed regions of the
     edge picture;
  3. every candidate is compared with every outline (rotation, scale, small shift), each asked kind gets a cost relative to the
     best kind at that place, and the cheapest assignment of the asked shapes to different places is tapped.
A tap counts exactly as in the guard: inside the hit radius of the right shape and nearer to it than to any other.
"""
import argparse
import itertools
import json
import multiprocessing as mp
import os
import sys

import cv2
import numpy as np

ORI = 6
TRUNC = 8.0
MASKS = None
ROTS = np.linspace(0, 2 * np.pi, 48, endpoint=False)
SCALES = (31.5, 35.5, 39.5)


def load_outlines(path):
    raw = json.load(open(path))
    lib = {}
    for k, rings in raw.items():
        pts, ang = [], []
        for ring in rings:
            r = np.array(ring, np.float32)
            for i in range(len(r)):
                a, b = r[i], r[(i + 1) % len(r)]
                d = b - a
                length = float(np.hypot(*d))
                n = max(1, int(np.ceil(length / 0.09)))
                for j in range(n):
                    pts.append(a + d * (j / n))
                    ang.append(np.arctan2(d[1], d[0]) % np.pi)
        lib[k] = (np.array(pts, np.float32), np.array(ang, np.float32))
    return lib


def place(lib, k, rot, scale):
    pts, ang = lib[k]
    c, s = np.cos(rot), np.sin(rot)
    q = pts @ np.array([[c, s], [-s, c]], np.float32) * scale
    a = (ang + rot) % np.pi
    return q, np.minimum((a / np.pi * ORI).astype(np.int32), ORI - 1)


def edge_maps(bgr):
    """Per-orientation truncated distance transforms of the colour edges."""
    img = cv2.GaussianBlur(bgr, (3, 3), 0.8)
    gx = np.stack([cv2.Sobel(img[:, :, c], cv2.CV_32F, 1, 0) for c in range(3)], 2)
    gy = np.stack([cv2.Sobel(img[:, :, c], cv2.CV_32F, 0, 1) for c in range(3)], 2)
    mag = np.sqrt(gx ** 2 + gy ** 2)
    best = mag.argmax(2)[..., None]
    gx = np.take_along_axis(gx, best, 2)[..., 0]
    gy = np.take_along_axis(gy, best, 2)[..., 0]
    edges = np.zeros(img.shape[:2], np.uint8)
    for c in range(3):
        edges |= cv2.Canny(img[:, :, c], 70, 170)
    tangent = (np.arctan2(gy, gx) + np.pi / 2) % np.pi
    bins = np.minimum((tangent / np.pi * ORI).astype(np.int32), ORI - 1)
    dts = []
    for o in range(ORI):
        m = edges > 0
        near = (bins == o) | (bins == (o + 1) % ORI) | (bins == (o - 1) % ORI)
        inv = np.where(m & near, 0, 255).astype(np.uint8)
        dts.append(np.minimum(cv2.distanceTransform(inv, cv2.DIST_L2, 3), TRUNC))
    return edges, np.stack(dts).astype(np.float32)


def response(dts, lib, kind, pad):
    """Lowest mean chamfer distance over rotation and scale at every position (padded picture)."""
    h, w = dts.shape[1:]
    padded = np.stack([cv2.copyMakeBorder(d, pad, pad, pad, pad, cv2.BORDER_CONSTANT, value=TRUNC) for d in dts])
    best = np.full((h, w), TRUNC, np.float32)
    size = 2 * pad + 1
    for rot in ROTS[::2]:
        for scale in SCALES:
            q, o = place(lib, kind, rot, scale)
            total = np.zeros((h, w), np.float32)
            for b in range(ORI):
                sel = q[o == b]
                if not len(sel):
                    continue
                t = np.zeros((size, size), np.float32)
                xy = np.clip(np.round(sel).astype(int) + pad, 0, size - 1)
                np.add.at(t, (xy[:, 1], xy[:, 0]), 1.0)
                total += cv2.matchTemplate(padded[b], t, cv2.TM_CCORR)
            best = np.minimum(best, total / len(q))
    return best


def peaks(score, n, gap):
    s = score.copy()
    out = []
    for _ in range(n):
        y, x = np.unravel_index(int(s.argmin()), s.shape)
        if s[y, x] >= TRUNC:
            break
        out.append((int(x), int(y), float(s[y, x])))
        cv2.circle(s, (int(x), int(y)), gap, float(TRUNC), -1)
    return out


def closed_regions(edges):
    """Centres of areas of plausible size enclosed by edges."""
    walls = cv2.dilate(edges, np.ones((3, 3), np.uint8))
    n, lab, stats, cent = cv2.connectedComponentsWithStats((walls == 0).astype(np.uint8), 8)
    out = []
    for i in range(1, n):
        x, y, w, h, area = stats[i]
        if 700 < area < 7000 and w < 100 and h < 100:
            out.append((int(cent[i][0]), int(cent[i][1])))
    return out


def match_all_kinds(dts, lib, centre, shift, step, rots=ROTS):
    """For one place: the lowest chamfer distance of every kind over rotation, scale and a shift around the centre."""
    h, w = dts.shape[1:]
    offs = np.arange(-shift, shift + 1, step)
    ox, oy = np.meshgrid(offs, offs)
    ox = ox.ravel()[:, None] + centre[0]
    oy = oy.ravel()[:, None] + centre[1]
    result = {}
    for k in lib:
        best = TRUNC
        for scale in SCALES:
            pts, ang = lib[k]
            qs, os_ = [], []
            for rot in rots:
                q, o = place(lib, k, rot, scale)
                qs.append(q)
                os_.append(o)
            q = np.stack(qs)
            o = np.stack(os_)
            for r in range(0, len(rots), 8):
                xs = np.clip(np.round(ox[:, None, :] + q[None, r:r + 8, :, 0]).astype(np.int32), 0, w - 1)
                ys = np.clip(np.round(oy[:, None, :] + q[None, r:r + 8, :, 1]).astype(np.int32), 0, h - 1)
                d = dts[o[None, r:r + 8, :], ys, xs]
                best = min(best, float(d.mean(2).min()))
        result[k] = best
    return result


def _norm_mask(mask, size=64):
    """Centre a mask on its centroid and scale it to a fixed area."""
    m = cv2.moments(mask.astype(np.uint8), True)
    if m['m00'] < 30:
        return None
    k = np.sqrt(820.0 / m['m00'])
    cx, cy = m['m10'] / m['m00'], m['m01'] / m['m00']
    mat = np.float32([[k, 0, size / 2 - k * cx], [0, k, size / 2 - k * cy]])
    return cv2.warpAffine(mask.astype(np.float32), mat, (size, size), flags=cv2.INTER_LINEAR) > 0.5


def mask_library(outlines_path):
    """Every outline filled (holes kept), at 72 rotations, normalised."""
    raw = json.load(open(outlines_path))
    kinds, stack = [], []
    for k, rings in raw.items():
        for rot in np.linspace(0, 2 * np.pi, 72, endpoint=False):
            c, sn = np.cos(rot), np.sin(rot)
            img = np.zeros((128, 128), np.uint8)
            polys = [np.round(np.array(r) @ np.array([[c, sn], [-sn, c]]) * 34 + 64).astype(np.int32) for r in rings]
            cv2.fillPoly(img, polys[:1], 1)
            for h in polys[1:]:
                cv2.fillPoly(img, [h], 0)
            img = cv2.dilate(img, np.ones((5, 5), np.uint8))        # the picture's shapes carry a stroke around their outline
            stack.append(_norm_mask(img).ravel())
            kinds.append(k)
    return kinds, np.stack(stack)


def mask_scores(mask, ml):
    """1 - best IoU of a mask with every kind."""
    n = _norm_mask(mask)
    kinds, stack = ml
    if n is None:
        return None
    n = n.ravel()
    inter = (stack & n).sum(1)
    union = (stack | n).sum(1)
    iou = inter / np.maximum(union, 1)
    out = {}
    for k, v in zip(kinds, iou):
        out[k] = min(out.get(k, 1.0), 1.0 - float(v))
    return out


def read_strip(strip, lib, ml, cells):
    """The paper is light and even, the shapes are a darker tint with a dark outline: segment, then compare the areas."""
    lum = cv2.cvtColor(strip, cv2.COLOR_BGR2GRAY)
    paper = float(np.percentile(lum, 70))
    fg = (lum < paper - 30).astype(np.uint8)
    fg = cv2.morphologyEx(fg, cv2.MORPH_OPEN, np.ones((3, 3), np.uint8))
    w = strip.shape[1] // cells
    out = []
    for c in range(cells):
        cell = fg[:, c * w:(c + 1) * w]
        n, lab, stats, _ = cv2.connectedComponentsWithStats(cell, 8)
        scores = None
        if n > 1:
            big = 1 + int(stats[1:, cv2.CC_STAT_AREA].argmax())
            comp = cv2.morphologyEx((lab == big).astype(np.uint8), cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
            holes_n, hl, hs, _ = cv2.connectedComponentsWithStats((comp == 0).astype(np.uint8), 4)
            for i in range(1, holes_n):
                x, y, ww, hh, area = hs[i]
                if x > 0 and y > 0 and x + ww < comp.shape[1] and y + hh < comp.shape[0] and area < 16:
                    comp[hl == i] = 1
            scores = mask_scores(comp, ml)
        if scores is None:
            _, dts = edge_maps(strip[:, c * w:(c + 1) * w])
            scores = match_strip_cell(dts, lib, (w // 2, strip.shape[0] // 2))
        out.append(scores)
    return out


def outline_regions(bgr, ml):
    """Areas enclosed by thick very dark or very light strokes: (centre, score of every kind)."""
    lum = cv2.cvtColor(bgr, cv2.COLOR_BGR2GRAY)
    out = []
    for stroke in ((lum < 72), (lum > 208), (lum < 72) | (lum > 208)):
        walls = cv2.morphologyEx(stroke.astype(np.uint8), cv2.MORPH_OPEN, np.ones((2, 2), np.uint8))
        walls = cv2.morphologyEx(walls, cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
        n, lab, stats, cent = cv2.connectedComponentsWithStats((walls == 0).astype(np.uint8), 4)
        for i in range(1, n):
            x, y, w, h, area = stats[i]
            if 500 < area < 7000 and w < 100 and h < 100:
                region = cv2.dilate((lab[y:y + h, x:x + w] == i).astype(np.uint8), np.ones((5, 5), np.uint8))
                region = np.pad(region, 3)
                sc = mask_scores(region, ml)
                if sc and min(sc.values()) < 0.35:
                    out.append(((int(cent[i][0]), int(cent[i][1])), sc))
    return out


def solve(job):
    path, idx, lib, truth = job
    ml = MASKS
    scene = cv2.imread(os.path.join(path, '%d.scene.jpg' % idx))
    strip = cv2.imread(os.path.join(path, '%d.strip.jpg' % idx))
    cells = len(truth['targets'])
    strip_scores = read_strip(strip, lib, ml, cells)[::-1]        # drawn right to left
    asked = [min(s, key=s.get) for s in strip_scores]
    want = [truth['shapes'][i]['k'] for i in truth['targets']]
    strip_ok = sum(a == b for a, b in zip(asked, want))

    edges, dts = edge_maps(scene)
    regions = outline_regions(scene, ml)
    cands = [c for c, sc in regions if min(sc[k] for k in asked) < 0.25]
    for k in set(asked):
        cands += [(x, y) for x, y, _ in peaks(response(dts, lib, k, 50), 5, 30)]
    cands += closed_regions(edges)
    merged = []
    for c in cands:
        if all((c[0] - m[0]) ** 2 + (c[1] - m[1]) ** 2 > 18 ** 2 for m in merged):
            merged.append(c)
    merged = merged[:24]
    scores = [match_all_kinds(dts, lib, c, 6, 3, ROTS) for c in merged]

    cost = np.array([[s[k] - 0.8 * min(s.values()) for s in scores] for k in asked])
    # a closed region at that place says more than the edge distance: its area compared with every outline
    for j, c in enumerate(merged):
        near = [sc for rc, sc in regions if (rc[0] - c[0]) ** 2 + (rc[1] - c[1]) ** 2 < 18 ** 2]
        for i, k in enumerate(asked):
            if near:
                sc = min(near, key=lambda d: min(d.values()))
                cost[i][j] += 6.0 * (sc[k] - min(sc.values())) - 1.0 * max(0.0, 0.3 - sc[k])
            else:
                cost[i][j] += 0.6
    order = [list(np.argsort(row)[:8]) for row in cost]
    best, pick = 1e9, None
    for combo in itertools.product(*order):
        pts = [merged[j] for j in combo]
        if any((a[0] - b[0]) ** 2 + (a[1] - b[1]) ** 2 < 55 ** 2 for a, b in itertools.combinations(pts, 2)):
            continue
        t = sum(cost[i][j] for i, j in enumerate(combo))
        if t < best:
            best, pick = t, pts

    hits = 0
    if pick:
        for n, i in enumerate(truth['targets']):
            d = [np.hypot(pick[n][0] - s['x'], pick[n][1] - s['y']) for s in truth['shapes']]
            if d[i] <= truth['shapes'][i]['hit'] and d[i] <= min(d):
                hits += 1
    return idx, hits == cells and pick is not None, hits, strip_ok, cells


def solve_segment(job):
    """Cut the dark shapes out of the light background and compare each area with every outline."""
    path, idx, lib, truth = job
    ml = MASKS
    scene = cv2.imread(os.path.join(path, '%d.scene.jpg' % idx))
    strip = cv2.imread(os.path.join(path, '%d.strip.jpg' % idx))
    cells = len(truth['targets'])
    strip_scores = read_strip(strip, lib, ml, cells)[::-1]        # drawn right to left
    asked = [min(s, key=s.get) for s in strip_scores]
    strip_ok = sum(a == truth['shapes'][i]['k'] for a, i in zip(asked, truth['targets']))

    lum = cv2.cvtColor(cv2.medianBlur(scene, 3), cv2.COLOR_BGR2GRAY)
    back = float(np.percentile(lum, 75))
    fg = (lum < back - 45).astype(np.uint8)
    fg = cv2.morphologyEx(fg, cv2.MORPH_OPEN, np.ones((3, 3), np.uint8))
    n, lab, stats, cent = cv2.connectedComponentsWithStats(fg, 8)
    found = []
    for i in range(1, n):
        x, y, w, h, area = stats[i]
        if area < 600:
            continue
        comp = np.pad((lab[y:y + h, x:x + w] == i).astype(np.uint8), 3)
        comp = cv2.morphologyEx(comp, cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
        sc = mask_scores(comp, ml)
        if sc:
            found.append(((float(cent[i][0]), float(cent[i][1])), sc))
    pick = []
    used = set()
    for k in asked:
        order = sorted((j for j in range(len(found)) if j not in used), key=lambda j: found[j][1][k] - min(found[j][1].values()))
        if not order:
            break
        used.add(order[0])
        pick.append(found[order[0]][0])

    hits = 0
    if len(pick) == cells:
        for n_, i in enumerate(truth['targets']):
            d = [np.hypot(pick[n_][0] - s['x'], pick[n_][1] - s['y']) for s in truth['shapes']]
            if d[i] <= truth['shapes'][i]['hit'] and d[i] <= min(d):
                hits += 1
    return idx, hits == cells, hits, strip_ok, cells


def _init(masks):
    global MASKS
    MASKS = masks
    cv2.setNumThreads(1)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('images')
    ap.add_argument('outlines')
    ap.add_argument('--limit', type=int, default=0)
    ap.add_argument('--jobs', type=int, default=os.cpu_count())
    ap.add_argument('--mode', choices=('segment', 'edges', 'best'), default='best')
    a = ap.parse_args()
    cv2.setNumThreads(1)
    lib = load_outlines(a.outlines)
    masks = mask_library(a.outlines)
    truth = [json.loads(line) for line in open(os.path.join(a.images, 'truth.jsonl'))]
    if a.limit:
        truth = truth[:a.limit]
    jobs = [(a.images, t['i'], lib, t) for t in truth]
    for mode, fn in (('segment', solve_segment), ('edges', solve)):
        if a.mode not in (mode, 'best'):
            continue
        solved = taps = strips = total = done = 0
        with mp.Pool(a.jobs, initializer=_init, initargs=(masks,)) as pool:
            for idx, ok, hits, strip_ok, cells in pool.imap_unordered(fn, jobs):
                done += 1
                solved += ok
                taps += hits
                strips += strip_ok
                total += cells
                if done % 100 == 0:
                    print('  %s %d/%d solved %d' % (mode, done, len(jobs), solved), file=sys.stderr, flush=True)
        print(json.dumps({'attack': 'opencv ' + mode, 'images': done, 'solved': solved, 'solved_pct': round(100.0 * solved / done, 2),
                          'taps_right_pct': round(100.0 * taps / total, 1), 'strip_cells_read_pct': round(100.0 * strips / total, 1)}), flush=True)


if __name__ == '__main__':
    main()
