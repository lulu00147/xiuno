<?php

// SQLite 单文件存储：WAL 日志、synchronous=NORMAL，适合多进程短事务并发读写。
// 注意：WAL 依赖共享内存，数据库文件必须放在本机磁盘，不能放在 NFS 等网络文件系统。
class db_pdo_sqlite {

	public $conf = array();
	public $wlink = NULL;  // 写连接（SQLite 读写共用）
	public $link = NULL;   // 最后一次使用的连接
	public $errno = 0;
	public $errstr = '';
	public $tablepre = '';
	public $sqls = array();
	public $stmts = array();    // 预处理语句缓存：SQL => PDOStatement
	public $tx_depth = 0;       // 事务嵌套深度（0 表示不在事务中）
	public $has_returning = NULL; // UPDATE ... RETURNING 能力缓存（NULL 未检测）
	
	public function __construct($conf) {
		$this->conf = $conf;
		$this->tablepre = $conf['master']['tablepre'] ?? '';
	}
	
	public function connect() {
		return (bool)$this->connect_master();
	}
	
	public function connect_master() {
		if($this->wlink) return $this->wlink;
		$host = $this->conf['master']['host'] ?? '';
		$this->wlink = $this->real_connect($host);
		return $this->wlink;
	}
	
	private function db_file($host) {
		if($host === '') $host = ':memory:';
		if($host === ':memory:') return $host;
		$abs = $host[0] === '/' || $host[0] === '\\' || (strlen($host) > 2 && $host[1] === ':');
		if($abs) return $host;
		$base = defined('APP_PATH') ? APP_PATH : getcwd().'/';
		return $base.$host;
	}
	
	public function real_connect($host) {
		$file = $this->db_file($host);
		if($file !== ':memory:' && !is_dir(dirname($file))) {
			$this->error(-1, '数据库目录不存在: '.dirname($file));
			return FALSE;
		}
		// Web SAPI（FPM/Apache/cli-server）默认启用持久连接：复用底层 SQLite 连接，省去每请求首次建连约 2ms；
		// CLI 脚本默认关闭，避免常驻句柄导致测试临时库在 Windows 上无法删除。可用 master.persistent 显式覆盖。
		$persistent = $this->conf['master']['persistent'] ?? (PHP_SAPI !== 'cli');
		try {
			$link = new PDO('sqlite:'.$file, '', '', array(
				PDO::ATTR_TIMEOUT => 5,
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_PERSISTENT => (bool)$persistent,
			));
			$link->exec('PRAGMA busy_timeout = 5000');
			$jm = strtolower((string)$link->query('PRAGMA journal_mode')->fetchColumn());
			$jm !== 'wal' AND $link->exec('PRAGMA journal_mode = WAL');
			$link->exec('PRAGMA synchronous = NORMAL');
			$link->exec('PRAGMA temp_store = MEMORY');
			$link->exec('PRAGMA cache_size = -16000');
			$link->exec('PRAGMA mmap_size = 268435456');
			$link->exec('PRAGMA journal_size_limit = 67108864');
		} catch (PDOException $e) {
			$this->error($e->errorInfo[1] ?? (int)$e->getCode(), '连接数据库失败:'.$e->getMessage());
			return FALSE;
		}
		return $link;
	}
	
	public function sql_find_one($sql, $params = NULL) {
		if($params !== NULL) {
			$st = $this->run_prepared($sql, $params);
			if(!$st) return FALSE;
		} else {
			$st = $this->query($sql);
			if(!$st) return FALSE;
		}
		$r = $st->fetch();
		// 必须关闭游标：缓存语句若保留打开的读游标，会阻塞 WAL 被动检查点，使 WAL 无限增长、提交变慢
		$st->closeCursor();
		return $r === FALSE ? NULL : $r;
	}
	
	public function sql_find($sql, $key = NULL, $params = NULL) {
		if($params !== NULL) {
			$st = $this->run_prepared($sql, $params);
			if(!$st) return FALSE;
		} else {
			$st = $this->query($sql);
			if(!$st) return FALSE;
		}
		$arrlist = $st->fetchAll();
		// fetchAll 耗尽结果集即释放读锁，无需额外 closeCursor
		$key AND $arrlist = arrlist_change_key($arrlist, $key);
		return $arrlist;
	}
	
