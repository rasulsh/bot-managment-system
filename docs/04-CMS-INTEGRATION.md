# Bot Guard — CMS Integration

Bot Guard attaches to a PHP application from the outside. It does not need to know
anything about the CMS, and the CMS does not need to know anything about it. This
doc covers how to integrate it cleanly with any PHP CMS, and the specific paths
you must exempt for common platforms.

## The integration model

The guard runs via **`auto_prepend_file`** — PHP loads `prepend.php` before your
application's front controller on every request. This is the whole integration:
one `php.ini` / `.user.ini` line. The guard makes its decision and either gets out
of the way (letting your CMS run normally) or produces its own response (challenge
/ block / 429) before your CMS ever executes.

Because it hooks at the PHP layer, not inside the CMS, it works with any PHP CMS
without a plugin, module, or code change to the CMS. It also means it protects the
CMS *and* everything else served by the same PHP pool.

```
Request ─▶ PHP ─▶ prepend.php (the guard) ─┬─ allow  ─▶ your CMS runs normally
                                            ├─ exempt ─▶ your CMS runs normally
                                            ├─ challenge/403/429 ─▶ guard responds, CMS never runs
                                            └─ any error ─▶ fail-open, your CMS runs normally
```

## Three integration methods, in order of preference

### Method 1 — `auto_prepend_file` (recommended, zero CMS changes)

Set it globally for the PHP pool that serves your CMS:

```ini
; php.ini, .user.ini in the web root, or cPanel MultiPHP INI Editor
auto_prepend_file = "/home/youruser/bot-guard/prepend.php"
```

Pros: no CMS code touched; survives CMS updates; protects the whole pool. This is
the intended method and what the rest of the docs assume.

### Method 2 — include from the CMS entry point

If you cannot set `auto_prepend_file` (some managed hosts restrict it), add one
line at the very top of the CMS's front controller — before it bootstraps:

```php
<?php
require '/home/youruser/bot-guard/prepend.php';
// ... the CMS's own index.php continues below ...
```

Put it as early as possible, before the CMS loads its own framework, so the guard
decides before the CMS spends any work. The guard's fail-open `try/catch` means a
guard error still lets the CMS run.

Caveat: this only protects requests that actually go through that entry point. If
the CMS has multiple entry points (a separate admin `index.php`, an API endpoint),
add the line to each, or prefer Method 1.

### Method 3 — a CMS-native hook (last resort)

Most CMSes have an earliest-possible hook (an mu-plugin in WordPress, a
pre-dispatch event, a bootstrap file). You can `require prepend.php` from there.
This runs later than Methods 1–2 (the CMS framework has already partly loaded), so
you lose some of the "decide before doing any work" benefit, but it still enforces.
Use only when you control neither `php.ini` nor the front controller.

## The exemption list is the important part

Whatever method you use, the one thing you must get right for a CMS is
**`exempt_paths`** (and sometimes `exempt_params`) in `guard/config.php`. Exempt
anything that:

- must never be challenged or blocked (payment callbacks, webhooks, cron, health
  checks), or
- is a machine-to-machine endpoint that legitimately has no browser, no
  Accept-Language, and no cookie (REST/GraphQL APIs, XML-RPC, feeds).

How the decision logic treats them: **every GET without a valid token is
challenged**, whatever headers it sends. `Accept` and `X-Requested-With` are chosen
by the client, so a rule built on them is one a scraper opts out of. Your own
pages are unaffected: static CSS/JS/images never reach PHP, and the XHR/fetch
calls a page makes carry the token cookie its page load obtained. A POST is never
challenged, so form submits and POSTed payment callbacks pass. What does need an
exemption is any **GET made by a machine that has no cookie**: feeds, price or
marketplace APIs, callbacks a gateway makes by GET, cron URLs and uptime monitors.

Also exempt the back office. Staff working in an admin panel make thousands of
requests a day from one browser, which is exactly what the per-device hourly and
daily budgets (`limits.device_hour` / `device_day`) exist to stop elsewhere.

