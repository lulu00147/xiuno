<?php

/*
 * 百万随机帖子压力测试（可选，不纳入 run.php 默认套件，因为要生成约 100 万行数据）。
 *
 * 用法示例（Windows 运行时）：
 *   ./_php861/php.exe -n -d extension_dir=./_php861/ext -d extension=php_pdo_sqlite.dll \
 *     -d extension=php_mbstring.dll -d extension=php_gd.dll -d extension=php_curl.dll \
 *     -d extension=php_openssl.dll test/stress_test.php
 *
 * 参数：
 *   --posts=1000000   帖子总数（含每帖首帖）
 *   --threads=100000  主题数
 *   --users=20000     用户数
 *   --forums=10       版块数
 *   --seed=20261220   随机种子
 *   --iter=100        模型层每项迭代次数（HTTP 约为其 1/3）
 *   --msgmin=500      随机帖子正文最少字数（Unicode 字符）
 *   --msgmax=5000     随机帖子正文最多字数（Unicode 字符）
 *   --dir=PATH        工作目录（默认系统临时目录 xiuno_stress_<pid>）
 *   --reuse           复用 --dir 中已生成的数据（需同时指定 --dir）
 *   --keep            保留临时目录与数据库
 *   --no-http         只做模型层与查询计划分析，不启动内置服务器
 *   --analyze         生成数据后执行 ANALYZE（用于对比统计信息对查询计划的影响）
 *
 * 覆盖：
 *   1. 生成百万随机帖子（主题/回帖/用户/版块/我的主题，正文随机内容且长度在 msgmin~msgmax 字之间），记录各阶段耗时与库大小；
 *   2. 模型层基准：首页/版块/主题页/用户主题页/发主题/回帖，输出 p50/p95/p99、QPS 与每次 SQL 数；
 *   3. 关键 SQL 的 EXPLAIN QUERY PLAN；
 *   4. HTTP 端到端（内置服务器 + curl）：真实请求首页、版块、主题页、用户页、登录后回帖。
 */
if(PHP_SAPI !== 'cli') exit('CLI only.');
if(!extension_loaded('pdo_sqlite')) exit("需要 pdo_sqlite 扩展。\n");

// 千万级数据需要保存每主题的汇总数组，CLI 压测脚本放宽内存上限
ini_set('memory_limit', '2048M');

include __DIR__.'/bootstrap.php';

// 生产模式：DEBUG=0 不启用 SQL 日志（DEBUG=1 会把每条 SQL 写入日志，严重拖慢写操作基准）
!defined('DEBUG') AND define('DEBUG', 0);

$opts = array(
	'posts' => 1000000,
	'threads' => 100000,
	'users' => 20000,
	'forums' => 10,
	'seed' => 20261220,
	'iter' => 100,
	'msgmin' => 500,
	'msgmax' => 5000,
	'dir' => '',
	'reuse' => FALSE,
	'keep' => FALSE,
	'http' => TRUE,
	'analyze' => FALSE,
);
foreach(array_slice($argv, 1) as $arg) {
	if($arg === '--keep') { $opts['keep'] = TRUE; continue; }
	if($arg === '--reuse') { $opts['reuse'] = TRUE; continue; }
	if($arg === '--no-http') { $opts['http'] = FALSE; continue; }
	if($arg === '--analyze') { $opts['analyze'] = TRUE; continue; }
	if(str_starts_with($arg, '--')) {
		$parts = explode('=', substr($arg, 2), 2);
		$k = $parts[0];
		$v = $parts[1] ?? NULL;
		if(!array_key_exists($k, $opts) || $v === NULL || is_bool($opts[$k])) {
			fwrite(STDERR, "未知参数: $arg\n");
			exit(1);
		}
		$opts[$k] = is_int($opts[$k]) ? intval($v) : (string)$v;
	}
}
$N = $opts['posts'];
$T = $opts['threads'];
$U = $opts['users'];
$F = $opts['forums'];
if($T < 1 || $N < $T || $U < 2 || $F < 1) {
	fwrite(STDERR, "参数不合法：需要 threads>=1, posts>=threads, users>=2, forums>=1\n");
	exit(1);
}
if($opts['msgmin'] < 1 || $opts['msgmax'] < $opts['msgmin']) {
	fwrite(STDERR, "参数不合法：需要 msgmin>=1 且 msgmax>=msgmin\n");
	exit(1);
}

$workdir = $opts['dir'] !== '' ? rtrim($opts['dir'], '/\\').DIRECTORY_SEPARATOR : sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_stress_'.getmypid().DIRECTORY_SEPARATOR;
!is_dir($workdir) AND mkdir($workdir, 0777, TRUE);
$dbfile = $workdir.'stress.sqlite';
$metafile = $workdir.'meta.json';

// --------------------------------------------------------------- 基础工具

function stress_rmdir(string $dir): void {
	if(!is_dir($dir)) return;
	foreach(scandir($dir) as $item) {
		if($item === '.' || $item === '..') continue;
		$p = $dir.'/'.$item;
		if(is_dir($p) && !is_link($p)) {
			stress_rmdir($p);
		} elseif(is_file($p) || is_link($p)) {
			unlink($p);
		}
	}
	rmdir($dir);
}

function stress_pdo(string $dbfile): PDO {
	$pdo = new PDO('sqlite:'.$dbfile, '', '', array(
		PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::ATTR_TIMEOUT => 10,
	));
	$pdo->exec('PRAGMA busy_timeout = 10000');
	$pdo->exec('PRAGMA journal_mode = WAL');
	$pdo->exec('PRAGMA synchronous = NORMAL');
	$pdo->exec('PRAGMA temp_store = MEMORY');
	$pdo->exec('PRAGMA cache_size = -16000');
	$pdo->exec('PRAGMA mmap_size = 268435456');
	$pdo->exec('PRAGMA journal_size_limit = 67108864');
	return $pdo;
}

function stress_post_date(int $pid, int $N, int $base, int $span): int {
	if($N <= 1) return $base;
	return $base + (int)floor(($pid - 1) * $span / ($N - 1));
}

