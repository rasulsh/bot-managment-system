#!/usr/bin/env python3
"""Attack on the shape puzzle with a small neural network trained on pictures drawn by the guard's own code (the attacker has
the source, so he can draw as many as he likes).

  python3 shapes_cnn.py TRAIN_DIR TEST_DIR [--epochs N]

Two small networks, CPU only:
  * a heatmap network over the whole picture (one channel per kind, stride 4): where each kind is;
  * a classifier over the strip cells: which kinds are asked.
The answer is the set of places with the highest joint probability, at least 50 px apart. Success is counted as in the guard.
"""
import argparse
import itertools
import json
import os
import sys
import time

import cv2
import numpy as np
import torch
import torch.nn as nn
import torch.nn.functional as F

STRIDE = 4


def load(dir_):
    truth = [json.loads(line) for line in open(os.path.join(dir_, 'truth.jsonl'))]
    scenes = np.stack([cv2.imread(os.path.join(dir_, '%d.scene.jpg' % t['i'])) for t in truth])
    strips = [cv2.imread(os.path.join(dir_, '%d.strip.jpg' % t['i'])) for t in truth]
    return truth, scenes, strips


def tensor(batch):
    return torch.from_numpy(batch).permute(0, 3, 1, 2).float() / 127.5 - 1.0


class Block(nn.Module):
    def __init__(self, ch, dil):
        super().__init__()
        self.a = nn.Conv2d(ch, ch, 3, padding=dil, dilation=dil, bias=False)
        self.an = nn.BatchNorm2d(ch)
        self.b = nn.Conv2d(ch, ch, 3, padding=dil, dilation=dil, bias=False)
        self.bn = nn.BatchNorm2d(ch)

    def forward(self, x):
        return F.relu(x + self.bn(self.b(F.relu(self.an(self.a(x))))))


class Heat(nn.Module):
    def __init__(self, kinds, ch=64):
        super().__init__()
        self.stem = nn.Sequential(
            nn.Conv2d(3, 32, 5, 2, 2, bias=False), nn.BatchNorm2d(32), nn.ReLU(),
            nn.Conv2d(32, ch, 3, 2, 1, bias=False), nn.BatchNorm2d(ch), nn.ReLU())
        self.body = nn.Sequential(Block(ch, 1), Block(ch, 2), Block(ch, 3), Block(ch, 2))
        self.head = nn.Conv2d(ch, kinds, 3, padding=1)
        nn.init.constant_(self.head.bias, -4.6)

    def forward(self, x):
        return self.head(self.body(self.stem(x)))


class Cells(nn.Module):
    def __init__(self, kinds):
        super().__init__()
        layers, c = [], 3
        for out in (32, 64, 96, 128):
            layers += [nn.Conv2d(c, out, 3, padding=1, bias=False), nn.BatchNorm2d(out), nn.ReLU(), nn.MaxPool2d(2)]
            c = out
        self.f = nn.Sequential(*layers)
        self.head = nn.Sequential(nn.Flatten(), nn.Dropout(0.3), nn.Linear(128 * 4 * 4, kinds))

    def forward(self, x):
        return self.head(self.f(x))


def cells_of(strip, n):
    w = strip.shape[1] // n
    return [cv2.resize(strip[:, c * w:(c + 1) * w], (64, 64), interpolation=cv2.INTER_AREA) for c in range(n)][::-1]  # right to left


