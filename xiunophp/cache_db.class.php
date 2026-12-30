<?php

/*
	基于数据表 bbs_cache 的持久化 key value 缓存，跟随当前数据库（SQLite）。
	由 cache_new($conf['cache'], $db) 注入同一个 $db 对象，复用连接。
*/
class cache_db {
	
	public $conf = array();
	public $db = NULL;
	public $table = 'cache';
	public $cachepre = '';
	public $errno = 0;
	public $errstr = '';
	public $json_ok = NULL;
	
	public function __construct($dbconf = array()) {
		// 直接复用全局 $db，避免创建新连接
		if(isset($dbconf['db']) && is_object($dbconf['db'])) {
			$this->db = $dbconf['db'];
		} else {
			$this->conf = $dbconf;
			$this->db = db_new($dbconf);
		}
		$this->cachepre = $dbconf['cachepre'] ?? 'pre_';
	}
	public function connect() {
		return db_connect($this->db);
	}
	public function set($k, $v, $life = 0) {
		$time = time();
		$expiry = $life ? $time + $life : 0;
		$r = db_upsert($this->table, array('k'=>$k, 'v'=>xn_json_encode($v), 'expiry'=>$expiry), $this->db);
		if($r === FALSE) return $this->fail();
		return TRUE;
	}
	public function get($k) {
		$time = time();
		$arr = db_find_one($this->table, array('k'=>$k), array(), array(), $this->db);
		if($arr === FALSE) return $this->fail();
		if(!$arr) return NULL;
		if($arr['expiry'] && $time >= $arr['expiry']) {
			db_delete($this->table, array('k'=>$k), $this->db);
			return NULL;
		}
		return xn_json_decode($arr['v']);
	}

	// 原子合并 JSON 值：计数键按增量累加，其余标量键写入绝对值；返回 NULL 表示当前库不支持 JSON1
	// 用于 runtime 这类多进程共同维护的计数缓存，避免整段 JSON 覆盖写丢增量
	public function merge_json($k, array $deltas, array $sets, array $default) {
		if($this->json_ok === NULL) {
			$r = $this->db->sql_find_one("SELECT json_extract('{\"a\":1}', '$.a') AS a");
			$this->json_ok = is_array($r);
		}
		if(!$this->json_ok) return NULL;
		$counter = array('users', 'posts', 'threads', 'todayusers', 'todayposts', 'todaythreads');
		$parts = array(); $params = array();
		foreach($deltas as $f=>$d) {
			if(!in_array($f, $counter, TRUE) || !is_int($d) || $d === 0) continue;
			$path = "'$.".$f."'";
			$parts[] = $path.', COALESCE(json_extract('.db_ident('v').', '.$path.'), 0) + ?';
			$params[] = $d;
		}
		foreach($sets as $f=>$v) {
			if(!is_scalar($v) || !preg_match('#^\w+$#', $f)) continue;
			$path = "'$.".$f."'";
			$parts[] = $path.', ?';
			$params[] = $v;
		}
		if(!$parts) return NULL;
		$table = db_ident($this->db->tablepre.$this->table);
		$sql = 'UPDATE '.$table.' SET '.db_ident('v').' = json_set('.db_ident('v').', '.implode(', ', $parts).') WHERE '.db_ident('k').'=?';
		$params[] = $k;
		$n = $this->db->exec($sql, $params);
		if($n === FALSE) return $this->fail();
		if($n > 0) return TRUE;
		// 行不存在：以默认值插入后重试合并（并发插入时 OR IGNORE 后仍走合并）
		$n = $this->db->exec('INSERT OR IGNORE INTO '.$table.' ('.db_ident('k').', '.db_ident('v').', '.db_ident('expiry').') VALUES (?, ?, 0)', array($k, xn_json_encode($default)));
		if($n === FALSE) return $this->fail();
		$n = $this->db->exec($sql, $params);
		if($n === FALSE) return $this->fail();
		return TRUE;
	}
	// 批量读取（请求级预取）：单条 IN 查询取回多个键，已过期项顺手删除
	public function get_multi(array $keys) {
		$keys = array_values(array_unique(array_map('strval', $keys)));
		if(!$keys) return array();
		$time = time();
		$ph = implode(',', array_fill(0, count($keys), '?'));
		$rows = $this->db->sql_find('SELECT `k`,`v`,`expiry` FROM '.db_ident($this->db->tablepre.$this->table)." WHERE `k` IN ($ph)", 'k', $keys);
		if($rows === FALSE) return $this->fail();
		$r = $expired = array();
		foreach($keys as $k) $r[$k] = NULL;
		foreach($rows as $k=>$row) {
			if($row['expiry'] && $time >= $row['expiry']) {
				$expired[] = $k;
				continue;
			}
			$r[$k] = xn_json_decode($row['v']);
		}
		$expired AND db_delete($this->table, array('k'=>$expired), $this->db);
		return $r;
	}
	public function delete($k) {
		$r = db_delete($this->table, array('k'=>$k), $this->db);
		if($r === FALSE) return $this->fail();
		return empty($r) ? FALSE : TRUE;
	}
	public function truncate() {
		$r = db_truncate($this->table, $this->db);
		if($r === FALSE) return $this->fail();
		return TRUE;
	}
	// 同步底层数据库错误并统一返回失败
	public function fail() {
		if($this->db) {
			$this->errno = $this->db->errno;
			$this->errstr = $this->db->errstr;
		}
		return FALSE;
	}
}

?>
