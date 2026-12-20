<?php
/*
 * SQLite 写性能基准（可选，不纳入 run.php 默认套件）。
 *
 * 用法：
 *   php test/bench_sqlite.php all     单进程 + 并发对比（默认）
 *   php test/bench_sqlite.php single  单进程读写
 *   php test/bench_sqlite.php conc    并发写：WAL+NORMAL 自动提交 vs BEGIN IMMEDIATE 批事务
 *
 * 覆盖：WAL + synchronous=NORMAL（每连接）、单语句/多语句事务、并发进程数、
 *       DELETE journal / synchronous=FULL 对照。数据写入系统临时目录。
 */
if(PHP_SAPI !== 'cli') exit('CLI only.');
if(!extension_loaded('pdo_sqlite')) exit("需要 pdo_sqlite 扩展。\n");

$dbfile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_bench.sqlite';
$script = __FILE__;

function open_db(string $dbfile, string $sync = 'NORMAL', string $journal = ''): PDO {
	$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5));
	$pdo->exec('PRAGMA busy_timeout = 5000');
	if($journal !== '') {
		$cur = strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn());
		$cur !== $journal AND $pdo->exec('PRAGMA journal_mode = '.$journal);
	}
	$pdo->exec('PRAGMA synchronous = '.$sync);
	$pdo->exec('PRAGMA temp_store = MEMORY');
	$pdo->exec('PRAGMA cache_size = -16000');
	$pdo->exec('PRAGMA mmap_size = 268435456');
	$pdo->exec('PRAGMA journal_size_limit = 67108864');
	return $pdo;
}

// ---------------- worker 模式（由主进程调度） ----------------
if(($argv[1] ?? '') === '--worker') {
	$wid = (int)($argv[2] ?? 1);
	$sync = $argv[3] ?? 'NORMAL';
	$tx = ($argv[4] ?? 'auto') === 'tx';
	$groups = (int)($argv[5] ?? 300);
	$pdo = open_db($dbfile, $sync);
	$st1 = $pdo->prepare('UPDATE bbs_thread SET views=views+1 WHERE tid=?');
	$st2 = $pdo->prepare('INSERT INTO bbs_post(tid,uid,message,message_fmt,create_date,isfirst,userip,doctype) VALUES(?,?,?,?,?,?,?,?)');
	$st3 = $pdo->prepare('UPDATE bbs_thread SET posts=posts+1,lastpid=lastpid+1,last_date=? WHERE tid=?');
	$st4 = $pdo->prepare('UPDATE bbs_user SET posts=posts+1 WHERE uid=?');
	$st5 = $pdo->prepare('REPLACE INTO bbs_cache(k,v,expiry) VALUES(?,?,?)');
	$ok = $busy = 0;
	$t0 = microtime(1);
	for($i = 0; $i < $groups; $i++) {
		$tid = ($wid * 7919 + $i) % 50000 + 1;
		try {
			if($tx) $pdo->exec('BEGIN IMMEDIATE');
			$st1->execute(array($tid));
			$st2->execute(array($tid, 7, 'reply '.$wid.'-'.$i, '<p>reply</p>', time(), 0, 123, 0));
			$st3->execute(array(time(), $tid));
			$st4->execute(array(7));
			$st5->execute(array('runtime', '{"users":1}', 0));
			if($tx) $pdo->exec('COMMIT');
			$ok++;
		} catch (PDOException $e) {
			if($tx) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {} }
			if(str_contains($e->getMessage(), 'locked') || str_contains($e->getMessage(), 'busy')) $busy++; else throw $e;
		}
	}
	$d = microtime(1) - $t0;
	echo json_encode(array('ok'=>$ok, 'busy'=>$busy, 'sec'=>round($d, 3)))."\n";
	exit;
}

$mode = $argv[1] ?? 'all';
$sync = 'NORMAL';

