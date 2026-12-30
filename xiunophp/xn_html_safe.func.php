<?php

// 基于官方 DOMDocument 的白名单 HTML 过滤，替代旧的自研状态机解析器。
function xn_html_safe($doc, $arg = array()) {
	$doc = (string)$doc;
	if($doc === '') return '';
	// 不含标签、实体、回车与 NUL 的合法 UTF-8 纯文本经 DOM 过滤后与原串一致，直接返回（免去 NUL 替换拷贝）
	// 逐字符 str_contains 在长正文上比字符集扫描快，且遇 '<' 等可提前短路
	if(!str_contains($doc, '<') && !str_contains($doc, '>') && !str_contains($doc, '&') && !str_contains($doc, "\r") && !str_contains($doc, "\0") && mb_check_encoding($doc, 'UTF-8')) return $doc;
	$doc = str_replace("\x00", '', $doc);

	libxml_use_internal_errors(TRUE);
	$dom = new DOMDocument('1.0', 'UTF-8');
	$html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="xn-root">'.$doc.'</div></body></html>';
	if(!$dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT)) {
		libxml_clear_errors();
		return htmlspecialchars($doc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
	libxml_clear_errors();
	$root = $dom->getElementById('xn-root');
	if(!$root) return '';

	xn_html_safe_node($root);

	$out = '';
	foreach($root->childNodes as $node) {
		$out .= $dom->saveHTML($node);
	}
	return $out;
}

// 递归清洗 DOM 子树：白名单标签与属性，未知标签保留内容后继续过滤子节点
function xn_html_safe_node(DOMNode $parent) {
	static $white_tag = array('a', 'b', 'i', 'u', 'font', 'strong', 'em', 'span',
		'table', 'tr', 'td', 'th', 'tbody', 'thead', 'tfoot', 'caption',
		'ol', 'ul', 'li', 'dl', 'dt', 'dd', 'menu', 'multicol',
		'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'p', 'div', 'pre',
		'br', 'img', 'code', 'blockquote', 'section', 'fieldset', 'legend');
	static $drop_tag = array('script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
		'form', 'input', 'button', 'textarea', 'select', 'option', 'link', 'meta', 'base', 'svg', 'math');
	static $white_attr = array('href', 'src', 'width', 'height', 'size', 'border', 'family', 'class', 'face', 'color',
		'alt', 'label', 'title', 'target', 'type', 'value', 'cellspacing', 'cellpadding', 'frameborder',
		'align', 'valign', 'name', 'style');

	$child = $parent->firstChild;
	while($child) {
		$next = $child->nextSibling;
		if($child instanceof DOMElement) {
			$tag = strtolower($child->tagName);
			if(in_array($tag, $drop_tag, TRUE)) {
				$parent->removeChild($child);
			} elseif(!in_array($tag, $white_tag, TRUE)) {
				// 未知标签：保留子节点内容，去掉标签本身；被提升的子节点要继续过滤
				$first = $child->firstChild;
				while($child->firstChild) {
					$parent->insertBefore($child->firstChild, $child);
				}
				$parent->removeChild($child);
				$child = $first ? $first : $next;
				continue;
			} else {
				foreach(iterator_to_array($child->attributes) as $attr) {
					$name = strtolower($attr->name);
					if(!in_array($name, $white_attr, TRUE)) {
						$child->removeAttribute($attr->name);
						continue;
					}
					$value = xn_html_safe_attr($tag, $name, $attr->value);
					if($value === FALSE) {
						$child->removeAttribute($attr->name);
					} elseif($value !== $attr->value) {
						$child->setAttribute($attr->name, $value);
					}
				}
				xn_html_safe_node($child);
			}
		} elseif(!($child instanceof DOMText)) {
			// 注释、处理指令、CDATA 等一律丢弃
			$parent->removeChild($child);
		}
		$child = $next;
	}
}

// 校验并规范化单个属性值；非法返回 FALSE
function xn_html_safe_attr(string $tag, string $name, string $value) {
	if($name === 'style') {
		$value = str_replace(array("\\", "\0"), '', $value);
		$value = preg_replace('#/\*.*?\*/#s', '', $value);
		$white_css = array('font', 'font-style', 'font-weight', 'font-family', 'font-size', 'width', 'height',
			'min-width', 'min-height', 'max-width', 'max-height', 'line-height', 'color', 'background',
			'background-color', 'background-image', 'background-position', 'border', 'border-left', 'border-right',
			'border-top', 'border-bottom', 'border-left-color', 'border-right-color', 'border-top-color',
			'border-bottom-color', 'border-left-width', 'border-right-width', 'border-top-width',
			'border-bottom-width', 'border-bottom-style', 'margin-left', 'margin-right', 'margin-top',
			'margin-bottom', 'margin', 'padding', 'padding-left', 'padding-right', 'padding-top', 'padding-bottom',
			'zoom', 'list-style', 'text-align', 'text-indent');
		$out = array();
		foreach(explode(';', $value) as $decl) {
			$decl = trim($decl);
			if($decl === '' || !str_contains($decl, ':')) continue;
			list($k, $v) = array_map('trim', explode(':', $decl, 2));
			$k = strtolower($k);
			if(!in_array($k, $white_css, TRUE)) continue;
			if($k === 'background-image') {
				if(!preg_match('#^url\((https?://|/)[^\s\'"<>();]+\)$#i', $v)) continue;
			} else {
				if(preg_match('#expression|javascript|url\s*\(|@import|behavior|-moz-binding#i', $v)) continue;
				if(!preg_match('~^[\w\s#(),.%+\-]+$~u', $v)) continue;
			}
			$out[] = $k.':'.$v;
		}
		return $out ? implode(';', $out) : FALSE;
	}
	if($name === 'href') {
		return preg_match('#^(https?://[^\s"\'<>]+|mailto:[\w%\.+\-]+@[\w%\.\-]+\.[\w%\.\-]+|ftp://[^\s"\'<>]+|(ed2k|thunder|magnet):[^\s"\'<>]+|(?!//)(?!.*:)[^\s"\'<>]*)$#i', $value) ? $value : FALSE;
	}
	if($name === 'src') {
		if($tag === 'img') {
			return preg_match('#^(https?://[^\s"\'<>]+|(?!//)(?!.*:)[^\s"\'<>]+|data:image/(png|gif|jpeg|jpg|webp);base64,[a-z0-9+/=]+)$#i', $value) ? $value : FALSE;
		}
		return preg_match('#^https?://[^\s"\'<>]+$#i', $value) ? $value : FALSE;
	}
	if(in_array($name, array('width', 'height', 'border', 'size', 'cellspacing', 'cellpadding', 'frameborder'), TRUE)) {
		return preg_match('#^-?\d+(px|%)?$#i', $value) ? $value : FALSE;
	}
	if($name === 'color' || $name === 'face' || $name === 'family') {
		return preg_match('#^[\w\-\#\x7f-\xff]+$#u', $value) ? $value : FALSE;
	}
	if($name === 'class' || $name === 'alt' || $name === 'label' || $name === 'title' || $name === 'name') {
		return preg_match('#^[\w\-:;\.\s\x7f-\xff]+$#u', $value) ? $value : FALSE;
	}
	if($name === 'target') return in_array($value, array('_blank', '_self'), TRUE) ? $value : FALSE;
	if($name === 'align') return in_array(strtolower($value), array('left', 'center', 'right', 'top', 'middle', 'bottom'), TRUE) ? $value : FALSE;
	if($name === 'valign') return in_array(strtolower($value), array('top', 'middle', 'bottom'), TRUE) ? $value : FALSE;
	if($name === 'type') return preg_match('#^[\w/\-]+$#', $value) ? $value : FALSE;
	if($name === 'value') return preg_match('#^[\w+/\-]*$#', $value) ? $value : FALSE;
	return FALSE;
}
