<?php
if (!defined('GP_BOOT')) { http_response_code(404); exit; }

// The Request log index (2026.12.18): a SQLite copy of the JSONL request log, so that the Request log searches every retained day at once.
//
//   * The JSONL files stay the source of truth. The guard writes them exactly as before and never reads or writes the index; the index can
//     be deleted at any time and is rebuilt from the logs.
//   * Only the background job writes the index (scripts/logindex.php, started every minute by the worker cron line through
//     scripts/logindex-cron.sh). A web request of the panel opens it READ ONLY; a request of the shop never touches it.
//   * pdo_sqlite is used, else the sqlite3 extension. Without either (or with SQLite older than GP_LX_MIN_SQLITE), with the index
//     missing, broken, still being built or switched off, the Request log keeps its day-by-day JSONL pager and says why in one line.
//   * The file is <panel data dir>/logindex.sqlite (data/panel/ by default: outside the web root, next to users.json and the audit log),
//     mode 0600, WAL journal (readers never wait for the writer), busy_timeout, ONE writer (a flock on logindex.sqlite.lock).
//
// Files next to the database:
//   logindex.sqlite.status.json   what the last job run did (rows, size, lag, backfill progress, errors): the Health and tasks card
//   logindex.sqlite.request.json  what an admin asked for on Health and tasks (build for all retained days, rebuild); the job consumes it
//   logindex.sqlite.off           present = the index is switched off (the job does nothing, the Request log uses the JSONL pager)
//   logindex.sqlite.lock          the writer's lock
//
// Schema (GP_LX_SCHEMA): see gp_lx_schema_sql(). One row per decision line of the log in `requests`; the user agent, the path and the
// address are kept once each in the small tables ua, paths and ips, and a row holds their numbers. requests.id is the time order:
// id = ts in milliseconds * 1024 + a counter, so ORDER BY id DESC is "newest first" ((ts, id) keyset pagination with one integer) and every
// index on one column (ip_id, dev, ua_id, path_id, act) is in effect an index on (column, ts). Each row keeps its day file and its byte
// offset in the day's text (file_id, off), so the full original line can be read again (gp_lx_raw).
//
// A day's text is the .gz archive (when there is one) followed by the plain file (when there is one and it is newer than the archive):
// exactly what the log rotation keeps, also while it merges late rows into an archive (scripts/guard-logrotate.sh), so the byte offsets
// stay valid when a day is compressed. A day whose files were replaced (the first line changed, or it got shorter) is indexed again.

define('GP_LX_SCHEMA', 1);
define('GP_LX_MIN_SQLITE', '3.8.3');
define('GP_LX_BATCH', 4000);                       // lines per write transaction (fewer under a rows-per-second limit: gp_lx_cx)
define('GP_LX_MAX_RPS', 5000);                     // default limit of the job: rows (requests) written per second (0 = none)
define('GP_LX_ID_MUL', 1024);                      // id = ts_ms * GP_LX_ID_MUL + n
define('GP_LX_LAG_WARN', 300);                     // seconds behind the log before Health and tasks warns
define('GP_LX_PENDING_KEEP', 3600);                // seconds a decision row waits for its outcome line in the live day

// ------------------------------------------------------------------ driver

// A thin layer over PDO (pdo_sqlite) or SQLite3: the same few calls on either, prepared statements only, exceptions on error.
final class GpLxDb {
	public $kind = '';
	public $h = null;
	public $path = '';
	public $ro = false;
	private $st = array();

	// The extension to use: 'pdo', 'sqlite3' or '' (none). GV_LOGINDEX_DRIVER=none|pdo|sqlite3 narrows it (tests simulate a PHP without one).
	public static function available() {
		$want = getenv('GV_LOGINDEX_DRIVER');
		$want = is_string($want) ? strtolower(trim($want)) : '';
		if ($want === 'none') { return ''; }
		$pdo = class_exists('PDO', false) && in_array('sqlite', PDO::getAvailableDrivers(), true);
		$s3 = class_exists('SQLite3', false);
		if ($want === 'sqlite3') { return $s3 ? 'sqlite3' : ''; }
		if ($want === 'pdo') { return $pdo ? 'pdo' : ''; }
		return $pdo ? 'pdo' : ($s3 ? 'sqlite3' : '');
	}

	// The SQLite library version of the extension in use, without opening a file ('' without one).
	public static function lib_version() {
		try {
			$kind = self::available();
			if ($kind === 'sqlite3') { $v = SQLite3::version(); return (string)($v['versionString'] ?? ''); }
			if ($kind === 'pdo') { $p = new PDO('sqlite::memory:'); return (string)$p->query('SELECT sqlite_version()')->fetchColumn(); }
		} catch (\Throwable $e) { /* reported as unknown */ }
		return '';
	}

	// A pdo_sqlite constant without the deprecation of PHP 8.5: Pdo\Sqlite::X where it exists (8.4+), else PDO::SQLITE_X.
	private static function pc($name) {
		if (class_exists('Pdo\\Sqlite', false) && defined('Pdo\\Sqlite::' . $name)) { return constant('Pdo\\Sqlite::' . $name); }
		return constant('PDO::SQLITE_' . $name);
	}

	public static function open($path, $ro) {
		$kind = self::available();
		if ($kind === '') { throw new RuntimeException('no SQLite extension'); }
		$db = new self();
		$db->kind = $kind; $db->path = $path; $db->ro = (bool)$ro;
		if ($kind === 'pdo') {
			$opt = array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5);
			if ($ro) { $opt[self::pc('ATTR_OPEN_FLAGS')] = self::pc('OPEN_READONLY'); }
			$db->h = new PDO('sqlite:' . $path, null, null, $opt);
		} else {
			$db->h = new SQLite3($path, $ro ? SQLITE3_OPEN_READONLY : (SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE));
			$db->h->enableExceptions(true);
			$db->h->busyTimeout(5000);
		}
		return $db;
	}

	private function stmt($sql) {
		if (!isset($this->st[$sql])) {
			if (count($this->st) > 64) { $this->st = array(); }
			$this->st[$sql] = $this->h->prepare($sql);
		}
		return $this->st[$sql];
	}

	private function bind($s, array $p) {
		$i = 0;
		foreach ($p as $v) {
			$i++;
			if ($this->kind === 'pdo') {
				if ($v === null) { $s->bindValue($i, null, PDO::PARAM_NULL); }
				elseif (is_int($v) || is_bool($v)) { $s->bindValue($i, (int)$v, PDO::PARAM_INT); }
				else { $s->bindValue($i, is_float($v) ? (string)$v : (string)$v, PDO::PARAM_STR); }
			} else {
				if ($v === null) { $s->bindValue($i, null, SQLITE3_NULL); }
				elseif (is_int($v) || is_bool($v)) { $s->bindValue($i, (int)$v, SQLITE3_INTEGER); }
				elseif (is_float($v)) { $s->bindValue($i, $v, SQLITE3_FLOAT); }
				else { $s->bindValue($i, (string)$v, SQLITE3_TEXT); }
			}
		}
	}

	// Every row of a query, as associative arrays.
	public function all($sql, array $p = array()) {
		$s = $this->stmt($sql);
		if ($this->kind === 'pdo') {
			$this->bind($s, $p);
			$s->execute();
			$rows = $s->fetchAll(PDO::FETCH_ASSOC);
			$s->closeCursor();
			return $rows;
		}
		$s->reset(); $s->clear();
		$this->bind($s, $p);
		$res = $s->execute();
		$rows = array();
		while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) { $rows[] = $r; }
		$res->finalize();
		return $rows;
	}

	// The rows one at a time (a long scan keeps no list in memory).
	public function each($sql, array $p = array()) {
		$s = $this->stmt($sql);
		if ($this->kind === 'pdo') {
			$this->bind($s, $p);
			$s->execute();
			try { while (($r = $s->fetch(PDO::FETCH_ASSOC)) !== false) { yield $r; } } finally { $s->closeCursor(); }
			return;
		}
		$s->reset(); $s->clear();
		$this->bind($s, $p);
		$res = $s->execute();
		try { while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) { yield $r; } } finally { $res->finalize(); }
	}

	public function one($sql, array $p = array()) { $r = $this->all($sql, $p); return $r ? $r[0] : null; }
	public function val($sql, array $p = array()) { $r = $this->one($sql, $p); return $r === null ? null : reset($r); }

	// A write: returns the number of rows it changed.
	public function run($sql, array $p = array()) {
		$s = $this->stmt($sql);
		if ($this->kind === 'pdo') {
			$this->bind($s, $p);
			$s->execute();
			$n = $s->rowCount();
			$s->closeCursor();
			return (int)$n;
		}
		$s->reset(); $s->clear();
		$this->bind($s, $p);
		$res = $s->execute();
		if ($res instanceof SQLite3Result) { $res->finalize(); }
		return (int)$this->h->changes();
	}

	// One statement without parameters (schema, PRAGMA, BEGIN / COMMIT), prepared and stepped to its end: a PRAGMA such as incremental_vacuum
	// does one page per row it returns. Not cached. (No exec(): the panel's self-test allows no function of that name under panel/.)
	public function sql($sql) {
		$s = $this->h->prepare($sql);
		if ($this->kind === 'pdo') {
			$s->execute();
			if ($s->columnCount() > 0) { while ($s->fetch(PDO::FETCH_NUM) !== false) { /* step on */ } }
			$s->closeCursor();
			return;
		}
		$r = $s->execute();
		// fetchArray() on the result of a statement without columns would run it again: only a statement with columns is stepped on.
		if ($r instanceof SQLite3Result) { if ($r->numColumns() > 0) { while ($r->fetchArray(SQLITE3_NUM) !== false) { /* step on */ } } $r->finalize(); }
		$s->close();
	}

	// Statements on TEMP tables only (the long id list of a search). A reader is query_only, which refuses TEMP tables too; its file is open
	// read only (SQLITE_OPEN_READONLY), so lifting query_only for these statements still writes nothing to the index.
	public function temp(callable $fn) {
		if (!$this->ro) { return $fn($this); }
		$this->sql('PRAGMA query_only=0');
		try { return $fn($this); } finally { $this->sql('PRAGMA query_only=1'); }
	}

	// The statement of an operator (panel/queries.php): $fn gets each row as a list and says whether to go on; returns the names of the columns.
	// Not cached, no parameters. Only what is fetched is computed, as far as SQLite can.
	public function read_only_rows($sql, callable $fn) {
		$s = $this->h->prepare($sql);
		$cols = array();
		if ($this->kind === 'pdo') {
			$s->execute();
			for ($i = 0, $n = $s->columnCount(); $i < $n; $i++) { $cols[] = (string)($s->getColumnMeta($i)['name'] ?? ''); }
			while (($r = $s->fetch(PDO::FETCH_NUM)) !== false) { if (!$fn($r)) { break; } }
			$s->closeCursor();
			return $cols;
		}
		if (!$s->readOnly()) { throw new RuntimeException('not a read-only statement'); }
		$res = $s->execute();
		for ($i = 0, $n = $res->numColumns(); $i < $n; $i++) { $cols[] = (string)$res->columnName($i); }
		while (($r = $res->fetchArray(SQLITE3_NUM)) !== false) { if (!$fn($r)) { break; } }
		$res->finalize();
		return $cols;
	}

	public function lastId() { return (int)($this->kind === 'pdo' ? $this->h->lastInsertId() : $this->h->lastInsertRowID()); }
	public function version() { return (string)$this->val('SELECT sqlite_version()'); }
	public function close() { $this->st = array(); if ($this->kind === 'sqlite3' && $this->h) { $this->h->close(); } $this->h = null; }
}