### WordPress

```php
'exempt_paths' => array(
    '/wp-admin/',        // the dashboard
    '/wp-login.php',     // login (has its own protections; don't double up)
    '/wp-cron.php',      // pseudo-cron pings
    '/wp-json/',         // the REST API
    '/xmlrpc.php',       // XML-RPC (or block it entirely at the server if unused)
),
```

If you run WooCommerce, also exempt the payment gateway callback/IPN paths — they
vary by gateway, but they live under `/wc-api/` or `/?wc-api=...` (use
`exempt_params` for the query-string form and list the gateway prefixes, e.g.
`'wc-api' => array('WC_Gateway_')`; an empty prefix matches nothing). Parameter
exemptions only count on the front-controller paths in `exempt_params_paths`
(default `/` and `/index.php`).

### OpenCart

OpenCart routes through `index.php?route=...`, so exemptions are usually by
**parameter**, not path:

```php
'exempt_params' => array(
    'route' => array(
        'payment/',      // all payment extension callbacks
        'api/',          // the OpenCart API, and marketplace/price APIs under it
        'feed/',         // product feeds fetched by machines
        'checkout/',     // optionally, to never risk the checkout flow
    ),
),
'exempt_paths' => array(
    '/admin/',           // the admin panel (adjust if you renamed it)
),
```

This is the platform the system was originally built alongside, so the
`exempt_params` mechanism exists specifically for this `route=` shape. Add the
admin directory (renamed admin folders are common — use your actual one).

#### Staff bypass: shop operators are never checked on the storefront (2026.12.05)

`/admin/` is exempt, but an operator who also browses the storefront all day is
checked, rate-limited and counted like any visitor, and can get a 429. With the
staff bypass, the OpenCart admin gives every signed-in operator a signed cookie,
`_gvs`. While it is valid, the guard lets that browser through the whole site
like an allowlist. It applies no score, JS challenge, CAPTCHA or rate limit,
and it counts nothing. The request is logged with the reason `STAFF` and is
hidden by the monitoring exclusions like an allow list. The dashboard never
counts it as people, bot or unverified.

* **Cookie:** `_gvs` = `<user id>|<expiry>|<HMAC-SHA256>`, with `Path=/; Secure; HttpOnly; SameSite=Lax`.
  An invalid, expired or rotated cookie is simply ignored, and the request is decided as usual.
* **Secret:** `guard/staff.key.php`. The panel creates it on its first page view
  after the install or update. The panel never shows it; *Settings → Staff
  bypass* shows only whether it is set, plus a short fingerprint. **Rotate
  secret** on that tab ends every staff cookie at once.
* **Lifetime:** `staff.ttl` (Settings → Staff bypass), default 43200 s (12 hours). The admin sets the cookie again on
  every admin page, so an operator who keeps the admin open stays exempt.

**The one manual edit (OpenCart 2.0.3.1).** Edit one file in the shop: `admin/controller/common/header.php`
(use your real admin folder if you renamed it). In the class `ControllerCommonHeader`, find the method
`public function index() {` and add these lines as the first lines inside it:

```php
		// Bot Guard: staff bypass (a signed-in operator is never checked on the storefront).
		$gv_staff = '/ABSOLUTE/PATH/TO/bot-guard/guard/integrations/opencart-staff.php';
		if ($this->user->isLogged() && is_file($gv_staff)) {
			try {
				require_once $gv_staff;
				gv_staff_mark($this->user->getId());
			} catch (\Throwable $e) {
			}
		}
```

The `is_file()` check keeps the admin working if Bot Guard is ever moved, rolled back or removed (a bare `require_once` of a
missing file would be a fatal error). The `try` / `catch (\Throwable $e)` keeps it working if the integration file is ever
damaged: on PHP 7 and later a parse error in an included file, and any exception or error thrown while it runs, is caught,
and the admin page renders without the cookie. PHP 5 has no `\Throwable`, so there a damaged file would still be fatal; the
shipped file is tested to parse on PHP 5.4. Replace `/ABSOLUTE/PATH/TO/bot-guard` with the absolute path of your Bot Guard
install: the folder that holds `prepend.php`, `guard/` and `panel/`, for example
`/home/shop/bot-guard`. Use the absolute path, never a relative one: OpenCart
runs the admin from its own folder. Save the file, then:

