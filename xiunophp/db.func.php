<?php

// 此处的 $db 是局部变量，要注意，它返回后在定义为全局变量，可以有多个实例。
function db_new($dbconf) {
	global $errno, $errstr;
	// 数据库初始化，这里并不会产生连接！
	if($dbconf) {
		//print_r($dbconf);
		// 代码不仅仅是给人看的，更重要的是给编译器分析的，不要玩 $db = new $dbclass()，那样不利于优化和 opcache 。
		$type = $dbconf['type'] ?? '';
		switch ($type) {
			case 'pdo_sqlite': $db = new db_pdo_sqlite($dbconf['pdo_sqlite']);	break;
			default: return xn_error(-1, 'Unsupported db type: '.$type);
		}
		if(!$db || ($db && $db->errstr)) {
			$errno = -1;
			$errstr = $db->errstr;
			return FALSE;
		}
		return $db;
	}
	return NULL;
}

// 测试连接
function db_connect($d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	
	$r = $d->connect();
	
	db_errno_errstr($r, $d);
	
	return $r;
}

function db_close($d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	$r = $d->close();
	
	db_errno_errstr($r, $d);
	
	return $r;
}

function db_sql_find_one($sql, $d = NULL, $params = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	$arr = $d->sql_find_one($sql, $params);
	
	db_errno_errstr($arr, $d, $sql);
	
	return $arr;
}

function db_sql_find($sql, $key = NULL, $d = NULL, $params = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	$arr = $d->sql_find($sql, $key, $params);
	
	db_errno_errstr($arr, $d, $sql);
	
	return $arr;
}

// 如果为 INSERT 或者 REPLACE，则返回自增 ID；
// 如果为 UPDATE 或者 DELETE，则返回受影响的行数；
// 对于非自增的表，INSERT 后，返回的一直是 0
// 判断是否执行成功: db_exec() === FALSE
function db_exec($sql, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	DEBUG AND xn_log($sql, 'db_exec');
	
	$n = $d->exec($sql);
	
	db_errno_errstr($n, $d, $sql);
	
	return $n;
}

// 预处理语句执行（参数绑定），SQL 会被驱动在连接内缓存复用
function db_exec_params($sql, $params = array(), $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	DEBUG AND xn_log($sql.' '.xn_json_encode($params), 'db_exec_params');
	
	$n = $d->exec($sql, $params);
	
	db_errno_errstr($n, $d, $sql);
	
	return $n;
}

function db_count($table, $cond = array(), $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	$r = $d->count($d->tablepre.$table, $cond);
	
	db_errno_errstr($r, $d);
	
	return $r;
}

function db_maxid($table, $field, $cond = array(), $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	$r = $d->maxid($d->tablepre.$table, $field, $cond);
	
	db_errno_errstr($r, $d);
	
	return $r;
}

// 事务：多语句写入合并为一次提交，减少锁竞争；出错时调用 db_rollback()
// 支持嵌套调用（SQLite 使用 SAVEPOINT）
function db_begin($d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	return $d->begin();
}

function db_commit($d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	return $d->commit();
}

function db_rollback($d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	return $d->rollback();
}

// NO SQL 封装
function db_create($table, $arr, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	return db_insert($table, $arr, $d);
}

function db_insert($table, $arr, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	$params = array();
	$sqladd = db_array_to_insert_params($arr, $params);
	if(!$sqladd) return FALSE;
	return db_exec_params("INSERT INTO {$d->tablepre}$table $sqladd", $params, $d);
}

function db_replace($table, $arr, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	$params = array();
	$sqladd = db_array_to_insert_params($arr, $params);
	if(!$sqladd) return FALSE;
	return db_exec_params("REPLACE INTO {$d->tablepre}$table $sqladd", $params, $d);
}

function db_update($table, $cond, $update, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	$params = array();
	$sqladd = db_array_to_update_params($update, $params);
	if(!$sqladd) return FALSE;
	$condadd = db_cond_to_params($cond, $params);
	return db_exec_params("UPDATE {$d->tablepre}$table SET $sqladd$condadd", $params, $d);
}

function db_delete($table, $cond, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	$params = array();
	$condadd = db_cond_to_params($cond, $params);
	return db_exec_params("DELETE FROM {$d->tablepre}$table $condadd", $params, $d);
}

function db_truncate($table, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	return $d->truncate($d->tablepre.$table);
}

function db_read($table, $cond, $d = NULL) {
	$db = $_SERVER['db'];
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	$params = array();
	$sqladd = db_cond_to_params($cond, $params);
	$sql = "SELECT * FROM {$d->tablepre}$table $sqladd LIMIT 1";
	return db_sql_find_one($sql, $d, $params);
}

function db_find($table, $cond = array(), $orderby = array(), $page = 1, $pagesize = 10, $key = '', $col = array(), $d = NULL) {
	$db = $_SERVER['db'];
	
	// 高效写法，定参有利于编译器优化
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	return $d->find($table, $cond, $orderby, $page, $pagesize, $key, $col);
}

function db_find_one($table, $cond = array(), $orderby = array(), $col = array(), $d = NULL) {
	$db = $_SERVER['db'];
	
	// 高效写法，定参有利于编译器优化
	$d = $d ? $d : $db;
	if(!$d) return FALSE;
	
	return $d->find_one($table, $cond, $orderby, $col);
}