// ------------------------------------------------------------------ paths and state files

function gp_lx_db_path() {
	$e = getenv('GV_LOGINDEX_DB');
	if (is_string($e) && $e !== '') { return $e; }
	return gv_panel_data_path('logindex.sqlite');
}
function gp_lx_status_path() { return gp_lx_db_path() . '.status.json'; }
function gp_lx_request_path() { return gp_lx_db_path() . '.request.json'; }
function gp_lx_off_path() { return gp_lx_db_path() . '.off'; }
function gp_lx_is_off() { clearstatcache(true, gp_lx_off_path()); return is_file(gp_lx_off_path()); }

// A small JSON file, written whole (temp + rename), 0600.
function gp_lx_json_write($path, array $data) {
	$tmp = $path . '.tmp' . getmypid();
	$old = umask(0077);
	$ok = @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n") !== false;
	umask($old);
	if ($ok) { @chmod($tmp, 0600); $ok = @rename($tmp, $path); }
	if (!$ok) { @unlink($tmp); }
	return $ok;
}
function gp_lx_json_read($path) {
	clearstatcache(true, $path);
	if (!is_file($path)) { return null; }
	$j = json_decode((string)@file_get_contents($path, false, null, 0, 1048576), true);
	return is_array($j) ? $j : null;
}

function gp_lx_status() { return gp_lx_json_read(gp_lx_status_path()); }

// What an admin asked for (Health and tasks): array('backfill' => bool, 'rebuild' => bool, 'by' => user, 'at' => time).
function gp_lx_request_get() { $r = gp_lx_json_read(gp_lx_request_path()); return is_array($r) ? $r : array(); }
// The job takes the request (under its lock) by renaming the file first: a button pressed while a run reads it writes a new file, which
// the next run takes; no press is lost and none is done twice (2026.12.18).
function gp_lx_request_take() {
	$p = gp_lx_request_path();
	$tmp = $p . '.taken' . getmypid();
	clearstatcache(true, $p);
	if (!is_file($p) || !@rename($p, $tmp)) { return array(); }
	$r = gp_lx_json_read($tmp);
	@unlink($tmp);
	return is_array($r) ? $r : array();
}
// $days: a backfill of only the newest so many days (Autopilot's look at the last week); one for every kept day includes it.
function gp_lx_request_set($what, $actor, $days = 0) {
	$r = gp_lx_request_get();
	if ($what === 'rebuild') { $r['rebuild'] = true; $r['backfill'] = true; unset($r['days']); }
	elseif ($what === 'backfill') {
		if ($days > 0 && empty($r['backfill'])) { $r['days'] = (int)$days; } elseif ($days <= 0) { unset($r['days']); }
		$r['backfill'] = true;
	}
	elseif ($what === 'cancel') { $r = array('cancel' => true); }
	$r['by'] = (string)$actor; $r['at'] = time();
	return gp_lx_json_write(gp_lx_request_path(), $r);
}
function gp_lx_set_off($off) {
	if ($off) { $old = umask(0077); $ok = @file_put_contents(gp_lx_off_path(), date('c') . "\n") !== false; umask($old); return $ok; }
	return !is_file(gp_lx_off_path()) || @unlink(gp_lx_off_path());
}

// The database and its WAL files, in bytes.
function gp_lx_db_bytes($path = null) {
	$path = $path === null ? gp_lx_db_path() : $path;
	$n = 0;
	foreach (array('', '-wal', '-shm') as $s) { clearstatcache(true, $path . $s); if (is_file($path . $s)) { $n += (int)@filesize($path . $s); } }
	return $n;
}

// ------------------------------------------------------------------ opening

function gp_lx_version_ok($v) { return $v !== '' && version_compare($v, GP_LX_MIN_SQLITE, '>='); }

// The schema. auto_vacuum must be set before the first table (incremental: the daily retention hands freed pages back to the disk).
function gp_lx_schema_sql() {
	return array(
		'CREATE TABLE meta (k TEXT PRIMARY KEY, v TEXT)',
		// One row per day file: what was read of it (off = bytes of the day's text, complete lines only) and how it looked then.
		'CREATE TABLE files (file_id INTEGER PRIMARY KEY, day TEXT NOT NULL UNIQUE, name TEXT NOT NULL,'
			. ' gz_size INTEGER, gz_mtime INTEGER, gz_usize INTEGER, pl_size INTEGER, pl_mtime INTEGER, pl_on INTEGER NOT NULL DEFAULT 0,'
			. ' off INTEGER NOT NULL DEFAULT 0, head TEXT NOT NULL DEFAULT \'\', rows INTEGER NOT NULL DEFAULT 0, bad INTEGER NOT NULL DEFAULT 0,'
			. ' min_id INTEGER, max_id INTEGER, done INTEGER NOT NULL DEFAULT 0, updated INTEGER)',
		'CREATE TABLE ips (ip_id INTEGER PRIMARY KEY, ip TEXT NOT NULL UNIQUE, ipx TEXT)',
		'CREATE INDEX ix_ips_x ON ips(ipx)',
		'CREATE TABLE ua (ua_id INTEGER PRIMARY KEY, ua TEXT NOT NULL UNIQUE)',
		'CREATE TABLE paths (path_id INTEGER PRIMARY KEY, p TEXT NOT NULL UNIQUE)',
		'CREATE TABLE requests (id INTEGER PRIMARY KEY, ts INTEGER NOT NULL, file_id INTEGER NOT NULL, off INTEGER NOT NULL, rid TEXT,'
			. ' ip_id INTEGER NOT NULL, dev TEXT, ua_id INTEGER NOT NULL, path_id INTEGER NOT NULL, m TEXT, q TEXT, act TEXT NOT NULL, rs TEXT,'
			. ' sc INTEGER NOT NULL DEFAULT 0, esc INTEGER NOT NULL DEFAULT 0, st INTEGER, cc TEXT, asn INTEGER, tok TEXT NOT NULL DEFAULT \'\','
			. ' botv TEXT, ovr TEXT NOT NULL DEFAULT \'\', sh INTEGER, hold INTEGER, tl TEXT, aj INTEGER, cap TEXT, cty TEXT, cfb TEXT, ct INTEGER, tt TEXT, bp TEXT, app TEXT, hst INTEGER)',
		'CREATE INDEX ix_r_ip ON requests(ip_id)',
		'CREATE INDEX ix_r_dev ON requests(dev) WHERE dev IS NOT NULL',
		'CREATE INDEX ix_r_ua ON requests(ua_id)',
		'CREATE INDEX ix_r_path ON requests(path_id)',
		'CREATE INDEX ix_r_act ON requests(act) WHERE act <> \'allow\'',
		gp_lx_marks_sql(),
		// Decision rows whose outcome line (o = 1, the HTTP status) has not been read yet.
		'CREATE TABLE pending (rid TEXT PRIMARY KEY, id INTEGER NOT NULL, file_id INTEGER NOT NULL)',
	);
}

