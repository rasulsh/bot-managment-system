#!/usr/bin/env python3
"""Build the release ZIP the way GitHub serves it: every tracked file under one wrapper folder, nothing filtered, no Unix modes.

  python3 scripts/release-zip.py ROOT OUT.zip [GIT_REF]     prints the size of OUT.zip in bytes

Without GIT_REF the working tree is used (tracked files plus untracked ones that are not ignored); with it, that commit.
RELEASE_ZIP_PAD_BYTES=N (tests only, scripts/harness-selftest.sh) adds N incompressible bytes as docs/img/zip-size-pad.png, an
extension every updater accepts, to build a large ZIP on purpose. Used by scripts/update-prev-e2e.sh and scripts/test-all.sh.
"""
import os
import subprocess
import sys
import zipfile


def main(argv):
    root, out = argv[1], argv[2]
    ref = argv[3] if len(argv) > 3 else ''
    if ref:
        names = subprocess.check_output(['git', '-C', root, 'ls-tree', '-r', '-z', '--name-only', ref]).decode().split('\0')
        read = lambda n: subprocess.check_output(['git', '-C', root, 'show', '%s:%s' % (ref, n)])
    else:
        names = subprocess.check_output(['git', '-C', root, 'ls-files', '-z', '--cached', '--others', '--exclude-standard']).decode().split('\0')
        read = lambda n: open(os.path.join(root, n), 'rb').read()
    pad = int(os.environ.get('RELEASE_ZIP_PAD_BYTES') or 0)
    with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
        for n in sorted(x for x in names if x):
            try:
                data = read(n)
            except (OSError, subprocess.CalledProcessError):
                continue                      # tracked but deleted in the working tree
            z.writestr('bot-managment-system-master/' + n, data)
        if pad > 0:
            z.writestr('bot-managment-system-master/docs/img/zip-size-pad.png', os.urandom(pad))
    print(os.path.getsize(out))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
