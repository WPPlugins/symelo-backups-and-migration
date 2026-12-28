# Bundled libraries

Symelo Backups and Migration bundles two libraries for the SFTP destination
(`src/Destinations/Sftp.php`). Their namespaces are prefixed with
`Symelo\Backups\Vendor\`, so a different copy loaded by another plugin can't
conflict with ours. The plugin autoloader (`src/Autoloader.php`) maps
`Symelo\Backups\Vendor\X\Y` to `vendor/X/Y.php`. Nothing here is loaded
until an SFTP destination is used.

| Library | Version | License | Folder | Namespace |
|---|---|---|---|---|
| [phpseclib](https://github.com/phpseclib/phpseclib) | 3.0.57 (2026-08-26, latest 3.0.x) | MIT (`phpseclib3/LICENSE`) | `phpseclib3/` | `Symelo\Backups\Vendor\phpseclib3` |
| [paragonie/constant_time_encoding](https://github.com/paragonie/constant_time_encoding) | v2.8.2 (2025-09-24) | MIT (`ParagonIE/ConstantTime/LICENSE.txt`) | `ParagonIE/ConstantTime/` | `Symelo\Backups\Vendor\ParagonIE\ConstantTime` |

Why these versions: phpseclib 3.0.x is the branch for PHP 5.6 to 8.x (4.x
needs PHP 8.1). It requires `paragonie/constant_time_encoding` `^1|^2|^3`;
3.x of that library needs PHP 8 (`"php": "^8"`), so we use the newest 2.x, which supports
PHP 7 and 8. phpseclib's other dependency, `paragonie/random_compat`, is an
empty package on PHP 7 and later (`random_bytes()` is built in), so it isn't
bundled.

## Sources and checksums

Neither project attaches release assets, so the source is GitHub's archive of
the release tag, checked against the tag's git tree.

| Archive | URL | SHA-256 | Tag commit |
|---|---|---|---|
| `phpseclib-3.0.57.tar.gz` | https://github.com/phpseclib/phpseclib/archive/refs/tags/3.0.57.tar.gz | `18023e70ca9257e66e289d201d4af4da5d2c91d1de8adc68c23a58dca4f29761` | `d17e0ddaeaf6f22f7e007cbb437d78792fe2a0e4` (tree `fddb8888e62945e1e080299b22640761223d90aa`) |
| `constant_time_encoding-2.8.2.tar.gz` | https://github.com/paragonie/constant_time_encoding/archive/refs/tags/v2.8.2.tar.gz | `706b58124065a1868a28b8108dcb58145eb90e4d95211ea9531ac2cb560c12e5` | `e30811f7bc69e4b5b6d5783e712c06c8eabf0226` (signed tag, verified by GitHub; tree `1877d35ec88b222e3dbdb9278a34362dbbc6432f`) |

Verification done for both archives (2026-10-12):

1. The tag commit from the GitHub API (`/repos/{owner}/{repo}/git/ref/tags/{tag}`)
   matches the commit in Packagist's metadata
   (`https://repo.packagist.org/p2/{vendor}/{package}.json`, `dist.reference`).
2. The commit ID in the archive's pax header equals that commit.
3. Every file in the archive has the same git blob SHA-1 as in the commit's
   tree from the GitHub API (`/git/trees/{tree}?recursive=1`): 344 files for
   phpseclib, 14 for constant_time_encoding.
4. The archives contain only regular files and folders with safe relative
   names. Nothing from them was executed.

GitHub generates tag archives on the fly, so a later download can have a
different SHA-256 although the content is identical; step 3 is the check that
matters.

## What is kept

- `phpseclib3/`: everything in phpseclib's `phpseclib/` folder (the key format
  plugins are found by scanning folders, so nothing may be left out), plus
  `LICENSE` and `AUTHORS`. Left out: `phpseclib/bootstrap.php` (Composer's
  check for `mbstring.func_overload`; `Sftp::unavailable_reason()` does that
  check instead) and the README, composer.json and other project files.
- `ParagonIE/ConstantTime/`: the library's `src/` folder plus `LICENSE.txt`.

## How the namespaces are prefixed