// How far the check page got inside an app (2026.12.45, guard/challenge.php gv_app_mark_take): act = app_js or app_nojs, of = the rid of the page's
// row in requests. A table of its own, because these are no requests of a visitor: nothing that counts requests can count them.
function gp_lx_marks_sql() { return 'CREATE TABLE IF NOT EXISTS app_marks (file_id INTEGER NOT NULL, off INTEGER NOT NULL, ts INTEGER NOT NULL, act TEXT NOT NULL, of TEXT NOT NULL, app TEXT, PRIMARY KEY (file_id, off)) WITHOUT ROWID'; }

// Create the file 0600 (the -wal and -shm files SQLite makes next to it take the same mode).
function gp_lx_prepare_file($path) {
	clearstatcache(true, $path);
	if (is_file($path)) { return; }
	$dir = dirname($path);
	if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
	$old = umask(0077);
	$fh = @fopen($path, 'x');
	umask($old);
	if ($fh) { fclose($fh); }
	@chmod($path, 0600);
}

// The writer (the background job only). Creates the schema on an empty file. Throws on any error; a database of another schema
// version throws 'schema' (the caller rebuilds it).
function gp_lx_open_writer($path) {
	gp_lx_prepare_file($path);
	$db = GpLxDb::open($path, false);
	$db->sql('PRAGMA busy_timeout=5000');
	$v = $db->version();
	if (!gp_lx_version_ok($v)) { $db->close(); throw new RuntimeException('SQLite ' . $v . ' is older than ' . GP_LX_MIN_SQLITE); }
	$fresh = (int)$db->val("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = 'meta'") === 0;
	if ($fresh) {
		if ((int)$db->val("SELECT count(*) FROM sqlite_master") > 0) { $db->close(); throw new RuntimeException('schema'); }
		$db->sql('PRAGMA auto_vacuum=INCREMENTAL');
	}
	$db->sql('PRAGMA journal_mode=WAL');
	$db->sql('PRAGMA synchronous=NORMAL');
	$db->sql('PRAGMA cache_size=-65536');
	$db->sql('PRAGMA temp_store=MEMORY');
	$db->sql('PRAGMA journal_size_limit=67108864');
	if ($fresh) {
		$db->sql('BEGIN IMMEDIATE');
		foreach (gp_lx_schema_sql() as $sql) { $db->sql($sql); }
		$db->run('INSERT INTO meta (k, v) VALUES (?, ?)', array('schema', (string)GP_LX_SCHEMA));
		$db->run('INSERT INTO meta (k, v) VALUES (?, ?)', array('created', (string)time()));
		// The days the job keeps up to date from the start: yesterday and today. Older days come with the backfill.
		$db->run('INSERT INTO meta (k, v) VALUES (?, ?)', array('scope_from', date('Ymd', time() - 86400)));
		$db->sql('COMMIT');
	}
	if ((string)gp_lx_meta($db, 'schema') !== (string)GP_LX_SCHEMA) { $db->close(); throw new RuntimeException('schema'); }
	// 2026.12.26: the log's AJAX flag (panel/insights.php). A column added to an existing index, not a new schema: nothing is read again,
	// rows written before stay NULL, and an older panel after a rollback leaves it empty.
	if (!gp_lx_has_aj($db)) { $db->sql('ALTER TABLE requests ADD COLUMN aj INTEGER'); }
	// 2026.12.39: what happened with a CAPTCHA (cap), of which type (cty), in place of a service (cfb), the seconds a solve took (ct) and the types
	// the visitor's pass holds (tt). Added the same way.
	if (!gp_lx_has_cty($db)) { foreach (array('cap TEXT', 'cty TEXT', 'cfb TEXT', 'ct INTEGER', 'tt TEXT') as $c) { if (!gp_lx_has($db, strtok($c, ' '))) { $db->sql('ALTER TABLE requests ADD COLUMN ' . $c); } } }
	// 2026.12.42: the product number an "add to basket" request sent.
	if (!gp_lx_has($db, 'bp')) { $db->sql('ALTER TABLE requests ADD COLUMN bp TEXT'); }
	// 2026.12.45: the app a visitor came with, the status its check page was sent with, and the marks of these pages.
	foreach (array('app TEXT', 'hst INTEGER') as $c) { if (!gp_lx_has($db, strtok($c, ' '))) { $db->sql('ALTER TABLE requests ADD COLUMN ' . $c); } }
	$db->sql(gp_lx_marks_sql());
	$db->sql('CREATE INDEX IF NOT EXISTS ix_r_hst ON requests(id) WHERE hst IS NOT NULL');
	$db->sql('CREATE INDEX IF NOT EXISTS ix_r_cty ON requests(ts) WHERE cty IS NOT NULL');
	return $db;
}

function gp_lx_has($db, $col) {
	foreach ($db->all('PRAGMA table_info(requests)') as $c) { if ((string)$c['name'] === $col) { return true; } }
	return false;
}
function gp_lx_has_aj($db) { return gp_lx_has($db, 'aj'); }
function gp_lx_has_cty($db) { return gp_lx_has($db, 'tt'); }          // the last of the five that is added

// A reader for the panel: read only, never waits long, never writes (query_only).
function gp_lx_open_reader($path = null) {
	$path = $path === null ? gp_lx_db_path() : $path;
	$db = GpLxDb::open($path, true);
	$db->sql('PRAGMA busy_timeout=3000');
	$db->sql('PRAGMA query_only=1');
	$db->sql('PRAGMA cache_size=-16384');
	$db->sql('PRAGMA temp_store=MEMORY');
	return $db;
}

function gp_lx_meta($db, $k) { return $db->val('SELECT v FROM meta WHERE k = ?', array((string)$k)); }
function gp_lx_meta_set($db, $k, $v) {
	if ($db->run('UPDATE meta SET v = ? WHERE k = ?', array((string)$v, (string)$k)) === 0) { $db->run('INSERT INTO meta (k, v) VALUES (?, ?)', array((string)$k, (string)$v)); }
}

// Delete the database and its side files (rebuild, or a broken file). The status, request and off files stay.
function gp_lx_drop($path) {
	foreach (array('', '-wal', '-shm', '-journal') as $s) { if (is_file($path . $s)) { @unlink($path . $s); } }
	clearstatcache();
	return !is_file($path);
}

// Whether an exception means the file itself is unusable (rebuild it) rather than a passing condition (busy, disk full).
function gp_lx_is_broken(\Throwable $e) {
	$m = strtolower($e->getMessage());
	return $m === 'schema' || strpos($m, 'malformed') !== false || strpos($m, 'not a database') !== false || strpos($m, 'no such table') !== false
		|| strpos($m, 'no such column') !== false || strpos($m, 'corrupt') !== false;
}

// ------------------------------------------------------------------ the panel's view of the index

// Whether the Request log can search the index, and why not. Cached for the request. array(
//   mode     'index' | 'fallback'
//   why      '' | off | no_driver | old_sqlite | missing | building | broken
//   db       a read-only GpLxDb in index mode, else null
//   driver, sqlite (the web server's PHP), status (the job's last status file or null), scope_from (oldest day kept up to date),
//   lag      seconds since the job last caught up with the log (null: never)
// )
function gp_lx_state($reset = false) {
	static $st = null;
	if ($reset) { if ($st && $st['db']) { $st['db']->close(); } $st = null; }
	if ($st !== null) { return $st; }
	$st = array('mode' => 'fallback', 'why' => '', 'db' => null, 'driver' => GpLxDb::available(), 'sqlite' => '', 'status' => gp_lx_status(),
		'scope_from' => '', 'lag' => null, 'path' => gp_lx_db_path(), 'error' => '');
	$s = $st['status'];
	if (is_array($s) && (int)($s['caught_up_at'] ?? 0) > 0) { $st['lag'] = max(0, time() - (int)$s['caught_up_at']); }
	if (gp_lx_is_off()) { $st['why'] = 'off'; return $st; }
	if ($st['driver'] === '') { $st['why'] = 'no_driver'; return $st; }
	clearstatcache(true, $st['path']);
	if (!is_file($st['path']) || (int)@filesize($st['path']) === 0) { $st['why'] = 'missing'; return $st; }
	try {
		$db = gp_lx_open_reader($st['path']);
		$st['sqlite'] = $db->version();
		if (!gp_lx_version_ok($st['sqlite'])) { $db->close(); $st['why'] = 'old_sqlite'; return $st; }
		$meta = array();
		foreach ($db->all('SELECT k, v FROM meta') as $r) { $meta[(string)$r['k']] = (string)$r['v']; }
		if (($meta['schema'] ?? '') !== (string)GP_LX_SCHEMA) { $db->close(); $st['why'] = 'broken'; return $st; }
		if (($meta['ready'] ?? '') !== '1') { $db->close(); $st['why'] = 'building'; return $st; }
		$st['scope_from'] = (string)($meta['scope_from'] ?? '');
		$st['db'] = $db;
		$st['mode'] = 'index';
	} catch (\Throwable $e) {
		$st['why'] = 'broken';
		$st['error'] = $e->getMessage();
	}
	return $st;
}

// ------------------------------------------------------------------ the day files

