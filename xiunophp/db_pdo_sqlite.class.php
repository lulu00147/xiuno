<?php

// SQLite 单文件存储：WAL 日志、synchronous=NORMAL，适合多进程短事务并发读写。
// 注意：WAL 依赖共享内存，数据库文件必须放在本机磁盘，不能放在 NFS 等网络文件系统。
class db_pdo_sqlite {

	public $conf = array(); // 配置
	public $wlink = NULL;  // 写连接
	public $rlink = NULL;  // 读连接（SQLite 与写共用同一连接）
	public $link = NULL;   // 最后一次使用的连接
	public $errno = 0;
	public $errstr = '';
	public $tablepre = '';
	public $sqls = array();
	public $stmts = array();    // 预处理语句缓存：SQL => PDOStatement
	public $tx_depth = 0;       // 事务嵌套深度（0 表示不在事务中）
	
	public function __construct($conf) {
		$this->conf = $conf;
		$this->tablepre = $conf['master']['tablepre'] ?? '';
	}
	
	// 根据配置文件连接
	public function connect() {
		return (bool)$this->connect_master();
	}
	
	// 连接写服务器
	public function connect_master() {
		if($this->wlink) return $this->wlink;
		$host = $this->conf['master']['host'] ?? '';
		$this->wlink = $this->real_connect($host);
		$this->rlink = $this->wlink;
		return $this->wlink;
	}
	
	// SQLite 无读写分离，读连接与写连接一致
	public function connect_slave() {
		return $this->connect_master();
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
		if($file !== ':memory:') {
			$dir = dirname($file);
			if(!is_dir($dir)) {
				$this->error(-1, '数据库目录不存在: '.$dir);
				return FALSE;
			}
		}
		try {
			$attr = array(
				PDO::ATTR_TIMEOUT => 5,
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			);
			$link = new PDO('sqlite:'.$file, '', '', $attr);
			// 每个连接都要设置 synchronous（连接级）；WAL 一旦开启会持久化到数据库文件，已是 WAL 时不再重复切换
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
			$r = $st->fetch();
			return $r === FALSE ? NULL : $r;
		}
		$query = $this->query($sql);
		if(!$query) return $query;
		$r = $query->fetch();
		return $r === FALSE ? NULL : $r;
	}
	
	public function sql_find($sql, $key = NULL, $params = NULL) {
		if($params !== NULL) {
			$st = $this->run_prepared($sql, $params);
			if(!$st) return FALSE;
			$arrlist = $st->fetchAll();
		} else {
			$query = $this->query($sql);
			if(!$query) return $query;
			$arrlist = $query->fetchAll();
		}
		$key AND $arrlist = arrlist_change_key($arrlist, $key);
		return $arrlist;
	}
	
	public function find($table, $cond = array(), $orderby = array(), $page = 1, $pagesize = 10, $key = '', $col = array()) {
		$page = max(1, $page);
		$params = array();
		$cond = db_cond_to_params($cond, $params);
		$orderby = db_orderby_to_sqladd($orderby);
		$offset = ($page - 1) * $pagesize;
		$cols = $col ? implode(',', $col) : '*';
		return $this->sql_find("SELECT $cols FROM {$this->tablepre}$table $cond$orderby LIMIT $offset,$pagesize", $key, $params);
	}
	
	public function find_one($table, $cond = array(), $orderby = array(), $col = array()) {
		$params = array();
		$cond = db_cond_to_params($cond, $params);
		$orderby = db_orderby_to_sqladd($orderby);
		$cols = $col ? implode(',', $col) : '*';
		return $this->sql_find_one("SELECT $cols FROM {$this->tablepre}$table $cond$orderby LIMIT 1", $params);
	}
	