def heat_target(truth, kinds, h, w):
    y = np.zeros((len(kinds), h // STRIDE, w // STRIDE), np.float32)
    yy, xx = np.mgrid[0:h // STRIDE, 0:w // STRIDE]
    for s in truth['shapes']:
        cx, cy = s['x'] / STRIDE - 0.5, s['y'] / STRIDE - 0.5
        g = np.exp(-((xx - cx) ** 2 + (yy - cy) ** 2) / (2 * 2.0 ** 2))
        k = kinds[s['k']]
        y[k] = np.maximum(y[k], g)
        y[k, int(round(cy)), int(round(cx))] = 1.0
    return y


def focal(logits, target):
    p = torch.sigmoid(logits).clamp(1e-4, 1 - 1e-4)
    pos = (target >= 0.999).float()
    loss = -(pos * (1 - p) ** 2 * torch.log(p) + (1 - pos) * (1 - target) ** 4 * p ** 2 * torch.log(1 - p))
    return loss.sum() / pos.sum().clamp(min=1)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('train')
    ap.add_argument('test')
    ap.add_argument('--epochs', type=int, default=14)
    ap.add_argument('--strip-epochs', type=int, default=14)
    a = ap.parse_args()
    torch.manual_seed(1)
    rng = np.random.default_rng(1)
    torch.set_num_threads(os.cpu_count())

    truth, scenes, strips = load(a.train)
    kinds = {k: i for i, k in enumerate(sorted({s['k'] for t in truth for s in t['shapes']}))}
    n_shapes = sum(len(t['shapes']) for t in truth)
    print('training pictures %d, shapes %d, kinds %d' % (len(truth), n_shapes, len(kinds)), file=sys.stderr)

    # -- strip cells
    cx = np.stack([c for t, s in zip(truth, strips) for c in cells_of(s, len(t['targets']))])
    cy = torch.tensor([kinds[t['shapes'][i]['k']] for t in truth for i in t['targets']])
    cells = Cells(len(kinds))
    opt = torch.optim.AdamW(cells.parameters(), 1.5e-3, weight_decay=1e-2)
    sch = torch.optim.lr_scheduler.OneCycleLR(opt, 3e-3, total_steps=a.strip_epochs * (len(cx) // 128))
    for ep in range(a.strip_epochs):
        cells.train()
        perm = rng.permutation(len(cx))
        for b in range(len(cx) // 128):
            idx = perm[b * 128:(b + 1) * 128]
            x = tensor(cx[idx])
            ang = torch.tensor(rng.uniform(-0.5, 0.5, len(idx)), dtype=torch.float32)
            sc = torch.tensor(rng.uniform(0.9, 1.1, len(idx)), dtype=torch.float32)
            mat = torch.stack([torch.stack([torch.cos(ang) * sc, -torch.sin(ang) * sc, torch.zeros_like(ang)], 1),
                               torch.stack([torch.sin(ang) * sc, torch.cos(ang) * sc, torch.zeros_like(ang)], 1)], 1)
            x = F.grid_sample(x, F.affine_grid(mat, x.shape, align_corners=False), align_corners=False, padding_mode='border')
            loss = F.cross_entropy(cells(x), cy[idx])
            opt.zero_grad()
            loss.backward()
            opt.step()
            sch.step()
        print('strip epoch %d loss %.3f' % (ep, loss.item()), file=sys.stderr, flush=True)

    # -- heatmap
    H, W = scenes.shape[1:3]
    targets = np.stack([heat_target(t, kinds, H, W) for t in truth])
    net = Heat(len(kinds))
    batch = 12
    steps = a.epochs * (len(truth) // batch)
    opt = torch.optim.AdamW(net.parameters(), 1e-3, weight_decay=1e-4)
    sch = torch.optim.lr_scheduler.OneCycleLR(opt, 3e-3, total_steps=steps)
    t0 = time.time()
    first = None
    for ep in range(a.epochs):
        net.train()
        perm = rng.permutation(len(truth))
        total = 0.0
        for b in range(len(truth) // batch):
            idx = perm[b * batch:(b + 1) * batch]
            x = tensor(scenes[idx])
            y = torch.from_numpy(targets[idx])
            flip = rng.integers(0, 4)
            if flip & 1:
                x, y = x.flip(3), y.flip(3)
            if flip & 2:
                x, y = x.flip(2), y.flip(2)
            if rng.integers(0, 2):
                x = x[:, list(rng.permutation(3))]
            loss = focal(net(x), y)
            opt.zero_grad()
            loss.backward()
            torch.nn.utils.clip_grad_norm_(net.parameters(), 5.0)
            opt.step()
            sch.step()
            total += loss.item()
        mean = total / (len(truth) // batch)
        first = mean if first is None else first
        print('heat epoch %d loss %.3f (%.0f s)' % (ep, mean, time.time() - t0), file=sys.stderr, flush=True)
    if mean > first:
        # A diverged network solves nothing; that says nothing about the puzzle, so report no number.
        sys.exit('training diverged (loss %.3f after %.3f): no result' % (mean, first))

    # -- attack
    net.eval()
    cells.eval()
    test, tsc, tst = load(a.test)
    inv = {i: k for k, i in kinds.items()}
    solved = taps = strip_ok = total = 0
    with torch.no_grad():
        for t, sc, st in zip(test, tsc, tst):
            x = tensor(sc[None])
            p = torch.sigmoid(net(x))
            p = (p + torch.sigmoid(net(x.flip(3))).flip(3)) / 2
            p = p[0].numpy()
            n = len(t['targets'])
            asked = cells(tensor(np.stack(cells_of(st, n)))).argmax(1).tolist()
            strip_ok += sum(inv[k] == t['shapes'][i]['k'] for k, i in zip(asked, t['targets']))
            cand = []
            for k in asked:
                m = p[k].copy()
                c = []
                for _ in range(4):
                    y, xx = np.unravel_index(int(m.argmax()), m.shape)
                    c.append((float(xx * STRIDE + STRIDE / 2 + 1), float(y * STRIDE + STRIDE / 2 + 1), float(m[y, xx])))
                    cv2.circle(m, (int(xx), int(y)), 9, 0.0, -1)
                cand.append(c)
            best, pick = -1e9, None
            for combo in itertools.product(*cand):
                if any((u[0] - v[0]) ** 2 + (u[1] - v[1]) ** 2 < 50 ** 2 for u, v in itertools.combinations(combo, 2)):
                    continue
                s = sum(np.log(c[2] + 1e-9) for c in combo)
                if s > best:
                    best, pick = s, combo
            hits = 0
            if pick:
                for j, i in enumerate(t['targets']):
                    d = [np.hypot(pick[j][0] - s['x'], pick[j][1] - s['y']) for s in t['shapes']]
                    hits += d[i] <= t['shapes'][i]['hit'] and d[i] <= min(d)
            taps += hits
            total += n
            solved += hits == n
    print(json.dumps({'attack': 'cnn', 'train_shapes': n_shapes, 'images': len(test), 'solved': int(solved),
                      'solved_pct': round(100.0 * solved / len(test), 2), 'taps_right_pct': round(100.0 * taps / total, 1),
                      'strip_cells_read_pct': round(100.0 * strip_ok / total, 1),
                      'train_minutes': round((time.time() - t0) / 60, 1)}))


if __name__ == '__main__':
    main()
