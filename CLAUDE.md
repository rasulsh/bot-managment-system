# Working on this repository

## First step in every new session

Run this before any test:

```bash
bash scripts/setup-dev.sh
```

It is idempotent (it checks first and only installs what is missing). It installs shellcheck and redis-server, a Python
3.11 virtualenv with `analyzer/requirements.txt` in `~/.cache/bot-guard/venv-py311` (outside the repository;
production runs Python 3.11), and Playwright Chromium and Firefox. Without it, the required suites below FAIL.

## Testing: there is no automatic CI

GitHub Actions is disabled for this repository. `.github/workflows/ci.yml` has no automatic trigger (no push,
pull_request or schedule); it runs only when someone starts it by hand. All routine testing happens locally, in the
Claude Code environment, with one command:

```bash
bash scripts/test-all.sh
```

`--quick` runs only the fast suites (lint and the unit self-tests); the full run is the default. The suites run several at a time
(`--jobs N`, default: the number of cores, at least 2), each in its own copy of the checkout with its own ports, temporary directory and
Redis; the ones that measure time run alone afterwards. `--jobs 1` runs them one after another in the checkout itself. The table, its
order and the exit code are the same either way. The run ends with a
summary table (suite, PASS / FAIL / SKIPPED / WARNING, duration, and the reason for every SKIPPED or WARNING row), also
written to `test-results/summary.txt` (git-ignored). Each suite's full output is in `test-results/logs/`. Exit code 0 means
no suite failed; a SKIPPED suite never counts as a pass, and a WARNING never counts as a failure. The only WARNING row is
"release ZIP size (soft limit 2 MB)": the size of the release ZIP, PASS up to 2 MB and WARNING above, **never a FAIL**.

**Required suites** FAIL, not SKIP, when their tool or packages are missing, with the hint "run
scripts/setup-dev.sh": shellcheck, `php -l` and the PHP self-tests on the installed PHP 8.x (including the Redis
self-test and the reason-code docs check), the analyzer self-test on Python 3.11, and the Chromium browser tests (the
browser challenge, the order confirmation with a bank page on another site, and the panel layout / UX test). Every other suite may be SKIPPED, with its reason.

## Rule for every pull request

Before opening a pull request, and again before every push that updates one:

1. Run `bash scripts/test-all.sh` **in full** (not `--quick`) on the final state of the branch.
2. Read the **whole** summary in `test-results/summary.txt`, not only its last lines. Check every row.
3. Fix every FAIL (read its log in `test-results/logs/`), then run the full suite again. Never skip, disable or
   quarantine a test to get a clean table.
4. Paste the summary table into the pull request description (in a code block), including the SKIPPED and WARNING
   rows and their reasons. Update it when you push again.
5. Never write "CI is green" or "CI passes": there is no CI. Report the local summary instead ("scripts/test-all.sh:
   N PASS, 0 FAIL, M SKIPPED, K WARNING", with the table).

Release ZIP size: the in-panel updater accepts up to 30 MB (`GP_UPD_MAX_ZIP`); 2 MB is only PHP's default `upload_max_filesize`. Keeping
the ZIP under 2 MB is a **soft warning**, not a rule: a PR that takes it over 2 MB says so in its description (hosts on PHP's defaults
must raise the upload limit before they can update), and is not blocked for it. `test-all.sh` shows it as the WARNING row
"release ZIP size (soft limit 2 MB)", never a FAIL, and "update from previous release" runs the previous release's panel with
`upload_max_filesize` and `post_max_size` at 32M (production allows 30 MB uploads), so a larger ZIP still installs there.
Never shorten comments, docs or the CHANGELOG to get under 2 MB.

Code changes also need a `VERSION` bump and a `CHANGELOG.md` entry; the `version-check` suite checks this against
`origin/master` (run `git fetch origin master` first if the ref is missing or stale).

## Adding or changing a suite

- **Ports.** `test-all.sh` gives every suite a free block of 30 in `GV_TEST_PORT`: web servers from +0, its own Redis from +10, "nothing
  listens here" from +16. Take the default port from it (`PORT="${X_PORT:-${GV_TEST_PORT:-8151}}"`); never write a second fixed number.
- **Redis.** A suite whose guard or panel would use the default Redis is registered with `with_redis` (its own instance, in
  `GV_TEST_REDIS_PORT`). Only the panel and the analyzer self-tests use the shared one on 6379, one at a time (`run_suite -l redis`).
- **Time.** A suite that asserts on milliseconds or on fixed sleeps is registered with `run_suite -l alone`.
- **Long suites.** Split them into parts with their own install (`run_suite -p PART`, as in `panel-layout-test.sh --part`): still one row.
- **Writes.** A suite writes into its temporary directory only. The two "unchanged" rows name the suite that wrote into the checkout.

## Suites that are SKIPPED in this environment, and why

After `scripts/setup-dev.sh`, the cloud environment (Ubuntu 24.04) has PHP 8.3, Python 3.11 (virtualenv), 3.12 and
3.13, the Ubuntu `redis-server` (7.0) and Playwright with Chromium and Firefox. In a typical run these are SKIPPED:

| Suite | Why it is skipped here |
|---|---|
| `php -l` and the PHP self-tests on PHP 8.0 and 8.5 | Only PHP 8.3 is installed (CI used 8.0 as the declared floor and 8.5 as the newest release). |
| analyzer self-test on Python 3.9 | Python 3.9 is not installed. |
| analyzer self-test on Python 3.12 (and 3.13 in a fresh container) | Those interpreters lack the analyzer packages; only the 3.11 virtualenv is set up. The access-log report self-test (standard library only) still runs on each. |
| Redis version matrix (5.0.14, 6.2.14, 7.4.1) | CI built these from source; here every suite uses the installed `redis-server`. |
| real web server: Apache 2.4 + `mod_php`, OpenLiteSpeed | Not installed. `.github/ci/webserver-test.sh` installs and reconfigures a system web server as root, so `test-all.sh` runs it only where the server is already installed. |

What these cover can still be run by starting the `ci` workflow by hand (Actions > ci > Run workflow) when a
change touches them (for example a PHP syntax change that must stay valid on 8.0, or `.htaccess` rules).

Other preconditions: `update-prev-e2e` needs the previous release in the git history (`git fetch --unshallow` in a
shallow clone), and `version-check` needs `origin/master`.