// 压测词表：汉语、英语为主，日韩及法德西俄等小语种少量出现
function stress_lexicon(): array {
	return array(
		'zh' => array('论坛', '测试', '帖子', '性能', 'SQLite', '索引', '压力', '并发', '优化', '随机',
			'主题', '回复', '用户', '版块', '数据', '查询', '缓存', '事务', '写入', '读取',
			'峰值', '延迟', '吞吐', '分页', '排序', '过滤', '页面', '内容', '讨论', '交流',
			'经验', '分享', '问题', '方案', '结果', '分析', '代码', '数据库', '连接', '锁'),
		'en' => array('forum', 'test', 'post', 'performance', 'SQLite', 'index', 'stress', 'concurrency', 'optimize', 'random',
			'topic', 'reply', 'user', 'board', 'data', 'query', 'cache', 'transaction', 'write', 'read',
			'peak', 'latency', 'throughput', 'page', 'sort', 'filter', 'content', 'discuss', 'share', 'issue',
			'plan', 'result', 'analyze', 'code', 'database', 'connect', 'lock', 'thread', 'server', 'client'),
		'ja' => array('フォーラム', 'テスト', '投稿', '性能', 'インデックス', '負荷', '並行', '最適化', 'ランダム', 'スレッド',
			'返信', 'ユーザー', '板', 'データ', '検索', 'キャッシュ', 'トランザクション', '書き込み', '読み取り', '遅延',
			'スループット', 'ページ', '並び替え', 'フィルター', 'コンテンツ', '討論', '経験', '共有', '問題', '解決',
			'結果', '分析', 'コード', 'データベース', '接続', 'ロック', 'サーバー', 'クライアント', 'リクエスト', 'レスポンス'),
		'ko' => array('포럼', '테스트', '게시물', '성능', '인덱스', '부하', '동시성', '최적화', '랜덤', '스레드',
			'답글', '사용자', '게시판', '데이터', '검색', '캐시', '트랜잭션', '쓰기', '읽기', '지연',
			'처리량', '페이지', '정렬', '필터', '내용', '토론', '경험', '공유', '문제', '해결',
			'결과', '분석', '코드', '데이터베이스', '연결', '잠금', '서버', '클라이언트', '요청', '응답'),
		'fr' => array('forum', 'test', 'message', 'performance', 'index', 'charge', 'concurrence', 'optimiser', 'aléatoire', 'sujet',
			'réponse', 'utilisateur', 'section', 'données', 'requête', 'cache', 'transaction', 'écriture', 'lecture', 'latence',
			'débit', 'page', 'tri', 'filtre', 'contenu', 'discussion', 'partage', 'problème', 'solution', 'résultat',
			'analyse', 'code', 'base de données', 'connexion', 'verrou', 'serveur', 'client', 'réseau'),
		'de' => array('Forum', 'Test', 'Beitrag', 'Leistung', 'Index', 'Last', 'Nebenläufigkeit', 'optimieren', 'zufällig', 'Thema',
			'Antwort', 'Benutzer', 'Bereich', 'Daten', 'Abfrage', 'Cache', 'Transaktion', 'Schreiben', 'Lesen', 'Latenz',
			'Durchsatz', 'Seite', 'Sortierung', 'Filter', 'Inhalt', 'Diskussion', 'teilen', 'Problem', 'Lösung', 'Ergebnis',
			'Analyse', 'Code', 'Datenbank', 'Verbindung', 'Sperre', 'Server', 'Client', 'Anfrage', 'Netzwerk'),
		'es' => array('foro', 'prueba', 'publicación', 'rendimiento', 'índice', 'carga', 'concurrencia', 'optimizar', 'aleatorio', 'tema',
			'respuesta', 'usuario', 'tablero', 'datos', 'consulta', 'caché', 'transacción', 'escritura', 'lectura', 'latencia',
			'página', 'ordenar', 'filtro', 'contenido', 'discusión', 'compartir', 'problema', 'solución', 'resultado', 'análisis',
			'código', 'base de datos', 'conexión', 'bloqueo', 'servidor', 'cliente', 'solicitud', 'red'),
		'ru' => array('форум', 'тест', 'сообщение', 'производительность', 'индекс', 'нагрузка', 'параллелизм', 'оптимизация', 'случайный', 'тема',
			'ответ', 'пользователь', 'раздел', 'данные', 'запрос', 'кэш', 'транзакция', 'запись', 'чтение', 'задержка',
			'пропускная', 'страница', 'сортировка', 'фильтр', 'содержание', 'обсуждение', 'проблема', 'решение', 'результат', 'анализ',
			'код', 'база данных', 'соединение', 'блокировка', 'сервер', 'клиент', 'сеть'),
	);
}

// 主题标题沿用中文词表
function stress_words(): array {
	return stress_lexicon()['zh'];
}

// 为每种语言构造随机短句片段池（片段与字符长度），供随机正文拼装
function stress_fragments(): array {
	$pools = array();
	foreach(stress_lexicon() as $lang=>$words) {
		$wc = count($words);
		$frags = $lens = array();
		$no_space = $lang === 'zh' || $lang === 'ja';
		$comma = $lang === 'zh' ? '，' : ($lang === 'ja' ? '、' : ', ');
		$end = $no_space ? '。' : '.';
		for($i = 0; $i < 512; $i++) {
			$n = mt_rand(5, 12);
			$s = '';
			for($j = 0; $j < $n; $j++) {
				$s .= $words[mt_rand(0, $wc - 1)];
				if($j < $n - 1) $s .= $j % 7 === 6 ? $comma : ($no_space ? '' : ' ');
			}
			$s .= $end;
			$frags[] = $s;
			$lens[] = mb_strlen($s, 'UTF-8');
		}
		$pools[$lang] = array('frags'=>$frags, 'lens'=>$lens, 'sep'=>$no_space ? '' : ' ');
	}
	return $pools;
}

// 正文语言分布：汉语 41%、英语 40%、日语 8%、韩语 5%、法德西俄合计 6%
function stress_pick_language(): string {
	$r = mt_rand(1, 100);
	if($r <= 41) return 'zh';
	if($r <= 81) return 'en';
	if($r <= 89) return 'ja';
	if($r <= 94) return 'ko';
	$others = array('fr', 'de', 'es', 'ru');
	return $others[mt_rand(0, count($others) - 1)];
}

// 随机拼装 $min~$max 字的正文：按语言片段池随机拼接后按目标字数截断，每帖内容与长度均随机
function stress_random_message(array $pools, int $min, int $max): string {
	$pool = $pools[stress_pick_language()];
	$frags = $pool['frags'];
	$lens = $pool['lens'];
	$sep = $pool['sep'];
	$fc = count($frags) - 1;
	$target = mt_rand($min, $max);
	$s = '';
	$len = 0;
	while($len < $target) {
		$i = mt_rand(0, $fc);
		if($s !== '' && $sep !== '') {
			$s .= $sep;
			$len++;
			if($len >= $target) break;
		}
		$s .= $frags[$i];
		$len += $lens[$i];
	}
	return $len === $target ? $s : mb_substr($s, 0, $target, 'UTF-8');
}

// --------------------------------------------------------------- 数据生成

echo "========== 百万随机帖子压力测试 ==========\n";
echo "规模: posts=".number_format($N)." threads=".number_format($T)." users=".number_format($U)." forums=$F seed={$opts['seed']} msg={$opts['msgmin']}-{$opts['msgmax']}字\n";
echo "工作目录: $workdir\n";

