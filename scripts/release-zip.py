#!/usr/bin/env python3
"""Build the release ZIP the way GitHub serves it: every tracked file under one wrapper folder (except those .gitattributes marks
export-ignore), no Unix modes.

  python3 scripts/release-zip.py ROOT OUT.zip [GIT_REF]     prints the size of OUT.zip in bytes

Without GIT_REF the working tree is used (tracked files plus untracked ones that are not ignored); with it, that commit.
RELEASE_ZIP_PAD_BYTES=N (tests only, scripts/harness-selftest.sh) adds N incompressible bytes as docs/img/zip-size-pad.png, an
extension every updater accepts, to build a large ZIP on purpose. Used by scripts/update-prev-e2e.sh and scripts/test-all.sh.
"""
import io
import os
import subprocess
import sys
import tarfile
import zipfile


def exported(root, names):
    """The names git archive would take: neither the file nor a folder above it is marked export-ignore."""
    paths = set(names)
    for n in names:
        parts = n.split('/')
        paths.update('/'.join(parts[:i]) for i in range(1, len(parts)))
    out = subprocess.check_output(['git', '-C', root, 'check-attr', '-z', '--stdin', 'export-ignore'],
                                  input=''.join(p + '\0' for p in sorted(paths)).encode()).decode().split('\0')
    ignored = {out[i] for i in range(0, len(out) - 2, 3) if out[i + 2] == 'set'}
    return [n for n in names if not any('/'.join(n.split('/')[:i]) in ignored for i in range(1, len(n.split('/')) + 1))]


def main(argv):
    root, out = argv[1], argv[2]
    ref = argv[3] if len(argv) > 3 else ''
    if ref:
        # git archive applies the commit's own export-ignore, as the download from GitHub does.
        tar = tarfile.open(fileobj=io.BytesIO(subprocess.check_output(['git', '-C', root, 'archive', '--format=tar', ref])))
        names = [m.name for m in tar.getmembers() if m.isfile()]
        read = lambda n: tar.extractfile(n).read()
    else:
        names = subprocess.check_output(['git', '-C', root, 'ls-files', '-z', '--cached', '--others', '--exclude-standard']).decode().split('\0')
        names = exported(root, [n for n in names if n])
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
