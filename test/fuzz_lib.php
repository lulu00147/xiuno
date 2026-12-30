<?php

/*
 * 模糊测试公共层：确定性随机源、告警捕获、缺陷记录与目标驱动。
 * 由 fuzz_test.php 与 fuzz_db_test.php 共用。
 */

function fz_init(int $seed, string $logfile): void {
	$GLOBALS['fz_seed'] = $seed;
	$GLOBALS['fz_logfile'] = $logfile;
	$GLOBALS['fz_errors'] = array();
	$GLOBALS['fz_findings'] = array();
	$GLOBALS['fz_checked'] = 0;
	is_dir(dirname($logfile)) || mkdir(dirname($logfile), 0777, TRUE);
}

// 每个目标、每个轮次独立播种：同一 --seed 下输入序列固定，目标之间互不扰动
function fz_seed(int $seed, string $target, int $i): void {
	mt_srand(crc32($target.':'.$seed.':'.$i), MT_RAND_MT19937);
}
function fz_rand(int $min, int $max): int {
	return mt_rand($min, $max);
}
function fz_pick(array $arr) {
	return $arr[mt_rand(0, count($arr) - 1)];
}
// 边界值抽样：区间端点、0、±1 与随机值的混合
function fz_int(int $min, int $max): int {
	return fz_pick(array($min, $max, 0, 1, -1, mt_rand($min, $max)));
}
// 随机字节串：字母表含标签、引号、控制符、多字节与非法字节
function fz_str(int $max = 40, string $alphabet = ''): string {
	$alphabet === '' AND $alphabet = "abcXYZ019 <>&\"'=/\\:%._-~;()[]{}#\n\r\t\0中文测试😀";
	$len = mt_rand(0, $max);
	$s = '';
	$n = strlen($alphabet);
	for($i = 0; $i < $len; $i++) {
		// 少量注入非法 UTF-8 字节
		if(mt_rand(0, 9) === 0) { $s .= chr(mt_rand(0x80, 0xFF)); continue; }
		$s .= $alphabet[mt_rand(0, $n - 1)];
	}
	return $s;
}
function fz_repr($v): string {
	if(!is_string($v)) return var_export($v, TRUE);
	$v = str_replace(array("\0", "\r", "\n", "\t"), array('\\0', '\\r', '\\n', '\\t'), $v);
	return strlen($v) > 300 ? substr($v, 0, 300).'...' : $v;
}

function fz_err_handler(int $no, string $str, string $file = '', int $line = 0): bool {
	$GLOBALS['fz_errors'][] = $str.' @ '.basename($file).':'.$line;
	return TRUE;
}

// 在错误捕获下执行目标函数：返回 [结果, 告警列表]
function fz_call(callable $fn): array {
	$GLOBALS['fz_errors'] = array();
	$result = NULL;
	set_error_handler('fz_err_handler');
	try {
		$result = $fn();
	} catch(Throwable $e) {
		$result = $e;
	}
	restore_error_handler();
	return array($result, $GLOBALS['fz_errors']);
}

// 记录一条缺陷：写入缺陷记录并打印；同一 (target, detail, input) 只记一次
function fz_bug(string $target, string $detail, $input): void {
	$key = $target.'|'.$detail.'|'.fz_repr($input);
	if(isset($GLOBALS['fz_findings'][$key])) return;
	$GLOBALS['fz_findings'][$key] = TRUE;
	$line = array('time'=>date('c'), 'seed'=>$GLOBALS['fz_seed'], 'target'=>$target, 'detail'=>$detail,
		'input_b64'=>base64_encode(is_string($input) ? $input : var_export($input, TRUE)));
	file_put_contents($GLOBALS['fz_logfile'], json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
	echo 'BUG  ['.$target.'] '.$detail.' | input='.fz_repr($input)."\n";
}

// 目标驱动：每轮独立播种，捕获告警与异常，校验函数返回的不变量
function fz_target(string $name, int $iters, callable $gen, callable $fn, callable $check): void {
	for($i = 0; $i < $iters; $i++) {
		fz_seed($GLOBALS['fz_seed'], $name, $i);
		$input = $gen();
		$GLOBALS['fz_checked']++;
		list($out, $errors) = fz_call(function() use ($fn, $input) { return $fn($input); });
		if($out instanceof Throwable) {
			fz_bug($name, '抛出异常: '.get_class($out).' '.$out->getMessage(), $input);
			continue;
		}
		if($errors) fz_bug($name, '触发告警: '.implode(' / ', $errors), $input);
		try {
			$why = (string)$check($input, $out);
		} catch(Throwable $e) {
			$why = '校验器异常: '.$e->getMessage();
		}
		if($why !== '') fz_bug($name, $why, $input);
	}
}

// 汇总并退出：有缺陷返回 1
function fz_finish(): void {
	$findings = count($GLOBALS['fz_findings']);
	echo "\n共检查 ".$GLOBALS['fz_checked']." 个随机输入，发现 ".$findings." 个缺陷\n";
	echo '缺陷记录: '.$GLOBALS['fz_logfile']."\n";
	if($findings) {
		echo "发现缺陷，请按记录逐条复现\n";
		exit(1);
	}
	echo "全部不变量成立\n";
	exit(0);
}