// The files of one day and which of them make its text: array('gz' => null|array(path, size, mtime), 'plain' => null|array(...), 'pl_on' => bool).
// The plain file follows the archive only when it is NEWER than the archive: the rotation gives a merged archive the modification time of the
// plain file and removes the plain file a moment later, so a plain file that is not newer is already inside the archive.
function gp_lx_day_files($dir, $day) {
	$base = rtrim($dir, '/\\') . '/guard-' . $day . '.jsonl';
	$out = array('gz' => null, 'plain' => null, 'pl_on' => false);
	foreach (array('gz' => $base . '.gz', 'plain' => $base) as $k => $p) {
		clearstatcache(true, $p);
		if (is_file($p) && !is_link($p)) { $out[$k] = array('path' => $p, 'size' => (int)@filesize($p), 'mtime' => (int)@filemtime($p)); }
	}
	$out['pl_on'] = $out['plain'] !== null && ($out['gz'] === null || $out['plain']['mtime'] > $out['gz']['mtime']);
	return $out;
}

// The days that have a log file in $dir, newest first.
function gp_lx_log_days($dir) {
	$days = array();
	foreach ((array)@glob(rtrim($dir, '/\\') . '/guard-*') as $f) {
		if (preg_match('/\/guard-(\d{8})\.jsonl(\.gz)?$/', $f, $m)) { $days[$m[1]] = true; }
	}
	$d = array_map('strval', array_keys($days));
	rsort($d, SORT_STRING);
	return $d;
}

// Uncompressed size of a .gz file (all of its members), or -1 when it cannot be read.
function gp_lx_gz_usize($path) {
	$gz = @gzopen($path, 'rb');
	if (!$gz) { return -1; }
	$n = 0;
	while (!gzeof($gz)) { $c = gzread($gz, 1048576); if ($c === false || $c === '') { break; } $n += strlen($c); }
	gzclose($gz);
	return $n;
}

// Complete lines of a .gz file from uncompressed byte $from (a line start): yields array(start, line, end).
function gp_lx_gz_lines($path, $from) {
	$gz = @gzopen($path, 'rb');
	if (!$gz) { return; }
	$at = 0; $buf = '';
	try {
		while (!gzeof($gz)) {
			$chunk = gzread($gz, 1048576);
			if ($chunk === false || $chunk === '') { break; }
			if ($buf === '' && $at < $from) {
				$len = strlen($chunk);
				if ($at + $len <= $from) { $at += $len; continue; }
				$chunk = (string)substr($chunk, $from - $at);
				$at = $from;
			}
			$buf .= $chunk;
			$off = 0;
			while (($nl = strpos($buf, "\n", $off)) !== false) {
				yield array($at + $off, substr($buf, $off, $nl - $off), $at + $nl + 1);
				$off = $nl + 1;
			}
			$at += $off;
			$buf = (string)substr($buf, $off);
		}
	} finally { gzclose($gz); }
}

// Complete lines of a plain file from byte $from (a line start) up to $size: yields array(start, line, end).
function gp_lx_plain_lines($path, $from, $size) {
	$fh = @fopen($path, 'rb');
	if (!$fh) { return; }
	try {
		fseek($fh, $from, SEEK_SET);
		$at = $from; $buf = '';
		while ($at + strlen($buf) < $size) {
			$chunk = fread($fh, (int)min(1048576, $size - $at - strlen($buf)));
			if ($chunk === false || $chunk === '') { break; }
			$buf .= $chunk;
			$off = 0;
			while (($nl = strpos($buf, "\n", $off)) !== false) {
				yield array($at + $off, substr($buf, $off, $nl - $off), $at + $nl + 1);
				$off = $nl + 1;
			}
			$at += $off;
			$buf = (string)substr($buf, $off);
		}
	} finally { fclose($fh); }
}

// The day's text from byte $from: the archive's lines, then the plain file's (offsets after the archive's size).
function gp_lx_day_lines(array $src, $from, $gz_usize) {
	if ($src['gz'] !== null && $from < $gz_usize) {
		foreach (gp_lx_gz_lines($src['gz']['path'], $from) as $l) { if ($l[2] > $gz_usize) { break; } yield $l; }
		$from = $gz_usize;
	}
	if ($src['pl_on']) {
		$base = $src['gz'] !== null ? $gz_usize : 0;
		foreach (gp_lx_plain_lines($src['plain']['path'], max(0, $from - $base), $src['plain']['size']) as $l) { yield array($l[0] + $base, $l[1], $l[2] + $base); }
	}
}

// A fingerprint of the day's first line (it never changes while a day only grows): '' while the day has no complete line.
function gp_lx_head(array $src) {
	$line = '';
	if ($src['gz'] !== null) {
		$gz = @gzopen($src['gz']['path'], 'rb');
		if ($gz) { $b = (string)gzread($gz, 8192); gzclose($gz); $p = strpos($b, "\n"); if ($p !== false) { $line = substr($b, 0, $p); } }
	} elseif ($src['pl_on']) {
		$fh = @fopen($src['plain']['path'], 'rb');
		if ($fh) { $b = (string)fread($fh, 8192); fclose($fh); $p = strpos($b, "\n"); if ($p !== false) { $line = substr($b, 0, $p); } }
	}
	return $line === '' ? '' : sha1($line);
}

// ------------------------------------------------------------------ writing rows

// The hex form of an address for range searches: '4' + 8 hex digits (IPv4) or '6' + 32 (IPv6); null when it is not an address.
function gp_lx_ipx($ip) {
	$b = @inet_pton((string)$ip);
	if ($b === false) { return null; }
	return (strlen($b) === 4 ? '4' : '6') . bin2hex($b);
}

// The number of a user agent, path or address, created when new. $cx caches what it has seen.
function gp_lx_dict(array &$cx, $kind, $value) {
	$value = (string)$value;
	if (isset($cx['dict'][$kind][$value])) { return $cx['dict'][$kind][$value]; }
	$db = $cx['db'];
	if ($kind === 'ua') { $id = $db->val('SELECT ua_id FROM ua WHERE ua = ?', array($value)); }
	elseif ($kind === 'p') { $id = $db->val('SELECT path_id FROM paths WHERE p = ?', array($value)); }
	else { $id = $db->val('SELECT ip_id FROM ips WHERE ip = ?', array($value)); }
	if ($id === null) {
		if ($kind === 'ua') { $db->run('INSERT INTO ua (ua) VALUES (?)', array($value)); }
		elseif ($kind === 'p') { $db->run('INSERT INTO paths (p) VALUES (?)', array($value)); }
		else { $db->run('INSERT INTO ips (ip, ipx) VALUES (?, ?)', array($value, gp_lx_ipx($value))); }
		$id = $db->lastId();
	}
	if (count($cx['dict'][$kind]) >= 50000) { $cx['dict'][$kind] = array(); }
	return $cx['dict'][$kind][$value] = (int)$id;
}

// A decision line as the values of a requests row (without id, file and offset), or null when it is not one.
function gp_lx_row_values(array $r) {
	$ts = isset($r['ts']) && is_numeric($r['ts']) ? (float)$r['ts'] : 0.0;
	if ($ts <= 0) { return null; }
	$str = function ($k) use ($r) { return isset($r[$k]) && is_scalar($r[$k]) ? (string)$r[$k] : ''; };
	$rs = array();
	foreach ((isset($r['rs']) && is_array($r['rs'])) ? $r['rs'] : array() as $c) { if (is_string($c) && $c !== '') { $rs[] = str_replace("\x1f", '', $c); } }
	$rid = $str('rid');
	return array(
		'ts' => (int)round($ts * 1000), 'rid' => ($rid !== '' && strlen($rid) <= 64) ? $rid : null,
		'ip' => substr($str('ip'), 0, 100), 'dev' => $str('dev') !== '' ? substr($str('dev'), 0, 128) : null,
		'ua' => $str('ua'), 'p' => $str('p'),
		'm' => $str('m') !== '' ? $str('m') : null, 'q' => $str('q') !== '' ? $str('q') : null,
		'act' => strtolower($str('act')), 'rs' => $rs ? "\x1f" . implode("\x1f", $rs) . "\x1f" : null,
		'sc' => (int)($r['sc'] ?? 0), 'esc' => (int)($r['esc'] ?? 0), 'st' => null,
		'cc' => $str('cc') !== '' ? $str('cc') : null, 'asn' => isset($r['asn']) && is_numeric($r['asn']) ? (int)$r['asn'] : null,
		'tok' => $str('tok'), 'botv' => $str('botv') !== '' ? $str('botv') : null, 'ovr' => $str('ovr'),
		'sh' => isset($r['sh']) && is_numeric($r['sh']) ? (int)$r['sh'] : null, 'hold' => isset($r['hold']) && is_numeric($r['hold']) ? (int)$r['hold'] : null,
		'tl' => $str('tl') !== '' ? $str('tl') : null, 'aj' => isset($r['aj']) ? (int)!empty($r['aj']) : null,
		'cap' => $str('cap') !== '' ? substr($str('cap'), 0, 8) : null, 'cty' => $str('cty') !== '' ? substr($str('cty'), 0, 16) : null, 'cfb' => $str('cfb') !== '' ? substr($str('cfb'), 0, 2) : null,
		'ct' => isset($r['ct']) && is_numeric($r['ct']) ? (int)$r['ct'] : null, 'tt' => $str('tt') !== '' ? substr($str('tt'), 0, 60) : null,
		'bp' => $str('bp') !== '' ? substr($str('bp'), 0, 12) : null,
		'app' => $str('app') !== '' ? substr($str('app'), 0, 64) : null, 'hst' => isset($r['hst']) && is_numeric($r['hst']) ? (int)$r['hst'] : null,
	);
}

