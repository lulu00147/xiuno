<?php

/*
* Copyright (C) 2015 xiuno.com
*/

// 表单输出的唯一转义出口，避免存储型 XSS
function form_esc($s): string {
	return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function form_radio_yes_no($name, $checked = 0) {
	return form_radio($name, array(1=>lang('yes'), 0=>lang('no')), intval($checked));
}

function form_radio($name, $arr, $checked = 0) {
	empty($arr) && $arr = array(lang('no'), lang('yes'));
	$s = '';
	foreach((array)$arr as $k=>$v) {
		$add = $k == $checked ? ' checked="checked"' : '';
		$s .= '<label class="custom-input custom-radio"><input type="radio" name="'.form_esc($name).'" value="'.form_esc($k).'"'.$add.' /> '.form_esc($v)."</label> &nbsp; \r\n";
	}
	return $s;
}

function form_checkbox($name, $checked = 0, $txt = '', $val = 1) {
	$add = $checked ? ' checked="checked"' : '';
	return '<label class="custom-input custom-checkbox mr-4"><input type="checkbox" name="'.form_esc($name).'" value="'.form_esc($val).'" '.$add.' /> '.form_esc($txt).'</label>';
}

/*
	form_multi_checkbox('cateid[]', array('value1'=>'text1', 'value2'=>'text2'), array('value1'));
*/
function form_multi_checkbox($name, $arr, $checked = array()) {
	$s = '';
	foreach($arr as $value=>$text) {
		$s .= form_checkbox($name, in_array($value, $checked), $text, $value);
	}
	return $s;
}

function form_select($name, $arr, $checked = 0, $id = TRUE) {
	if(empty($arr)) return '';
	$idadd = $id === TRUE ? 'id="'.form_esc($name).'"' : ($id ? 'id="'.form_esc($id).'"' : '');
	return '<select name="'.form_esc($name).'" class="custom-select" '.$idadd."'> \r\n".form_options($arr, $checked)."</select> \r\n";
}

function form_options($arr, $checked = 0) {
	$s = '';
	foreach((array)$arr as $k=>$v) {
		$add = $k == $checked ? ' selected="selected"' : '';
		$s .= '<option value="'.form_esc($k).'"'.$add.'>'.form_esc($v)."</option> \r\n";
	}
	return $s;
}

function form_style($width, $height = FALSE): string {
	$stylearr = array();
	if($width !== FALSE) $stylearr[] = 'width: '.(is_numeric($width) ? $width.'px' : $width);
	if($height !== FALSE) $stylearr[] = 'height: '.(is_numeric($height) ? $height.'px' : $height);
	return $stylearr ? ' style="'.form_esc(implode('; ', $stylearr)).'"' : '';
}

function form_text($name, $value, $width = FALSE, $holdplacer = '') {
	return '<input type="text" name="'.form_esc($name).'" id="'.form_esc($name).'" placeholder="'.form_esc($holdplacer).'" value="'.form_esc($value).'" class="form-control"'.form_style($width).' />';
}

function form_hidden($name, $value) {
	return '<input type="hidden" name="'.form_esc($name).'" id="'.form_esc($name).'" value="'.form_esc($value).'" />';
}

function form_textarea($name, $value, $width = FALSE, $height = FALSE) {
	return '<textarea name="'.form_esc($name).'" id="'.form_esc($name).'" class="form-control"'.form_style($width, $height).'>'.form_esc($value).'</textarea>';
}

function form_password($name, $value, $width = FALSE) {
	return '<input type="password" name="'.form_esc($name).'" id="'.form_esc($name).'" class="form-control" value="'.form_esc($value).'"'.form_style($width).' />';
}

function form_time($name, $value, $width = FALSE) {
	return '<input type="text" name="'.form_esc($name).'" id="'.form_esc($name).'" class="form-control" value="'.form_esc($value).'"'.form_style($width).' />';
}

?>