	public function find($table, $cond = array(), $orderby = array(), $page = 1, $pagesize = 10, $key = '', $col = array(), $index = '', $offset = NULL) {
		$page = max(1, intval($page));
		$pagesize = max(1, intval($pagesize));
		$params = array();
		$cond = db_cond_to_params($cond, $params);
		$orderby_arr = $orderby;
		$orderby = db_orderby_to_sqladd($orderby);
		// 显式偏移量用于深页反向查询等无法用整页号表达的区间
		$offset = $offset === NULL ? ($page - 1) * $pagesize : max(0, intval($offset));
		$cols = $col ? implode(',', array_map('db_ident', $col)) : '*';
		$from = db_ident($this->tablepre.$table);
		// 显式索引提示：避免 IN 条件 + ORDER BY 走临时 B 树全量排序
		$index !== '' AND $from .= ' INDEXED BY '.db_ident($index);
		// 深偏移优化：子查询走覆盖索引只取主键（跳过行不回表），再按主键取整行
		static $pkmap = array('thread'=>'tid', 'post'=>'pid', 'user'=>'uid', 'forum'=>'fid', 'group'=>'gid', 'forum_access'=>'gid', 'attach'=>'aid');
		$pk = $pkmap[$table] ?? '';
		if($offset >= 1000 && !$col && $key !== '' && $key === $pk && $orderby !== '') {
			$keycol = db_ident($key);
			$table_sql = db_ident($this->tablepre.$table);
			$subfrom = $table_sql.($index !== '' ? ' INDEXED BY '.db_ident($index) : '');
			$outer_order = db_orderby_to_sqladd($orderby_arr, 't');
			$sql = 'SELECT t.* FROM '.$table_sql.' t JOIN (SELECT '.$keycol.' FROM '.$subfrom." $cond$orderby LIMIT $offset,$pagesize) x ON t.$keycol = x.$keycol".$outer_order;
			return $this->sql_find($sql, $key, $params);
		}
		return $this->sql_find('SELECT '.$cols.' FROM '.$from." $cond$orderby LIMIT $offset,$pagesize", $key, $params);
	}
	
	public function find_one($table, $cond = array(), $orderby = array(), $col = array()) {
		$params = array();
		$cond = db_cond_to_params($cond, $params);
		$orderby = db_orderby_to_sqladd($orderby);
		$cols = $col ? implode(',', array_map('db_ident', $col)) : '*';
		return $this->sql_find_one('SELECT '.$cols.' FROM '.db_ident($this->tablepre.$table)." $cond$orderby LIMIT 1", $params);
	}
	
	public function query($sql) {
		$attempt = 0;
		while(TRUE) {
			if(!$this->wlink && !$this->connect_master()) return FALSE;
			$link = $this->link = $this->wlink;
			try {
				$query = $link->query($sql);
			} catch (PDOException $e) {
				if($this->retry_transient($e, $attempt)) continue;
				return FALSE;
			}
			$this->errno = 0;
			$this->errstr = '';
			if(count($this->sqls) < 1000) $this->sqls[] = $sql;
			return $query;
		}
	}
	
	// $params 为 NULL 时执行原始 SQL；传入数组时使用预处理语句
	public function exec($sql, $params = NULL) {
		if($params !== NULL) {
			$st = $this->run_prepared($sql, $params);
			if(!$st) return FALSE;
			$n = $st->rowCount();
		} else {
			$attempt = 0;
			while(TRUE) {
				if(!$this->wlink && !$this->connect_master()) return FALSE;
				$link = $this->link = $this->wlink;
				try {
					$n = $link->exec($sql);
				} catch (PDOException $e) {
					if($this->retry_transient($e, $attempt)) continue;
					return FALSE;
				}
				$this->errno = 0;
				$this->errstr = '';
				if(count($this->sqls) < 1000) $this->sqls[] = $sql;
				break;
			}
		}
		preg_match('/^\s*([a-zA-Z]+)/', $sql, $m);
		$keyword = strtoupper($m[1] ?? '');
		if($keyword === 'CREATE' || $keyword === 'DROP' || $keyword === 'ALTER') {
			$this->stmts = array(); // 表结构变更后旧语句缓存失效
		}
		if($keyword === 'INSERT' || $keyword === 'REPLACE') {
			return $this->last_insert_id();
		}
		return $n;
	}
	
