# CAPTCHA attack benchmark

Development only: nothing here is served, and `.gitattributes` keeps this folder out of the release ZIP.

It attacks the pictures the way someone with this source code would. The pictures come from the guard's own drawing code
(`gen.php`), and `truth.jsonl` is used only to count.

| Script | Attack |
|---|---|
| `ocr.py text` | ddddocr 1.6.1 and tesseract 5.3.4 on the text CAPTCHAs: as they are, limited to the alphabet, and after a clean-up; also after splitting the picture by the colour of each character |
| `ocr.py shapes` | ready-made OCR cannot order shapes; ddddocr's object detector finds boxes and four are tapped at random |
| `shapes_cv.py` | OpenCV with every outline from the source: `segment` cuts the dark shapes out of the light background and compares areas; `edges` matches outlines over rotation and scale; `--mode best` (default) runs both |
| `shapes_cnn.py` | two small networks (PyTorch, CPU) trained on 2,600 generated puzzles (22,088 shapes) |

## Running it

```bash
python3 -m venv /tmp/bench && /tmp/bench/bin/pip install ddddocr opencv-python-headless numpy pillow torch
```

(`tesseract` comes from the system packages.) Then, from an empty work folder, with `B` the path of this folder:

```bash
php $B/gen.php text classic-2 500 2
```

```bash
php $B/gen.php strongtext strong 1000
```

```bash
OMP_NUM_THREADS=1 /tmp/bench/bin/python $B/ocr.py text classic-2
```

```bash
OMP_NUM_THREADS=1 /tmp/bench/bin/python $B/ocr.py text strong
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

| Shape puzzle (strong mode), 600 puzzles | Share solved |
|---|---|
| ready-made OCR / object detector | 0 % |
| OpenCV: cut the dark shapes out, compare them with the outlines from the source code | **81.7 %** (93.3 % of single taps) |
| OpenCV: edge matching of every outline from the source code | **100 %** |
| small network trained on 22,088 generated shapes, 40 minutes on 4 CPUs | **100 %** (100 % of single taps) |
| random taps | under 0.1 % |

| Text CAPTCHA, share of pictures read | ready-made OCR | best of all ways tried |
|---|---|---|
| classic level 1 (4 digits, 500 pictures) | 99.2 % | 99.2 % |
| classic level 2 (5 digits, 500) | 100 % | 100 % |
| classic level 3 (5 digits, 500) | 72 % | 72 % |
| classic level 4 (6 letters + digits, 500) | 0.2 % | 0.2 % |
| classic level 5 (7 letters + digits, 500) | 0 % | 0 % |
| strong mode, `captcha.type = text` (6 letters + digits, overlap yes, 1,000) | 3.5 % | 5.9 % |

"Ready-made OCR" is the best of ddddocr and tesseract, each as it is and after a clean-up. "All ways tried" adds a script of our own that
splits the picture by the colour of each character.

## What the numbers mean

* **A program solves the shape puzzle**, and not only a trained network: with the outlines from the source code, an OpenCV script
  does too. The puzzle is drawn to be easy for people (dark, clean shapes on a calm background), and that is easy for a program. There is no target
  for these attacks any more; clutter added against them made the puzzle hard for people. What limits an attacker who writes a solver is what
  a pass is worth (`captcha.pass_ttl`, `captcha.pass_pages`, one User-Agent and network), the proof of work and the budgets.
* **The text CAPTCHA of strong mode** is the classic drawing at level 3 with 6 letters and digits and overlap `yes`. Ready-made OCR reads about
  4 in 100, our colour-splitting script about 6 in 100. It was not tested against a model trained on it; assume such a model reads it.
* **Readability** was judged by eye, not measured with people. Use *Try it* in the panel: it shows the success rate, the median time and the
  misses per shape.