$meta = NULL;
if($opts['reuse'] && is_file($metafile) && is_file($dbfile)) {
	$meta = json_decode(file_get_contents($metafile), TRUE);
	$meta = is_array($meta) ? $meta : NULL;
}
if($meta === NULL) {
	$meta = stress_seed($dbfile, $N, $T, $U, $F, (int)$opts['seed'], $opts['analyze'], (int)$opts['msgmin'], (int)$opts['msgmax']);
	file_put_contents($metafile, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
} else {
	echo "[1] 复用已有数据: $dbfile (msg=".($meta['msgmin'] ?? '?')."-".($meta['msgmax'] ?? '?')."字)\n";
}
$meta = $meta + array('db_bytes' => is_file($dbfile) ? filesize($dbfile) : 0);

function stress_seed(string $dbfile, int $N, int $T, int $U, int $F, int $seed, bool $analyze, int $msgmin, int $msgmax): array {
	global $root;

	foreach(array('', '-wal', '-shm', '-journal') as $suffix) {
		is_file($dbfile.$suffix) AND unlink($dbfile.$suffix);
	}
	$pdo = stress_pdo($dbfile);
	// 造数阶段是一次性批量写入：关闭每次提交的 fsync 并放大页缓存，缩短千万级数据准备时间
	$pdo->exec('PRAGMA synchronous = OFF');
	$pdo->exec('PRAGMA cache_size = -65536');
	$pdo->exec(file_get_contents(APP_PATH.'install/install_sqlite.sql'));

	mt_srand($seed);
	$now = time();
	$span = 730 * 86400;
	$base = $now - $span - 3600;

	$words = stress_words();
	$wc = count($words);
	$pools = stress_fragments();
	$ips = array();
	for($i = 0; $i < 256; $i++) {
		$ips[] = ip2long(mt_rand(1, 223).'.'.mt_rand(0, 255).'.'.mt_rand(0, 255).'.'.mt_rand(1, 254));
	}
	$ipc = count($ips) - 1;

	echo "\n[1] 数据生成\n";
	$t0 = microtime(TRUE);

	// 用户
	$insUser = $pdo->prepare('INSERT INTO bbs_user (uid,gid,email,username,password,threads,posts,create_ip,create_date,login_ip,login_date,logins) VALUES (?,?,?,?,?,0,0,?,?,?,?,?)');
	$pdo->beginTransaction();
	for($uid = 2; $uid <= $U; $uid++) {
		$gid = mt_rand(1, 100) <= 96 ? 101 : array(0, 4, 5, 6, 7)[mt_rand(0, 4)];
		if($uid === 2) {
			$gid = 101;
			$email = 'member@example.com';
			$username = 'member';
		} else {
			$email = "u$uid@example.com";
			$username = "user$uid";
		}
		$cdate = mt_rand($base, $now - 3600);
		$insUser->execute(array($uid, $gid, $email, $username, '', $ips[mt_rand(0, $ipc)], $cdate, $ips[mt_rand(0, $ipc)], $cdate, mt_rand(1, 100)));
		if(($uid & 4095) === 0) { $pdo->commit(); $pdo->beginTransaction(); }
	}
	$pdo->commit();
	$t1 = microtime(TRUE);
	printf("  用户 %d 行                      %.2fs  (%s 行/s)\n", $U - 1, $t1 - $t0, number_format(($U - 1) / max($t1 - $t0, 0.001), 0));

	// 版块
	$pdo->prepare('UPDATE bbs_forum SET name=?, brief=? WHERE fid=1')->execute(array('默认版块', '默认版块介绍'));
	$insForum = $pdo->prepare('INSERT INTO bbs_forum (fid,name,brief,`rank`,threads,create_date) VALUES (?,?,?,?,0,?)');
	$pdo->beginTransaction();
	for($fid = 2; $fid <= $F; $fid++) {
		$insForum->execute(array($fid, "版块 $fid", "版块 $fid 介绍", 0, $now));
	}
	$pdo->commit();

	// 主题 + 首帖
	$insPost = $pdo->prepare('INSERT INTO bbs_post (tid,pid,uid,isfirst,create_date,userip,images,files,doctype,quotepid,message) VALUES (?,?,?,?,?,?,0,0,0,0,?)');
	$insThread = $pdo->prepare('INSERT INTO bbs_thread (fid,tid,top,uid,userip,subject,create_date,last_date,views,posts,images,files,mods,closed,firstpid,lastuid,lastpid) VALUES (?,?,0,?,?,?,?,?,?,0,0,0,0,0,?,0,?)');

	$replies = new SplFixedArray($T + 1);
	$lastpid = new SplFixedArray($T + 1);
	$lastuid = new SplFixedArray($T + 1);
	$lastdate = new SplFixedArray($T + 1);
	$thread_fid = new SplFixedArray($T + 1);
	$fThreads = array_fill(0, $F + 1, 0);
	$uThreads = new SplFixedArray($U + 1);
	$uPosts = new SplFixedArray($U + 1);
	for($i = 0; $i <= $T; $i++) {
		$replies[$i] = 0;
		$lastpid[$i] = 0;
		$lastuid[$i] = 0;
		$lastdate[$i] = 0;
		$thread_fid[$i] = 0;
	}
	for($i = 0; $i <= $U; $i++) { $uThreads[$i] = 0; $uPosts[$i] = 0; }

	$t2 = microtime(TRUE);
	$pdo->beginTransaction();
	for($i = 1; $i <= $T; $i++) {
		$uid = mt_rand(1, 50) === 1 ? 0 : mt_rand(1, $U);
		$fid = mt_rand(1, $F);
		$date = stress_post_date($i, $N, $base, $span);
		$subject = $words[mt_rand(0, $wc - 1)].$words[mt_rand(0, $wc - 1)].$words[mt_rand(0, $wc - 1)].' '.$i;
		$msg = stress_random_message($pools, $msgmin, $msgmax);
		$ip = $ips[mt_rand(0, $ipc)];
		$views = mt_rand(0, 300);
		$insPost->execute(array($i, $i, $uid, 1, $date, $ip, $msg));
		$insThread->execute(array($fid, $i, $uid, $ip, $subject, $date, $date, $views, $i, $i));
		$thread_fid[$i] = $fid;
		$fThreads[$fid]++;
		if($uid > 0) { $uThreads[$uid] = $uThreads[$uid] + 1; $uPosts[$uid] = $uPosts[$uid] + 1; }
		if(($i % 20000) === 0) { $pdo->commit(); $pdo->beginTransaction(); }
	}
	$pdo->commit();
	$t3 = microtime(TRUE);
	printf("  主题 %d / 首帖 %d 行            %.2fs  (%s 行/s)\n", $T, $T, $t3 - $t2, number_format($T / max($t3 - $t2, 0.001), 0));

	// 回帖：99% 均匀分布，1% 落到前 20 个热帖，制造长帖
	$hot = min(20, $T);
	$t4 = microtime(TRUE);
	$pdo->beginTransaction();
	for($pid = $T + 1; $pid <= $N; $pid++) {
		$tid = mt_rand(1, 100) === 1 ? mt_rand(1, $hot) : mt_rand(1, $T);
		$uid = mt_rand(1, 50) === 1 ? 0 : mt_rand(1, $U);
		$date = stress_post_date($pid, $N, $base, $span);
		$msg = stress_random_message($pools, $msgmin, $msgmax);
		$ip = $ips[mt_rand(0, $ipc)];
		$insPost->execute(array($tid, $pid, $uid, 0, $date, $ip, $msg));
		$replies[$tid] = $replies[$tid] + 1;
		$lastpid[$tid] = $pid;
		$lastuid[$tid] = $uid;
		$lastdate[$tid] = $date;
		if($uid > 0) $uPosts[$uid] = $uPosts[$uid] + 1;
		if(($pid & 32767) === 0) { $pdo->commit(); $pdo->beginTransaction(); }
	}
	$pdo->commit();
	$t5 = microtime(TRUE);
	$replyTotal = $N - $T;
	printf("  回帖 %d 行                    %.2fs  (%s 行/s)\n", $replyTotal, $t5 - $t4, number_format($replyTotal / max($t5 - $t4, 0.001), 0));

	// 汇总：thread.last_* / user / forum / mythread
	$hotTid = 1;
	$hotReplies = -1;
	$normalTid = 1;
	$normalDiff = PHP_INT_MAX;
	for($i = 1; $i <= $T; $i++) {
		$r = $replies[$i];
		if($r > $hotReplies) { $hotReplies = $r; $hotTid = $i; }
		$d = abs($r - 9);
		if($d < $normalDiff) { $normalDiff = $d; $normalTid = $i; }
	}
	$hotReplies = (int)$replies[$hotTid];
	$normalReplies = (int)$replies[$normalTid];
	// 写基准使用独立主题，避免反复压测把用于读基准的普通帖/热帖越写越长
	$writeTid = 0;
	for($i = 1; $i <= $T; $i++) {
		if($i === $normalTid || $i === $hotTid) continue;
		if($replies[$i] >= 3 && $replies[$i] <= 8) { $writeTid = $i; break; }
	}
	$writeTid || $writeTid = $normalTid === 1 ? min(2, $T) : 1;
	$writeReplies = (int)$replies[$writeTid];

	$updThread = $pdo->prepare('UPDATE bbs_thread SET posts=?,lastpid=?,lastuid=?,last_date=? WHERE tid=?');
	$pdo->beginTransaction();
	for($i = 1; $i <= $T; $i++) {
		$r = intval($replies[$i]);
		if($r > 0) {
			$updThread->execute(array($r, intval($lastpid[$i]), intval($lastuid[$i]), intval($lastdate[$i]), $i));
		}
	}
	$pdo->commit();

	$pdo->exec('INSERT OR IGNORE INTO bbs_mythread (uid,tid) SELECT uid,tid FROM bbs_thread WHERE uid > 0');

	$topUid = 2;
	$topThreads = -1;
	$updUser = $pdo->prepare('UPDATE bbs_user SET threads=?, posts=? WHERE uid=?');
	$pdo->beginTransaction();
	for($uid = 1; $uid <= $U; $uid++) {
		if($uThreads[$uid] > $topThreads) { $topThreads = $uThreads[$uid]; $topUid = $uid; }
		if($uid >= 2) $updUser->execute(array(intval($uThreads[$uid]), intval($uPosts[$uid]), $uid));
	}
	$pdo->commit();

	$updForum = $pdo->prepare('UPDATE bbs_forum SET threads=?, todaythreads=0, todayposts=0 WHERE fid=?');
	$pdo->beginTransaction();
	for($fid = 1; $fid <= $F; $fid++) $updForum->execute(array($fThreads[$fid], $fid));
	$pdo->commit();
	$t6 = microtime(TRUE);
	printf("  汇总更新                      %.2fs\n", $t6 - $t5);

	if($analyze) {
		$ta = microtime(TRUE);
		$pdo->exec('ANALYZE');
		printf("  ANALYZE                       %.2fs\n", microtime(TRUE) - $ta);
	}

	// 校验
	$cntPost = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
	$cntThread = (int)$pdo->query('SELECT COUNT(*) FROM bbs_thread')->fetchColumn();
	$cntUser = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user')->fetchColumn();
	$cntMy = (int)$pdo->query('SELECT COUNT(*) FROM bbs_mythread')->fetchColumn();
	ck('post 行数 = '.number_format($N), $cntPost === $N);
	ck('thread 行数 = '.number_format($T), $cntThread === $T);
	ck('user 行数 = '.number_format($U), $cntUser === $U);
	ck('mythread 行数只含有效用户', $cntMy > 0 && $cntMy <= $T);

	// 只回读三个基准主题的标题，避免在内存中保存全部主题标题
	$subjects = array();
	$st = $pdo->prepare('SELECT subject FROM bbs_thread WHERE tid=?');
	foreach(array($hotTid, $normalTid, $writeTid) as $_tid) {
		$st->execute(array($_tid));
		$subjects[$_tid] = (string)$st->fetchColumn();
	}
	unset($st);

	$pdo->exec('PRAGMA synchronous = NORMAL');
	$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
	$pdo = NULL;
	clearstatcache(TRUE, $dbfile);
	$dbBytes = is_file($dbfile) ? filesize($dbfile) : 0;
	printf("  数据库大小: %.1f MB（%.2fs 完成种子数据）\n", $dbBytes / 1048576, microtime(TRUE) - $t0);

	return array(
		'posts' => $N, 'threads' => $T, 'users' => $U, 'forums' => $F, 'seed' => $seed,
		'msgmin' => $msgmin, 'msgmax' => $msgmax,
		'hot_tid' => $hotTid, 'hot_fid' => intval($thread_fid[$hotTid]), 'hot_replies' => $hotReplies, 'hot_subject' => $subjects[$hotTid],
		'normal_tid' => $normalTid, 'normal_fid' => intval($thread_fid[$normalTid]), 'normal_replies' => $normalReplies, 'normal_subject' => $subjects[$normalTid],
		'write_tid' => $writeTid, 'write_fid' => intval($thread_fid[$writeTid]), 'write_replies' => $writeReplies, 'write_subject' => $subjects[$writeTid],
		'top_uid' => $topUid, 'top_threads' => $topThreads, 'top_username' => 'user'.$topUid,
		'seed_seconds' => round(microtime(TRUE) - $t0, 2), 'db_bytes' => $dbBytes,
		'created_at' => time(),
	);
}

// --------------------------------------------------------------- 模型层基准

$model_tmp = $workdir.'model_tmp/';
$model_log = $workdir.'model_log/';
$model_upload = $workdir.'model_upload/';
!is_dir($model_tmp) AND mkdir($model_tmp, 0777, TRUE);
!is_dir($model_log) AND mkdir($model_log, 0777, TRUE);
!is_dir($model_upload) AND mkdir($model_upload, 0777, TRUE);

$conf = include APP_PATH.'conf/conf.default.php';
$conf['db']['pdo_sqlite']['master']['host'] = $dbfile;
$conf['cache']['enable'] = TRUE;
$conf['cache']['type'] = 'db';
$conf['tmp_path'] = $model_tmp;
$conf['log_path'] = $model_log;
$conf['upload_path'] = $model_upload;
$conf['upload_url'] = 'upload/';
$conf['runlevel'] = 5;
$conf['url_rewrite_on'] = 0;
$conf['auth_key'] = 'stress-test-auth-key-0123456789abcdef';
$conf['lang'] = 'zh-cn';
$_SERVER['conf'] = $conf;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'xiuno-stress-test';
$lang = include APP_PATH.'lang/zh-cn/bbs.php';

include APP_PATH.'xiunophp/xiunophp.php';
// 保留错误显示，但关闭 DEBUG 的 SQL 日志与错误处理器，贴近线上行为
error_reporting(E_ALL);
ini_set('display_errors', '1');
include APP_PATH.'model/plugin.func.php';
include plugin_include(APP_PATH.'model.inc.php');

$grouplist = group_list_cache();
$forumlist = forum_list_cache();
$runtime = runtime_init();
$forumlist_show = forum_list_access_filter($forumlist, 0);
$fids = arrlist_values($forumlist_show, 'fid');
$_SESSION = array();
$g_static_users = array();

function stress_reset_request(): void {
	$GLOBALS['g_static_users'] = array();
	$GLOBALS['g_thread_cache'] = array();
	$GLOBALS['g_post_cache'] = array();
	$GLOBALS['g_post_raw_cache'] = array();
	$GLOBALS['g_static_attach_by_pid'] = array();
	$GLOBALS['g_session_fetch'] = array();
	$GLOBALS['uid'] = 0;
	$GLOBALS['gid'] = 0;
	$_SESSION = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/';
	$_REQUEST = array();
}

function stress_bench(string $name, int $iters, callable $fn): array {
	global $db;
	// 预热
	for($i = 0; $i < 2; $i++) {
		stress_reset_request();
		$fn(-1 - $i);
	}
	// 统计单次执行的 SQL 条数
	stress_reset_request();
	$db->sqls = array();
	$fn(-999);
	$sqlCount = count($db->sqls);
	// 计时
	$times = array();
	for($i = 0; $i < $iters; $i++) {
		stress_reset_request();
		$t0 = hrtime(TRUE);
		$fn($i);
		$times[] = (hrtime(TRUE) - $t0) / 1e6;
	}
	sort($times);
	$avg = array_sum($times) / $iters;
	return array(
		'name' => $name,
		'iters' => $iters,
		'p50' => $times[(int)floor(($iters - 1) * 0.50)],
		'p95' => $times[(int)floor(($iters - 1) * 0.95)],
		'p99' => $times[(int)floor(($iters - 1) * 0.99)],
		'avg' => $avg,
		'qps' => 1000 / max($avg, 0.000001),
		'sql' => $sqlCount,
	);
}

function stress_print_header(): void {
	echo "\n  操作                                    次数   p50(ms)  p95(ms)  p99(ms)  avg(ms)     ops/s  SQL/次\n";
	echo "  -----------------------------------------------------------------------------------------------------\n";
}

function stress_print_row(array $r): void {
	printf("  %-36s %6d  %8.2f %8.2f %8.2f %8.2f %9.0f %6d\n",
		$r['name'], $r['iters'], $r['p50'], $r['p95'], $r['p99'], $r['avg'], $r['qps'], $r['sql']);
}

$iters = max(10, (int)$opts['iter']);
$readIters = $iters;
$threadIters = max(10, (int)round($iters / 2));
$writeIters = max(10, (int)round($iters / 2));
$cacheIters = $iters * 10;

$normalTid = (int)$meta['normal_tid'];
$hotTid = (int)$meta['hot_tid'];
$writeTid = (int)($meta['write_tid'] ?? $normalTid);
$writeFid = (int)($meta['write_fid'] ?? $meta['normal_fid']);
$topUid = (int)$meta['top_uid'];
$hotPages = max(1, (int)ceil(($meta['hot_replies'] + 1) / 100));
$hotDeepPage = min(3, $hotPages);
$hotMidPage = max(1, (int)floor($hotPages / 2));
$hotAnchorList = post__find(array('tid'=>$hotTid), array('pid'=>1), $hotMidPage, 100);
$hotAnchorPid = $hotAnchorList ? intval(array_key_last($hotAnchorList)) : 0;

$homePages = max(1, (int)ceil($meta['threads'] / 20));
$homeMidPage = max(2, (int)floor($homePages / 2));
$homeLastPage = $homePages;
$f1Threads = (int)($forumlist[1]['threads'] ?? 1);
$f1Pages = max(1, (int)ceil($f1Threads / 20));
$f1MidPage = min($f1Pages, (int)floor($f1Pages / 2) + 1);
$f1LastPage = $f1Pages;
// 游标锚点：模拟用户在第 middle 页点击 ▶/◀ 时的相邻页锚点
$homeAnchorList = $homeMidPage > 1 ? thread_find_by_fids($fids, $homeMidPage, 20, 'lastpid') : array();
$homeNextCursor = thread_list_cursor($homeAnchorList, 'lastpid', TRUE);
$homePrevCursor = thread_list_cursor($homeAnchorList, 'lastpid', FALSE);
$f1AnchorList = $f1MidPage > 1 ? thread_find_by_fid(1, $f1MidPage, 20, 'lastpid', TRUE) : array();
$f1NextCursor = thread_list_cursor($f1AnchorList, 'lastpid', TRUE);
$f1PrevCursor = thread_list_cursor($f1AnchorList, 'lastpid', FALSE);

$rows = array();
$rows[] = stress_bench('首页列表 page=1', $readIters, function() use ($fids) {
	$threadlist = thread_find_by_fids($fids, 1, 20, 'lastpid');
	thread_list_access_filter($threadlist, 0);
});
$rows[] = stress_bench("首页列表 page={$homeMidPage}（深翻页）", $readIters, function() use ($fids, $homeMidPage) {
	$threadlist = thread_find_by_fids($fids, $homeMidPage, 20, 'lastpid');
	thread_list_access_filter($threadlist, 0);
});
$rows[] = stress_bench("首页列表 page={$homeLastPage}（末页）", $readIters, function() use ($fids, $homeLastPage) {
	$threadlist = thread_find_by_fids($fids, $homeLastPage, 20, 'lastpid');
	thread_list_access_filter($threadlist, 0);
});
if($homeNextCursor) {
	$rows[] = stress_bench("首页列表 游标下一页(page=".($homeMidPage + 1).")", $readIters, function() use ($fids, $homeMidPage, $homeNextCursor) {
		$threadlist = thread_find_by_fids($fids, $homeMidPage + 1, 20, 'lastpid', $homeNextCursor, 'next');
		thread_list_access_filter($threadlist, 0);
	});
}
if($homePrevCursor) {
	$rows[] = stress_bench("首页列表 游标上一页(page=".($homeMidPage - 1).")", $readIters, function() use ($fids, $homeMidPage, $homePrevCursor) {
		$threadlist = thread_find_by_fids($fids, $homeMidPage - 1, 20, 'lastpid', $homePrevCursor, 'prev');
		thread_list_access_filter($threadlist, 0);
	});
}
$fidsPartial = count($fids) > 2 ? array_slice($fids, 0, intval(ceil(count($fids) / 2))) : array();
if(count($fidsPartial) >= 2 && count($fidsPartial) < count($fids)) {
	$rows[] = stress_bench('首页列表 部分版块('.count($fidsPartial).'个) page=1', $readIters, function() use ($fidsPartial) {
		$threadlist = thread_find_by_fids($fidsPartial, 1, 20, 'lastpid');
		thread_list_access_filter($threadlist, 0);
	});
}
$rows[] = stress_bench('版块列表 fid=1 page=1', $readIters, function() {
	$threadlist = thread_find_by_fid(1, 1, 20, 'lastpid');
	thread_list_access_filter($threadlist, 0);
});
$rows[] = stress_bench("版块列表 fid=1 中间页($f1MidPage/$f1Pages)", $readIters, function() use ($f1MidPage) {
	$threadlist = thread_find_by_fid(1, $f1MidPage, 20, 'lastpid');
	thread_list_access_filter($threadlist, 0);
});
$rows[] = stress_bench("版块列表 fid=1 末页($f1LastPage)", $readIters, function() use ($f1LastPage) {
	$threadlist = thread_find_by_fid(1, $f1LastPage, 20, 'lastpid');
	thread_list_access_filter($threadlist, 0);
});
if($f1NextCursor) {
	$rows[] = stress_bench("版块列表 fid=1 游标下一页(page=".($f1MidPage + 1).")", $readIters, function() use ($f1MidPage, $f1NextCursor) {
		$threadlist = thread_find_by_fid(1, $f1MidPage + 1, 20, 'lastpid', FALSE, $f1NextCursor, 'next');
		thread_list_access_filter($threadlist, 0);
	});
}
// 主题页按路由真实流程：原始主题行 + 回帖游标页（作者并入用户批量预取）+ 格式化回写
$rows[] = stress_bench('主题页 普通帖（~10 楼）', $threadIters, function() use ($normalTid) {
	$thread = thread_read_cache_raw($normalTid);
	list($postlist, $has_more) = post_find_page($normalTid, 100, 0, 'next', 1, array($thread['uid'], $thread['lastuid']));
	thread_format_cache($thread);
});
$rows[] = stress_bench('主题页 热帖第1页（100 楼）', $threadIters, function() use ($hotTid) {
	$thread = thread_read_cache_raw($hotTid);
	list($postlist, $has_more) = post_find_page($hotTid, 100, 0, 'next', 1, array($thread['uid'], $thread['lastuid']));
	thread_format_cache($thread);
});
$rows[] = stress_bench("主题页 热帖翻页（第{$hotDeepPage}页）", $threadIters, function() use ($hotTid, $hotDeepPage) {
	$thread = thread_read_cache_raw($hotTid);
	list($postlist, $has_more) = post_find_page($hotTid, 100, 0, 'next', $hotDeepPage, array($thread['uid'], $thread['lastuid']));
	thread_format_cache($thread);
});
if($hotAnchorPid) {
	$rows[] = stress_bench("主题页 热帖游标深页(page=".($hotMidPage + 1).")", $threadIters, function() use ($hotTid, $hotAnchorPid, $hotMidPage) {
		$thread = thread_read_cache_raw($hotTid);
		list($postlist, $has_more) = post_find_page($hotTid, 100, $hotAnchorPid, 'next', $hotMidPage + 1, array($thread['uid'], $thread['lastuid']));
		$first = post_read($thread['firstpid']);
		thread_format_cache($thread);
	});
}
$rows[] = stress_bench('用户主题列表', $readIters, function() use ($topUid) {
	$u = user_read($topUid);
	$threadlist = mythread_find_by_uid($topUid, 1, 20);
	thread_list_access_filter($threadlist, 0);
});
$rows[] = stress_bench('缓存读取 cache_get(runtime)', $cacheIters, function() {
	cache_get('runtime');
});

// 写操作：用普通会员 gid=101，消息带 <p> 标签且长度为 msgmin~msgmax 随机，走完整 HTML 过滤
$writeGid = 101;
$writeLongip = ip2long('1.2.3.4');
$benchPools = stress_fragments();
$writeMessages = array();
$wmCount = 64;
for($i = 0; $i < $wmCount; $i++) $writeMessages[] = stress_random_message($benchPools, (int)$opts['msgmin'], (int)$opts['msgmax']);
$rows[] = stress_bench('回帖（普通会员，HTML 内容）', $writeIters, function($i) use ($U, $writeTid, $writeFid, $writeGid, $writeLongip, $writeMessages, $wmCount) {
	$GLOBALS['gid'] = $writeGid;
	$GLOBALS['uid'] = 0;
	$uid = mt_rand(1, $U);
	$post = array(
		'tid' => $writeTid,
		'uid' => $uid,
		'create_date' => time(),
		'userip' => $writeLongip,
		'isfirst' => 0,
		'doctype' => 0,
		'quotepid' => 0,
		'message' => '<p>'.$writeMessages[abs($i) % $wmCount].'</p>',
	);
	$pid = post_create($post, $writeFid, $writeGid);
	runtime_save();
	return $pid;
});
$rows[] = stress_bench('发主题（普通会员，HTML 内容）', $writeIters, function($i) use ($U, $F, $writeGid, $writeLongip, $writeMessages, $wmCount) {
	$GLOBALS['gid'] = $writeGid;
	$GLOBALS['uid'] = 0;
	$arr = array(
		'fid' => mt_rand(1, $F),
		'uid' => mt_rand(1, $U),
		'sid' => '',
		'subject' => '压力测试主题 '.$i.' '.mt_rand(1000, 9999),
		'message' => '<p>'.$writeMessages[abs($i) % $wmCount].'</p>',
		'time' => time(),
		'longip' => $writeLongip,
		'doctype' => 0,
	);
	$pid = 0;
	$tid = thread_create($arr, $pid);
	runtime_save();
	return $tid;
});

echo "\n[2] 模型层基准（每次迭代模拟一次请求，重置请求级用户缓存）\n";
stress_print_header();
foreach($rows as $r) stress_print_row($r);

// --------------------------------------------------------------- 查询计划

echo "\n[3] SQLite 查询计划（EXPLAIN QUERY PLAN）\n";
$explainSqls = array(
	"论坛主题列表: 版块按 lastpid 倒序取 20 条" => "SELECT * FROM `bbs_thread` WHERE `fid`=? ORDER BY `lastpid` DESC LIMIT 0,20",
	"论坛主题列表: 深翻页 offset=5000" => "SELECT * FROM `bbs_thread` WHERE `fid`=? ORDER BY `lastpid` DESC LIMIT 5000,20",
	"全站主题列表: 多版块 IN 按 lastpid 倒序" => "SELECT `tid` FROM `bbs_thread` WHERE `fid` IN (1,2,3,4,5,6,7,8,9,10) ORDER BY `lastpid` DESC LIMIT 0,20",
	"主题页帖子列表: tid 过滤按 pid 正序" => "SELECT * FROM `bbs_post` WHERE `tid`=? ORDER BY `pid` ASC LIMIT 0,100",
	"用户主题列表: mythread 主键范围" => "SELECT * FROM `bbs_mythread` WHERE `uid`=? ORDER BY `tid` DESC LIMIT 0,20",
	"主题页第 1 帖: 按 tid 取 pid 最小" => "SELECT * FROM `bbs_post` WHERE `tid`=? ORDER BY `pid` ASC LIMIT 0,1",
	"最后回复: 按 tid 取 pid 最大" => "SELECT * FROM `bbs_post` WHERE `tid`=? ORDER BY `pid` DESC LIMIT 0,1",
);
foreach($explainSqls as $label => $sql) {
	$stmt = $db->wlink->prepare("EXPLAIN QUERY PLAN $sql");
	$stmt->execute();
	$plan = array();
	foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row2) $plan[] = $row2['detail'] ?? '';
	unset($stmt);
	echo "  $label\n";
	echo "    $sql\n";
	echo "    -> ".implode(' | ', $plan)."\n";
}