// Insert one row, choosing a free id in its millisecond. Returns the id.
function gp_lx_insert(array &$cx, array $v, $file_id, $off) {
	$db = $cx['db'];
	$base = $v['ts'] * GP_LX_ID_MUL;
	$id = isset($cx['idnext'][$v['ts']]) ? $cx['idnext'][$v['ts']] : $base;
	$vals = array(0, $v['ts'], (int)$file_id, (int)$off, $v['rid'], gp_lx_dict($cx, 'ip', $v['ip']), $v['dev'], gp_lx_dict($cx, 'ua', $v['ua']),
		gp_lx_dict($cx, 'p', $v['p']), $v['m'], $v['q'], $v['act'], $v['rs'], $v['sc'], $v['esc'], $v['st'], $v['cc'], $v['asn'], $v['tok'],
		$v['botv'], $v['ovr'], $v['sh'], $v['hold'], $v['tl'], $v['aj'], $v['cap'], $v['cty'], $v['cfb'], $v['ct'], $v['tt'], $v['bp'], $v['app'], $v['hst']);
	$sql = 'INSERT OR IGNORE INTO requests (id, ts, file_id, off, rid, ip_id, dev, ua_id, path_id, m, q, act, rs, sc, esc, st, cc, asn, tok, botv, ovr, sh, hold, tl, aj, cap, cty, cfb, ct, tt, bp, app, hst)'
		. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
	for ($try = 0; $try < 4; $try++) {
		$vals[0] = $id;
		if ($db->run($sql, $vals) === 1) {
			if (count($cx['idnext']) > 20000) { $cx['idnext'] = array(); }
			$cx['idnext'][$v['ts']] = $id + 1;
			return $id;
		}
		// Taken (another row of the same millisecond from an earlier run): the next free number after the highest one used.
		$id = (int)$db->val('SELECT max(id) FROM requests WHERE id >= ? AND id < ?', array($base, $base + GP_LX_ID_MUL * 4)) + 1;
	}
	throw new RuntimeException('no free id for ts ' . $v['ts']);
}

// ------------------------------------------------------------------ ingest

// A job context: the writer, caches, counters, the time limit and the throttle.
// max_rps (2026.12.18): at most this many rows (requests) written per second, 0 = no limit; the batches get smaller with it (a fifth of a
// second of rows, at least 100 lines), so the job works in short bursts with a short sleep after each, whatever the CPU throttle.
function gp_lx_cx($db, array $opt = array()) {
	$rps = max(0, (int)($opt['max_rps'] ?? 0));
	return array('db' => $db, 'dict' => array('ua' => array(), 'p' => array(), 'ip' => array()), 'idnext' => array(),
		'deadline' => isset($opt['budget']) && $opt['budget'] > 0 ? microtime(true) + (float)$opt['budget'] : 0.0,
		'throttle' => max(5, min(100, (int)($opt['throttle'] ?? 100))), 'log' => $opt['log'] ?? null,
		'max_rps' => $rps, 'batch' => $rps > 0 ? max(100, min(GP_LX_BATCH, intdiv($rps, 5))) : GP_LX_BATCH, 'rate_due' => microtime(true),
		'rested' => 0.0, 'paced' => 0.0,
		'rows' => 0, 'bad' => 0, 'outcomes' => 0, 'days' => array(), 'reindexed' => array(), 'deleted_days' => array(), 'busy' => 0.0,
		'dir' => (string)($opt['log_dir'] ?? gp_log_dir()), 'today' => (string)($opt['today'] ?? date('Ymd')));
}
function gp_lx_over(array $cx) { return $cx['deadline'] > 0 && microtime(true) >= $cx['deadline']; }
function gp_lx_say(array $cx, $msg) { if (is_callable($cx['log'])) { ($cx['log'])($msg); } }

// The duty cycle: after $spent seconds of work, rest so the job uses about `throttle` percent of a CPU (CloudLinux counts the job against
// the same LVE limit as the shop's own PHP).
function gp_lx_rest(array &$cx, $spent) {
	$cx['busy'] += $spent;
	if ($cx['throttle'] >= 100 || $spent <= 0) { return; }
	$rest = $spent * (100 - $cx['throttle']) / $cx['throttle'];
	if ($cx['deadline'] > 0) { $rest = min($rest, max(0, $cx['deadline'] - microtime(true))); }
	if ($rest > 0.001) { usleep((int)($rest * 1e6)); $cx['rested'] += $rest; }
}

// The rows-per-second limit (2026.12.18), after each batch of $rows rows: a token bucket that never saves more than one second of rows, so a
// pause (a retention pass, a slow disk) is not made up for by a burst. Sleeps until the rows written so far are due, or the time budget ends.
function gp_lx_pace(array &$cx, $rows) {
	if ($cx['max_rps'] <= 0 || $rows <= 0) { return; }
	$now = microtime(true);
	$cx['rate_due'] = max($cx['rate_due'], $now - 1.0) + $rows / $cx['max_rps'];
	$wait = $cx['rate_due'] - $now;
	if ($cx['deadline'] > 0) { $wait = min($wait, max(0, $cx['deadline'] - $now)); }
	if ($wait > 0.001) { usleep((int)($wait * 1e6)); $cx['paced'] += $wait; }
}

// Delete the rows of a day (by id range, an hour at a time, so no transaction is long).
function gp_lx_delete_day(array &$cx, array $f, $forget = true) {
	$db = $cx['db'];
	$lo = $f['min_id'] !== null ? (int)$f['min_id'] : null;
	$hi = $f['max_id'] !== null ? (int)$f['max_id'] : null;
	if ($lo !== null && $hi !== null) {
		$step = 3600000 * GP_LX_ID_MUL;
		for ($a = $lo; $a <= $hi; $a += $step) {
			$db->sql('BEGIN IMMEDIATE');
			$db->run('DELETE FROM requests WHERE id >= ? AND id < ? AND file_id = ?', array($a, min($hi + 1, $a + $step), (int)$f['file_id']));
			$db->sql('COMMIT');
		}
	}
	$db->run('DELETE FROM pending WHERE file_id = ?', array((int)$f['file_id']));
	$db->run('DELETE FROM app_marks WHERE file_id = ?', array((int)$f['file_id']));
	if ($forget) { $db->run('DELETE FROM files WHERE file_id = ?', array((int)$f['file_id'])); }
	else { $db->run('UPDATE files SET off = 0, rows = 0, bad = 0, min_id = NULL, max_id = NULL, done = 0, head = \'\' WHERE file_id = ?', array((int)$f['file_id'])); }
}