1. **If the shop uses OCMOD** (Extensions → Modifications lists modifications),
   press **Refresh** on that page. OpenCart runs its cached copy under
   `system/modification/`, and Refresh rebuilds it from the file you edited.
2. Open the admin once (sign in, or reload any admin page). Then open the
   storefront in the same browser. *Logs* shows your requests as **Allowed**
   with the reason **STAFF** (use *Show hidden*: they are hidden like an allow
   list).

Notes:

* `guard/integrations/opencart-staff.php` loads no OpenCart class and no Bot Guard
  code, and it parses on PHP 5.4 and later. It fails silently: if the secret or
  the settings cannot be read, it sets no cookie and the admin page renders as
  always.
* The cookie is `Secure`: **the admin must be opened over https**. Over plain
  http the browser drops it, and the bypass does nothing.
* The cookie belongs to the host the admin runs on. The admin must be on the
  same host name as the storefront (`shop.example/admin/`), not on a separate
  sub-domain.
* The PHP user that runs the shop must be able to read `guard/staff.key.php`
  (written with mode 0600 by the panel, which runs as the same web user on a
  normal install).
* Anyone who copies an operator's cookie skips the guard until it expires.
  `HttpOnly` keeps it away from page scripts. If you suspect a leak, press
  **Rotate secret**.
* To undo, remove the lines again (and press Refresh under Modifications).

#### Tell the guard about verified payments (2026.12.33)

One line in your payment gateway's callback, after the server-side verification, marks a **confirmed customer**, the one sign of a
customer that no request can fake: `if (function_exists('gv_confirm_customer')) { gv_confirm_customer(); }`. It changes no decision.
If the gateway sends the customer back with a `POST`, set a flag in the session there and call it on the next page instead.
Where it goes, and which visitor gets the mark: [16-ORDER-CONFIRMATION.md](16-ORDER-CONFIRMATION.md).

### Magento

```php
'exempt_paths' => array(
    '/admin/',           // or your custom admin frontname
    '/rest/',            // the REST API
    '/graphql',          // the GraphQL endpoint
    '/soap/',            // SOAP API if used
    '/pub/health_check.php',
    // payment callbacks vary by method — exempt each gateway's return/IPN path
),
```

### Drupal

```php
'exempt_paths' => array(
    '/admin/',
    '/jsonapi/',
    '/user/login',
    '/cron/',            // if you expose cron over HTTP with a key
),
```

### Joomla

```php
'exempt_paths' => array(
    '/administrator/',
    '/api/',
),
```

### Laravel and other PHP frameworks

> **Not tested.** This section applies the generic checklist below; no CI job runs a Laravel
> application. Check every route of your own application.

Laravel's front controller is `public/index.php`, served by the same PHP pool, so
`auto_prepend_file` needs nothing from the framework. Exempt what machines call: your API
prefix, webhook and payment-callback routes, and the health-check route (Laravel 11 and later
register `/up` by default). Exempting by path works because Laravel uses path routing (the
`exempt_params` form is for front controllers that select a handler with a query parameter, as
OpenCart does).

```php
'exempt_paths' => array(
    '/api/',        // your API prefix (adjust)
    '/webhooks/',   // payment and service callbacks (adjust)
    '/up',          // the health-check route
),
```

If you cannot set `auto_prepend_file`, put `require '<install-dir>/prepend.php';` on the first
line of `public/index.php` (Method 2 above). A queue worker or `artisan` command runs on the
CLI, which the guard skips.

### A plain PHP site

> **Not tested** beyond the generic mechanism (the repository's own dev router prepends the
> guard in front of a plain PHP script).

