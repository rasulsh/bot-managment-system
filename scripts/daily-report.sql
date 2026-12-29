-- The button "Daily report" of the Export page (panel/queries.php). The schema: "Copy the schema" on that page.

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
SELECT a.value ->> '$.kind' AS kind, a.value ->> '$.act' AS action, a.value ->> '$.ctype' AS captcha, a.value ->> '$.who' AS who, a.value ->> '$.g.ua' AS user_agent,
  net(a.value ->> '$.asn') AS network, a.value ->> '$.cc' AS cc, at(a.value ->> '$.made') AS made, at(a.value ->> '$.until') AS until, a.value ->> '$.hits' AS requests_met,
  a.value ->> '$.shown' AS visitors_met, a.value ->> '$.solved' AS solved, a.value ->> '$.why' AS why
FROM panel, json_each(panel.json, '$.active') a WHERE panel.name = 'autopilot' ORDER BY a.value ->> '$.made' DESC;

-- name: Autopilot: ended in the last 7 days
SELECT a.value ->> '$.end' AS how, a.value ->> '$.reason' AS reason, a.value ->> '$.kind' AS kind, a.value ->> '$.act' AS action, a.value ->> '$.who' AS who, a.value ->> '$.g.ua' AS user_agent,
  net(a.value ->> '$.asn') AS network, at(a.value ->> '$.made') AS made, at(a.value ->> '$.ended') AS ended, a.value ->> '$.hits' AS requests_met, a.value ->> '$.solved' AS solved
FROM panel, json_each(panel.json, '$.ended') a WHERE panel.name = 'autopilot' AND a.value ->> '$.ended' >= unixepoch() - 7 * 86400 ORDER BY a.value ->> '$.ended' DESC;

-- name: Reading allowance: asked and stopped, 24 hours (On)
SELECT a.value ->> '$.dev' AS device, a.value ->> '$.ip' AS ip, net(a.value ->> '$.asn') AS network, a.value ->> '$.ua' AS user_agent, a.value ->> '$.product' AS products, a.value ->> '$.listing' AS listings,
  a.value ->> '$.asked' AS asked, a.value ->> '$.solved' AS solved, a.value ->> '$.stop' AS stopped, a.value ->> '$.watch' AS price_watcher, a.value ->> '$.basket' AS basket, at(a.value ->> '$.last') AS last
FROM panel, json_each(panel.json, '$.active') a WHERE panel.name = 'allowance' ORDER BY a.value ->> '$.stop' DESC, a.value ->> '$.asked' DESC;

-- name: Reading allowance: what Preview would have done, by day
SELECT json_extract(panel.json, '$.mode') AS mode, d.key AS day, d.value ->> '$.clients' AS clients, d.value ->> '$.asked' AS asked, d.value ->> '$.stopped' AS stopped, d.value ->> '$.basket' AS with_basket, d.value ->> '$.paid' AS paid,
  json_extract(panel.json, '$.limits.product') AS free_products, json_extract(panel.json, '$.limits.listing') AS free_listings
FROM panel LEFT JOIN json_each(panel.json, '$.days') d WHERE panel.name = 'allowance' ORDER BY d.key DESC;

-- name: Price watchers
SELECT w.key AS client, w.value ->> '$.same' AS same_products, w.value ->> '$.days' AS days_same_of_all, w.value ->> '$.ip' AS ip, net(w.value ->> '$.asn') AS network, w.value ->> '$.ua' AS user_agent, at(w.value ->> '$.last') AS last
FROM panel, json_each(panel.json) w WHERE panel.name = 'price_watchers' ORDER BY w.value ->> '$.same' DESC;

-- name: CAPTCHAs by type and result, 24 hours
SELECT cty AS type, cap AS result, count(*) AS n, count(DISTINCT ip_id) AS addresses, sum(cfb IS NOT NULL AND cfb <> '') AS shown_in_its_place, round(avg(ct), 1) AS seconds
FROM requests WHERE id >= since(1) AND cty IS NOT NULL GROUP BY cty, cap ORDER BY cty, n DESC;

-- name: What blocked possible customers, 24 hours
SELECT b.key AS blocked_by, b.value ->> '$.n' AS requests, b.value ->> '$.visitors' AS visitors, b.value ->> '$.paid' AS confirmed_customers, b.value ->> '$.confirmed' AS solved_a_captcha, b.value ->> '$.basket' AS basket_pages,
  b.value ->> '$.checkout' AS checkout_pages, b.value ->> '$.score' AS highest_score, at(b.value ->> '$.last') AS last, b.value ->> '$.ips' AS ips
FROM panel, json_each(panel.json) b WHERE panel.name = 'blocked_customers' ORDER BY b.value ->> '$.paid' DESC, b.value ->> '$.n' DESC;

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
SELECT g.value ->> '$.ua' AS user_agent, net(g.value ->> '$.asn') AS network, g.value ->> '$.cc' AS cc, g.value ->> '$.n' AS page_visits, round(g.value ->> '$.days', 1) AS a_day_before, g.value ->> '$.ips' AS addresses, g.value ->> '$.sus' AS suspicious
FROM panel, json_each(panel.json, '$.groups') g WHERE panel.name = 'groups' AND (g.value ->> '$.sus' OR g.value ->> '$.days' < 0.1 * (g.value ->> '$.n')) ORDER BY g.value ->> '$.sus' DESC, g.value ->> '$.n' DESC;

-- name: Jobs that failed or are late
SELECT j.key AS job, j.value ->> '$.state' AS state, j.value ->> '$.last_success' AS last_success, j.value ->> '$.last_failure' AS last_failure, j.value ->> '$.failures' AS failures, j.value ->> '$.last_error' AS last_error
FROM panel, json_each(panel.json) j WHERE panel.name = 'jobs' AND (j.value ->> '$.state' NOT IN ('ok', 'optional', 'not_run') OR unixepoch(j.value ->> '$.last_failure') >= unixepoch() - 86400);

-- name: Open alerts
SELECT a.value ->> '$.level' AS level, a.value ->> '$.text' AS alert FROM panel, json_each(panel.json, '$.alerts') a WHERE panel.name = 'health';