// Bring one day up to date. Returns 'done' (the day's text is all in the index), 'more' (the time ran out) or 'gone' (no file any more).
function gp_lx_ingest_day(array &$cx, $day) {
	$db = $cx['db'];
	$src = gp_lx_day_files($cx['dir'], $day);
	$f = $db->one('SELECT * FROM files WHERE day = ?', array($day));
	if ($src['gz'] === null && $src['plain'] === null) {
		if ($f) { gp_lx_delete_day($cx, $f); $cx['deleted_days'][] = $day; }
		return 'gone';
	}
	$same_gz = $f && $src['gz'] !== null && (int)$f['gz_size'] === $src['gz']['size'] && (int)$f['gz_mtime'] === $src['gz']['mtime'] && $f['gz_usize'] !== null;
	$same_pl = $f && (int)$f['pl_on'] === ($src['pl_on'] ? 1 : 0) && (!$src['pl_on'] || ((int)$f['pl_size'] === $src['plain']['size'] && (int)$f['pl_mtime'] === $src['plain']['mtime']));
	if ($f && ($src['gz'] === null ? $f['gz_size'] === null : $same_gz) && $same_pl
		&& (int)$f['off'] >= ($src['gz'] !== null ? (int)$f['gz_usize'] : 0) + ($src['pl_on'] ? (int)$f['pl_size'] : 0)) {
		// Nothing new since the last run (the usual case every minute for every day but the live one).
		if ((int)$f['done'] === 0 && $day < $cx['today']) {
			$db->run('UPDATE files SET done = 1 WHERE file_id = ?', array((int)$f['file_id']));
			$db->run('DELETE FROM pending WHERE file_id = ?', array((int)$f['file_id']));
		}
		return 'done';
	}
	$usize = 0;
	if ($src['gz'] !== null) {
		$usize = $same_gz ? (int)$f['gz_usize'] : gp_lx_gz_usize($src['gz']['path']);
		if ($usize < 0) { return 'done'; }                // unreadable now (being written?): the next run tries again
	}
	$len = $usize + ($src['pl_on'] ? $src['plain']['size'] : 0);
	$head = gp_lx_head($src);
	$name = 'guard-' . $day . '.jsonl' . ($src['gz'] !== null && !$src['pl_on'] ? '.gz' : '');
	if (!$f) {
		$db->run('INSERT INTO files (day, name, off, head, updated) VALUES (?, ?, 0, ?, ?)', array($day, $name, '', time()));
		$f = $db->one('SELECT * FROM files WHERE day = ?', array($day));
	} elseif (((string)$f['head'] !== '' && $head !== (string)$f['head']) || (int)$f['off'] > $len) {
		// Replaced (another first line) or shorter than what was read: the day is read again from its start.
		gp_lx_say($cx, $day . ': the file changed, indexing the day again');
		gp_lx_delete_day($cx, $f, false);
		$cx['reindexed'][] = $day;
		$f = $db->one('SELECT * FROM files WHERE day = ?', array($day));
	}
	$fid = (int)$f['file_id'];
	$fp = array($src['gz'] ? $src['gz']['size'] : null, $src['gz'] ? $src['gz']['mtime'] : null, $src['gz'] ? $usize : null,
		$src['pl_on'] ? $src['plain']['size'] : null, $src['pl_on'] ? $src['plain']['mtime'] : null, $src['pl_on'] ? 1 : 0);
	$off = (int)$f['off'];
	$stats = array('rows' => (int)$f['rows'], 'bad' => (int)$f['bad'], 'min_id' => $f['min_id'] !== null ? (int)$f['min_id'] : null, 'max_id' => $f['max_id'] !== null ? (int)$f['max_id'] : null);
	$finished = $day < $cx['today'];
	$marks = array();                              // the marks of check pages inside an app, written with the batch they were read in
	$commit = function ($upto, array $buf, array $outs, $complete) use (&$cx, $db, $fid, &$stats, $fp, $head, $name, $day, &$marks) {
		$db->sql('BEGIN IMMEDIATE');
		try {
			foreach ($buf as $b) {
				$id = gp_lx_insert($cx, $b['v'], $fid, $b['off']);
				$stats['rows']++;
				$stats['min_id'] = $stats['min_id'] === null ? $id : min($stats['min_id'], $id);
				$stats['max_id'] = $stats['max_id'] === null ? $id : max($stats['max_id'], $id);
				if ($b['v']['st'] === null && $b['v']['rid'] !== null) { $db->run('INSERT OR REPLACE INTO pending (rid, id, file_id) VALUES (?, ?, ?)', array($b['v']['rid'], $id, $fid)); }
			}
			foreach ($marks as $m) { $db->run('INSERT OR REPLACE INTO app_marks (file_id, off, ts, act, of, app) VALUES (?, ?, ?, ?, ?, ?)', array_merge(array($fid), $m)); }
			foreach ($outs as $rid => $st) {             // outcomes of rows written by an earlier batch
				$pid = $db->val('SELECT id FROM pending WHERE rid = ?', array((string)$rid));
				if ($pid !== null) {
					$db->run('UPDATE requests SET st = ? WHERE id = ?', array($st, (int)$pid));
					$db->run('DELETE FROM pending WHERE rid = ?', array((string)$rid));
					$cx['outcomes']++;
				}
			}
			$db->run('UPDATE files SET name = ?, gz_size = ?, gz_mtime = ?, gz_usize = ?, pl_size = ?, pl_mtime = ?, pl_on = ?, off = ?, head = ?, rows = ?, bad = ?,'
				. ' min_id = ?, max_id = ?, done = ?, updated = ? WHERE file_id = ?',
				array($name, $fp[0], $fp[1], $fp[2], $fp[3], $fp[4], $fp[5], (int)$upto, $head, $stats['rows'], $stats['bad'], $stats['min_id'], $stats['max_id'],
					$complete ? 1 : 0, time(), $fid));
			if ($complete && $day < $cx['today']) { $db->run('DELETE FROM pending WHERE file_id = ?', array($fid)); }
			$db->sql('COMMIT');
			$marks = array();
		} catch (\Throwable $e) {
			try { $db->sql('ROLLBACK'); } catch (\Throwable $e2) { /* already rolled back */ }
			$cx['dict'] = array('ua' => array(), 'p' => array(), 'ip' => array());
			$cx['idnext'] = array();
			throw $e;
		}
	};
	if ($off >= $len) { $commit($off, array(), array(), $finished); return 'done'; }
	$buf = array(); $bufrid = array(); $outs = array(); $upto = $off; $n = 0; $t0 = microtime(true);
	foreach (gp_lx_day_lines($src, $off, $usize) as $l) {
		$upto = $l[2];
		$line = $l[1];
		if ($line !== '' && substr($line, -1) === "\r") { $line = substr($line, 0, -1); }
		$r = $line === '' ? null : json_decode($line, true);
		if (!is_array($r)) { if (trim($line) !== '') { $stats['bad']++; $cx['bad']++; } }
		elseif (isset($r['o']) && $r['o'] === 1) {
			if (in_array($r['act'] ?? null, array('app_js', 'app_nojs'), true) && is_string($r['of'] ?? null) && is_numeric($r['ts'] ?? null)) {
				$marks[] = array($l[0], (int)round((float)$r['ts'] * 1000), $r['act'], substr($r['of'], 0, 64), is_string($r['app'] ?? null) ? substr($r['app'], 0, 64) : null);
			}
			$rid = isset($r['rid']) && is_scalar($r['rid']) ? (string)$r['rid'] : '';
			$st = isset($r['st']) && is_numeric($r['st']) ? (int)$r['st'] : null;
			if ($rid !== '' && $st !== null) {
				if (isset($bufrid[$rid])) { $buf[$bufrid[$rid]]['v']['st'] = $st; unset($bufrid[$rid]); $cx['outcomes']++; }
				else { $outs[$rid] = $st; }
			}
		} else {
			$v = gp_lx_row_values($r);
			if ($v === null) { $stats['bad']++; $cx['bad']++; }
			else {
				$buf[] = array('v' => $v, 'off' => $l[0]);
				if ($v['rid'] !== null) { $bufrid[$v['rid']] = count($buf) - 1; }
				$cx['rows']++;
			}
		}
		if (++$n >= $cx['batch']) {
			$commit($upto, $buf, $outs, false);
			$nrows = count($buf);
			$buf = array(); $bufrid = array(); $outs = array(); $n = 0;
			gp_lx_rest($cx, microtime(true) - $t0);
			gp_lx_pace($cx, $nrows);
			$t0 = microtime(true);
			if (gp_lx_over($cx)) { $cx['days'][$day] = $upto; return 'more'; }
		}
	}
	$commit($upto, $buf, $outs, $finished);
	gp_lx_rest($cx, microtime(true) - $t0);
	gp_lx_pace($cx, count($buf));
	$cx['days'][$day] = $upto;
	return 'done';
}

// ------------------------------------------------------------------ the job

// Days the job keeps up to date (scope_from and newer, within the retention), newest first, plus the days of the files table (one whose
// files are gone is deleted by gp_lx_ingest_day).
function gp_lx_scope_days(array $cx, $scope_from) {
	$days = array();
	$keep = gp_lx_retention_days();
	// A day past the retention window is not read again (the rotation deletes its file at its next run).
	foreach (gp_lx_log_days($cx['dir']) as $d) { if ($d >= $scope_from && gp_lx_day_age($d, $cx['today']) <= $keep) { $days[$d] = true; } }
	foreach ($cx['db']->all('SELECT day FROM files WHERE day >= ?', array((string)$scope_from)) as $r) { $days[(string)$r['day']] = true; }
	$d = array_map('strval', array_keys($days));
	rsort($d, SORT_STRING);
	return $d;
}

// The retained days of the log (as the rotation counts them: a day is kept while today minus the day is at most log_retention_days).
function gp_lx_retention_days() {
	$cfg = function_exists('gp_cfg') ? gp_cfg() : gv_cfg_load();
	$n = (int)($cfg['log_retention_days'] ?? 60);
	return $n >= 1 ? $n : 60;
}
function gp_lx_day_age($day, $today) {
	$a = DateTime::createFromFormat('!Ymd', (string)$day, new DateTimeZone('UTC'));
	$b = DateTime::createFromFormat('!Ymd', (string)$today, new DateTimeZone('UTC'));
	return ($a && $b) ? (int)round(($b->getTimestamp() - $a->getTimestamp()) / 86400) : 0;
}