Every occurrence of `phpseclib3\` and `ParagonIE\ConstantTime` in the PHP
files gets the prefix `Symelo\Backups\Vendor\`, keeping the original
backslash style (`\` or `\\`). That covers `namespace` and `use`
statements and also the class names phpseclib builds at run time from
strings: format plugins (`Crypt/Common/AsymmetricKey.php`), elliptic curves
(`Crypt/EC.php`, `Crypt/EC/Formats/Keys/*.php`), big-integer engines
(`Math/BigInteger.php`, `Math/BigInteger/Engines/Engine.php`),
`class_exists()` checks (`Crypt/Random.php`), callables (`File/X509.php`)
and code generated for `eval()` (`Crypt/Common/SymmetricKey.php`). The
script then checks that no unprefixed reference is left; afterwards run
`php -l` on every file.

Global constants that phpseclib defines (`NET_SSH2_*`, `NET_SFTP_*`) are
guarded with `defined()` and have the same values in every copy, so they
don't conflict with another plugin's phpseclib.

## Updating

1. Pick the latest 3.0.x tag of phpseclib and check the
   constant_time_encoding constraint in its `composer.json`.
2. In a new, empty scratch folder, download the tag archives. Look up each
   tag's commit and tree with the GitHub API, save the recursive tree listing
   as JSON, and compare the commit with Packagist.
3. Run the three scripts below (keep them outside the download folder; run
   Python with `-I`, never anything from the archives):

   ```sh
   python3 -I verify_tar.py phpseclib-3.0.X.tar.gz phpseclib-tree.json <commit>
   python3 -I verify_tar.py constant_time_encoding-2.X.tar.gz cte-tree.json <commit>
   python3 -I extract_tar.py phpseclib-3.0.X.tar.gz extract/
   python3 -I extract_tar.py constant_time_encoding-2.X.tar.gz extract/
   python3 -I prefix.py extract/phpseclib-3.0.X extract/constant_time_encoding-2.X /path/to/symelo-backups/vendor
   find /path/to/symelo-backups/vendor -name '*.php' -exec php -l {} \;
   ```

4. Update the versions, checksums and commits in this file, and test an SFTP
   destination (password and key login, upload, download, list, delete).

### verify_tar.py

```python
"""Verify a GitHub tag archive against the tag's git tree.

Usage: python3 -I verify_tar.py ARCHIVE TREE_JSON EXPECTED_COMMIT

- The pax global header of a `git archive` tarball holds the commit ID.
- Every regular file's git blob SHA-1 must equal the blob in the tree
  listing from the GitHub API (git/trees/{tree}?recursive=1).
- Members must be plain files or directories with safe relative names.
Nothing from the archive is executed.
"""
import hashlib
import json
import sys
import tarfile

archive, tree_json, expected_commit = sys.argv[1], sys.argv[2], sys.argv[3]

with open(tree_json, 'r', encoding='utf-8') as fh:
    tree = json.load(fh)
if tree.get('truncated'):
    sys.exit('tree listing truncated')
blobs = {e['path']: e['sha'] for e in tree['tree'] if e['type'] == 'blob'}

ok = 0
with tarfile.open(archive, 'r:gz') as tar:
    commit = tar.pax_headers.get('comment', '')
    if commit != expected_commit:
        sys.exit('commit mismatch: %r != %r' % (commit, expected_commit))
    for m in tar.getmembers():
        name = m.name
        if name.startswith('/') or '..' in name.split('/') or '\\' in name:
            sys.exit('unsafe name: %r' % name)
        if m.isdir():
            continue
        if not m.isfile():
            sys.exit('unexpected member type: %r' % name)
        rel = name.split('/', 1)[1]
        data = tar.extractfile(m).read()
        sha = hashlib.sha1(b'blob %d\0' % len(data) + data).hexdigest()
        if blobs.get(rel) != sha:
            sys.exit('blob mismatch: %s' % rel)
        ok += 1

print('commit %s: %d files match the tag tree' % (commit, ok))
```

### extract_tar.py

```python
"""Extract regular files of a .tar.gz into a folder, refusing unsafe names.

Usage: python3 -I extract_tar.py ARCHIVE OUT_DIR
"""
import os
import sys
import tarfile

archive, out = sys.argv[1], os.path.realpath(sys.argv[2])
os.makedirs(out, exist_ok=True)

with tarfile.open(archive, 'r:gz') as tar:
    for m in tar.getmembers():
        parts = m.name.split('/')
        if m.name.startswith('/') or '..' in parts or '\\' in m.name:
            sys.exit('unsafe name: %r' % m.name)
        target = os.path.realpath(os.path.join(out, m.name))
        if not target.startswith(out + os.sep):
            sys.exit('escapes output: %r' % m.name)
        if m.isdir():
            os.makedirs(target, exist_ok=True)
        elif m.isfile():
            os.makedirs(os.path.dirname(target), exist_ok=True)
            with open(target, 'wb') as fh:
                fh.write(tar.extractfile(m).read())
            os.chmod(target, 0o644)
        else:
            sys.exit('unexpected member type: %r' % m.name)
print('extracted to', out)
```

### prefix.py

```python
"""Copy phpseclib 3 and constant_time_encoding into vendor/ with prefixed namespaces.

Usage: python3 -I prefix.py PHPSECLIB_DIR CTE_DIR OUT_VENDOR_DIR

PHPSECLIB_DIR: extracted phpseclib-3.0.x folder (contains phpseclib/, LICENSE)
CTE_DIR:       extracted constant_time_encoding-2.x folder (contains src/, LICENSE.txt)
OUT_VENDOR_DIR: the plugin's vendor/ folder (phpseclib3/ and ParagonIE/ are replaced)

Every "phpseclib3\\" and "ParagonIE\\ConstantTime" reference (code, strings,
eval'd code, comments) gets the prefix "Symelo\\Backups\\Vendor\\", keeping the
backslash style of the original (single or doubled).
"""
import os
import re
import shutil
import sys

src_seclib, src_cte, out = sys.argv[1], sys.argv[2], sys.argv[3]

SECLIB = re.compile(r'(?<![A-Za-z0-9_])phpseclib3(\\+)')
CTE = re.compile(r'(?<![A-Za-z0-9_])ParagonIE(\\+)ConstantTime')


def seclib_sub(m):
    b = m.group(1)
    return 'Symelo' + b + 'Backups' + b + 'Vendor' + b + 'phpseclib3' + b


def cte_sub(m):
    b = m.group(1)
    return 'Symelo' + b + 'Backups' + b + 'Vendor' + b + 'ParagonIE' + b + 'ConstantTime'


def copy_tree(src, dst, skip=()):
    for root, dirs, files in os.walk(src):
        dirs.sort()
        rel = os.path.relpath(root, src)
        target_dir = os.path.join(dst, rel) if rel != '.' else dst
        os.makedirs(target_dir, exist_ok=True)
        for name in sorted(files):
            if rel == '.' and name in skip:
                continue
            with open(os.path.join(root, name), 'rb') as fh:
                data = fh.read()
            if name.endswith('.php'):
                text = data.decode('utf-8')
                text = SECLIB.sub(seclib_sub, text)
                text = CTE.sub(cte_sub, text)
                data = text.encode('utf-8')
            with open(os.path.join(target_dir, name), 'wb') as fh:
                fh.write(data)


for sub in ('phpseclib3', 'ParagonIE'):
    shutil.rmtree(os.path.join(out, sub), ignore_errors=True)

seclib_out = os.path.join(out, 'phpseclib3')
copy_tree(os.path.join(src_seclib, 'phpseclib'), seclib_out, skip=('bootstrap.php',))
for name in ('LICENSE', 'AUTHORS'):
    shutil.copyfile(os.path.join(src_seclib, name), os.path.join(seclib_out, name))

cte_out = os.path.join(out, 'ParagonIE', 'ConstantTime')
copy_tree(os.path.join(src_cte, 'src'), cte_out)
shutil.copyfile(os.path.join(src_cte, 'LICENSE.txt'), os.path.join(cte_out, 'LICENSE.txt'))

# Check: no unprefixed references remain.
bad = re.compile(r'(?<!Vendor\\)(?<!Vendor\\\\)(?<![A-Za-z0-9_])(phpseclib3\\|ParagonIE\\+ConstantTime)')
problems = 0
for root, _dirs, files in os.walk(out):
    for name in files:
        if not name.endswith('.php'):
            continue
        path = os.path.join(root, name)
        with open(path, 'r', encoding='utf-8') as fh:
            for no, line in enumerate(fh, 1):
                if bad.search(line):
                    problems += 1
                    print('UNPREFIXED %s:%d: %s' % (path, no, line.strip()))
print('done, %d unprefixed references' % problems)
sys.exit(1 if problems else 0)
```