	// 执行带 RETURNING 的预处理语句并取回首行；未命中返回 NULL，出错返回 FALSE
	public function exec_fetch($sql, array $params) {
		$st = $this->run_prepared($sql, $params);
		if(!$st) return FALSE;
		$row = $st->fetch(PDO::FETCH_ASSOC);
		$st->closeCursor();
		return $row === FALSE ? NULL : $row;
	}
	
	// SQLite 3.35+ 支持 UPDATE ... RETURNING；读 PDO 暴露的库版本，不额外发 SQL，实例内缓存
	public function supports_returning() {
		if($this->has_returning !== NULL) return $this->has_returning;
		if(!$this->wlink && !$this->connect_master()) return FALSE;
		try {
			$v = (string)$this->wlink->getAttribute(PDO::ATTR_SERVER_VERSION);
		} catch (PDOException $e) {
			return FALSE;
		}
		return $this->has_returning = version_compare($v, '3.35', '>=');
	}
	
	// 表名统一由驱动加前缀，调用方只传逻辑表名（与 find/find_one 一致）
	public function count($table, $cond = array()) {
		$params = array();
		$cond = db_cond_to_params($cond, $params);
		$arr = $this->sql_find_one('SELECT COUNT(*) AS num FROM '.db_ident($this->tablepre.$table)." $cond", $params);
		return !empty($arr) ? intval($arr['num']) : $arr;
	}

	public function maxid($table, $field, $cond = array()) {
		$params = array();
		$sqladd = db_cond_to_params($cond, $params);
		$arr = $this->sql_find_one('SELECT MAX('.db_ident($field).') AS maxid FROM '.db_ident($this->tablepre.$table)." $sqladd", $params);
		return !empty($arr) ? intval($arr['maxid']) : $arr;
	}

	public function truncate($table) {
		$table = $this->tablepre.$table;
		$r = $this->exec('DELETE FROM '.db_ident($table));
		if($r !== FALSE && $this->wlink) {
			try {
				// 清空后重置自增序列；无 AUTOINCREMENT 的表 sqlite_sequence 可能不存在，忽略
				$this->wlink->exec('DELETE FROM sqlite_sequence WHERE name = '.$this->wlink->quote($table));
			} catch (PDOException $e) {
			}
		}
		return $r;
	}
	
	public function last_insert_id() {
		return $this->wlink ? (int)$this->wlink->lastInsertId() : 0;
	}
	
	// 把值转成 SQL 字符串字面量，由 PDO 驱动按方言转义
	public function quote($v) {
		if(!$this->wlink && !$this->connect_master()) return "''";
		$r = $this->wlink->quote((string)$v);
		return $r === FALSE ? "''" : $r;
	}
	
	public function begin() {
		if(!$this->wlink && !$this->connect_master()) return FALSE;
		$this->link = $this->wlink;
		try {
			if($this->tx_depth === 0) {
				// IMMEDIATE 在事务开始时就拿写锁，避免读后升级写锁时出现 SQLITE_BUSY
				$this->wlink->exec('BEGIN IMMEDIATE');
			} else {
				$this->wlink->exec('SAVEPOINT xn_sp'.$this->tx_depth);
			}
			$this->tx_depth++;
			return TRUE;
		} catch (PDOException $e) {
			$this->fail($e);
			return FALSE;
		}
	}
	
	public function commit() {
		if(!$this->wlink || $this->tx_depth <= 0) return FALSE;
		$this->link = $this->wlink;
		$depth = $this->tx_depth - 1;
		try {
			$this->wlink->exec($depth === 0 ? 'COMMIT' : 'RELEASE SAVEPOINT xn_sp'.$depth);
			$this->tx_depth = $depth;
			return TRUE;
		} catch (PDOException $e) {
			$this->fail($e);
			return FALSE;
		}
	}
	
