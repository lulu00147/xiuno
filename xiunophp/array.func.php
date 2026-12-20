<?php

function array_value($arr, $key, $default = '') {
	return isset($arr[$key]) ? $arr[$key] : $default;
}

// 比较数组的值，如果不相同则保留，以第一个数组为准
function array_diff_value($arr1, $arr2) {
	foreach($arr1 as $k=>$v) {
		if(isset($arr2[$k]) && $arr2[$k] == $v) unset($arr1[$k]);
	}
	return $arr1;
}

// 对多维数组按某一列排序
function arrlist_multisort($arrlist, $col, $asc = TRUE) {
	$colarr = array();
	foreach($arrlist as $k=>$arr) {
		$colarr[$k] = $arr[$col];
	}
	$asc = $asc ? SORT_ASC : SORT_DESC;
	array_multisort($colarr, $asc, $arrlist);
	return $arrlist;
}

// 从一个二维数组中取出一个 key=>value 格式的一维数组
function arrlist_key_values($arrlist, $key, $value = NULL, $pre = '') {
	$return = array();
	if($key) {
		foreach((array)$arrlist as $k=>$arr) {
			$return[$pre.$arr[$key]] = $value ? $arr[$value] : $k;
		}
	} else {
		foreach((array)$arrlist as $arr) {
			$return[] = $arr[$value];
		}
	}
	return $return;
}

// 从一个二维数组中取出某一列
function arrlist_values($arrlist, $key) {
	if(!$arrlist) return array();
	$return = array();
	foreach($arrlist as $arr) {
		$return[] = $arr[$key];
	}
	return $return;
}

// 从一个二维数组中对某一列求和
function arrlist_sum($arrlist, $key) {
	if(!$arrlist) return 0;
	$n = 0;
	foreach($arrlist as $arr) {
		$n += $arr[$key];
	}
	return $n;
}

// 将 key 更换为某一列的值
function arrlist_change_key($arrlist, $key = '', $pre = '') {
	$return = array();
	if(empty($arrlist)) return $return;
	foreach($arrlist as $arr) {
		if(empty($key)) {
			$return[] = $arr;
		} else {
			$return[$pre.$arr[$key]] = $arr;
		}
	}
	return $return;
}