// --------------------------------------------------------------- HTTP 端到端

if($opts['http'] && extension_loaded('curl')) {
	$db->close();
	stress_http_bench($root, $workdir, $dbfile, $meta, $iters, $opts['keep']);
} elseif($opts['http']) {
	echo "\n[4] 跳过 HTTP 端到端：未加载 curl 扩展\n";
}

// --------------------------------------------------------------- 清理

if(isset($db) && $db) $db->close();
$db = NULL;
$cache = NULL;
$_SERVER['db'] = NULL;
$_SERVER['cache'] = NULL;
unset($stmt, $row2, $plan);
gc_collect_cycles();
if($opts['keep'] || $opts['reuse']) {
	echo "\n保留工作目录: $workdir\n";
} else {
	stress_rmdir($workdir);
}

// --------------------------------------------------------------- HTTP 实现

function stress_ext_args(): array {
	$extdir = ini_get('extension_dir');
	if(!$extdir || !is_dir($extdir)) $extdir = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext';
	$real = realpath($extdir);
	$real AND $extdir = $real;
	// 内置服务器属于 cli SAPI：显式开启 OPcache 与输出缓冲，贴近线上 php.ini 默认（output_buffering=4096）
	$cmd = array(PHP_BINARY, '-n', '-d', 'extension_dir='.$extdir, '-d', 'opcache.enable_cli=1', '-d', 'output_buffering=4096');
	$is_win = PHP_OS_FAMILY === 'Windows';
	foreach(array('pdo_sqlite', 'mbstring', 'gd', 'openssl', 'fileinfo') as $name) {
		$file = $is_win ? 'php_'.$name.'.dll' : $name.'.so';
		if(is_file($extdir.DIRECTORY_SEPARATOR.$file)) {
			$cmd[] = '-d';
			$cmd[] = 'extension='.$file;
		}
	}
	return $cmd;
}

