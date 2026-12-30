<?php

// 统一解析当前数据库实例，允许函数显式传入以覆盖全局连接
function db_instance($d = NULL) {
	return $d ?: ($_SERVER['db'] ?? NULL);
}

// 创建数据库驱动实例（不建立真实连接，连接在首次查询时建立）
function db_new($dbconf) {
	global $errno, $errstr;
	if(!$dbconf) return NULL;
	$type = $dbconf['type'] ?? '';
	if($type !== 'pdo_sqlite') return xn_error(-1, 'Unsupported db type: '.$type);
	$db = new db_pdo_sqlite($dbconf['pdo_sqlite'] ?? array());
	if($db->errstr !== '') {
		$errno = -1;
		$errstr = $db->errstr;
		return FALSE;
	}
	return $db;
}

// 持久连接可能跨请求复用：请求异常结束时若仍处于事务中，先回滚避免锁残留
function db_shutdown() {
	$db = $_SERVER['db'] ?? ($GLOBALS['db'] ?? NULL);
	if($db && $db->tx_depth > 0) $db->rollback();
}

function db_connect($d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$r = $d->connect();
	db_errno_errstr($r, $d);
	return $r;
}

// 如果为 INSERT 或者 REPLACE，则返回自增 ID；UPDATE/DELETE 返回受影响行数；失败返回 FALSE
function db_exec($sql, $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	DEBUG AND xn_log($sql, 'db_exec');
	$n = $d->exec($sql);
	db_errno_errstr($n, $d, $sql);
	return $n;
}

// 预处理语句执行（参数绑定），SQL 会被驱动在连接内缓存复用
function db_exec_params($sql, $params = array(), $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	DEBUG AND xn_log($sql.' '.xn_json_encode($params), 'db_exec_params');
	$n = $d->exec($sql, $params);
	db_errno_errstr($n, $d, $sql);
	return $n;
}

function db_count($table, $cond = array(), $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$r = $d->count($table, $cond);
	db_errno_errstr($r, $d);
	return $r;
}

function db_maxid($table, $field, $cond = array(), $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$r = $d->maxid($table, $field, $cond);
	db_errno_errstr($r, $d);
	return $r;
}

// 事务：多语句写入合并为一次提交，支持嵌套（SQLite 使用 SAVEPOINT）
function db_begin($d = NULL) {
	$d = db_instance($d);
	return $d ? $d->begin() : FALSE;
}

function db_commit($d = NULL) {
	$d = db_instance($d);
	return $d ? $d->commit() : FALSE;
}

function db_rollback($d = NULL) {
	$d = db_instance($d);
	return $d ? $d->rollback() : FALSE;
}

function db_insert($table, $arr, $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$params = array();
	$sqladd = db_array_to_insert_params($arr, $params);
	if(!$sqladd) return FALSE;
	return db_exec_params("INSERT INTO ".db_ident($d->tablepre.$table)." $sqladd", $params, $d);
}

function db_replace($table, $arr, $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$params = array();
	$sqladd = db_array_to_insert_params($arr, $params);
	if(!$sqladd) return FALSE;
	return db_exec_params("REPLACE INTO ".db_ident($d->tablepre.$table)." $sqladd", $params, $d);
}

// 按主键 k 冲突更新（表须以 k 为主键或唯一索引）：INSERT ... ON CONFLICT(k) DO UPDATE
function db_upsert($table, $arr, $d = NULL) {
	$d = db_instance($d);
	if(!$d || !$arr) return FALSE;
	$params = array();
	$sqladd = db_array_to_insert_params($arr, $params);
	$update = array();
	foreach(array_keys($arr) as $k) {
		if($k === 'k') continue;
		$update[] = db_ident($k).'=excluded.'.db_ident($k);
	}
	if(!$update) return FALSE;
	return db_exec_params("INSERT INTO ".db_ident($d->tablepre.$table)." $sqladd ON CONFLICT(".db_ident('k').") DO UPDATE SET ".implode(',', $update), $params, $d);
}

function db_update($table, $cond, $update, $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$params = array();
	$sqladd = db_array_to_update_params($update, $params);
	if(!$sqladd) return FALSE;
	$condadd = db_cond_to_params($cond, $params);
	return db_exec_params("UPDATE ".db_ident($d->tablepre.$table)." SET $sqladd$condadd", $params, $d);
}

// UPDATE ... RETURNING 取回更新后的行（SQLite 3.35+）；旧版本退化为 UPDATE + SELECT
function db_update_fetch($table, $cond, $update, $cols = array(), $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$params = array();
	$sqladd = db_array_to_update_params($update, $params);
	if(!$sqladd) return FALSE;
	$condadd = db_cond_to_params($cond, $params);
	if(!$d->supports_returning()) {
		$r = db_exec_params("UPDATE ".db_ident($d->tablepre.$table)." SET $sqladd$condadd", $params, $d);
		return $r === FALSE ? FALSE : db_find_one($table, $cond, array(), $cols, $d);
	}
	$sqlcols = $cols ? implode(',', array_map('db_ident', $cols)) : '*';
	$sql = "UPDATE ".db_ident($d->tablepre.$table)." SET $sqladd$condadd RETURNING $sqlcols";
	DEBUG AND xn_log($sql.' '.xn_json_encode($params), 'db_update_fetch');
	$r = $d->exec_fetch($sql, $params);
	db_errno_errstr($r, $d, $sql);
	return $r;
}

