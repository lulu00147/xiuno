<?php

// 中断流程很危险！可能会导致数据问题，线上模式不允许中断流程！
function error_handle($errno, $errstr, $errfile, $errline) {
	
	$ajax = (bool)_SERVER('ajax', FALSE);
	IN_CMD AND $errstr = str_replace('<br>', "\n", $errstr);
	
	$subject = "Error[$errno]: $errstr, File: $errfile, Line: $errline";
	$message = array();
	xn_log($subject, 'php_error'); // 所有PHP错误报告都记录日志

	$arr = debug_backtrace();
	array_shift($arr);
	foreach($arr as $v) {
		$args = '';
		if(!empty($v['args']) && is_array($v['args'])) foreach ($v['args'] as $v2) $args .= ($args ? ' , ' : '').(is_array($v2) ? 'array('.count($v2).')' : (is_object($v2) ? 'object' : $v2));
		!isset($v['file']) AND $v['file'] = '';
		!isset($v['line']) AND $v['line'] = '';
		$message[] = "File: $v[file], Line: $v[line], $v[function]($args) ";
	}
	$txt = $subject."\r\n".implode("\r\n", $message);
	$msg_html = '';
	foreach($message as $v) {
		$msg_html .= htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."<br>\r\n";
	}
	$html = "<fieldset class=\"fieldset small notice\">
			<b>".htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</b>
			<div>".$msg_html."</div>
		</fieldset>";
	echo ($ajax || IN_CMD) ? $txt : $html;
	DEBUG == 2 AND xn_log($txt, 'debug_error');
	return TRUE;
}

// 使用全局变量记录错误信息
function xn_error($no, $str, $return = FALSE) {
	global $errno, $errstr;
	$errno = $no;
	$errstr = $str;
	return $return;
}

/*
	param(1);
	param(1, '');
	param(1, 0);
	param(1, array());
	param(1, array(''));
	param(1, array(0));
*/
// 返回原始参数值（不转义、不加斜杠），写入数据库前保持原样，输出时统一转义
function param($key, $defval = '') {
	if(!isset($_REQUEST[$key]) || ($key === 0 && empty($_REQUEST[$key]))) {
		return is_array($defval) ? array() : $defval;
	}
	return param_force($_REQUEST[$key], $defval);
}

// 安全获取单词类参数
function param_word($key, $len = 32) {
	$s = param($key);
	$s = xn_safe_word($s, $len);
	return $s;
}

function param_base64($key, $len = 0) {
	$s = base64_decode_file_data(param($key, ''));
	if($s === FALSE) return '';
	$len AND $s = substr($s, 0, $len);
	return $s;
}

// 规范化入口脚本形式的 REQUEST_URI，仅处理第一个 ?，保留查询串内容
function request_uri_normalize($uri) {
	$uri = (string)$uri;
	$pos = strpos($uri, '?');
	if($pos === FALSE) return $uri;
	$path = substr($uri, 0, $pos);
	if(!str_ends_with($path, '/index.php')) return $uri;
	return substr($path, 0, -10).'/'.substr($uri, $pos + 1);
}

// 当前请求是否走 HTTPS（含可信代理声明的协议）
function request_is_https(): bool {
	$https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
	if($https) return TRUE;
	$proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
	if($proto !== 'https') return FALSE;
	$conf = _SERVER('conf');
	$trusted = (array)array_value((array)$conf, 'trusted_proxy', array());
	return ip_in_list((string)($_SERVER['REMOTE_ADDR'] ?? ''), $trusted);
}

// 统一的 Cookie 写入：HttpOnly + SameSite=Lax + 按需 Secure
function cookie_set(string $name, string $value, int $expire = 0): bool {
	global $conf;
	$path = trim((string)array_value((array)$conf, 'cookie_path', ''));
	$path === '' AND $path = '/';
	$domain = trim((string)array_value((array)$conf, 'cookie_domain', ''));
	$options = array(
		'expires' => $expire,
		'path' => $path,
		'secure' => request_is_https(),
		'httponly' => TRUE,
		'samesite' => 'Lax',
	);
	$domain !== '' AND $options['domain'] = $domain;
	return setcookie($name, $value, $options);
}

function cookie_clear(string $name): bool {
	return cookie_set($name, '', time() - 86400);
}