// 保存 $db 错误到全局
function db_errno_errstr($r, $d = NULL, $sql = '') {
	global $errno, $errstr;
	if($r === FALSE) { //  && $d->errno != 0
		$errno = $d->errno;
		$errstr = $d->errstr;
		$s = 'SQL:'.$sql."\r\nerrno: ".$errno.", errstr: ".$errstr;
		xn_log($s, 'db_error');
	}
}

// 安全的错误信息
function db_errstr_safe($errno, $errstr) {
	return $errstr;
}

// 使用 PDO::quote() 按驱动转义字符串；无连接时退化为标准 SQL 单引号加倍
function db_quote($v, $d = NULL) {
	if($d === NULL) {
		$d = $_SERVER['db'] ?? ($GLOBALS['db'] ?? NULL);
	}
	if(is_object($d) && method_exists($d, 'quote')) {
		$r = $d->quote($v);
		if($r !== FALSE) return $r;
	}
	return "'".str_replace("'", "''", (string)$v)."'";
}

function db_sql_value($v, $d = NULL) {
	if(is_int($v) || is_float($v)) return $v;
	if(is_bool($v)) return $v ? 1 : 0;
	return db_quote($v, $d);
}

// -------------------> 参数化条件构造（预处理语句使用）

/*
// 格式：
array('id'=>123, 'groupid'=>123)
array('id'=>array(1,2,3,4,5))
array('id'=>array('>' => 100, '<' => 200))
array('username'=>array('LIKE' => 'jack'))
*/
function db_cond_to_params($cond, &$params) {
	$s = '';
	if(!empty($cond)) {
		$s = ' WHERE ';
		foreach($cond as $k=>$v) {
			if(!is_array($v)) {
				$params[] = $v;
				$s .= "`$k`=? AND ";
			} elseif(empty($v)) {
				// 空数组作为 IN 条件时，不应匹配任何行
				$s .= '1=0 AND ';
			} elseif(isset($v[0])) {
				$s .= '(';
				foreach ($v as $v1) {
					$params[] = $v1;
					$s .= "`$k`=? OR ";
				}
				$s = substr($s, 0, -4);
				$s .= ') AND ';
			} else {
				foreach($v as $k1=>$v1) {
					if($k1 === 'LIKE') {
						$k1 = ' LIKE ';
						$v1 = "%$v1%";
					}
					$params[] = $v1;
					$s .= "`$k`$k1? AND ";
				}
			}
		}
		$s = substr($s, 0, -4);
	}
	return $s;
}

function db_array_to_update_params($arr, &$params) {
	$s = '';
	foreach($arr as $k=>$v) {
		$op = substr($k, -1);
		if($op === '+' || $op === '-') {
			$k = substr($k, 0, -1);
			$params[] = $v;
			$s .= "`$k`=$k$op?,";
		} else {
			$params[] = $v;
			$s .= "`$k`=?,";
		}
	}
	return substr($s, 0, -1);
}

function db_array_to_insert_params($arr, &$params) {
	$keys = array();
	foreach($arr as $k=>$v) {
		$keys[] = '`'.str_replace('`', '``', $k).'`';
		$params[] = $v;
	}
	if(!$keys) return '';
	return '('.implode(',', $keys).') VALUES ('.implode(',', array_fill(0, count($keys), '?')).')';
}


// -------------------> 兼容辅助函数（字符串拼接版本，供插件/测试使用）

function db_cond_to_sqladd($cond, $d = NULL) {
	$s = '';
	if(!empty($cond)) {
		$s = ' WHERE ';
		foreach($cond as $k=>$v) {
			if(!is_array($v)) {
				$v = db_sql_value($v, $d);
				$s .= "`$k`=$v AND ";
			} elseif(empty($v)) {
				$s .= '1=0 AND ';
			} elseif(isset($v[0])) {
				$s .= '(';
				foreach ($v as $v1) {
					$v1 = db_sql_value($v1, $d);
					$s .= "`$k`=$v1 OR ";
				}
				$s = substr($s, 0, -4);
				$s .= ') AND ';
			} else {
				foreach($v as $k1=>$v1) {
					if($k1 == 'LIKE') {
						$k1 = ' LIKE ';
						$v1="%$v1%";
					}
					$v1 = db_sql_value($v1, $d);
					$s .= "`$k`$k1$v1 AND ";
				}
			}
		}
		$s = substr($s, 0, -4);
	}
	return $s;
}

function db_orderby_to_sqladd($orderby) {
	$s = '';
	if(!empty($orderby)) {
		$s .= ' ORDER BY ';
		$comma = '';
		foreach($orderby as $k=>$v) {
			$s .= $comma."`$k` ".($v == 1 ? ' ASC ' : ' DESC ');
			$comma = ',';
		}
	}
	return $s;
}

function db_array_to_update_sqladd($arr, $d = NULL) {
	$s = '';
	foreach($arr as $k=>$v) {
		$op = substr($k, -1);
		if($op == '+' || $op == '-') {
			$k = substr($k, 0, -1);
			$v = db_sql_value($v, $d);
			$s .= "`$k`=$k$op$v,";
		} else {
			$v = db_sql_value($v, $d);
			$s .= "`$k`=$v,";
		}
	}
	return substr($s, 0, -1);
}

function db_array_to_insert_sqladd($arr, $d = NULL) {
	$keys = array();
	$values = array();
	foreach($arr as $k=>$v) {
		$keys[] = '`'.str_replace('`', '``', $k).'`';
		$values[] = db_sql_value($v, $d);
	}
	$keystr = implode(',', $keys);
	$valstr = implode(',', $values);
	return "($keystr) VALUES ($valstr)";
}

?>
