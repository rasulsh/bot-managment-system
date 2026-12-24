# CAPTCHA attack benchmark

Development only: nothing here is served, and `.gitattributes` keeps this folder out of the release ZIP.

It attacks the pictures the way someone with this source code would. The pictures come from the guard's own drawing code
(`gen.php`), and `truth.jsonl` is used only to count.

| Script | Attack |
|---|---|
| `ocr.py text` | ddddocr 1.6.1 and tesseract 5.3.4 on the text CAPTCHAs: as they are, limited to the alphabet, and after a clean-up |
| `ocr.py shapes` | ready-made OCR cannot order shapes; ddddocr's object detector finds boxes and four are tapped at random |
| `shapes_cv.py` | OpenCV: every outline from the source, matched over rotation and scale, with contour areas |
| `shapes_cnn.py` | two small networks (PyTorch, CPU) trained on 2,600 generated puzzles (23,408 shapes) |

## Running it

```bash
python3 -m venv /tmp/bench && /tmp/bench/bin/pip install ddddocr opencv-python-headless numpy pillow torch
```

(`tesseract` comes from the system packages.) Then, from an empty work folder, with `B` the path of this folder:

```bash
php $B/gen.php text classic-2 500 2
```

```bash
php $B/gen.php strongtext strong-2 500 2
```

```bash
OMP_NUM_THREADS=1 /tmp/bench/bin/python $B/ocr.py text classic-2
```

```bash
php $B/gen.php shapes test 600 && php $B/gen.php outlines outlines.json
```

```bash
/tmp/bench/bin/python $B/shapes_cv.py test outlines.json
```

```bash
php $B/gen.php shapes train 2600 && /tmp/bench/bin/python $B/shapes_cnn.py train test --epochs 14
```

## Results (2026.12.29)

| Attack, share solved per picture | Classic drawing (500 pictures) | Strong mode (1,000 pictures) |
|---|---|---|
| ready-made OCR, level 1 (4 digits) | 99.8 % | 0.6 % |
| ready-made OCR, level 2 (5 digits) | 100 % | 0.1 % |
| ready-made OCR, level 3 (5 digits) | 72 % | 0.3 % |
| ready-made OCR, level 4 (6 letters + digits) | 0 % | 0 % |
| ready-made OCR, level 5 (7 letters + digits) | 0 % | 0 % |
| ready-made OCR, level 3, letters + digits, 6 characters, overlap yes | 3.8 % | 0 % |

| Shape puzzle (strong mode) | Share solved |
|---|---|
| ready-made OCR / object detector (600 puzzles) | 0 % |
| OpenCV with every outline from the source code (600 puzzles) | 3.0 % (40.6 % of single taps) |
| small network trained on 23,408 generated shapes, 28 minutes on 4 CPUs (600 puzzles) | **76 %** (92.6 % of single taps) |
| random taps | under 0.1 % |

"Ready-made OCR" is the best of ddddocr and tesseract, each as it is and after a clean-up.

## What the numbers mean

* **The shape puzzle is not unbreakable.** It stops ready-made OCR and the hand-written OpenCV attack, but a small network trained
  for half an hour on a CPU solves three in four. Someone who builds that solver gets through. What limits them is what a pass is
  worth (`captcha.pass_ttl`, `captcha.pass_pages`, one User-Agent and network), the proof of work and the budgets.
* **The text CAPTCHA of strong mode** is read by ready-made OCR under 1 % of the time, not never: the target of 0 % is narrowly missed on
  levels 1-3. Tighter spacing reached it but made the longer codes too hard to read. It was not tested against a model
  trained on it; assume such a model reads it too.
* **Readability** was judged by eye by the author of the change, not measured with people. Use *Try it* in the panel: it shows the
  success rate and the median time.
