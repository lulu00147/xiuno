<?php

/*
 * 模糊测试：固定种子随机生成输入，验证各函数的契约与不变量。
 *
 * - 全部用例确定可复现：同一 --seed 产生同一输入序列。
 * - 任一不变量被破坏即记录缺陷：写入缺陷记录文件，并在标准输出打印 BUG 行。
 * - 默认 60 轮/目标，可用 --iters=N 做更长时间的搜索；--seed=N 切换输入序列。
 * - 退出码：无缺陷 0，否则 1。
 */

if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
include __DIR__.'/fuzz_lib.php';

$opts = array('seed'=>20261230, 'iters'=>60, 'log'=>APP_PATH.'log/fuzz_findings.log');
foreach(array_slice($argv, 1) as $arg) {
	if(!preg_match('/^--(seed|iters|log)=(.+)$/', $arg, $m)) continue;
	$opts[$m[1]] = ($m[1] === 'log') ? $m[2] : intval($m[2]);
}
$seed = $opts['seed'];
$iters = max(1, $opts['iters']);
fz_init($seed, $opts['log']);

$conf = array(
	'db'=>array(), 'cache'=>array(),
	'tmp_path'=>sys_get_temp_dir().DIRECTORY_SEPARATOR, 'log_path'=>sys_get_temp_dir().DIRECTORY_SEPARATOR,
	'timezone'=>'Asia/Shanghai', 'auth_key'=>'fuzz-auth-key-0123456789abcdefghij',
	'lang'=>'zh-cn', 'url_rewrite_on'=>0, 'sitename'=>'fuzz', 'trusted_proxy'=>array('10.0.0.0/8'), 'cdn_on'=>1,
);
$_SERVER['conf'] = $conf;
$_SERVER['time'] = time();
$_SERVER['ip'] = '1.2.3.4';
$_SERVER['useragent'] = 'fuzz';
$_SERVER['lang'] = array('month_ago'=>'月前', 'day_ago'=>'天前', 'hour_ago'=>'小时前', 'minute_ago'=>'分钟前', 'second_ago'=>'秒前');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
include $root.'/xiunophp/xiunophp.php';
include $root.'/model/misc.func.php';
include $root.'/model/form.func.php';
include $root.'/model/post.func.php';
include $root.'/model/check.func.php';
include $root.'/model/user.func.php';
error_reporting(E_ALL);
ini_set('display_errors', '1');

// ----------------------------------------------------------> HTML 过滤契约