// ---------------- 初始化测试库 ----------------
foreach(array('', '-wal', '-shm', '-journal') as $suffix) is_file($dbfile.$suffix) && unlink($dbfile.$suffix);
$pdo = open_db($dbfile, $sync, 'wal');
$pdo->exec('CREATE TABLE bbs_thread (
	tid INTEGER PRIMARY KEY AUTOINCREMENT, fid INTEGER NOT NULL DEFAULT 0, uid INTEGER NOT NULL DEFAULT 0,
	subject TEXT NOT NULL DEFAULT \'\', lastpid INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0,
	posts INTEGER NOT NULL DEFAULT 0, last_date INTEGER NOT NULL DEFAULT 0, create_date INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('CREATE INDEX bbs_thread_fid_lastpid ON bbs_thread(fid, lastpid)');
$pdo->exec('CREATE INDEX bbs_thread_lastpid ON bbs_thread(lastpid)');
$pdo->exec('CREATE TABLE bbs_post (
	pid INTEGER PRIMARY KEY AUTOINCREMENT, tid INTEGER NOT NULL DEFAULT 0, uid INTEGER NOT NULL DEFAULT 0,
	message TEXT NOT NULL DEFAULT \'\', message_fmt TEXT NOT NULL DEFAULT \'\', create_date INTEGER NOT NULL DEFAULT 0,
	isfirst INTEGER NOT NULL DEFAULT 0, userip INTEGER NOT NULL DEFAULT 0, doctype INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('CREATE INDEX bbs_post_tid_pid ON bbs_post(tid, pid)');
$pdo->exec('CREATE TABLE bbs_user (uid INTEGER PRIMARY KEY AUTOINCREMENT, posts INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('CREATE TABLE bbs_cache (k TEXT NOT NULL PRIMARY KEY, v TEXT NOT NULL DEFAULT \'\', expiry INTEGER NOT NULL DEFAULT 0)');

$pdo->beginTransaction();
$ins = $pdo->prepare('INSERT INTO bbs_thread(fid,uid,subject,lastpid,views,posts,last_date,create_date) VALUES(?,?,?,?,?,?,?,?)');
for($i = 1; $i <= 50000; $i++) {
	$ins->execute(array($i % 20 + 1, $i % 3000 + 1, 'thread subject number '.$i, 50000 - $i, $i % 100, 0, 1700000000 + $i, 1700000000 + $i));
}
$pdo->commit();
unset($ins);
$pdo->beginTransaction();
for($i = 1; $i <= 3000; $i++) $pdo->exec('INSERT INTO bbs_user(uid,posts) VALUES('.$i.',0)');
$pdo->commit();

$sqliteVersion = $pdo->query('SELECT sqlite_version()')->fetchColumn();
echo "journal_mode=wal, synchronous=NORMAL, rows=50000, sqlite=$sqliteVersion\n";

function bench(string $name, int $n, callable $fn): void {
	$t = microtime(1);
	for($i = 0; $i < $n; $i++) $fn($i);
	$d = microtime(1) - $t;
	printf("  %-40s %6d 次  %7.3f s  %9.1f 次/s\n", $name, $n, $d, $n / $d);
}

if($mode === 'all' || $mode === 'single') {
	$st1 = $pdo->prepare('UPDATE bbs_thread SET views=views+1 WHERE tid=?');
	$st2 = $pdo->prepare('INSERT INTO bbs_post(tid,uid,message,message_fmt,create_date,isfirst,userip,doctype) VALUES(?,?,?,?,?,?,?,?)');
	$st3 = $pdo->prepare('UPDATE bbs_thread SET posts=posts+1,lastpid=lastpid+1,last_date=? WHERE tid=?');
	$st4 = $pdo->prepare('UPDATE bbs_user SET posts=posts+1 WHERE uid=?');
	$st5 = $pdo->prepare('REPLACE INTO bbs_cache(k,v,expiry) VALUES(?,?,?)');

	echo "--- 写（每次独立提交 vs 批事务）---\n";
	$insThread = $pdo->prepare('INSERT INTO bbs_thread(fid,uid,subject,lastpid,views,posts,last_date,create_date) VALUES(?,?,?,?,?,?,?,?)');
	bench('INSERT 单条（模拟发帖）', 1000, fn($i) => $insThread->execute(array(3, 7, 'new post '.$i, 60000 + $i, 0, 0, time(), time())));
	bench('单条 UPDATE 自动提交', 2000, fn($i) => $st1->execute(array($i % 50000 + 1)));
	$N = 1000;
	$t0 = microtime(1);
	for($i = 0; $i < $N; $i++) {
		$tid = $i + 1;
		$st1->execute(array($tid));
		$st2->execute(array($tid, 7, 'reply '.$i, '<p>reply</p>', time(), 0, 123, 0));
		$st3->execute(array(time(), $tid));
		$st4->execute(array(7));
		$st5->execute(array('runtime', '{"users":1}', 0));
	}
	$d = microtime(1) - $t0;
	printf("  %-40s %6d 组  %7.3f s  %9.1f 组/s (%d SQL/s)\n", '5 条写自动提交（一次请求）', $N, $d, $N / $d, (int)($N * 5 / $d));
	$t0 = microtime(1);
	for($i = 0; $i < $N; $i++) {
		$tid = $i + 1;
		$pdo->exec('BEGIN IMMEDIATE');
		$st1->execute(array($tid));
		$st2->execute(array($tid, 7, 'reply '.$i, '<p>reply</p>', time(), 0, 123, 0));
		$st3->execute(array(time(), $tid));
		$st4->execute(array(7));
		$st5->execute(array('runtime', '{"users":1}', 0));
		$pdo->exec('COMMIT');
	}
	$d = microtime(1) - $t0;
	printf("  %-40s %6d 组  %7.3f s  %9.1f 组/s (%d SQL/s)\n", '5 条写 BEGIN IMMEDIATE 批事务', $N, $d, $N / $d, (int)($N * 5 / $d));

	echo "--- 读 ---\n";
	$sel = $pdo->prepare('SELECT * FROM bbs_thread WHERE tid=?');
	bench('主键点查', 5000, function($i) use ($sel) { $sel->execute(array($i % 50000 + 1)); $sel->fetch(); });
	foreach(array(0, 1000, 20000) as $off) {
		bench("分页 ORDER BY lastpid LIMIT $off,20", 300, fn() => $pdo->query("SELECT * FROM bbs_thread ORDER BY lastpid DESC LIMIT $off,20")->fetchAll());
	}
	bench('COUNT(*) 全表', 200, fn() => $pdo->query('SELECT COUNT(*) FROM bbs_thread')->fetchColumn());
	$orSql = 'SELECT * FROM bbs_thread WHERE ('.implode(' OR ', array_map(fn($t) => "tid=$t", range(1, 500))).')';
	bench('500 项 OR 链（thread_find_by_tids）', 100, fn() => $pdo->query($orSql)->fetchAll());
	bench("LIKE '%keyword%' 全表扫描", 30, fn() => $pdo->query("SELECT * FROM bbs_thread WHERE subject LIKE '%number 4999%'")->fetchAll());
}

// ---------------- 并发对比 ----------------
function run_workers(string $script, string $dbfile, int $n, string $sync, string $tx, int $groups = 300, string $journal = ''): array {
	$extdir = ini_get('extension_dir');
	if(!$extdir || !is_dir($extdir)) $extdir = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext';
	$ext = PHP_OS_FAMILY === 'Windows' ? 'php_pdo_sqlite.dll' : 'pdo_sqlite.so';
	$procs = array(); $pipesArr = array();
	$t0 = microtime(1);
	for($i = 1; $i <= $n; $i++) {
		$cmd = array(PHP_BINARY, '-n', '-d', 'extension_dir='.$extdir, '-d', 'extension='.$ext, $script, '--worker', (string)$i, $sync, $tx, (string)$groups, $journal);
		$p = proc_open($cmd, array(1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
		$procs[] = $p;
		$pipesArr[] = $pipes;
	}
	$ok = $busy = 0;
	foreach($procs as $idx => $p) {
		$out = stream_get_contents($pipesArr[$idx][1]);
		$err = stream_get_contents($pipesArr[$idx][2]);
		fclose($pipesArr[$idx][1]); fclose($pipesArr[$idx][2]);
		proc_close($p);
		$j = json_decode(trim($out), true);
		if(!$j) { echo "  worker error: $out $err\n"; continue; }
		$ok += $j['ok']; $busy += $j['busy'];
	}
	$d = microtime(1) - $t0;
	return array($ok, $busy, $d);
}

if($mode === 'all' || $mode === 'conc') {
	// 释放单进程阶段持有的语句与连接，避免切换日志模式时仍占用文件
	unset($st1, $st2, $st3, $st4, $st5, $insThread, $sel);
	$pdo = NULL;
	function set_journal(string $dbfile, string $journal): void {
		$p = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5));
		$p->exec('PRAGMA busy_timeout = 5000');
		$p->exec('PRAGMA journal_mode = '.$journal);
		$p = NULL;
	}
	set_journal($dbfile, 'wal');
	// 保持一个长连接，避免 WAL 在“最后一个连接关闭”时反复清理 -wal/-shm（Windows 下短连接密集开关有瞬时只读竞态）
	$keeper = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5));
	echo "--- 并发写：5 条写/组，WAL + synchronous=NORMAL ---\n";
	foreach(array('auto', 'tx') as $tx) {
		foreach(array(1, 2, 4, 8) as $n) {
			list($ok, $busy, $d) = run_workers($script, $dbfile, $n, 'NORMAL', $tx);
			printf("  %-4s workers=%d  %5d 组  busy=%d  %7.3f s  %8.1f 组/s (%d SQL/s)\n",
				$tx === 'tx' ? '事务' : '自动', $n, $ok, $busy, $d, $ok / $d, (int)($ok * 5 / $d));
		}
	}
	echo "--- 对照：workers=4, tx ---\n";
	foreach(array(array('NORMAL', 'delete'), array('FULL', 'wal'), array('OFF', 'wal')) as $case) {
		list($syncMode, $journal) = $case;
		$keeper = NULL;
		set_journal($dbfile, $journal);
		if($journal === 'wal') $keeper = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5));
		$workerJournal = '';
		list($ok, $busy, $d) = run_workers($script, $dbfile, 4, $syncMode, 'tx', 300, $workerJournal);
		printf("  journal=%-6s synchronous=%-6s  %5d 组  busy=%d  %7.3f s  %8.1f 组/s\n",
			$journal, $syncMode, $ok, $busy, $d, $ok / $d);
	}
	$keeper = NULL;
}

// 清理
$pdo = NULL;
foreach(array('', '-wal', '-shm', '-journal') as $suffix) is_file($dbfile.$suffix) && unlink($dbfile.$suffix);