function db_delete($table, $cond, $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	$params = array();
	$condadd = db_cond_to_params($cond, $params);
	return db_exec_params("DELETE FROM ".db_ident($d->tablepre.$table)." $condadd", $params, $d);
}

function db_truncate($table, $d = NULL) {
	$d = db_instance($d);
	return $d ? $d->truncate($table) : FALSE;
}

function db_find($table, $cond = array(), $orderby = array(), $page = 1, $pagesize = 10, $key = '', $col = array(), $d = NULL, $index = '', $offset = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	return $d->find($table, $cond, $orderby, $page, $pagesize, $key, $col, $index, $offset);
}

function db_find_one($table, $cond = array(), $orderby = array(), $col = array(), $d = NULL) {
	$d = db_instance($d);
	if(!$d) return FALSE;
	return $d->find_one($table, $cond, $orderby, $col);
}

// 保存 $db 错误到全局
function db_errno_errstr($r, $d = NULL, $sql = '') {
	global $errno, $errstr;
	if($r !== FALSE) return;
	$errno = $d ? $d->errno : -1;
	$errstr = $d ? $d->errstr : 'database unavailable';
	xn_log('SQL:'.$sql."\r\nerrno: ".$errno.", errstr: ".$errstr, 'db_error');
}

// 标识符转义：字段名/表名仅允许来自代码内部与配置
function db_ident($name) {
	return '`'.str_replace('`', '``', (string)$name).'`';
}

// 参数化条件构造
// array('id'=>123)
// array('id'=>array(1,2,3,4,5))
// array('id'=>array('>' => 100, '<' => 200))
// array('username'=>array('LIKE' => 'jack'))
function db_cond_to_params($cond, &$params) {
	if(empty($cond)) return '';
	$ops = array('>'=>'>', '<'=>'<', '>='=>'>=', '<='=>'<=', '!='=>'!=', '<>'=>'<>', '='=>'=');
	$parts = array();
	foreach($cond as $k=>$v) {
		$col = db_ident($k);
		if(!is_array($v)) {
			$params[] = $v;
			$parts[] = "$col=?";
		} elseif(empty($v)) {
			// 空数组作为 IN 条件时，不应匹配任何行
			$parts[] = '1=0';
		} elseif(array_is_list($v)) {
			if(count($v) === 1) {
				$params[] = $v[0];
				$parts[] = "$col=?";
			} else {
				foreach($v as $v1) $params[] = $v1;
				$parts[] = $col.' IN ('.implode(',', array_fill(0, count($v), '?')).')';
			}
		} else {
			foreach($v as $k1=>$v1) {
				if($k1 === 'LIKE') {
					$params[] = '%'.$v1.'%';
					$parts[] = "$col LIKE ?";
				} elseif(isset($ops[$k1])) {
					$params[] = $v1;
					$parts[] = $col.$ops[$k1].'?';
				} else {
					$parts[] = '1=0';
				}
			}
		}
	}
	return $parts ? ' WHERE '.implode(' AND ', $parts) : '';
}

function db_array_to_update_params($arr, &$params) {
	$parts = array();
	foreach($arr as $k=>$v) {
		$op = substr($k, -1);
		if($op === '+' || $op === '-') {
			$col = substr($k, 0, -1);
			$params[] = $v;
			$parts[] = db_ident($col).'='.db_ident($col).$op.'?';
		} else {
			$params[] = $v;
			$parts[] = db_ident($k).'=?';
		}
	}
	return implode(',', $parts);
}

// 将更新数组（支持 col+/col- 自增语法）应用到内存行，用于同步请求级缓存，避免更新后再查库
function db_update_apply(&$row, $update) {
	foreach((array)$update as $k=>$v) {
		$op = substr($k, -1);
		if($op === '+' || $op === '-') {
			$col = substr($k, 0, -1);
			$row[$col] = intval($row[$col] ?? 0) + ($op === '+' ? intval($v) : -intval($v));
		} else {
			$row[$k] = $v;
		}
	}
}

function db_array_to_insert_params($arr, &$params) {
	if(!$arr) return '';
	$keys = array();
	foreach($arr as $k=>$v) {
		$keys[] = db_ident($k);
		$params[] = $v;
	}
	return '('.implode(',', $keys).') VALUES ('.implode(',', array_fill(0, count($keys), '?')).')';
}

// 排序子句构造（仅字段名，方向数字化；$prefix 用于联表查询限定表别名）
function db_orderby_to_sqladd($orderby, $prefix = '') {
	$parts = array();
	$prefix = $prefix === '' ? '' : $prefix.'.';
	foreach((array)$orderby as $k=>$v) {
		$parts[] = $prefix.db_ident($k).($v == 1 ? ' ASC' : ' DESC');
	}
	return $parts ? ' ORDER BY '.implode(',', $parts) : '';
}