// 按 Cookie 会话复用 curl 句柄（HTTP keep-alive），避免把 TCP 建连耗时计入每次请求
function stress_curl(string $method, string $url, ?array $data = NULL, ?string $jar = NULL, bool $ajax = FALSE): array {
	!isset($GLOBALS['stress_curl_handles']) AND $GLOBALS['stress_curl_handles'] = array();
	$key = $jar ?? '';
	if(!isset($GLOBALS['stress_curl_handles'][$key])) {
		$ch = curl_init();
		$opts = array(
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_HEADER => FALSE,
			CURLOPT_FOLLOWLOCATION => FALSE,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TCP_KEEPALIVE => 1,
		);
		if($jar !== NULL) {
			$opts[CURLOPT_COOKIEJAR] = $jar;
			$opts[CURLOPT_COOKIEFILE] = $jar;
		}
		curl_setopt_array($ch, $opts);
		$GLOBALS['stress_curl_handles'][$key] = $ch;
	}
	$ch = $GLOBALS['stress_curl_handles'][$key];
	curl_setopt($ch, CURLOPT_URL, $url);
	curl_setopt($ch, CURLOPT_HTTPGET, TRUE);
	curl_setopt($ch, CURLOPT_HTTPHEADER, $ajax ? array('X-Requested-With: XMLHttpRequest') : array());
	if($method === 'POST') {
		curl_setopt($ch, CURLOPT_POST, TRUE);
		curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data ?? array()));
	}
	$body = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$err = curl_error($ch);
	return array($code, (string)$body, $err);
}