// Retention: drop the days the log no longer keeps (older than log_retention_days, or whose files are gone), then the user agents, paths
// and addresses no row uses any more, then hand the free pages back (incremental vacuum). Bounded by the job's time.
function gp_lx_retention(array &$cx) {
	$db = $cx['db'];
	$keep = gp_lx_retention_days();
	$dropped = 0;
	foreach ($db->all('SELECT * FROM files ORDER BY day') as $f) {
		$src = gp_lx_day_files($cx['dir'], (string)$f['day']);
		if (gp_lx_day_age((string)$f['day'], $cx['today']) > $keep || ($src['gz'] === null && $src['plain'] === null)) {
			gp_lx_delete_day($cx, $f);
			$cx['deleted_days'][] = (string)$f['day'];
			$dropped++;
			if (gp_lx_over($cx)) { return array('dropped' => $dropped, 'complete' => false); }
		}
	}
	$db->run('DELETE FROM app_marks WHERE file_id NOT IN (SELECT file_id FROM files)');       // of a day that an older version deleted (after a rollback)
	$gc = 0;
	foreach (array(array('ua', 'ua_id', 'ix_r_ua'), array('paths', 'path_id', 'ix_r_path'), array('ips', 'ip_id', 'ix_r_ip')) as $t) {
		$max = (int)$db->val('SELECT max(' . $t[1] . ') FROM ' . $t[0]);
		for ($a = 0; $a <= $max; $a += 20000) {
			$db->sql('BEGIN IMMEDIATE');
			$gc += $db->run('DELETE FROM ' . $t[0] . ' WHERE ' . $t[1] . ' >= ? AND ' . $t[1] . ' < ? AND NOT EXISTS (SELECT 1 FROM requests INDEXED BY ' . $t[2]
				. ' WHERE requests.' . $t[1] . ' = ' . $t[0] . '.' . $t[1] . ')', array($a, $a + 20000));
			$db->sql('COMMIT');
			if (gp_lx_over($cx)) { return array('dropped' => $dropped, 'gc' => $gc, 'complete' => false); }
		}
	}
	$cx['dict'] = array('ua' => array(), 'p' => array(), 'ip' => array());
	$freed = 0;
	for ($i = 0; $i < 64; $i++) {
		$free = (int)$db->val('PRAGMA freelist_count');
		if ($free <= 0) { break; }
		$db->sql('PRAGMA incremental_vacuum(4096)');
		$freed += min($free, 4096);
		if (gp_lx_over($cx)) { return array('dropped' => $dropped, 'gc' => $gc, 'freed_pages' => $freed, 'complete' => false); }
	}
	return array('dropped' => $dropped, 'gc' => $gc, 'freed_pages' => $freed, 'complete' => true);
}

// The days the backfill still has to read: retained days older than scope_from that have a file, newest first.
function gp_lx_backfill_todo(array $cx, $scope_from, $days = 0) {
	$keep = gp_lx_retention_days();
	if ($days > 0) { $keep = min($keep, $days - 1); }
	$out = array();
	foreach (gp_lx_log_days($cx['dir']) as $d) {
		if ($d < $scope_from && gp_lx_day_age($d, $cx['today']) <= $keep) { $out[] = $d; }
	}
	return $out;
}

// The bytes of a day's files on disk (for the backfill's progress and time estimate).
function gp_lx_day_disk_bytes($dir, $day) {
	$s = gp_lx_day_files($dir, $day);
	return ($s['gz'] ? $s['gz']['size'] : 0) + ($s['pl_on'] ? $s['plain']['size'] : 0);
}

// One job run. $opt: budget (seconds, 0 = no limit), throttle (percent of a CPU, 100 = no rest), max_rps (rows per second, 0 = no limit),
// backfill (true: run the backfill now,
// as `logindex.php backfill` does, whether or not it was asked for on Health and tasks), rebuild (true: start again from an empty file),
// log (callable for progress lines), log_dir, today (tests). Returns the status that was written (gp_lx_status()).
function gp_lx_run(array $opt = array()) {
	$path = gp_lx_db_path();
	$t_start = microtime(true);
	$prev = gp_lx_status();
	$prev = is_array($prev) ? $prev : array();
	$status = array('v' => 1, 'mode' => 'index', 'ok' => true, 'error' => '', 'driver' => GpLxDb::available(), 'sqlite' => '', 'php' => PHP_VERSION,
		'last_run' => time(), 'run_ms' => 0, 'rows' => 0, 'bytes' => 0, 'files' => 0, 'days' => array(), 'scope_from' => '', 'oldest_day' => '',
		'newest_ts' => 0, 'caught_up_at' => (int)($prev['caught_up_at'] ?? 0), 'ingested' => 0, 'bad_lines' => 0, 'reindexed' => array(),
		'backfill' => is_array($prev['backfill'] ?? null) ? $prev['backfill'] : array('state' => 'none'), 'retention' => is_array($prev['retention'] ?? null) ? $prev['retention'] : array(),
		'path' => $path, 'lock' => '', 'throttle' => max(5, min(100, (int)($opt['throttle'] ?? 100))), 'max_rps' => max(0, (int)($opt['max_rps'] ?? 0)),
		'batch' => 0, 'rested_s' => 0.0, 'paced_s' => 0.0, 'pid' => getmypid());
	if (gp_lx_is_off()) {
		$status['mode'] = 'off';
		gp_lx_json_write(gp_lx_status_path(), $status);
		return $status;
	}
	if ($status['driver'] === '') {
		$status['mode'] = 'no_driver'; $status['ok'] = false;
		$status['error'] = 'this PHP (' . PHP_VERSION . ', ' . PHP_BINARY . ') has neither pdo_sqlite nor sqlite3';
		gp_lx_json_write(gp_lx_status_path(), $status);
		return $status;
	}
	$dir = dirname($path);
	if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
	$old = umask(0077);
	$lock = @fopen($path . '.lock', 'c');
	umask($old);
	// The one writer (2026.12.18 note): every write to the index happens here, under an exclusive lock on <index>.lock that is never waited
	// for. The per-minute run (scripts/logindex-cron.sh, which also holds analyzer/.logindex.lock), `logindex.php backfill` / `rebuild` over
	// SSH and a test all come through this function; a second one finds the lock taken and returns at once without opening the database
	// (lock = busy: the cron run skips this minute, the command-line backfill waits 5 s and tries again). The panel never comes here: its
	// buttons leave a request file (gp_lx_request_set) that the run holding the lock takes.
	if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
		if ($lock) { fclose($lock); }
		$prev['lock'] = 'busy';
		return $prev + array('mode' => 'index', 'ok' => true, 'error' => '');
	}
	gp_lx_trace('in');
	$req = gp_lx_request_take();
	if (!empty($req['cancel']) && isset($status['backfill']['state']) && $status['backfill']['state'] === 'running') { $status['backfill']['state'] = 'cancelled'; }
	$want_backfill = !empty($opt['backfill']) || !empty($req['backfill']) || (($status['backfill']['state'] ?? '') === 'running' && empty($req['cancel']));
	$db = null;
	try {
		if (!empty($opt['rebuild']) || !empty($req['rebuild'])) {
			gp_lx_drop($path);
			$status['backfill'] = array('state' => 'none');
			$status['caught_up_at'] = 0;
			$want_backfill = true;
		}
		try { $db = gp_lx_open_writer($path); }
		catch (\Throwable $e) {
			if (!gp_lx_is_broken($e)) { throw $e; }
			// Another schema, or not a database: it is only an index, so it is made again from the logs.
			gp_lx_drop($path);
			$status['rebuilt'] = $e->getMessage();
			$db = gp_lx_open_writer($path);
		}
		$status['sqlite'] = $db->version();
		$cx = gp_lx_cx($db, $opt);
		// 1. The days already kept up to date (today first). caught_up_at is the time this read STARTED: every line written before it is
		// in the index once the read ends ("Index up to HH:MM:SS" on the Request log); a line written during the read may be too, or waits
		// for the next run.
		$scope_from = (string)gp_lx_meta($db, 'scope_from');
		$caught_up = true;
		$t_read = time();
		foreach (gp_lx_scope_days($cx, $scope_from) as $d) {
			if (gp_lx_ingest_day($cx, $d) === 'more') { $caught_up = false; break; }
		}
		if ($caught_up) {
			$status['caught_up_at'] = $t_read;
			if ((string)gp_lx_meta($db, 'ready') !== '1') { gp_lx_meta_set($db, 'ready', '1'); }
		}
		// The outcome of a live row arrives within seconds; one that waited an hour never will.
		$db->run('DELETE FROM pending WHERE id < ? AND file_id IN (SELECT file_id FROM files WHERE day >= ?)',
			array((int)((time() - GP_LX_PENDING_KEEP) * 1000) * GP_LX_ID_MUL, (string)gp_lx_meta($db, 'scope_from')));
		// 2. Retention, once a day (and whenever a day lost its files).
		if ($caught_up && ((string)gp_lx_meta($db, 'retention_day') !== $cx['today'] || $cx['deleted_days']) && !gp_lx_over($cx)) {
			$ret = gp_lx_retention($cx);
			$ret['day'] = $cx['today']; $ret['at'] = time(); $ret['keep_days'] = gp_lx_retention_days();
			$status['retention'] = $ret;
			if (!empty($ret['complete'])) { gp_lx_meta_set($db, 'retention_day', $cx['today']); }
		}
		// 3. The backfill: older retained days, newest first, one day at a time; each finished day joins the kept-up-to-date range.
		if ($want_backfill && $caught_up) {
			$bf = $status['backfill'];
			$days = (int)($req['days'] ?? 0);              // 0: every kept day
			if (($bf['state'] ?? '') === 'running') { $days = empty($req['backfill']) && empty($opt['backfill']) ? (int)($bf['days'] ?? 0) : ((int)($bf['days'] ?? 0) > 0 ? $days : 0); }
			if (($bf['state'] ?? '') !== 'running') {
				$todo = gp_lx_backfill_todo($cx, $scope_from, $days);
				$tb = 0; foreach ($todo as $d) { $tb += gp_lx_day_disk_bytes($cx['dir'], $d); }
				$bf = array('state' => 'running', 'started' => time(), 'by' => (string)($req['by'] ?? 'cli'), 'days_total' => count($todo), 'days_done' => 0,
					'bytes_total' => $tb, 'bytes_done' => 0, 'rows' => 0, 'busy_s' => 0.0, 'eta_s' => null, 'day' => '');
			}
			$bf['days'] = $days;
			$rows0 = $cx['rows']; $busy0 = $cx['busy']; $wall0 = microtime(true);
			while (!gp_lx_over($cx)) {
				$todo = gp_lx_backfill_todo($cx, (string)gp_lx_meta($db, 'scope_from'), $days);
				if (!$todo) { $bf['state'] = 'done'; $bf['finished'] = time(); $bf['day'] = ''; break; }
				$d = $todo[0];
				$bf['day'] = $d;
				gp_lx_say($cx, 'backfill ' . $d . ' (' . ($bf['days_done'] + 1) . ' of ' . max($bf['days_total'], $bf['days_done'] + 1) . ')');
				$r = gp_lx_ingest_day($cx, $d);
				if ($r === 'more') { break; }
				gp_lx_meta_set($db, 'scope_from', $d);
				$bf['days_done']++;
				$bf['bytes_done'] += gp_lx_day_disk_bytes($cx['dir'], $d);
				// Between two days the live day is brought up to date again (a long backfill from the command line keeps the index fresh).
				$t_read = time(); $live_done = true;
				foreach (gp_lx_scope_days($cx, $cx['today']) as $ld) { if (gp_lx_ingest_day($cx, $ld) === 'more') { $live_done = false; break; } }
				if ($live_done) { $status['caught_up_at'] = $t_read; }
			}
			$bf['rows'] = (int)($bf['rows'] ?? 0) + ($cx['rows'] - $rows0);
			$bf['busy_s'] = round((float)($bf['busy_s'] ?? 0) + ($cx['busy'] - $busy0), 1);
			$bf['wall_s'] = round((float)($bf['wall_s'] ?? 0) + (microtime(true) - $wall0), 1);
			$left = max(0, (int)$bf['bytes_total'] - (int)$bf['bytes_done']);
			// The time left at the speed the backfill really had (with its rests and the rows-per-second limit).
			$rate = $bf['wall_s'] > 0 && $bf['bytes_done'] > 0 ? $bf['bytes_done'] / $bf['wall_s'] : 0;
			$bf['eta_s'] = $bf['state'] === 'running' && $rate > 0 ? (int)round($left / $rate) : null;
			$status['backfill'] = $bf;
		}
		$db->sql('PRAGMA wal_checkpoint(PASSIVE)');
		// The numbers for Health and tasks.
		$status['scope_from'] = (string)gp_lx_meta($db, 'scope_from');
		$fs = $db->one('SELECT count(*) AS n, sum(rows) AS r, min(day) AS d0, max(max_id) AS mx FROM files');
		$status['files'] = (int)$fs['n']; $status['rows'] = (int)$fs['r']; $status['oldest_day'] = (string)$fs['d0'];
		$status['newest_ts'] = $fs['mx'] !== null ? intdiv((int)$fs['mx'], GP_LX_ID_MUL) : 0;
		foreach ($db->all('SELECT day, rows, bad, done, off FROM files ORDER BY day DESC LIMIT 400') as $r) {
			$status['days'][] = array('day' => (string)$r['day'], 'rows' => (int)$r['rows'], 'bad' => (int)$r['bad'], 'done' => (int)$r['done']);
		}
		$status['ingested'] = $cx['rows']; $status['bad_lines'] = $cx['bad']; $status['reindexed'] = $cx['reindexed'];
		$status['batch'] = $cx['batch']; $status['rested_s'] = round($cx['rested'], 2); $status['paced_s'] = round($cx['paced'], 2);
	} catch (\Throwable $e) {
		$status['ok'] = false;
		$status['error'] = substr(get_class($e) . ': ' . $e->getMessage(), 0, 500);
	}
	if ($db) { $db->close(); }
	$status['bytes'] = gp_lx_db_bytes($path);
	$status['run_ms'] = (int)round((microtime(true) - $t_start) * 1000);
	gp_lx_json_write(gp_lx_status_path(), $status);
	gp_lx_trace('out');
	flock($lock, LOCK_UN);
	fclose($lock);
	return $status;
}

