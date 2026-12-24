#!/usr/bin/env python3
"""Attack on the CAPTCHAs with ready-made OCR: ddddocr and tesseract, as an attacker would run them.

  python3 ocr.py text DIR [--jobs J]      text CAPTCHAs written by gen.php: an image counts as solved when a reader gets it exactly
  python3 ocr.py shapes DIR               the shape puzzle: ready-made OCR reads characters, so it can only tap by guessing; its
                                          object detector finds boxes, and this taps four of them at random (--seed)

For text, each tool is run the ways an attacker would try it first: as it is, limited to the alphabet (it is in the source
code), and after a simple clean-up (grey, median filter, threshold). Two more ways are written for this code: each character has
its own colour, so the picture is split by colour and the pieces are read again, laid apart or one by one. "best" is the best single way; "any" counts an image
that any way read (an attacker who could tell which one is right).
truth.jsonl is used only to count.
"""
import argparse
import io
import json
import multiprocessing as mp
import os
import random
import subprocess
import sys

import cv2
import numpy as np

ALPHABET = {'digits': '0123456789', 'alnum': '34679ACDEFGHJKLMNPQRTUVWXY'}
WAYS = ('ddddocr', 'ddddocr alphabet', 'ddddocr cleaned', 'tesseract', 'tesseract cleaned', 'split by colour, one line', 'split by colour, one by one')
OCR = {}


def engines(charset):
    import ddddocr
    if 'plain' not in OCR:
        OCR['plain'] = ddddocr.DdddOcr(show_ad=False)
    if charset not in OCR:
        o = ddddocr.DdddOcr(show_ad=False)
        o.set_ranges(ALPHABET[charset] + (ALPHABET[charset].lower() if charset == 'alnum' else ''))
        OCR[charset] = o
    return OCR['plain'], OCR[charset]


def cleaned(png):
    g = cv2.imdecode(np.frombuffer(png, np.uint8), cv2.IMREAD_GRAYSCALE)
    g = cv2.medianBlur(g, 3)
    g = cv2.resize(g, None, fx=2, fy=2, interpolation=cv2.INTER_CUBIC)
    _, b = cv2.threshold(g, 0, 255, cv2.THRESH_BINARY + cv2.THRESH_OTSU)
    return cv2.imencode('.png', b)[1].tobytes()


def tesseract(png, charset):
    out = subprocess.run(['tesseract', 'stdin', 'stdout', '--psm', '7', '-c',
                          'tessedit_char_whitelist=' + ALPHABET[charset]], input=png, capture_output=True, env=dict(os.environ, OMP_THREAD_LIMIT='1'))
    return out.stdout.decode('utf-8', 'replace')


def split_colours(png, n):
    """One black-on-white picture per character colour, left to right."""
    img = cv2.imdecode(np.frombuffer(png, np.uint8), cv2.IMREAD_COLOR)
    grey = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
    ys, xs = np.nonzero(grey < 108)                 # paper and patches are lighter than every character
    if len(ys) < 50 * n:
        return []
    px = img[ys, xs][:, ::-1].astype(np.float32)
    cv2.setRNGSeed(1)
    _, lab, _ = cv2.kmeans(px, n, None, (cv2.TERM_CRITERIA_EPS + cv2.TERM_CRITERIA_MAX_ITER, 20, 1.0), 4, cv2.KMEANS_PP_CENTERS)
    label = lab.ravel()
    pieces = []
    for k in range(n):
        sel = label == k
        if sel.sum() < 30:
            continue
        mask = np.zeros(grey.shape, np.uint8)
        mask[ys[sel], xs[sel]] = 255
        mask = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((3, 3), np.uint8))
        m, comp, stats, _ = cv2.connectedComponentsWithStats(mask, 8)
        if m < 2:
            continue
        keep = 1 + np.nonzero(stats[1:, cv2.CC_STAT_AREA] >= max(12, 0.08 * stats[1:, cv2.CC_STAT_AREA].max()))[0]
        mask = np.isin(comp, keep).astype(np.uint8)
        x, y, w, h = cv2.boundingRect(mask)
        piece = 255 - 255 * mask[:, x:x + w]
        pieces.append((x + w / 2, piece))
    return [p for _, p in sorted(pieces, key=lambda t: t[0])]


def split_reads(png, reader, n):
    pieces = split_colours(png, n)
    if not pieces:
        return '', ''
    h = pieces[0].shape[0]
    gap = np.full((h, max(2, h // 20)), 255, np.uint8)
    line = np.hstack([x for p in pieces for x in (gap, p)] + [gap])
    one = ''
    for p in pieces:
        pad = np.full((h, h // 3), 255, np.uint8)
        one += norm(reader.classification(cv2.imencode('.png', np.hstack([pad, p, pad]))[1].tobytes()))[:1]
    return reader.classification(cv2.imencode('.png', line)[1].tobytes()), one


def norm(s):
    return ''.join(c for c in str(s).upper() if c.isalnum())


def text_job(job):
    path, t = job
    png = open(os.path.join(path, '%d.png' % t['i']), 'rb').read()
    plain, limited = engines(t['charset'])
    clean = cleaned(png)
    read = (plain.classification(png), limited.classification(png), limited.classification(clean),
            tesseract(png, t['charset']), tesseract(clean, t['charset']))
    want = norm(t['answer'])
    read += split_reads(png, limited, len(want))
    return [norm(r) == want for r in read]


def text(path, jobs):
    truth = [json.loads(line) for line in open(os.path.join(path, 'truth.jsonl'))]
    with mp.get_context('spawn').Pool(jobs) as pool:
        res = pool.map(text_job, [(path, t) for t in truth], chunksize=10)
    n = len(res)
    ways = {w: round(100.0 * sum(r[i] for r in res) / n, 1) for i, w in enumerate(WAYS)}
    return {'attack': 'ocr', 'images': n, 'ways_pct': ways, 'best_pct': max(ways.values()),
            'any_pct': round(100.0 * sum(any(r) for r in res) / n, 1)}


def shapes(path, seed):
    import ddddocr
    det = ddddocr.DdddOcr(det=True, ocr=False, show_ad=False)
    truth = [json.loads(line) for line in open(os.path.join(path, 'truth.jsonl'))]
    rng = random.Random(seed)
    solved = boxes_total = 0
    for t in truth:
        boxes = det.detection(open(os.path.join(path, '%d.scene.jpg' % t['i']), 'rb').read())
        boxes_total += len(boxes)
        if len(boxes) < len(t['targets']):
            continue
        picks = rng.sample(boxes, len(t['targets']))
        ok = True
        for box, i in zip(picks, t['targets']):
            x, y = (box[0] + box[2]) / 2, (box[1] + box[3]) / 2
            d = [np.hypot(x - s['x'], y - s['y']) for s in t['shapes']]
            ok = ok and d[i] <= t['shapes'][i]['hit'] and d[i] <= min(d)
        solved += ok
    return {'attack': 'ocr-shapes', 'images': len(truth), 'boxes_per_image': round(boxes_total / len(truth), 1),
            'solved': int(solved), 'solved_pct': round(100.0 * solved / len(truth), 2)}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('mode', choices=('text', 'shapes'))
    ap.add_argument('dir')
    ap.add_argument('--jobs', type=int, default=os.cpu_count() or 2)
    ap.add_argument('--seed', type=int, default=1)
    a = ap.parse_args()
    print(json.dumps(text(a.dir, a.jobs) if a.mode == 'text' else shapes(a.dir, a.seed)))


if __name__ == '__main__':
    sys.exit(main())