	public function rollback() {
		if(!$this->wlink || $this->tx_depth <= 0) return FALSE;
		$this->link = $this->wlink;
		$depth = $this->tx_depth - 1;
		try {
			if($depth === 0) {
				$this->wlink->exec('ROLLBACK');
			} else {
				$this->wlink->exec('ROLLBACK TO SAVEPOINT xn_sp'.$depth);
				$this->wlink->exec('RELEASE SAVEPOINT xn_sp'.$depth);
			}
			$this->tx_depth = $depth;
			return TRUE;
		} catch (PDOException $e) {
			$this->fail($e);
			return FALSE;
		}
	}
	
	public function version() {
		$r = $this->sql_find_one('SELECT sqlite_version() AS v');
		return $r['v'] ?? '';
	}
	
	// 执行预处理语句，复用连接内缓存的 PDOStatement；返回执行完成的语句或 NULL
	private function run_prepared($sql, array $params) {
		$attempt = 0;
		while(TRUE) {
			if(!$this->wlink && !$this->connect_master()) return NULL;
			$this->link = $this->wlink;
			try {
				$st = $this->stmt($sql);
				$this->bind($st, $params);
				$st->execute();
			} catch (PDOException $e) {
				if($this->retry_transient($e, $attempt)) continue;
				return NULL;
			}
			$this->errno = 0;
			$this->errstr = '';
			if(count($this->sqls) < 1000) $this->sqls[] = $sql;
			return $st;
		}
	}
	
	private function stmt($sql) {
		if(isset($this->stmts[$sql])) return $this->stmts[$sql];
		$st = $this->wlink->prepare($sql);
		if(count($this->stmts) >= 256) {
			unset($this->stmts[array_key_first($this->stmts)]);
		}
		return $this->stmts[$sql] = $st;
	}
	
	private function bind(PDOStatement $st, array $params) {
		$i = 1;
		foreach($params as $v) {
			if(is_int($v)) {
				$st->bindValue($i++, $v, PDO::PARAM_INT);
			} elseif(is_bool($v)) {
				$st->bindValue($i++, (int)$v, PDO::PARAM_INT);
			} elseif($v === NULL) {
				$st->bindValue($i++, NULL, PDO::PARAM_NULL);
			} else {
				$st->bindValue($i++, (string)$v, PDO::PARAM_STR);
			}
		}
	}
	
	private function fail(PDOException $e) {
		$this->errno = $e->errorInfo[1] ?? (int)$e->getCode();
		$this->errstr = $e->getMessage();
	}
	
	// SQLITE_BUSY(5) / SQLITE_LOCKED(6) / SQLITE_READONLY(8)：
	// 多进程短连接在 WAL 最后一个连接清理 -wal/-shm 时可能瞬时出现；非事务语句重连后重试即可恢复
	private function is_transient() {
		return $this->tx_depth === 0 && in_array((int)$this->errno, array(5, 6, 8), TRUE);
	}

	// 瞬时错误统一记录、关闭连接并退避，最多重试 2 次
	private function retry_transient(PDOException $e, &$attempt) {
		$this->fail($e);
		if($attempt >= 2 || !$this->is_transient()) return FALSE;
		$attempt++;
		$this->close();
		usleep(2000 * $attempt);
		return TRUE;
	}
	
	public function error($errno = 0, $errstr = '') {
		$error = $this->link ? $this->link->errorInfo() : array(0, 0, '');
		$this->errno = $errno ? $errno : ($error[1] ?? 0);
		$this->errstr = $errstr !== '' ? $errstr : ($error[2] ?? '');
	}
	
	public function close() {
		$this->wlink = NULL;
		$this->link = NULL;
		$this->stmts = array();
		$this->tx_depth = 0;
		$this->has_returning = NULL;
		return TRUE;
	}
	
	public function __destruct() {
		$this->close();
	}
}