function stress_curl_reset(): void {
	if(!empty($GLOBALS['stress_curl_handles'])) {
		foreach($GLOBALS['stress_curl_handles'] as $ch) unset($ch);
	}
	$GLOBALS['stress_curl_handles'] = array();
}

function stress_http_case(string $name, int $iters, callable $request, callable $verify): array {
	$request(-1); // 预热
	$times = array();
	$fail = 0;
	for($i = 0; $i < $iters; $i++) {
		$t0 = hrtime(TRUE);
		$res = $request($i);
		$times[] = (hrtime(TRUE) - $t0) / 1e6;
		$verify($res) OR $fail++;
	}
	ck("HTTP $name 响应正常", $fail === 0);
	sort($times);
	$avg = array_sum($times) / $iters;
	return array(
		'name' => $name,
		'iters' => $iters,
		'p50' => $times[(int)floor(($iters - 1) * 0.50)],
		'p95' => $times[(int)floor(($iters - 1) * 0.95)],
		'p99' => $times[(int)floor(($iters - 1) * 0.99)],
		'avg' => $avg,
		'qps' => 1000 / max($avg, 0.000001),
		'sql' => 0,
	);
}

function stress_http_bench(string $root, string $workdir, string $dbfile, array $meta, int $iters, bool $keep): void {
	$site = $workdir.'site'.DIRECTORY_SEPARATOR;
	if(is_dir($site)) stress_rmdir($site);
	mkdir($site, 0777, TRUE);
	foreach(array('admin', 'lang', 'model', 'route', 'xiunophp') as $dir) {
		test_copy_tree($root.'/'.$dir, $site.$dir);
	}
	test_copy_tree($root.'/view/htm', $site.'view/htm');
	foreach(array('conf', 'db', 'upload', 'log', 'tmp', 'plugin') as $dir) {
		is_dir($site.$dir) || mkdir($site.$dir, 0777, TRUE);
	}
	foreach(glob($root.'/conf/*.php') as $f) {
		basename($f) !== 'conf.php' AND copy($f, $site.'conf/'.basename($f));
	}
	foreach(array('index.php', 'index.inc.php', 'model.inc.php') as $f) copy($root.'/'.$f, $site.$f);
	foreach(array('upload/tmp', 'upload/attach', 'upload/avatar', 'upload/forum', 'log', 'tmp') as $dir) {
		is_dir($site.$dir) || mkdir($site.$dir, 0777, TRUE);
	}

	$siteconf = include $root.'/conf/conf.default.php';
	$siteconf['db']['pdo_sqlite']['master']['host'] = $dbfile;
	$siteconf['tmp_path'] = $site.'tmp'.DIRECTORY_SEPARATOR;
	$siteconf['log_path'] = $site.'log'.DIRECTORY_SEPARATOR;
	$siteconf['upload_path'] = $site.'upload'.DIRECTORY_SEPARATOR;
	$siteconf['upload_url'] = 'upload/';
	$siteconf['runlevel'] = 5;
	$siteconf['installed'] = 1;
	$siteconf['auth_key'] = 'stress-test-auth-key-0123456789abcdef';
	$siteconf['session_delay_update'] = 60;
	$siteconf['update_views_on'] = 0;
	$siteconf['url_rewrite_on'] = 0;
	file_put_contents($site.'conf/conf.php', "<?php\r\nreturn ".var_export($siteconf, TRUE).";\r\n");

	// 为 HTTP 登录准备会员账号密码
	$pdo = stress_pdo($dbfile);
	$hash = password_hash('StressPass!2026', PASSWORD_DEFAULT);
	$pdo->prepare('UPDATE bbs_user SET email=?, username=?, gid=101, password=? WHERE uid=2')->execute(array('member@example.com', 'member', $hash));
	$pdo->prepare('UPDATE bbs_user SET password=? WHERE uid=1')->execute(array($hash));
	$pdo = NULL;

	$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	$addr = stream_socket_get_name($probe, FALSE);
	fclose($probe);
	$port = (int)substr($addr, strrpos($addr, ':') + 1);
	$base = 'http://127.0.0.1:'.$port;
	$logfile = $workdir.'http_server.log';
	file_put_contents($logfile, '');
	$cmd = array_merge(stress_ext_args(), array('-S', '127.0.0.1:'.$port, '-t', $site));
	$proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('file', $logfile, 'a'), 2 => array('file', $logfile, 'a')), $pipes);
	$ready = FALSE;
	set_error_handler(function() { return TRUE; });
	for($i = 0; $i < 60; $i++) {
		$s = stream_socket_client('tcp://127.0.0.1:'.$port, $e, $m, 0.2);
		if($s) { fclose($s); $ready = TRUE; break; }
		usleep(100000);
	}
	restore_error_handler();

	echo "\n[4] HTTP 端到端（内置服务器 + OPcache + curl，生产模式 DEBUG=0 + 会话 + 模板）\n";
	ck('内置服务器启动', $ready);
	if(!$ready) {
		echo "--- server.log ---\n".substr((string)file_get_contents($logfile), -2000)."\n";
		if(is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
		stress_rmdir($site);
		return;
	}

	$jar = $workdir.'http_cookies.txt';
	is_file($jar) AND unlink($jar);
	// 预热一次，建立会话与缓存
	list($c, $b) = stress_curl('GET', $base.'/', NULL, $jar);

	$normalTid = (int)$meta['normal_tid'];
	$hotTid = (int)$meta['hot_tid'];
	$writeTid = (int)($meta['write_tid'] ?? $normalTid);
	$hotPages = max(1, (int)ceil(($meta['hot_replies'] + 1) / 100));
	$hotDeepPage = min(3, $hotPages);
	$hotAnchorList = $hotPages >= 2 ? post__find(array('tid'=>$hotTid), array('pid'=>1), $hotDeepPage - 1, 100) : array();
	$hotAnchorPid = $hotAnchorList ? intval(array_key_last($hotAnchorList)) : 0;
	$topUid = (int)$meta['top_uid'];
	$normalSubject = (string)$meta['normal_subject'];
	$hotSubject = (string)$meta['hot_subject'];

	$httpIters = max(20, (int)round($iters / 2));
	$httpWriteIters = max(10, (int)round($iters / 4));
	$httpNewIters = max(5, (int)round($iters / 10));

	$rows = array();
	$okHome = function($res) { return $res[0] === 200 && str_contains($res[1], 'threadlist') && str_contains($res[1], 'Xiuno BBS'); };
	$rows[] = stress_http_case('GET / 首页（老访客带 Cookie）', $httpIters, function() use ($base, $jar) {
		return stress_curl('GET', $base.'/', NULL, $jar);
	}, $okHome);
	$rows[] = stress_http_case('GET / 首页（新访客无 Cookie）', $httpNewIters, function() use ($base) {
		return stress_curl('GET', $base.'/');
	}, $okHome);
	$rows[] = stress_http_case('GET /?forum-1.htm 版块页', $httpIters, function() use ($base, $jar) {
		return stress_curl('GET', $base.'/?forum-1.htm', NULL, $jar);
	}, function($res) { return $res[0] === 200 && str_contains($res[1], 'threadlist'); });
	$rows[] = stress_http_case('GET /?thread-'.$normalTid.'.htm 普通帖', $httpIters, function() use ($base, $jar, $normalTid) {
		return stress_curl('GET', $base.'/?thread-'.$normalTid.'.htm', NULL, $jar);
	}, function($res) use ($normalSubject) { return $res[0] === 200 && str_contains($res[1], $normalSubject); });
	$rows[] = stress_http_case('GET /?thread-'.$hotTid.'.htm 热帖第1页', $httpIters, function() use ($base, $jar, $hotTid) {
		return stress_curl('GET', $base.'/?thread-'.$hotTid.'.htm', NULL, $jar);
	}, function($res) use ($hotSubject) { return $res[0] === 200 && str_contains($res[1], $hotSubject); });
	if($hotPages >= 2 && $hotAnchorPid > 0) {
		$hotDeepUrl = $base.'/?thread-'.$hotTid.'.htm&cursor='.$hotAnchorPid.'&dir=next&page='.$hotDeepPage;
		$rows[] = stress_http_case('GET /?thread-'.$hotTid.'.htm 热帖游标翻页(第'.$hotDeepPage.'页)', $httpIters, function() use ($hotDeepUrl, $jar) {
			return stress_curl('GET', $hotDeepUrl, NULL, $jar);
		}, function($res) use ($hotSubject) { return $res[0] === 200 && str_contains($res[1], $hotSubject); });
	}
	$rows[] = stress_http_case('GET /?user-thread-'.$topUid.'.htm 用户主题', $httpIters, function() use ($base, $jar, $topUid) {
		return stress_curl('GET', $base.'/?user-thread-'.$topUid.'.htm', NULL, $jar);
	}, function($res) { return $res[0] === 200 && str_contains($res[1], 'threadlist'); });

	// 登录后回帖
	$loginJar = $workdir.'http_login.txt';
	is_file($loginJar) AND unlink($loginJar);
	list($code, $html) = stress_curl('GET', $base.'/?user-login.htm', NULL, $loginJar);
	$token = test_csrf_token($html);
	list($code, $body) = stress_curl('POST', $base.'/?user-login.htm', array(
		'email' => 'member@example.com', 'password' => 'StressPass!2026', '_token' => $token,
	), $loginJar, TRUE);
	$j = json_decode($body, TRUE);
	ck('HTTP 会员登录成功', is_array($j) && ($j['code'] ?? '') === '0');
	list($code, $html) = stress_curl('GET', $base.'/?thread-'.$writeTid.'.htm', NULL, $loginJar);
	$csrf = test_csrf_token($html);
	ck('HTTP 登录后获取 CSRF token', strlen($csrf) === 64);
	$rows[] = stress_http_case('POST 回帖（登录会员，含会话/CSRF）', $httpWriteIters, function($i) use ($base, $loginJar, $writeTid, $csrf) {
		return stress_curl('POST', $base.'/?post-create-'.$writeTid.'.htm', array(
			'doctype' => 0,
			'message' => '<p>HTTP 压力测试回复 '.$i.'</p>',
			'_token' => $csrf,
		), $loginJar, TRUE);
	}, function($res) {
		$j = json_decode($res[1], TRUE);
		return $res[0] === 200 && is_array($j) && ($j['code'] ?? '') === '0';
	});

	stress_print_header();
	foreach($rows as $r) stress_print_row($r);

	// 服务器日志检查
	$logtext = (string)file_get_contents($logfile);
	if(preg_match_all('/PHP (Fatal|Parse|Warning|Deprecated|Notice)[^\r\n]*/', $logtext, $mm)) {
		foreach(array_slice($mm[0], 0, 5) as $line) echo "  服务器日志异常: $line\n";
		ck('HTTP 服务端无 PHP 告警', FALSE);
	} else {
		ck('HTTP 服务端无 PHP 告警', TRUE);
	}

	stress_curl_reset();
	if(is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
	if($keep) {
		echo "  站点副本保留在: $site\n";
	} else {
		stress_rmdir($site);
	}
}

test_finish();
