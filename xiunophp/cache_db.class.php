<?php

/*
	基于数据表 bbs_cache 的持久化 key value 缓存，跟随当前数据库（SQLite）。
	由 cache_new($conf['cache'], $db) 注入同一个 $db 对象，复用连接。
*/
class cache_db {
	
	public $conf = array();
	public $db = NULL;
	public $link = NULL;
	public $table = 'cache';
	public $cachepre = '';
	public $errno = 0;
	public $errstr = '';
	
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
		$table = $this->db->tablepre.$this->table;
		// UPSERT 直接原地更新，避免 REPLACE 的 DELETE + INSERT 开销
		$sql = "INSERT INTO `$table` (`k`,`v`,`expiry`) VALUES (?,?,?) ON CONFLICT(`k`) DO UPDATE SET `v`=excluded.`v`, `expiry`=excluded.`expiry`";
		$r = db_exec_params($sql, array($k, xn_json_encode($v), $expiry), $this->db);
		if($r === FALSE) {
			$this->errno = $this->db->errno;
			$this->errstr = $this->db->errstr;
			return FALSE;
		}
		return TRUE;
	}
	public function get($k) {
		$time = time();
		$arr = db_find_one($this->table, array('k'=>$k), array(), array(), $this->db);
		if($arr === FALSE) {
			$this->errno = $this->db->errno;
			$this->errstr = $this->db->errstr;
			return FALSE;
		}
		if(!$arr) return NULL;
		if($arr['expiry'] && $time > $arr['expiry']) {
			db_delete($this->table, array('k'=>$k), $this->db);
			return NULL;
		}
		return xn_json_decode($arr['v'], 1);
	}
	public function delete($k) {
		$r = db_delete($this->table, array('k'=>$k), $this->db);
		if($r === FALSE) {
			$this->errno = $this->db->errno;
			$this->errstr = $this->db->errstr;
			return FALSE;
		}
		return empty($r) ? FALSE : TRUE;
	}
	public function truncate() {
		$r = db_truncate($this->table, $this->db);
		if($r === FALSE) {
			$this->errno = $this->db->errno;
			$this->errstr = $this->db->errstr;
			return FALSE;
		}
		return TRUE;
	}
	public function error($errno, $errstr) {
		$this->errno = $errno;
		$this->errstr = $errstr;
	}
	public function __destruct() {
	}
}

?>