	public function query($sql) {
		$attempt = 0;
		while(TRUE) {
			if(!$this->rlink && !$this->connect_slave()) return FALSE;
			$link = $this->link = $this->rlink;
			try {
				$query = $link->query($sql);
			} catch (PDOException $e) {
				$this->fail($e);
				if($attempt < 2 && $this->is_transient()) {
					$attempt++;
					$this->close();
					usleep(2000 * $attempt);
					continue;
				}
				return FALSE;
			}
			if($query === FALSE) {
				$this->error();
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
		$attempt = 0;
		while(TRUE) {
			if(!$this->wlink && !$this->connect_master()) return FALSE;
			$link = $this->link = $this->wlink;
			try {
				if($params !== NULL) {
					$st = $this->stmt($sql);
					$this->bind($st, $params);
					$st->execute();
					$n = $st->rowCount();
				} else {
					$n = $link->exec($sql);
				}
			} catch (PDOException $e) {
				$this->fail($e);
				if($attempt < 2 && $this->is_transient()) {
					$attempt++;
					$this->close();
					usleep(2000 * $attempt);
					continue;
				}
				return FALSE;
			}
			if($n === FALSE) {
				$this->error();
				return FALSE;
			}
			$this->errno = 0;
			$this->errstr = '';
			if(count($this->sqls) < 1000) $this->sqls[] = $sql;
			$head = strtoupper(substr(ltrim($sql), 0, 7));
			$ddl = substr($head, 0, 6);
			if($ddl === 'CREATE' || $ddl === 'DROP' || $ddl === 'ALTER') {
				$this->stmts = array(); // 表结构变更后旧语句缓存失效
			}
			if($head === 'INSERT ' || $head === 'REPLACE') {
				return $this->last_insert_id();
			}
			return $n;
		}
	}
	
	public function count($table, $cond = array()) {
		$params = array();
		$cond = db_cond_to_params($cond, $params);
		$sql = "SELECT COUNT(*) AS num FROM `$table` $cond";
		$arr = $this->sql_find_one($sql, $params);
		return !empty($arr) ? intval($arr['num']) : $arr;
	}
	
	public function maxid($table, $field, $cond = array()) {
		$params = array();
		$sqladd = db_cond_to_params($cond, $params);
		$sql = "SELECT MAX($field) AS maxid FROM `$table` $sqladd";
		$arr = $this->sql_find_one($sql, $params);
		return !empty($arr) ? intval($arr['maxid']) : $arr;
	}
	
	public function truncate($table) {
		$r = $this->exec("DELETE FROM `$table`");
		if($r !== FALSE && $this->wlink) {
			try {
				// 清空后重置自增序列
				$this->wlink->exec("DELETE FROM sqlite_sequence WHERE name = ".$this->wlink->quote($table));
			} catch (PDOException $e) {
				// 表没有 AUTOINCREMENT 时 sqlite_sequence 可能不存在，忽略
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
			if($depth === 0) {
				$this->wlink->exec('COMMIT');
			} else {
				$this->wlink->exec('RELEASE SAVEPOINT xn_sp'.$depth);
			}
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
			return FALSE;
		}
	}
	
	public function version() {
		$r = $this->sql_find_one("SELECT sqlite_version() AS v");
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
				$this->fail($e);
				if($attempt < 2 && $this->is_transient()) {
					$attempt++;
					$this->close();
					usleep(2000 * $attempt);
					continue;
				}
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
		if(!$params) return;
		$i = 1;
		foreach($params as $v) {
			if(is_int($v)) {
				$st->bindValue($i++, $v, PDO::PARAM_INT);
			} elseif(is_bool($v)) {
				$st->bindValue($i++, (int)$v, PDO::PARAM_INT);
			} elseif($v === NULL) {
				$st->bindValue($i++, NULL, PDO::PARAM_NULL);
			} else {
				$st->bindValue($i++, $v, PDO::PARAM_STR);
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
	
	// 设置错误。
	public function error($errno = 0, $errstr = '') {
		$error = $this->link ? $this->link->errorInfo() : array(0, 0, '');
		$this->errno = $errno ? $errno : (isset($error[1]) ? $error[1] : 0);
		$this->errstr = $errstr !== '' ? $errstr : (isset($error[2]) ? $error[2] : '');
	}
	
	public function close() {
		$this->wlink = NULL;
		$this->rlink = NULL;
		$this->link = NULL;
		$this->stmts = array();
		$this->tx_depth = 0;
		return TRUE;
	}
	
	public function __destruct() {
		$this->close();
	}
}

?>
