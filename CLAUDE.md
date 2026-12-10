# Working on this repository

## Testing: there is no automatic CI

GitHub Actions is disabled for this repository. `.github/workflows/ci.yml` has no automatic trigger (no push,
pull_request or schedule); it runs only when someone starts it by hand. All routine testing happens locally, in the
Claude Code environment, with one command:

```bash
bash scripts/test-all.sh
```

`--quick` runs only the fast suites (lint and the unit self-tests); the full run is the default. The run ends with a
summary table (suite, PASS / FAIL / SKIPPED, duration, and the reason for every SKIPPED suite), also written to
`test-results/summary.txt` (git-ignored). Each suite's full output is in `test-results/logs/`. Exit code 0 means
no suite failed; a SKIPPED suite never counts as a pass.

## Rule for every pull request

Before opening a pull request, and again before every push that updates one:

1. Run `bash scripts/test-all.sh` **in full** (not `--quick`) on the final state of the branch.
2. Read the **whole** summary in `test-results/summary.txt`, not only its last lines. Check every row.
3. Fix every FAIL (read its log in `test-results/logs/`), then run the full suite again. Never skip, disable or
   quarantine a test to get a clean table.
4. Paste the summary table into the pull request description (in a code block), including the SKIPPED rows and
   their reasons. Update it when you push again.
5. Never write "CI is green" or "CI passes": there is no CI. Report the local summary instead ("scripts/test-all.sh:
   N PASS, 0 FAIL, M SKIPPED", with the table).

Code changes also need a `VERSION` bump and a `CHANGELOG.md` entry; the `version-check` suite checks this against
`origin/master` (run `git fetch origin master` first if the ref is missing or stale).

## Suites that are SKIPPED in this environment, and why

The cloud environment is Ubuntu 24.04 with PHP 8.3, Python 3.11 / 3.12 / 3.13, the Ubuntu `redis-server` (7.0) and
Playwright with Chromium only. In a typical run these are SKIPPED:

| Suite | Why it is skipped here |
|---|---|
| `php -l` and the PHP self-tests on PHP 8.0 and 8.5 | Only PHP 8.3 is installed (CI used 8.0 as the declared floor and 8.5 as the newest release). |
| analyzer self-test on Python 3.9 | Python 3.9 is not installed (3.11 and 3.13 run when their analyzer packages are installed; 3.12 runs only the access-log report self-test unless the packages are installed for it too). |
| Redis version matrix (5.0.14, 6.2.14, 7.4.1) | CI built these from source; here every suite uses the installed `redis-server`. |
| browser challenge in Firefox | Only Playwright's Chromium is installed. The Chromium run of the same test does run. |
| real web server: Apache 2.4 + `mod_php`, OpenLiteSpeed | Not installed. `.github/ci/webserver-test.sh` installs and reconfigures a system web server as root, so `test-all.sh` runs it only where the server is already installed. |

What these cover can still be run by starting the `ci` workflow by hand (Actions > ci > Run workflow) when a
change touches them (for example a PHP syntax change that must stay valid on 8.0, or `.htaccess` rules).

## Setting up a fresh environment

A new session's container may lack some tools; each missing tool turns its suites into SKIPPED rows. To get the
fullest run here:

```bash
apt-get install -y shellcheck
```

```bash
pip install -r analyzer/requirements.txt
```

```bash
python3.11 -m pip install --break-system-packages -r analyzer/requirements.txt
```

`update-prev-e2e` needs the previous release in the git history (`git fetch --unshallow` in a shallow clone), and
`version-check` needs `origin/master`.
