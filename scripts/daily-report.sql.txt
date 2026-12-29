-- The button "Daily report" of the Export page (panel/queries.php). The schema: "Copy the schema" on that page.
-- Only what SQLite 3.25 has too: json_extract() instead of ->>, strftime() instead of unixepoch().

-- name: Requests of the last 7 days by day
SELECT day(ts) AS day, count(*) AS requests, count(DISTINCT ip_id) AS addresses, count(DISTINCT dev) AS devices,
  sum(act = 'challenge' AND sh = 0) AS checks, sum(act IN ('403', '429') AND sh = 0) AS blocked, sum(act = 'allow_bot') AS verified_bots
FROM requests WHERE id >= since(7) GROUP BY day(ts) ORDER BY 1 DESC;

-- name: Autopilot: state
SELECT json_extract(json, '$.mode') AS mode, at(json_extract(json, '$.at')) AS last_run, json_extract(json, '$.error') AS error,
  json_extract(json, '$.day.n') AS actions_today, json_extract(json, '$.day.left') AS over_the_daily_limit,
  json_extract(json, '$.people.limit') AS product_pages_a_day, (SELECT count(*) FROM json_each(panel.json, '$.active')) AS in_force
FROM panel WHERE name = 'autopilot';

-- name: Autopilot: in force
SELECT json_extract(a.value, '$.kind') AS kind, json_extract(a.value, '$.act') AS action, json_extract(a.value, '$.ctype') AS captcha, json_extract(a.value, '$.who') AS who, json_extract(a.value, '$.g.ua') AS user_agent,
  net(json_extract(a.value, '$.asn')) AS network, json_extract(a.value, '$.cc') AS cc, at(json_extract(a.value, '$.made')) AS made, at(json_extract(a.value, '$.until')) AS until, json_extract(a.value, '$.hits') AS requests_met,
  json_extract(a.value, '$.shown') AS visitors_met, json_extract(a.value, '$.solved') AS solved, json_extract(a.value, '$.why') AS why
FROM panel, json_each(panel.json, '$.active') a WHERE panel.name = 'autopilot' ORDER BY json_extract(a.value, '$.made') DESC;

-- name: Autopilot: ended in the last 7 days
SELECT json_extract(a.value, '$.end') AS how, json_extract(a.value, '$.reason') AS reason, json_extract(a.value, '$.kind') AS kind, json_extract(a.value, '$.act') AS action, json_extract(a.value, '$.who') AS who, json_extract(a.value, '$.g.ua') AS user_agent,
  net(json_extract(a.value, '$.asn')) AS network, at(json_extract(a.value, '$.made')) AS made, at(json_extract(a.value, '$.ended')) AS ended, json_extract(a.value, '$.hits') AS requests_met, json_extract(a.value, '$.solved') AS solved
FROM panel, json_each(panel.json, '$.ended') a WHERE panel.name = 'autopilot' AND json_extract(a.value, '$.ended') >= CAST(strftime('%s', 'now') AS INTEGER) - 7 * 86400 ORDER BY json_extract(a.value, '$.ended') DESC;

-- name: Reading allowance: asked and stopped, 24 hours (On)
SELECT json_extract(a.value, '$.dev') AS device, json_extract(a.value, '$.ip') AS ip, net(json_extract(a.value, '$.asn')) AS network, json_extract(a.value, '$.ua') AS user_agent, json_extract(a.value, '$.product') AS products, json_extract(a.value, '$.listing') AS listings,
  json_extract(a.value, '$.asked') AS asked, json_extract(a.value, '$.solved') AS solved, json_extract(a.value, '$.stop') AS stopped, json_extract(a.value, '$.watch') AS price_watcher, json_extract(a.value, '$.basket') AS basket, at(json_extract(a.value, '$.last')) AS last
FROM panel, json_each(panel.json, '$.active') a WHERE panel.name = 'allowance' ORDER BY json_extract(a.value, '$.stop') DESC, json_extract(a.value, '$.asked') DESC;

-- name: Reading allowance: what Preview would have done, by day
SELECT json_extract(panel.json, '$.mode') AS mode, d.key AS day, json_extract(d.value, '$.clients') AS clients, json_extract(d.value, '$.asked') AS asked, json_extract(d.value, '$.stopped') AS stopped, json_extract(d.value, '$.basket') AS with_basket, json_extract(d.value, '$.paid') AS paid,
  json_extract(panel.json, '$.limits.product') AS free_products, json_extract(panel.json, '$.limits.listing') AS free_listings
FROM panel LEFT JOIN json_each(panel.json, '$.days') d WHERE panel.name = 'allowance' ORDER BY d.key DESC;