// 独立于实现的契约复核：解析过滤结果，检查标签/属性白名单与危险协议
function fz_html_contract_ok(string $html, &$why = ''): bool {
	$why = '';
	if($html === '') return TRUE;
	$doc = new DOMDocument('1.0', 'UTF-8');
	libxml_use_internal_errors(TRUE);
	$ok = $doc->loadHTML('<html><body><div id="fz-root">'.$html.'</div></body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
	libxml_clear_errors();
	if(!$ok) { $why = '输出无法被 DOM 解析'; return FALSE; }
	$root = $doc->getElementById('fz-root');
	if(!$root) { $why = '输出吞掉了根节点'; return FALSE; }
	$white_tag = array('a','b','i','u','font','strong','em','span','table','tr','td','th','tbody','thead','tfoot','caption','ol','ul','li','dl','dt','dd','menu','multicol','h1','h2','h3','h4','h5','h6','hr','p','div','pre','br','img','code','blockquote','section','fieldset','legend');
	$white_attr = array('href','src','width','height','size','border','family','class','face','color','alt','label','title','target','type','value','cellspacing','cellpadding','frameborder','align','valign','name','style');
	$stack = array($root);
	while($stack) {
		$el = array_pop($stack);
		foreach($el->childNodes as $node) {
			if(!($node instanceof DOMElement)) continue;
			$tag = strtolower($node->tagName);
			if(!in_array($tag, $white_tag, TRUE)) { $why = '出现非白名单标签 '.$tag; return FALSE; }
			foreach($node->attributes as $attr) {
				$name = strtolower($attr->name);
				$value = (string)$attr->value;
				if(!in_array($name, $white_attr, TRUE)) { $why = '出现非白名单属性 '.$name; return FALSE; }
				if(preg_match('/^on/i', $name)) { $why = '出现事件属性 '.$name; return FALSE; }
				if(($name === 'href' || $name === 'src') && preg_match('#^\s*(javascript|vbscript|data)\s*:#i', $value)) {
					// 仅允许 img 的位图 data URI
					if(!($tag === 'img' && $name === 'src' && preg_match('#^data:image/(png|gif|jpe?g|webp);base64,#i', $value))) {
						$why = $tag.' 的可执行协议 '.$value; return FALSE;
					}
				}
				if($name === 'style' && preg_match('#expression|javascript|@import|behavior|-moz-binding#i', $value)) { $why = '样式含危险片段 '.$value; return FALSE; }
			}
			$stack[] = $node;
		}
	}
	return TRUE;
}

function fz_html_corpus(): array {
	return array(
		'<script>alert(1)</script>',
		'<SCRIPT SRC=//evil/x.js></SCRIPT>',
		'<img src=x onerror=alert(1)>',
		'<a href="javascript:alert(1)">x</a>',
		'<a href="jAvAsCrIpT:alert(1)">x</a>',
		'<a href="jav&#x09;ascript:alert(1)">x</a>',
		'<a href="&#106;avascript:alert(1)">x</a>',
		'<a href="java\nscript:alert(1)">x</a>',
		'<div style="background-image:url(javascript:alert(1))">x</div>',
		'<div style="width:expression(alert(1))">x</div>',
		'<svg onload=alert(1)>',
		'<iframe src=javascript:alert(1)></iframe>',
		'<object data="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=="></object>',
		'<p class="x" onclick="alert(1)">t</p>',
		'<a href="data:text/html,<script>alert(1)</script>">x</a>',
		'<img src="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=">',
		'<style>@import "x";</style>',
		'<math><mtext><script>alert(1)</script></mtext></math>',
		'<table background="javascript:alert(1)"><tr><td>x</td></tr></table>',
		'<div><p>ok</p></div>',
		'plain text 中文 & <符号>',
		'<b>bold</b><i>italic</i>',
		'<a href="https://example.com/a?b=c&d=e">link</a>',
		'<img src="//evil/x.png">',
		'<a href="/rel/path">rel</a>',
		'<font color="red" size="3">f</font>',
		'<pre>a\nb</pre>',
		'<div style="color:#fff;width:100px">s</div>',
		'<div style="background:url(http://x/y.png)">s</div>',
		'<a href="mailto:a@b.c">m</a>',
		'<!--<script>alert(1)</script>-->',
		'<div id="xn-root">x</div>',
		'</div><script>alert(1)</script>',
	);
}

// 变异：在语料上随机插入/删除/替换/重复片段，模拟绕过尝试
function fz_html_mutate(string $s): string {
	$pool = array('<', '>', '&', '"', "'", '/', '#', ';', ':', '=', ' ', "\n", "\0", 'javascript:', 'script', 'onerror=', '&#x6a;', '&#106;', '%6a', '\x01');
	$times = mt_rand(1, 6);
	for($i = 0; $i < $times; $i++) {
		$pos = mt_rand(0, strlen($s));
		$op = mt_rand(0, 2);
		if($op === 0) {
			$s = substr($s, 0, $pos).fz_pick($pool).substr($s, $pos);
		} elseif($op === 1 && strlen($s) > 0) {
			$s = substr($s, 0, $pos).substr($s, $pos + 1);
		} else {
			$s = substr($s, 0, $pos).fz_pick($pool).fz_pick($pool).substr($s, $pos);
		}
	}
	return $s;
}

fz_target('html_safe', $iters, function() {
	$s = fz_html_mutate(fz_pick(fz_html_corpus()));
	return $s;
}, function($s) { return xn_html_safe($s); }, function($s, $out) {
	$why = '';
	if(!fz_html_contract_ok((string)$out, $why)) return $why;
	// 过滤结果必须是稳定的：对已过滤输出再过滤应得到同样结果
	$again = xn_html_safe((string)$out);
	if($again !== (string)$out) return '二次过滤结果不稳定';
	return '';
});

// ----------------------------------------------------------> 转义与文本

fz_target('form_esc 转义完整', $iters, function() { return fz_str(60); },
function($s) { return form_esc($s); },
function($input, $out) {
	if(preg_match('/[<>"\']/', (string)$out)) return '输出残留未转义字符';
	return '';
});

fz_target('xn_txt_to_html 不注入标签', $iters, function() { return fz_str(80); },
function($s) { return xn_txt_to_html($s); },
function($input, $out) {
	$s = str_replace(array('<br>', '&nbsp;', '&amp;', '&lt;', '&gt;', '&quot;', '&#039;'), '', (string)$out);
	if(strpbrk($s, '<>"\'') !== FALSE) return '输出残留可执行字符';
	return '';
});

fz_target('xn_urlencode 往返', $iters, function() { return fz_str(60); },
function($s) { return xn_urlencode($s); },
function($input, $out) {
	if($input === '') return '';
	if(!preg_match('#^\w+$#', (string)$out)) return '编码结果含非词字符';
	$back = xn_urldecode((string)$out);
	if($back !== $input) return '往返不一致: '.fz_repr($back);
	return '';
});

// ----------------------------------------------------------> 文件与路径

fz_target('file_ext 安全后缀', $iters, function() { return fz_str(48, 'abcXYZ09/.\\-_.phpPHP中文'); },
function($s) { return file_ext($s, 7); },
function($input, $out) {
	$ext = (string)$out;
	if($ext === '' || !preg_match('#^\w+$#', $ext)) return '后缀含非法字符';
	if(strlen($ext) > 7) return '后缀超长';
	return '';
});

fz_target('file_name 无路径分隔', $iters, function() { return fz_str(48, 'abc/\\-_.中文'); },
function($s) { return file_name($s); },
function($input, $out) {
	if(strpbrk((string)$out, '/\\') !== FALSE) return '残留路径分隔符';
	if($out !== '' && substr($input, -strlen($out)) !== $out) return '不是路径末段';
	return '';
});

// ----------------------------------------------------------> 分页

fz_target('pagination 页码边界', $iters,
function() {
	return array(
		fz_pick(array(0, 1, 2, 19, 20, 21, 1000, 100000)),
		fz_pick(array(-2, 0, 1, 2, 3, 50, 100000)),
		fz_pick(array(-5, 0, 1, 5, 20, 100)),
	);
},
function($in) { return pagination('?thread-1.htm&page={page}', $in[0], $in[1], $in[2]); },
function($in, $out) {
	$total = max(0, (int)$in[0]);
	$pagesize = max(1, (int)$in[2]);
	$totalpage = (int)ceil($total / $pagesize);
	if($totalpage < 2) return (string)$out === '' ? '' : '不足两页仍输出分页';
	if(str_contains((string)$out, '{page}')) return '未替换页码占位';
	if(!preg_match_all('/page=(\d+)/', (string)$out, $m)) return '无任何页码链接';
	foreach($m[1] as $n) {
		$n = (int)$n;
		if($n < 1 || $n > $totalpage) return '页码越界 '.$n;
	}
	if(substr_count((string)$out, 'page-item active') !== 1) return '当前页高亮数量不为 1';
	return '';
});

fz_target('xn_page_bounds 区间合法', $iters,
function() {
	return array(
		fz_pick(array(0, 1, 19, 20, 21, 100, 1000, 100000)),
		fz_pick(array(-2, 0, 1, 2, 3, 99, 100, 500, 100000)),
		fz_pick(array(-5, 0, 1, 5, 20, 100)),
	);
},
function($in) { return xn_page_bounds($in[0], $in[1], $in[2]); },
function($in, $out) {
	$total = max(0, (int)$in[0]);
	$pagesize = max(1, (int)$in[2]);
	$page = max(1, (int)$in[1]);
	$totalpage = max(1, (int)ceil($total / $pagesize));
	if($out === NULL) {
		return ($total > 0 && $page > $totalpage) ? '' : '合法页返回 NULL';
	}
	if(!is_array($out) || !isset($out['offset'], $out['limit'], $out['reverse'])) return '返回结构不完整';
	$off = (int)$out['offset'];
	$lim = (int)$out['limit'];
	if($off < 0) return '负偏移';
	if($lim < 1) return '非法长度';
	if($lim > $pagesize) return '长度超过页大小';
	if(!is_bool($out['reverse'])) return 'reverse 不是布尔值';
	if($out['reverse']) {
		if($total > 0 && $off + $lim > $total) return '反向区间越过总行数';
	} elseif($off !== ($page - 1) * $pagesize) {
		return '顺序区间偏移不符';
	}
	return '';
});

// ----------------------------------------------------------> URL 解析

fz_target('xn_url_parse 路由还原', $iters,
function() {
	$route = fz_pick(array('thread', 'forum', 'user', 'home', 'post', 'attach'));
	$id = mt_rand(0, 999999);
	$url = '/'.$route.'-'.$id.'.htm';
	$raw = '/index.php?'.substr($url, 1);
	if(mt_rand(0, 1)) {
		$k = fz_pick(array('a', 'page', 'keyword', 'x1'));
		$v = fz_pick(array('1', '2', 'abc', '中文', 'a&b'));
		$url .= '&'.$k.'='.rawurlencode($v);
		$raw .= '&'.$k.'='.rawurlencode($v);
	}
	// 模拟浏览器原始请求，经 request_uri_normalize 后即应用实际传给 xn_url_parse 的形式
	$_SERVER['REQUEST_URI'] = request_uri_normalize($raw);
	return $url;
},
function($s) { return xn_url_parse($s); },
function($input, $out) {
	$m = array();
	if(!preg_match('#^/([a-z]+)-(\d+)\.htm#', $input, $m)) return '';
	if(!is_array($out)) return '未返回数组';
	if(($out[0] ?? NULL) !== $m[1]) return '路由段解析错误';
	if(intval($out[1] ?? -1) !== (int)$m[2]) return '路由参数解析错误';
	return '';
});

fz_target('xn_url_parse 畸形输入', $iters, function() { return fz_str(80, '?&=/-._%\n<>\0abc'); },
function($s) { $_SERVER['REQUEST_URI'] = '/'.$s; return xn_url_parse($s); },
function($input, $out) { return is_array($out) ? '' : '未返回数组'; });

// ----------------------------------------------------------> 序列化与加密

fz_target('xn_json_encode 往返', $iters,
function() {
	$leaf = function() {
		return fz_pick(array('', 'abc', 'a<b>&"\'', '中文', '😀', mt_rand(-100000, 100000), TRUE, FALSE, NULL));
	};
	$a = array();
	$n = mt_rand(0, 4);
	for($i = 0; $i < $n; $i++) {
		if(mt_rand(0, 1)) {
			$a[] = $leaf();
		} else {
			$a['k'.mt_rand(0, 9)] = mt_rand(0, 1) ? array($leaf(), $leaf()) : $leaf();
		}
	}
	return $a;
},
function($s) { return xn_json_encode($s); },
function($input, $out) {
	if($out === FALSE) return '编码失败';
	$back = xn_json_decode((string)$out);
	if($back !== $input) return '往返不一致';
	return '';
});

fz_target('xn_encrypt 往返', $iters, function() { return fz_str(80); },
function($s) { return xn_encrypt($s); },
function($input, $out) {
	$back = xn_decrypt((string)$out);
	if($back !== $input) return '往返不一致: '.fz_repr($back);
	return '';
});

fz_target('xn_key_normalize 长度', $iters, function() { return fz_str(80); },
function($s) { return xn_key_normalize($s); },
function($input, $out) {
	$out = (string)$out;
	if(strlen($out) > 64) return '归一化键过长 '.strlen($out);
	if($out !== xn_key_normalize($input)) return '归一化不稳定';
	if(strlen($input) <= 32 && $out !== $input) return '短键被改写';
	return '';
});

// ----------------------------------------------------------> SQL 条件与 IP

fz_target('db_cond_to_params 参数对齐', $iters,
function() {
	$keys = array('id', 'pid', 'uid', 'name', 'create_date');
	$cond = array();
	$n = mt_rand(0, 3);
	for($i = 0; $i < $n; $i++) {
		$k = fz_pick($keys);
		$mode = mt_rand(0, 2);
		if($mode === 0) {
			$cond[$k] = fz_pick(array(mt_rand(-100, 100), "a'b", 'x?y', '中文'));
		} elseif($mode === 1) {
			$c = mt_rand(0, 3);
			$list = array();
			for($j = 0; $j < $c; $j++) $list[] = mt_rand(0, 9);
			$cond[$k] = $list;
		} else {
			$cond[$k] = array(fz_pick(array('>', '<', '>=', '<=', '!=', '=')) => mt_rand(0, 100));
		}
	}
	return $cond;
},
function($s) { $params = array(); $sql = db_cond_to_params($s, $params); return array($sql, $params); },
function($input, $out) {
	list($sql, $params) = $out;
	if(!is_string($sql)) return '未返回 SQL 片段';
	if(substr_count($sql, '?') !== count($params)) return '占位符与参数数量不一致';
	if($sql !== '' && !str_starts_with($sql, ' WHERE ')) return '条件片段缺少 WHERE 前缀';
	return '';
});

fz_target('ip_in_list 掩码一致', $iters,
function() {
	$ip = mt_rand(0, 255).'.'.mt_rand(0, 255).'.'.mt_rand(0, 255).'.'.mt_rand(0, 255);
	$subnet = mt_rand(1, 254).'.'.mt_rand(0, 255).'.'.mt_rand(0, 255).'.0';
	return array($ip, array($subnet.'/'.mt_rand(1, 32), '10.9.8.7'));
},
function($in) { return ip_in_list($in[0], $in[1]); },
function($in, $out) {
	list($ip, $list) = $in;
	$ipnum = ip2long($ip);
	$expect = FALSE;
	foreach($list as $item) {
		if(!str_contains($item, '/')) {
			if($item === $ip) $expect = TRUE;
			continue;
		}
		list($sub, $bits) = explode('/', $item, 2);
		$bits = (int)$bits;
		$mask = $bits === 32 ? 0xFFFFFFFF : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
		if((ip2long($sub) & $mask) === ($ipnum & $mask)) $expect = TRUE;
	}
	return ($out === $expect) ? '' : '与掩码计算结果不一致';
});

// ----------------------------------------------------------> 字数、时间与高亮

fz_target('xn_safe_word 字符集', $iters, function() { return array(fz_str(40), mt_rand(0, 20)); },
function($in) { return xn_safe_word($in[0], $in[1]); },
function($in, $out) {
	$s = (string)$out;
	if(!preg_match('#^\w*$#', $s)) return '含非词字符';
	if(strlen($s) > (int)$in[1]) return '超出长度上限';
	return '';
});

fz_target('humandate 不出现负数', $iters,
function() { return $_SERVER['time'] + mt_rand(-2000000000, 2000000000); },
function($s) { return humandate($s); },
function($input, $out) {
	if((string)$out === '') return '输出为空';
	if(preg_match('/^-/', (string)$out)) return '未来时间输出负数';
	if(str_contains((string)$out, 'lang[')) return '语言包缺键';
	return '';
});

fz_target('post_highlight_keyword 输出安全', $iters,
function() {
	$s = fz_str(80);
	if($s === '') return array('abc', 'b');
	$start = mt_rand(0, max(0, strlen($s) - 1));
	$k = substr($s, $start, mt_rand(1, 3));
	return array($s, $k);
},
function($in) { return post_highlight_keyword($in[0], $in[1]); },
function($in, $out) {
	$x = preg_replace('#<span class="red">.*?</span>#s', '', (string)$out);
	if(strpbrk($x, '<>') !== FALSE) return '高亮输出残留标签';
	return '';
});

fz_target('post_brief 无标签残留', $iters, function() { return fz_str(300); },
function($s) { return post_brief($s, 100); },
function($input, $out) {
	if(strpbrk((string)$out, '<>') !== FALSE) return '简介残留标签';
	if(xn_strlen((string)$out) > 105) return '简介超长';
	return '';
});

fz_target('xn_parse_str 抗 NUL', $iters, function() { return fz_str(60, 'a=&\0[]%?'); },
function($s) { $r = array(); xn_parse_str($s, $r); return $r; },
function($input, $out) { return is_array($out) ? '' : '未返回数组'; });

// url() 生成的链接必须能被 request_uri_normalize + xn_url_parse 还原成同一路由与参数
fz_target('url() 伪静态往返', $iters,
function() {
	$mode = fz_pick(array(0, 1, 2, 3));
	$route = fz_pick(array('thread', 'forum', 'user', 'attach', 'post'));
	$id = fz_rand(1, 999999);
	$extra = mt_rand(0, 1) ? array('page'=>2) : array();
	$_SERVER['conf']['url_rewrite_on'] = $mode;
	return array($mode, $route, $id, $extra);
},
function($in) {
	$href = url($in[1].'-'.$in[2], $in[3]);
	$raw = str_starts_with($href, '?') ? '/index.php'.$href : '/'.ltrim($href, '/');
	$norm = request_uri_normalize($raw);
	$_SERVER['REQUEST_URI'] = $norm;
	$_GET = $_POST = $_COOKIE = array();
	$_REQUEST = xn_url_parse($norm);
	return array($href, $norm);
},
function($in, $out) {
	list($mode, $route, $id, $extra) = $in;
	list($href, $norm) = $out;
	$_SERVER['conf']['url_rewrite_on'] = 0;
	if(($_REQUEST[0] ?? NULL) !== $route) return '路由段不一致 href='.$href.' norm='.$norm;
	if((int)($_REQUEST[1] ?? 0) !== (int)$id) return '路由参数不一致 href='.$href.' norm='.$norm;
	if($extra && (string)($_REQUEST['page'] ?? '') !== '2') return '附加参数丢失 norm='.$norm;
	return '';
});

// ----------------------------------------------------------> 正文渲染与输入校验

fz_target('post_message_render 过滤契约', $iters,
function() {
	$gid = fz_pick(array(0, 2, 4, 5));
	$doctype = fz_pick(array(0, 1, 2, -1));
	$s = fz_html_mutate(fz_pick(fz_html_corpus()));
	return array($s, $doctype, $gid);
},
function($in) { return post_message_render($in[0], $in[1], $in[2]); },
function($in, $out) {
	list($s, $doctype, $gid) = $in;
	if((int)$doctype === 0) {
		$why = '';
		return fz_html_contract_ok((string)$out, $why) ? '' : 'HTML 正文未过滤干净: '.$why;
	}
	$t = str_replace(array('<br>', '&nbsp;', '&amp;', '&lt;', '&gt;', '&quot;', '&#039;'), '', (string)$out);
	return strpbrk($t, '<>"\'') === FALSE ? '' : '纯文本正文残留可执行字符';
});

fz_target('user_return_url_check 只放行 http(s)', $iters,
function() {
	$prefix = fz_pick(array('http://', 'https://', 'HTTP://', 'javascript:', 'data:text/html,', '//', '/', 'ftp://', 'http://user:p@', 'http://a b', 'http:\\'));
	$host = fz_pick(array('example.com', 'evil.example', '127.0.0.1', 'a-b.c', '', 'x@y'));
	return $prefix.$host.fz_str(12, '/a?b=c#d');
},
function($s) { return user_return_url_check($s); },
function($input, $out) {
	if($out !== TRUE) return '';
	$p = parse_url((string)$input);
	if($p === FALSE || empty($p['scheme']) || empty($p['host'])) return '放行了不完整地址';
	if(!in_array(strtolower($p['scheme']), array('http', 'https'), TRUE)) return '放行了非 http(s) 协议';
	if(isset($p['user']) || isset($p['pass'])) return '放行了带凭证地址';
	if(preg_match('/[\x00-\x20\\\\]/', (string)$input)) return '放行了含空白或反斜杠地址';
	return '';
});

fz_target('is_username/is_email/is_password 边界', $iters,
function() {
	$kind = fz_pick(array('u', 'e', 'p'));
	$s = fz_str(40, 'abcXYZ09 .@-_中文　');
	return array($kind, $s);
},
function($in) {
	$err = '';
	if($in[0] === 'u') return array(is_username($in[1], $err), $err);
	if($in[0] === 'e') return array(is_email($in[1], $err), $err);
	return array(is_password($in[1], $err), $err);
},
function($in, $out) {
	list($kind, $s) = $in;
	list($ok, $err) = $out;
	if(!is_bool($ok)) return '返回非布尔值';
	if(!$ok) return '';
	if($kind === 'u') {
		if(mb_strlen($s, 'UTF-8') > 16) return '用户名超长仍通过';
		if(str_contains($s, ' ') || str_contains($s, '　')) return '用户名含空格仍通过';
	} elseif($kind === 'e') {
		if(mb_strlen($s, 'UTF-8') > 32) return '邮箱超长仍通过';
		if(!str_contains($s, '@')) return '邮箱缺 @ 仍通过';
	} else {
		if(strlen($s) < 6 || strlen($s) > 64) return '密码长度越界仍通过';
	}
	return '';
});

fz_target('form_style 只输出合法尺寸', $iters,
function() { return array(fz_str(12, '0123456789.px%emrwv-;: "'), fz_str(12, '0123456789.px%emrwv-;: "')); },
function($in) { return form_style($in[0], $in[1]); },
function($in, $out) {
	$s = (string)$out;
	if($s === '') return '';
	if(!str_starts_with($s, ' style="') || !str_ends_with($s, '"')) return '尺寸样式格式异常';
	$inner = substr($s, 8, -1);
	if(!preg_match('#^(width|height): -?\d+(?:\.\d+)?(?:px|%|em|rem|vw|vh)?(; (width|height): -?\d+(?:\.\d+)?(?:px|%|em|rem|vw|vh)?)?$#', $inner)) return '尺寸样式格式异常';
	return '';
});

fz_target('http_referer 只回站内相对地址', $iters,
function() {
	$_SESSION = array();
	$_REQUEST = array();
	$_SERVER['HTTP_HOST'] = 'bbs.example';

	$_SERVER['PHP_SELF'] = '/index.php';
	$_SERVER['HTTP_REFERER'] = fz_pick(array('http://bbs.example/thread-1.htm', 'https://evil.example/x', '//evil.example', 'javascript:alert(1)', '/thread-1.htm?page=2', 'http://bbs.example/user-login.htm', "a'b"));
	$_SERVER['REQUEST_URI'] = '/';
	return $_SERVER['HTTP_REFERER'];
},
function($s) { return http_referer(); },
function($in, $out) {
	$s = (string)$out;
	if($s === './') return '';
	// 站内绝对地址（http://当前域名/…）与站内相对地址都合法
	$s2 = $s;
	str_starts_with($s2, 'http://bbs.example/') AND $s2 = substr($s2, strlen('http://bbs.example/'));
	str_starts_with($s2, 'https://bbs.example/') AND $s2 = substr($s2, strlen('https://bbs.example/'));
	if(str_starts_with($s2, '//') || str_contains($s2, ':') || strpbrk($s2, "\\ \"'\r\n") !== FALSE) return '放行了非站内地址';
	return '';
});

fz_target('base64_decode_file_data 严格解码', $iters,
function() {
	$payload = fz_str(30, 'ABCabc0123+/=!@ _-');
	$prefix = fz_pick(array('', 'data:image/png;base64,', 'data:text/plain,', 'data:image/png;base64'));
	return $prefix.$payload;
},
function($s) { return base64_decode_file_data($s); },
function($input, $out) {
	if($out === FALSE) return '';
	// 成功解码的必须是严格 base64 字符集
	$data = str_starts_with((string)$input, 'data:') ? substr((string)$input, strpos((string)$input, ',') + 1) : (string)$input;
	$data = preg_replace('#\s+#', '', $data);
	// 空负载解码为空串属正常（调用方另有空值校验）
	if($data === '') return $out === '' ? '' : '空输入解码异常';
	if(base64_decode($data, TRUE) !== $out) return '非严格 base64 仍解码成功';
	return '';
});

fz_target('xn_json_decode 垃圾输入', $iters, function() { return fz_str(40, '{}[],:"0123456789abcdef \n\t'); },
function($s) { return xn_json_decode($s); },
function($input, $out) { return ($out === NULL || is_array($out) || is_scalar($out)) ? '' : '返回类型异常'; });

// ----------------------------------------------------------> HTML 病理输入（固定集合，不受轮次影响）

$html_cases = array(
	'deep span 2000' => str_repeat('<span>', 2000).'x'.str_repeat('</span>', 2000),
	'many p 1000' => str_repeat('<p>x</p>', 1000),
	'entity 50000' => str_repeat('&amp;', 50000),
	'unclosed div 300' => str_repeat('<div>', 300).'x',
	'script storm' => str_repeat('<script>alert(1)</script>', 1000),
	'attr 50k' => '<p class="'.str_repeat('a', 50000).'">x</p>',
	'nul control' => str_repeat("\0\x01", 5000).'x',
	'plain 200k' => str_repeat('a', 200000),
);
foreach($html_cases as $cname=>$cs) {
	$GLOBALS['fz_checked']++;
	$t0 = hrtime(true);
	list($out, $errors) = fz_call(function() use ($cs) { return xn_html_safe($cs); });
	$ms = (hrtime(true) - $t0) / 1e6;
	if($errors) fz_bug('html 病理输入', '触发告警: '.implode(' / ', $errors), $cname);
	if($out instanceof Throwable) {
		fz_bug('html 病理输入', '抛出异常: '.$out->getMessage(), $cname);
		continue;
	}
	$why = '';
	if(!fz_html_contract_ok((string)$out, $why)) fz_bug('html 病理输入', $why, $cname);
	if(!str_contains($cs, '<')) continue;
	if(xn_html_safe((string)$out) !== (string)$out) fz_bug('html 病理输入', '二次过滤不稳定', $cname);
	if($ms > 1000) fz_bug('html 病理输入', '单次过滤耗时异常 '.round($ms).'ms', $cname);
}

// ----------------------------------------------------------> 汇总

fz_finish();