Use `auto_prepend_file`, or `require` `prepend.php` at the top of every entry point. Exempt each
script a machine calls (a cron URL, a payment callback, a feed) and your own back office:

```php
'exempt_paths' => array('/cron.php', '/callback/', '/feed.xml', '/admin/'),
```

Applications that are **not written in PHP** (Node, Python, Ruby, static hosting) cannot use the
guard directly: it only sees requests that reach PHP.

### A generic checklist for any CMS

Exempt, at minimum:

1. The admin/back-office path.
2. The login endpoint (it usually has its own brute-force protection; layering the
   challenge on top can lock admins out).
3. Any cron-over-HTTP endpoint.
4. Every REST/GraphQL/SOAP/XML-RPC API base path.
5. Every payment gateway callback / IPN / webhook path (these are server-to-server;
   a challenge would break payments silently).
6. Health checks and uptime-monitor endpoints.

Then run the **monitor period** and read the logs: any legitimate machine client
that shows up with a high shadow-action rate is a missing exemption. Add it before
you enforce.

## Making the honeypot fit the CMS

Set `honeypot_path` to something that 404s on your CMS and that you can link to
invisibly. On most CMSes any unused path works (`/old-archive`, `/legacy`, etc.) —
confirm it genuinely returns 404 and does not collide with a CMS route or a
catch-all. Add the invisible link in a template the CMS renders on every page
(the footer template), and disallow the path in `robots.txt`. See the Setup guide
for the exact link markup.

## The challenge and CMS caching / CDN

Two interactions to know about:

- **Full-page caching (Varnish, CMS page cache, CDN).** The challenge interstitial
  is served with `Cache-Control: no-store`, so it must not be cached. If your cache
  ignores `no-store`, exclude the guard's behaviour from caching — but in practice
  the challenge only fires for token-less navigations, which a good page cache
  should be serving from cache anyway (a cache hit never reaches PHP, so the guard
  never runs on it). Bot Guard is most useful for the *uncached* traffic (logged-in
  users, dynamic pages, and the bots hammering endpoints that bust the cache).
- **The guard cookie and cache keys.** The guard sets a `_gv` cookie. If your cache
  varies on cookies, make sure the `_gv` cookie does not fragment your cache
  needlessly — typically you already strip unknown cookies from the cache key;
  `_gv` can be treated like any other non-cache-affecting cookie.

## CDN in front of the CMS

If a CDN terminates connections in front of your origin, the guard sees the CDN's
IP as `REMOTE_ADDR` unless you tell it otherwise. Set `cdn_ranges` to the CDN's
IPv4 ranges so the guard trusts the last hop of `X-Forwarded-For` to recover the
real client IP. Without this, every visitor behind the CDN shares one IP for
rate-limiting purposes. (CIDR matching is IPv4 only — if your CDN edge is IPv6, see
the code review; you will need to feed the real client IP another way.)

## Updating the CMS

Because the integration is a single `php.ini` / `.user.ini` line (Method 1) or one
`require` (Method 2), a CMS update does not touch Bot Guard and Bot Guard does not
touch the CMS. After a major CMS update, just re-check that no new admin/API path
needs exempting — run a short monitor window and read the logs.

## Multiple sites / multi-tenant

One Bot Guard install can front several sites on the same PHP pool: they share the
guard, the analyzer, and the panel, and their traffic is distinguished in the logs
by host. If sites need different thresholds, run separate installs with separate
`GV_CONFIG` files (point each vhost's `auto_prepend_file` at a different
`prepend.php`, or set the `GV_CONFIG` environment variable per vhost to a different
`config.php`). The config loader honors `GV_CONFIG` before falling back to the
shipped `guard/config.php`.

## Note: the challenge handshake and exemptions

The handshake POST (`X-GV`, `X-GV-P` headers) goes to the same URL as the page and is handled
before exemptions, is metered per IP (`limits.mint`) and needs Redis only for single use.
Exempt paths are unaffected. Add your panel's URL prefix (e.g. `/gv-admin/`) to `exempt_paths`.