// CSRF Token：按会话生成，表单隐藏域或 X-CSRF-Token 请求头提交
function csrf_token(): string {
	if(empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['csrf_token'];
}

function csrf_field(): string {
	return '<input type="hidden" name="_token" value="'.htmlspecialchars(csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'" />';
}

function csrf_check(): bool {
	$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
	if($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS') return TRUE;
	$expected = (string)($_SESSION['csrf_token'] ?? '');
	$token = (string)($_POST['_token'] ?? '');
	if($token === '') $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
	return $expected !== '' && $token !== '' && hash_equals($expected, $token);
}

// 判断以逗号分隔的字符串中是否包含某个值
function xn_in_list($s, $str) {
	if(!$s || !$str) return FALSE;
	return strpos(','.$str.',', ','.$s.',') !== FALSE;
}

// 安全过滤字符串，仅仅保留 [a-zA-Z0-9_]
function xn_safe_word($s, $len) {
	$s = preg_replace('#\W+#', '', $s);
	$s = substr($s, 0, $len);
	return $s;
}

// 仅支持一维数组的类型强制转换（按默认值类型转换，不修改字符串原文）
function param_force($val, $defval) {
	if(is_array($defval)) {
		$item = empty($defval) ? '' : reset($defval);
		if(!is_array($val)) return array();
		foreach($val as &$v) {
			if(is_array($v)) {
				$v = $item;
			} else {
				$v = is_string($item) ? (string)$v : intval($v);
			}
		}
		unset($v);
		return $val;
	}
	if(is_array($val)) return $defval;
	return is_string($defval) ? (string)$val : intval($val);
}

/*
	lang('mobile_length_error');
	lang('mobile_length_error', array('mobile'=>$mobile));
*/
function lang($key, $arr = array()) {
	$lang = _SERVER('lang', array());
	is_array($lang) OR $lang = array();
	if(!isset($lang[$key])) return 'lang['.$key.']';
	$s = $lang[$key];
	if(!empty($arr)) {
		foreach($arr as $k=>$v) {
			$s = str_replace('{'.$k.'}', $v, $s);
		}
	}
	return $s;
}

function jump($message, $url = '', $delay = 3) {
	$ajax = (bool)_SERVER('ajax', FALSE);
	$message = (string)$message;
	if($ajax || !$url) return $message;
	$url == 'back' AND $url = 'javascript:history.back()';
	$href = htmlspecialchars((string)$url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	$text = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	$jsurl = xn_json_encode((string)$url);
	$script = '<script>setTimeout(function() {window.location='.$jsurl.'}, '.($delay * 1000).');</script>';
	return '<a href="'.$href.'">'.$text.'</a>'.$script;
}

function xn_strlen($s) {
	return mb_strlen($s, 'UTF-8');
}

function xn_substr($s, $start, $len) {
	return mb_substr($s, $start, $len, 'UTF-8');
}

// 纯文本转 HTML
function xn_txt_to_html($s) {
	$s = (string)$s;
	// 无待转义字符且为合法 UTF-8 时跳过 htmlspecialchars；空格/制表/换行按需替换
	if(str_contains($s, '&') || str_contains($s, '<') || str_contains($s, '>') || str_contains($s, '"') || str_contains($s, "'") || !mb_check_encoding($s, 'UTF-8')) {
		$s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
	str_contains($s, ' ') AND $s = str_replace(' ', '&nbsp;', $s);
	str_contains($s, "\t") AND $s = str_replace("\t", ' &nbsp; &nbsp; &nbsp; &nbsp;', $s);
	str_contains($s, "\r") AND $s = str_replace("\r\n", "\n", $s);
	str_contains($s, "\n") AND $s = str_replace("\n", '<br>', $s);
	return $s;
}

function xn_urlencode($s) {
    $s = rawurlencode((string)$s);
    $s = str_replace('_', '_5f', $s);
    $s = str_replace('-', '_2d', $s);
    $s = str_replace('.', '_2e', $s);
    $s = str_replace('~', '_7e', $s);
    $s = str_replace('%', '_', $s);
    return $s;
}

function xn_urldecode($s) {
    $s = str_replace('_', '%', $s);
    $s = urldecode($s);
    return $s; 
}

function xn_json_encode($data, $pretty = FALSE) {
	$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG;
	$pretty AND $flags |= JSON_PRETTY_PRINT;
	return json_encode($data, $flags);
}

function xn_json_decode($json) {
	if(!is_string($json)) return NULL;
	$json = trim($json, "\xEF\xBB\xBF");
	$json = trim($json, "\xFE\xFF");
	return json_decode($json, TRUE);
}

// 键名超长时哈希，避免超出缓存/KV 存储的键长度限制
function xn_key_normalize($k) {
	$k = (string)$k;
	return strlen($k) > 32 ? hash('sha256', $k) : $k;
}


function pagination_tpl($url, $text, $active = '') {
	global $g_pagination_tpl;
	empty($g_pagination_tpl) AND $g_pagination_tpl = '<li class="page-item{active}"><a href="{url}" class="page-link">{text}</a></li>';
	$url = htmlspecialchars((string)$url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	return str_replace(array('{url}', '{text}', '{active}'), array($url, $text, $active), $g_pagination_tpl);
}

// 分页导航（Bootstrap 样式）；$prev_url/$next_url 可携带游标，用于覆盖相邻页链接
function pagination($url, $totalnum, $page, $pagesize = 20, $prev_url = '', $next_url = '') {
	$pagesize = max(1, (int)$pagesize);
	$totalnum = max(0, (int)$totalnum);
	$totalpage = ceil($totalnum / $pagesize);
	if($totalpage < 2) return '';
	$page = max(1, min($totalpage, $page));
	$shownum = 5;	// 显示多少个页 * 2

	$start = max(1, $page - $shownum);
	$end = min($totalpage, $page + $shownum);

	// 不足 $shownum，补全左右两侧
	$right = $page + $shownum - $totalpage;
	$right > 0 && $start = max(1, $start - $right);
	$left = $page - $shownum;
	$left < 0 && $end = min($totalpage, $end - $left);

	$s = '';
	$prev = $prev_url !== '' ? $prev_url : str_replace('{page}', $page-1, $url);
	$page != 1 && $s .= pagination_tpl($prev, '◀', '');
	if($start > 1) $s .= pagination_tpl(str_replace('{page}', 1, $url),'1 '.($start > 2 ? '...' : ''));
	for($i=$start; $i<=$end; $i++) {
		$s .= pagination_tpl(str_replace('{page}', $i, $url), $i, $i == $page ? ' active' : '');
	}
	if($end != $totalpage) $s .= pagination_tpl(str_replace('{page}', $totalpage, $url), ($totalpage - $end > 1 ? '...' : '').$totalpage);
	$next = $next_url !== '' ? $next_url : str_replace('{page}', $page+1, $url);
	$page != $totalpage && $s .= pagination_tpl($next, '▶');
	return $s;
}

// 深页区间定位：按总行数计算读取区间；超过半数的深页从末尾反向取同一区间（reverse 标记升序查询后需反转）
// 反向偏移按 行数-页号*页大小 直接计算，末页不足一页时长度收敛为实际剩余行数
function xn_page_bounds($total, $page, $pagesize) {
	$total = max(0, (int)$total);
	$pagesize = max(1, (int)$pagesize);
	$page = max(1, (int)$page);
	$totalpage = max(1, (int)ceil($total / $pagesize));
	if($total > 0 && $page > $totalpage) return NULL;
	$reverse = $page > 100 && $page > $totalpage / 2;
	if(!$reverse) return array('offset'=>($page - 1) * $pagesize, 'limit'=>$pagesize, 'reverse'=>FALSE);
	$offset = $total - $page * $pagesize;
	$limit = $pagesize;
	if($offset < 0) {
		$limit = max(1, $total - ($page - 1) * $pagesize);
		$offset = 0;
	}
	return array('offset'=>$offset, 'limit'=>$limit, 'reverse'=>TRUE);
}

// 纯游标分页导航：只输出上一页/下一页箭头，不生成页码链接，避免任意深页 OFFSET 扫描
function pagination_cursor($prev_url = '', $next_url = '') {
	$s = '';
	$prev_url !== '' && $s .= pagination_tpl($prev_url, '◀');
	$next_url !== '' && $s .= pagination_tpl($next_url, '▶');
	return $s;
}

function humandate($timestamp, $lan = array()) {
	$seconds = (int)(isset($_SERVER['time']) ? $_SERVER['time'] : time()) - (int)$timestamp;
	$lan = !empty($_SERVER['lang']) ? $_SERVER['lang'] : $lan;
	if(!$lan) $lan = array(
		'month_ago'=>'月前',
		'day_ago'=>'天前',
		'hour_ago'=>'小时前',
		'minute_ago'=>'分钟前',
		'second_ago'=>'秒前',
	);
	if($seconds > 31536000) {
		return date('Y-n-j', $timestamp);
	} elseif($seconds > 2592000) {
		return floor($seconds / 2592000).$lan['month_ago'];
	} elseif($seconds > 86400) {
		return floor($seconds / 86400).$lan['day_ago'];
	} elseif($seconds > 3600) {
		return floor($seconds / 3600).$lan['hour_ago'];
	} elseif($seconds > 60) {
		return floor($seconds / 60).$lan['minute_ago'];
	} else {
		// 未来时间戳（服务器与数据源时钟偏差、导入数据）不输出负数
		$seconds < 0 AND $seconds = 0;
		return $seconds.$lan['second_ago'];
	}
}

function humannumber($num) {
	// 四舍五入到万：ceil 会让 100001 显示为 11万，在整万边界多进一位
	$num > 100000 && $num = round($num / 10000).'万';
	return $num;
}

function humansize($num) {
	// 阈值用 >=：恰好 1K/1M/1G 时单位应进位，旧写法会显示 1024.00K
	if($num >= 1073741824) {
		return number_format($num / 1073741824, 2, '.', '').'G';
	} elseif($num >= 1048576) {
		return number_format($num / 1048576, 2, '.', '').'M';
	} elseif($num >= 1024) {
		return number_format($num / 1024, 2, '.', '').'K';
	} else {
		return $num.'B';
	}
}

// 校验 IPv4（用户表以 longip 存储，仅支持 IPv4）
function ip_valid($ip): bool {
	return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== FALSE;
}

// IP 是否属于可信代理列表，支持 CIDR
function ip_in_list($ip, array $list): bool {
	if(!ip_valid($ip)) return FALSE;
	$ipnum = ip2long($ip);
	foreach($list as $item) {
		$item = trim((string)$item);
		if($item === $ip) return TRUE;
		if(!str_contains($item, '/')) continue;
		[$subnet, $bits] = explode('/', $item, 2);
		$bits = (int)$bits;
		if($bits < 1 || $bits > 32 || !ip_valid($subnet)) continue;
		$mask = $bits === 32 ? 0xFFFFFFFF : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
		if((ip2long($subnet) & $mask) === ($ipnum & $mask)) return TRUE;
	}
	return FALSE;
}

// 仅在直连地址可信时采信 X-Forwarded-For，避免伪造客户端 IP
function ip() {
	global $conf;
	$remote = (string)_SERVER('REMOTE_ADDR');
	if(!ip_valid($remote)) $remote = '127.0.0.1';

	$trusted = (array)array_value($conf, 'trusted_proxy', array());
	if(empty($conf['cdn_on']) || empty($trusted) || !ip_in_list($remote, $trusted)) return $remote;

	$chain = explode(',', (string)_SERVER('HTTP_X_FORWARDED_FOR'));
	// XFF: client, proxy1, proxy2 ... 自右向左跳过可信代理，首个不可信地址即客户端
	for($i = count($chain) - 1; $i >= 0; $i--) {
		$ip = trim($chain[$i]);
		if(ip_valid($ip) && !ip_in_list($ip, $trusted)) return $ip;
	}
	return $remote;
}

// 日志记录
function xn_log($s, $file = 'error') {
	if(DEBUG == 0 && strpos($file, 'error') === FALSE) return;
	$time = _SERVER('time', time());
	$ip = _SERVER('ip', '');
	$conf = _SERVER('conf', array());
	$log_path = is_array($conf) && isset($conf['log_path']) ? (string)$conf['log_path'] : './';
	$uid = intval(G('uid')); // xiunophp 未定义 $uid
	$day = date('Ym', $time); // 按照月存放，否则 Ymd 目录太多。
	$mtime = date('Y-m-d H:i:s'); // 默认值为 time()
	$url = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
	$logpath = $log_path.$day;
	if(!is_dir($logpath)) {
		xn_mkdir($logpath, 0777, TRUE);
	}

	$s = str_replace(array("\r\n", "\n", "\t"), ' ', $s);
	$s = "<?php exit;?>\t$mtime\t$ip\t$url\t$uid\t$s\r\n";
	
	error_log($s, 3, $logpath."/$file.php");
}

// 随机字符
function xn_rand($n = 16) {
	$str = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
	$len = strlen($str);
	$return = '';
	for($i=0; $i<$n; $i++) {
		$r = random_int(0, $len - 1);
		$return .= $str[$r];
	}
	return $return;
}

// 检测文件是否可写，兼容 windows
function xn_is_writable($file) {
	if(PHP_OS_FAMILY !== 'Windows') return is_writable($file);
	if(is_file($file)) {
		$fp = fopen($file, 'a+');
		if(!$fp) return FALSE;
		fclose($fp);
		return TRUE;
	}
	if(is_dir($file)) {
		$tmpfile = $file.bin2hex(random_bytes(6)).'.tmp';
		if(!touch($tmpfile) || !is_file($tmpfile)) return FALSE;
		xn_unlink($tmpfile);
		return TRUE;
	}
	return FALSE;
}

function xn_debug_info() {
	$db = $_SERVER['db'] ?? NULL;
	$starttime = (float)($_SERVER['starttime'] ?? microtime(1));
	$s = '';
	if(DEBUG > 1) {
		$s .= '<fieldset class="fieldset small debug break-all">';
		$s .= '<p>Processed Time:'.(microtime(1) - $starttime).'</p>';
		if(IN_CMD) {
			if($db) foreach($db->sqls as $sql) {
				$s .= "$sql\r\n";
			}
		} else {
			$s .= "\r\n<ul>\r\n";
			if($db) foreach($db->sqls as $sql) {
				$s .= '<li>'.htmlspecialchars($sql, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</li>\r\n";
			}
			$s .= "</ul>\r\n";
			$s .= '_REQUEST:<br>';
			$s .= xn_txt_to_html(print_r($_REQUEST, 1));
			if(!empty($_SESSION)) {
			$s .= '_SESSION:<br>';
			$s .= xn_txt_to_html(print_r($_SESSION, 1));
		}
	}
		$s .= '</fieldset>';
	}
	return $s;
}

// 解码客户端提交的 base64 数据
function base64_decode_file_data($data) {
	$data = (string)$data;
	if(str_starts_with($data, 'data:')) {
		$pos = strpos($data, ',');
		if($pos === FALSE) return FALSE;
		$data = substr($data, $pos + 1);	// 去掉 data:image/png;base64,
	}
	return base64_decode(preg_replace('#\s+#', '', $data), TRUE);
}

function http_location($url) {
	header('Location:'.$url);
	exit;
}

// 获取 referer（仅保留站内地址，支持相对路径与本站绝对地址）
function http_referer() {
	$len = strlen(http_url_path());
	$referer = param('referer', '');
	empty($referer) AND $referer = (string)_SERVER('HTTP_REFERER', '');
	empty($referer) AND $referer = './';
	$referer = str_replace("'", '', (string)$referer); // 单引号会截断模板中的 JS 字符串，导致 XSS
	// 只有以本站地址开头时才截取，否则按完整地址过滤，防止短地址或外部地址绕过
	$referer2 = strpos($referer, http_url_path()) === 0 ? substr($referer, $len) : $referer;
	// 安全过滤：禁止协议相对地址与外部地址，只允许站内相对路径/本站绝对地址；登录相关页不作为回跳目标
	$valid = substr($referer2, 0, 2) !== '//'
		&& preg_match('#^[\w\-/]*(?:\.(?:htm|php))?(?:\?[\w\-=.%\#&/+]*)?$#', $referer2);
	if($valid) {
		foreach(array('user-login', 'user-logout', 'user-create') as $r) {
			if(strpos($referer, url($r)) !== FALSE || strpos($referer, $r.'.htm') !== FALSE) {
				$valid = FALSE;
				break;
			}
		}
	}
	return $valid ? $referer : './';
}

// 无 Notice 方式的获取超级全局变量中的 key
function _SERVER($k, $def = NULL) { return isset($_SERVER[$k]) ? $_SERVER[$k] : $def; }
function G($k, $def = NULL) { return isset($GLOBALS[$k]) ? $GLOBALS[$k] : $def; }
function _SESSION($k, $def = NULL) {
	global $g_session; 
	return isset($_SESSION[$k]) ? $_SESSION[$k] : (isset($g_session[$k]) ? $g_session[$k] : $def); 
}

?>