// For scripts/logindex-writer-test.sh only: with GV_LOGINDEX_TRACE set, each run that holds the writer lock appends "<pid> in|out <time>"
// to that file, so the test can show that no two runs ever held it at the same time. Unset in production: nothing is written.
function gp_lx_trace($what) {
	$f = getenv('GV_LOGINDEX_TRACE');
	if (!is_string($f) || $f === '') { return; }
	@file_put_contents($f, getmypid() . ' ' . $what . ' ' . sprintf('%.6f', microtime(true)) . "\n", FILE_APPEND | LOCK_EX);
}

// ------------------------------------------------------------------ reading a row back

// The original JSONL line of an indexed row (its day file and byte offset), with its outcome line joined as _out. array(row|null, error).
// The line must start at the offset and carry the row's request id, so a day that changed since never shows another request.
function gp_lx_raw($db, $id) {
	$r = $db->one('SELECT r.off, r.rid, r.ts, f.day FROM requests r JOIN files f ON f.file_id = r.file_id WHERE r.id = ?', array((int)$id));
	if (!$r) { return array(null, 'missing'); }
	$src = gp_lx_day_files(gp_log_dir(), (string)$r['day']);
	if ($src['gz'] === null && $src['plain'] === null) { return array(null, 'missing'); }
	$usize = $src['gz'] !== null ? (int)$db->val('SELECT gz_usize FROM files WHERE day = ?', array((string)$r['day'])) : 0;
	if ($src['gz'] !== null && $usize <= 0) { $usize = gp_lx_gz_usize($src['gz']['path']); }
	$row = null; $n = 0;
	foreach (gp_lx_day_lines($src, (int)$r['off'], $usize) as $l) {
		if ($row === null) {
			$j = json_decode($l[1], true);
			if ($l[0] !== (int)$r['off'] || !is_array($j) || (isset($j['o']) && $j['o'] === 1) || (string)($j['rid'] ?? '') !== (string)$r['rid']) { return array(null, 'missing'); }
			$row = $j; $row['_out'] = null; $row['_s'] = (int)$r['off']; $row['_day'] = (string)$r['day']; $row['_id'] = (int)$id;
			if ((string)$r['rid'] === '') { break; }
			continue;
		}
		if (++$n > GP_LOGP_LOOKAHEAD) { break; }
		if (strpos($l[1], '"o"') !== false) {
			$o = json_decode($l[1], true);
			if (is_array($o) && isset($o['o']) && $o['o'] === 1 && (string)($o['rid'] ?? '') === (string)$r['rid']) { $row['_out'] = $o; break; }
		}
	}
	return $row === null ? array(null, 'missing') : array($row, '');
}

// The original lines of several indexed rows at once (the CSV export of an index page): one pass per day file from the lowest offset, not one
// per row. $rows: log rows with _id, _day, _s and rid (gp_lxs_row). Returns the rows in the same order, each replaced by its original line
// (with _out) where that line could be read and still carries the row's request id; a row whose line is gone stays the index row.
function gp_lx_raw_many($db, array $rows) {
	$by = array();
	foreach ($rows as $i => $r) {
		if (!isset($r['_day'], $r['_s']) || strlen((string)$r['_day']) !== 8) { continue; }
		$by[(string)$r['_day']][(int)$r['_s']] = $i;
	}
	foreach ($by as $day => $offs) {
		$src = gp_lx_day_files(gp_log_dir(), $day);
		if ($src['gz'] === null && $src['plain'] === null) { continue; }
		$usize = $src['gz'] !== null ? (int)$db->val('SELECT gz_usize FROM files WHERE day = ?', array($day)) : 0;
		if ($src['gz'] !== null && $usize <= 0) { $usize = gp_lx_gz_usize($src['gz']['path']); }
		ksort($offs);
		$max = (int)array_key_last($offs);
		$wait = array();                                   // request id => row index, rows whose outcome line is still ahead
		$after = 0;
		foreach (gp_lx_day_lines($src, (int)array_key_first($offs), $usize) as $l) {
			if (isset($offs[$l[0]])) {
				$i = $offs[$l[0]];
				$j = json_decode($l[1], true);
				if (is_array($j) && !(isset($j['o']) && $j['o'] === 1) && (string)($j['rid'] ?? '') === (string)$rows[$i]['rid']) {
					$j['_out'] = null; $j['_s'] = (int)$l[0]; $j['_day'] = $day; $j['_id'] = (int)$rows[$i]['_id'];
					$rows[$i] = $j;
					if ((string)$j['rid'] !== '') { $wait[(string)$j['rid']] = $i; }
				}
			} elseif ($wait && strpos($l[1], '"o"') !== false) {
				$o = json_decode($l[1], true);
				if (is_array($o) && isset($o['o']) && $o['o'] === 1 && isset($wait[(string)($o['rid'] ?? '')])) {
					$rows[$wait[(string)$o['rid']]]['_out'] = $o;
					unset($wait[(string)$o['rid']]);
				}
			}
			if ($l[0] > $max && (!$wait || ++$after > GP_LOGP_LOOKAHEAD)) { break; }
		}
	}
	return $rows;
}