-- name: Price watchers
SELECT w.key AS client, json_extract(w.value, '$.same') AS same_products, json_extract(w.value, '$.days') AS days_same_of_all, json_extract(w.value, '$.ip') AS ip, net(json_extract(w.value, '$.asn')) AS network, json_extract(w.value, '$.ua') AS user_agent, at(json_extract(w.value, '$.last')) AS last
FROM panel, json_each(panel.json) w WHERE panel.name = 'price_watchers' ORDER BY json_extract(w.value, '$.same') DESC;

-- name: CAPTCHAs by type and result, 24 hours
SELECT cty AS type, cap AS result, count(*) AS n, count(DISTINCT ip_id) AS addresses, sum(cfb IS NOT NULL AND cfb <> '') AS shown_in_its_place, round(avg(ct), 1) AS seconds
FROM requests WHERE id >= since(1) AND cty IS NOT NULL GROUP BY cty, cap ORDER BY cty, n DESC;

-- name: What blocked possible customers, 24 hours
SELECT b.key AS blocked_by, json_extract(b.value, '$.n') AS requests, json_extract(b.value, '$.visitors') AS visitors, json_extract(b.value, '$.paid') AS confirmed_customers, json_extract(b.value, '$.confirmed') AS solved_a_captcha, json_extract(b.value, '$.basket') AS basket_pages,
  json_extract(b.value, '$.checkout') AS checkout_pages, json_extract(b.value, '$.score') AS highest_score, at(json_extract(b.value, '$.last')) AS last, json_extract(b.value, '$.ips') AS ips
FROM panel, json_each(panel.json) b WHERE panel.name = 'blocked_customers' ORDER BY json_extract(b.value, '$.paid') DESC, json_extract(b.value, '$.n') DESC;

-- name: Busiest devices, 24 hours
SELECT dev AS device, count(*) AS requests, count(DISTINCT page_key(p, q)) AS different_pages, sum(page_kind(p, q) = 'product') AS product_views, sum(act IN ('403', '429', 'challenge') AND sh = 0) AS stopped_or_checked,
  count(DISTINCT ip) AS addresses, max(ip) AS one_address, net(max(asn)) AS network, max(sc) AS highest_score, max(tl) AS token, max(ua) AS user_agent
FROM log WHERE id >= since(1) AND dev IN (SELECT dev FROM requests WHERE id >= since(1) AND dev IS NOT NULL AND act <> 'allow_bot' GROUP BY dev ORDER BY count(*) DESC LIMIT 25)
GROUP BY dev ORDER BY requests DESC;

-- name: Busiest addresses, 24 hours
SELECT ip, net(max(asn)) AS network, max(cc) AS cc, count(*) AS requests, count(DISTINCT dev) AS devices, count(DISTINCT ua) AS user_agents, count(DISTINCT page_key(p, q)) AS different_pages,
  sum(act IN ('403', '429', 'challenge') AND sh = 0) AS stopped_or_checked, max(sc) AS highest_score, max(botv) AS crawler, max(ua) AS one_user_agent
FROM log WHERE id >= since(1) AND ip_id IN (SELECT ip_id FROM requests WHERE id >= since(1) GROUP BY ip_id ORDER BY count(*) DESC LIMIT 25)
GROUP BY ip ORDER BY requests DESC;

-- name: New or suspicious groups, 24 hours
SELECT json_extract(g.value, '$.ua') AS user_agent, net(json_extract(g.value, '$.asn')) AS network, json_extract(g.value, '$.cc') AS cc, json_extract(g.value, '$.n') AS page_visits, round(json_extract(g.value, '$.days'), 1) AS a_day_before, json_extract(g.value, '$.ips') AS addresses, json_extract(g.value, '$.sus') AS suspicious
FROM panel, json_each(panel.json, '$.groups') g WHERE panel.name = 'groups' AND (json_extract(g.value, '$.sus') OR json_extract(g.value, '$.days') < 0.1 * (json_extract(g.value, '$.n'))) ORDER BY json_extract(g.value, '$.sus') DESC, json_extract(g.value, '$.n') DESC;

-- name: Jobs that failed or are late
SELECT j.key AS job, json_extract(j.value, '$.state') AS state, json_extract(j.value, '$.last_success') AS last_success, json_extract(j.value, '$.last_failure') AS last_failure, json_extract(j.value, '$.failures') AS failures, json_extract(j.value, '$.last_error') AS last_error
FROM panel, json_each(panel.json) j WHERE panel.name = 'jobs' AND (json_extract(j.value, '$.state') NOT IN ('ok', 'pending', 'unscheduled') OR CAST(strftime('%s', json_extract(j.value, '$.last_failure')) AS INTEGER) >= CAST(strftime('%s', 'now') AS INTEGER) - 86400);

-- name: Open alerts
SELECT json_extract(a.value, '$.level') AS level, json_extract(a.value, '$.text') AS alert FROM panel, json_each(panel.json, '$.alerts') a WHERE panel.name = 'health';
