/*
 * ui.js — 轻量前端基础库：DOM 选择器/事件/表单/AJAX，以及弹窗、提示、下拉、折叠组件。
 * 零第三方依赖，仅面向现代浏览器。
 */
(function(window, document) {
'use strict';

window.xn = window.xn || {};
var xn = window.xn;

var slice = Array.prototype.slice;
var unitless = {opacity: 1, zIndex: 1, fontWeight: 1, lineHeight: 1, flex: 1, flexGrow: 1, flexShrink: 1, order: 1, zoom: 1};

function isElement(v) {
	return !!(v && v.nodeType === 1);
}
function isNode(v) {
	return !!(v && v.nodeType);
}
function matches(el, selector) {
	return el.matches ? el.matches(selector) : false;
}
function parseHTML(html) {
	var tpl = document.createElement('template');
	tpl.innerHTML = String(html).trim();
	return slice.call(tpl.content.childNodes).filter(function(n) { return n.nodeType === 1; });
}
function isHidden(el) {
	if(el === window || el === document) return false;
	if(el.style && el.style.display === 'none') return true;
	var st = window.getComputedStyle(el);
	return st.display === 'none' || st.visibility === 'hidden';
}
function defaultDisplay(el) {
	if(/^(SPAN|A|I|EM|STRONG|B|SMALL|LABEL)$/.test(el.tagName)) return 'inline';
	if(/^(IMG|INPUT|BUTTON|SELECT|TEXTAREA)$/.test(el.tagName)) return 'inline-block';
	return 'block';
}
function lang_text(key, def) {
	return window.lang && window.lang[key] !== undefined ? window.lang[key] : def;
}

/* ---------------- 集合对象 ---------------- */

function Collection(nodes) {
	var n = 0;
	if(nodes) {
		for(var i = 0; i < nodes.length; i++) {
			if(nodes[i] !== null && nodes[i] !== undefined) this[n++] = nodes[i];
		}
	}
	this.length = n;
}

function $(selector, context) {
	if(typeof selector === 'function') {
		ready(selector);
		return new Collection([]);
	}
	if(selector instanceof Collection) return selector;
	if(!selector) return new Collection([]);
	if(typeof selector === 'string') {
		var s = selector.trim();
		if(s.charAt(0) === '<') return new Collection(parseHTML(s));
		var root = context ? (context instanceof Collection ? context[0] : context) : document;
		if(!root || !root.querySelectorAll) return new Collection([]);
		return new Collection(slice.call(root.querySelectorAll(s)));
	}
	if(selector === window || selector === document || isNode(selector)) return new Collection([selector]);
	if(typeof selector.length === 'number') return new Collection(slice.call(selector));
	return new Collection([selector]);
}

function ready(fn) {
	if(document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function() { fn(); }, {once: true});
	} else {
		fn();
	}
}

$.fn = Collection.prototype;
$.fn.constructor = $;
window.$ = $;

/* ---------------- 遍历与查询 ---------------- */

$.fn.each = function(fn) {
	for(var i = 0; i < this.length; i++) {
		if(fn.call(this[i], i, this[i]) === false) break;
	}
	return this;
};
$.fn.get = function(i) {
	if(i === undefined) return slice.call(this);
	i = i < 0 ? this.length + i : i;
	return i >= 0 && i < this.length ? this[i] : undefined;
};
$.fn.eq = function(i) {
	var el = this.get(i);
	return new Collection(el === undefined ? [] : [el]);
};
$.fn.first = function() { return this.eq(0); };
$.fn.last = function() { return this.eq(this.length - 1); };
$.fn.find = function(selector) {
	var r = [];
	this.each(function() {
		if(!this.querySelectorAll) return;
		var list = this.querySelectorAll(selector);
		for(var i = 0; i < list.length; i++) {
			if(r.indexOf(list[i]) === -1) r.push(list[i]);
		}
	});
	return new Collection(r);
};
$.fn.filter = function(fn) {
	var r = [];
	for(var i = 0; i < this.length; i++) {
		var el = this[i];
		var ok = typeof fn === 'function' ? fn.call(el, i, el) : (typeof fn === 'string' ? isElement(el) && matches(el, fn) : false);
		if(ok) r.push(el);
	}
	return new Collection(r);
};
$.fn.not = function(fn) {
	var r = [];
	for(var i = 0; i < this.length; i++) {
		var el = this[i];
		var ok = typeof fn === 'function' ? fn.call(el, i, el) : (typeof fn === 'string' ? isElement(el) && matches(el, fn) : false);
		if(!ok) r.push(el);
	}
	return new Collection(r);
};
$.fn.is = function(selector) {
	for(var i = 0; i < this.length; i++) {
		var el = this[i];
		if(selector === ':hidden') { if(isHidden(el)) return true; continue; }
		if(selector === ':visible') { if(!isHidden(el)) return true; continue; }
		if(typeof selector === 'function') { if(selector.call(el, i, el)) return true; continue; }
		if(isElement(el) && matches(el, selector)) return true;
	}
	return false;
};
$.fn.closest = function(selector) {
	var r = [];
	this.each(function() {
		var cur = this;
		while(cur && cur.nodeType === 1) {
			if(matches(cur, selector)) {
				if(r.indexOf(cur) === -1) r.push(cur);
				break;
			}
			cur = cur.parentNode;
		}
	});
	return new Collection(r);
};
$.fn.parent = function(selector) {
	var r = [];
	this.each(function() {
		var p = this.parentNode;
		if(isElement(p) && (!selector || matches(p, selector)) && r.indexOf(p) === -1) r.push(p);
	});
	return new Collection(r);
};
$.fn.parents = function(selector) {
	var r = [];
	this.each(function() {
		var p = this.parentNode;
		while(p && p.nodeType === 1) {
			if((!selector || matches(p, selector)) && r.indexOf(p) === -1) r.push(p);
			p = p.parentNode;
		}
	});
	return new Collection(r);
};
$.fn.children = function(selector) {
	var r = [];
	this.each(function() {
		var list = this.children || [];
		for(var i = 0; i < list.length; i++) {
			if(!selector || matches(list[i], selector)) r.push(list[i]);
		}
	});
	return new Collection(r);
};
$.fn.siblings = function(selector) {
	var r = [];
	this.each(function() {
		var p = this.parentNode;
		if(!p) return;
		for(var i = 0; i < p.children.length; i++) {
			var el = p.children[i];
			if(el !== this && (!selector || matches(el, selector))) r.push(el);
		}
	});
	return new Collection(r);
};
$.fn.offsetParent = function() {
	var el = this[0];
	var op = el && (el.offsetParent || document.body);
	return new Collection(op ? [op] : []);
};
$.fn.position = function() {
	var el = this[0];
	return el ? {left: el.offsetLeft || 0, top: el.offsetTop || 0} : {left: 0, top: 0};
};

/* ---------------- 属性、样式、表单值 ---------------- */

$.fn.attr = function(name, value) {
	if(arguments.length === 1) {
		return this[0] && this[0].getAttribute ? this[0].getAttribute(name) : undefined;
	}
	return this.each(function() {
		if(!this.setAttribute) return;
		if(value === null || value === undefined) this.removeAttribute(name);
		else this.setAttribute(name, value);
	});
};
$.fn.prop = function(name, value) {
	if(arguments.length === 1) return this[0] ? this[0][name] : undefined;
	return this.each(function() { this[name] = value; });
};
$.fn.data = function(key, value) {
	var name = 'data-' + String(key).replace(/[A-Z]/g, function(m) { return '-' + m.toLowerCase(); });
	if(arguments.length > 1) {
		return this.each(function() {
			if(value === null || value === undefined) {
				this.removeAttribute(name);
			} else {
				this.setAttribute(name, typeof value === 'object' ? JSON.stringify(value) : String(value));
			}
		});
	}
	var el = this[0];
	if(!el) return undefined;
	var v = el.getAttribute(name);
	if(v === null) return undefined;
	if(v === 'true') return true;
	if(v === 'false') return false;
	if(v === 'null') return null;
	if(/^-?\d+(\.\d+)?$/.test(v)) return Number(v);
	if(v.charAt(0) === '{' || v.charAt(0) === '[') {
		try { return JSON.parse(v); } catch(e) {}
	}
	return v;
};
$.fn.val = function(value) {
	if(arguments.length === 0) {
		var el = this[0];
		return el ? el.value : undefined;
	}
	return this.each(function() { this.value = value === null || value === undefined ? '' : value; });
};
$.fn.text = function(value) {
	if(arguments.length === 0) return this[0] ? this[0].textContent : '';
	return this.each(function() { this.textContent = value === null || value === undefined ? '' : value; });
};
$.fn.html = function(value) {
	if(arguments.length === 0) return this[0] ? this[0].innerHTML : '';
	return this.each(function() { this.innerHTML = value === null || value === undefined ? '' : value; });
};
$.fn.css = function(prop, value) {
	if(typeof prop === 'object') {
		for(var k in prop) {
			if(Object.prototype.hasOwnProperty.call(prop, k)) this.css(k, prop[k]);
		}
		return this;
	}
	var camel = prop.replace(/-([a-z])/g, function(m, c) { return c.toUpperCase(); });
	if(arguments.length === 1) {
		var el = this[0];
		if(!el) return undefined;
		if(el.style && el.style[camel] !== undefined && el.style[camel] !== '') return el.style[camel];
		return window.getComputedStyle(el).getPropertyValue(prop);
	}
	return this.each(function() {
		if(!this.style) return;
		var v = value;
		if(typeof v === 'number' && !unitless[camel]) v = v + 'px';
		this.style[camel] = v === null || v === undefined ? '' : v;
	});
};
function sizeGetter(el, dimension, outer) {
	if(el === window) return dimension === 'width' ? window.innerWidth : window.innerHeight;
	if(el === document) return dimension === 'width' ? document.documentElement.clientWidth : document.documentElement.clientHeight;
	var rect = el && el.getBoundingClientRect ? el.getBoundingClientRect() : {width: 0, height: 0};
	var val = dimension === 'width' ? rect.width : rect.height;
	if(!outer && el && window.getComputedStyle) {
		var st = window.getComputedStyle(el);
		val -= parseFloat(st.paddingLeft || 0) + parseFloat(st.paddingRight || 0);
		if(dimension === 'width') val -= parseFloat(st.borderLeftWidth || 0) + parseFloat(st.borderRightWidth || 0);
		else val -= parseFloat(st.borderTopWidth || 0) + parseFloat(st.borderBottomWidth || 0);
	}
	return Math.round(val || 0);
}
function sizeSetter(collection, dimension, value) {
	return collection.each(function() {
		if(!this.style) return;
		this.style[dimension] = typeof value === 'number' ? value + 'px' : value;
	});
}
$.fn.width = function(value) {
	if(arguments.length === 0) return sizeGetter(this[0], 'width', false);
	return sizeSetter(this, 'width', value);
};
$.fn.height = function(value) {
	if(arguments.length === 0) return sizeGetter(this[0], 'height', false);
	return sizeSetter(this, 'height', value);
};
$.fn.outerWidth = function() { return sizeGetter(this[0], 'width', true); };
$.fn.outerHeight = function() { return sizeGetter(this[0], 'height', true); };

$.fn.addClass = function(names) {
	var list = String(names || '').split(/\s+/).filter(Boolean);
	return this.each(function() {
		if(!this.classList) return;
		for(var i = 0; i < list.length; i++) this.classList.add(list[i]);
	});
};
$.fn.removeClass = function(names) {
	var list = String(names || '').split(/\s+/).filter(Boolean);
	return this.each(function() {
		if(!this.classList) return;
		for(var i = 0; i < list.length; i++) this.classList.remove(list[i]);
	});
};
$.fn.hasClass = function(name) {
	return !!(this[0] && this[0].classList && this[0].classList.contains(name));
};
$.fn.toggleClass = function(name, state) {
	var cls = String(name || '').split(/\s+/).filter(Boolean);
	return this.each(function() {
		if(!this.classList) return;
		for(var i = 0; i < cls.length; i++) {
			if(state === undefined) this.classList.toggle(cls[i]);
			else if(state) this.classList.add(cls[i]);
			else this.classList.remove(cls[i]);
		}
	});
};

/* ---------------- 显示与隐藏 ---------------- */

function showEl(el) {
	if(el.classList && el.classList.contains('collapse')) {
		el.classList.add('show');
		return;
	}
	if(el.classList && el.classList.contains('dropdown-menu')) {
		el.style.display = 'block';
		return;
	}
	if(el.style.display === 'none' || isHidden(el)) {
		el.style.display = '';
		if(isHidden(el)) el.style.display = defaultDisplay(el);
	}
}
function hideEl(el) {
	if(el.classList && el.classList.contains('collapse')) {
		el.classList.remove('show');
		return;
	}
	if(el.classList && el.classList.contains('dropdown-menu')) {
		el.style.display = 'none';
		return;
	}
	el.style.display = 'none';
}
$.fn.show = function() { return this.each(function() { showEl(this); }); };
$.fn.hide = function() { return this.each(function() { hideEl(this); }); };
$.fn.toggle = function() { return this.each(function() { if(isHidden(this)) showEl(this); else hideEl(this); }); };
$.fn.slideToggle = function() { return this.toggle(); };
$.fn.slideDown = function() { return this.show(); };
$.fn.slideUp = function() { return this.hide(); };

/* ---------------- DOM 操作 ---------------- */

function resolveNodes(content) {
	if(content instanceof Collection) return slice.call(content);
	if(typeof content === 'string') return parseHTML(content);
	if(isNode(content)) return [content];
	if(content && typeof content.length === 'number') return slice.call(content);
	return [];
}
$.fn.append = function(content) {
	var nodes = resolveNodes(content);
	return this.each(function() {
		if(!this.appendChild) return;
		if(typeof content === 'string') {
			this.insertAdjacentHTML('beforeend', content);
		} else {
			for(var i = 0; i < nodes.length; i++) this.appendChild(nodes[i]);
		}
	});
};
$.fn.appendTo = function(target) {
	var targets = $(target);
	for(var t = 0; t < targets.length; t++) {
		for(var i = 0; i < this.length; i++) targets[t].appendChild(this[i]);
	}
	return this;
};
$.fn.insertBefore = function(target) {
	var targets = $(target);
	var ref = targets[0];
	if(!ref || !ref.parentNode) return this;
	for(var i = 0; i < this.length; i++) ref.parentNode.insertBefore(this[i], ref);
	return this;
};
$.fn.insertAfter = function(target) {
	var targets = $(target);
	var ref = targets[0];
	if(!ref || !ref.parentNode) return this;
	for(var i = 0; i < this.length; i++) ref.parentNode.insertBefore(this[i], ref.nextSibling);
	return this;
};
$.fn.wrap = function(wrapper) {
	return this.each(function() {
		if(!this.parentNode) return;
		var nodes = typeof wrapper === 'string' ? parseHTML(wrapper) : resolveNodes(wrapper);
		if(!nodes.length) return;
		var w = nodes[0].cloneNode(true);
		this.parentNode.insertBefore(w, this);
		w.appendChild(this);
	});
};
$.fn.remove = function() {
	return this.each(function() {
		if(this.parentNode) this.parentNode.removeChild(this);
		if(this._uiEvents) {
			for(var i = 0; i < this._uiEvents.length; i++) {
				this.removeEventListener(this._uiEvents[i].type, this._uiEvents[i].wrapper, false);
			}
			this._uiEvents = null;
		}
	});
};
$.fn.empty = function() {
	return this.each(function() { this.innerHTML = ''; });
};
function copyFormState(src, dst) {
	if(src.nodeType !== 1 || dst.nodeType !== 1) return;
	var tag = src.tagName;
	if(tag === 'INPUT') {
		dst.value = src.value;
		dst.checked = src.checked;
	} else if(tag === 'TEXTAREA') {
		dst.value = src.value;
	} else if(tag === 'SELECT') {
		for(var i = 0; i < src.options.length; i++) {
			if(dst.options[i]) dst.options[i].selected = src.options[i].selected;
		}
	}
	var sc = src.children, dc = dst.children;
	if(sc && dc && sc.length === dc.length) {
		for(var j = 0; j < sc.length; j++) copyFormState(sc[j], dc[j]);
	}
}
$.fn.clone = function() {
	var r = [];
	this.each(function() {
		if(!this.cloneNode) return;
		var c = this.cloneNode(true);
		copyFormState(this, c);
		r.push(c);
	});
	return new Collection(r);
};

/* ---------------- 事件 ---------------- */

function normalizeEvent(e) {
	if(e.which === undefined) e.which = e.keyCode || 0;
}
function addEvent(el, type, selector, handler) {
	if(!el.addEventListener) return;
	if(!el._uiEvents) el._uiEvents = [];
	var wrapper = function(e) {
		normalizeEvent(e);
		if(selector) {
			var cur = e.target;
			while(cur && cur !== el) {
				if(isElement(cur) && matches(cur, selector)) {
					var res = handler.call(cur, e);
					if(res === false) {
						e.preventDefault();
						e.stopPropagation();
					}
					break;
				}
				cur = cur.parentNode;
			}
		} else {
			var res = handler.call(el, e);
			if(res === false) {
				e.preventDefault();
				e.stopPropagation();
			}
		}
	};
	el.addEventListener(type, wrapper, false);
	el._uiEvents.push({type: type, selector: selector || null, handler: handler, wrapper: wrapper});
}
$.fn.on = function(types, selector, handler) {
	if(typeof selector === 'function') {
		handler = selector;
		selector = null;
	}
	if(typeof handler !== 'function') return this;
	var list = String(types).split(/\s+/).filter(Boolean);
	return this.each(function() {
		for(var i = 0; i < list.length; i++) {
			var item = list[i];
			var pos = item.indexOf('.');
			addEvent(this, pos === -1 ? item : item.slice(0, pos), selector || null, handler);
		}
	});
};
$.fn.off = function(types, selector, handler) {
	if(typeof selector === 'function') {
		handler = selector;
		selector = null;
	}
	var list = types ? String(types).split(/\s+/).filter(Boolean) : null;
	return this.each(function() {
		if(!this._uiEvents) return;
		var remain = [];
		for(var i = 0; i < this._uiEvents.length; i++) {
			var ev = this._uiEvents[i];
			var typeOk = !list || list.some(function(t) { return t === ev.type || t.indexOf(ev.type + '.') === 0; });
			var selectorOk = selector === null || selector === undefined || selector === ev.selector;
			var handlerOk = !handler || handler === ev.handler;
			if(typeOk && selectorOk && handlerOk) {
				this.removeEventListener(ev.type, ev.wrapper, false);
			} else {
				remain.push(ev);
			}
		}
		this._uiEvents = remain;
	});
};
$.fn.trigger = function(type) {
	var name = String(type).split('.')[0];
	return this.each(function() {
		if(!this.dispatchEvent) return;
		if(name === 'click' && this.click) {
			this.click();
			return;
		}
		var ev = new Event(name, {bubbles: true, cancelable: true});
		this.dispatchEvent(ev);
		if(name === 'submit' && this.tagName === 'FORM' && !ev.defaultPrevented) {
			HTMLFormElement.prototype.submit.call(this);
		}
	});
};
$.fn.focus = function() {
	return this.each(function() { if(this.focus) this.focus(); });
};
$.fn.blur = function() {
	return this.each(function() { if(this.blur) this.blur(); });
};
$.fn.click = function(handler) {
	if(typeof handler === 'function') return this.on('click', handler);
	return this.trigger('click');
};
$.fn.submit = function(handler) {
	if(typeof handler === 'function') return this.on('submit', handler);
	return this.trigger('submit');
};
$.fn.keyup = function(handler) { return this.on('keyup', handler); };
$.fn.change = function(handler) { return this.on('change', handler); };

/* ---------------- 队列 ---------------- */

function dequeue(el) {
	if(el._uiRunning) return;
	var q = el._uiQueue;
	if(!q || !q.length) return;
	el._uiRunning = true;
	var fn = q[0];
	var called = false;
	var next = function() {
		if(called) return;
		called = true;
		q.shift();
		el._uiRunning = false;
		dequeue(el);
	};
	fn.call($(el), next);
}
$.fn.queue = function(fn) {
	return this.each(function() {
		if(!this._uiQueue) this._uiQueue = [];
		this._uiQueue.push(fn);
		dequeue(this);
	});
};
$.fn.delay = function(ms) {
	return this.queue(function(next) { window.setTimeout(next, ms || 0); });
};

/* ---------------- 表单序列化 ---------------- */

$.fn.serializeArray = function() {
	var r = [];
	this.each(function() {
		var els = this.elements ? slice.call(this.elements) : (isElement(this) && matches(this, 'input,select,textarea') ? [this] : []);
		for(var i = 0; i < els.length; i++) {
			var el = els[i];
			if(!el.name || el.disabled) continue;
			var type = (el.type || '').toLowerCase();
			if(type === 'submit' || type === 'button' || type === 'image' || type === 'reset' || type === 'file') continue;
			if((type === 'checkbox' || type === 'radio') && !el.checked) continue;
			if(el.tagName === 'SELECT') {
				if(el.multiple) {
					for(var j = 0; j < el.options.length; j++) {
						if(el.options[j].selected) r.push({name: el.name, value: el.options[j].value});
					}
				} else {
					r.push({name: el.name, value: el.value});
				}
			} else {
				r.push({name: el.name, value: el.value});
			}
		}
	});
	return r;
};
function encodePair(k, v) {
	return encodeURIComponent(k).replace(/%20/g, '+') + '=' + encodeURIComponent(v === null || v === undefined ? '' : v).replace(/%20/g, '+');
}
$.fn.serialize = function() {
	return this.serializeArray().map(function(item) { return encodePair(item.name, item.value); }).join('&');
};
$.fn.serializeObject = function() {
	var json = {}, push_counters = {};
	var patterns = {
		validate: /^[a-zA-Z][a-zA-Z0-9_]*(?:\[(?:\d*|[a-zA-Z0-9_]+)\])*$/,
		key: /[a-zA-Z0-9_]+|(?=\[\])/g,
		push: /^$/,
		fixed: /^\d+$/,
		named: /^[a-zA-Z0-9_]+$/
	};
	function build(base, key, value) {
		base[key] = value;
		return base;
	}
	function push_counter(key) {
		if(push_counters[key] === undefined) push_counters[key] = 0;
		return push_counters[key]++;
	}
	$.each(this.serializeArray(), function() {
		if(!patterns.validate.test(this.name)) return;
		var keys = this.name.match(patterns.key);
		var merge = this.value;
		var reverse_key = this.name;
		var k;
		while((k = keys.pop()) !== undefined) {
			reverse_key = reverse_key.replace(new RegExp('\\[' + k + '\\]$'), '');
			if(k.match(patterns.push)) {
				merge = build([], push_counter(reverse_key), merge);
			} else if(k.match(patterns.fixed)) {
				merge = build([], k, merge);
			} else if(k.match(patterns.named)) {
				merge = build({}, k, merge);
			}
		}
		json = $.extend(true, json, merge);
	});
	return json;
};

/* ---------------- 按钮、校验、表单辅助 ---------------- */

/*
 * 表单控件取值/赋值：$select.checked(1)、$checkbox.checked([2,3])、$radio.checked()
 */
$.fn.checked = function(v) {
	if(v !== undefined) {
		var values = Array.isArray(v) ? v.map(function(vv) { return vv + ''; }) : [v + ''];
		return this.each(function() {
			var tag = this.tagName.toLowerCase();
			if(tag === 'select') {
				var found = false;
				$(this).find('option').each(function() {
					var on = values.indexOf(this.value) !== -1;
					this.selected = on;
					if(on) found = true;
				});
				if(!found && !this.multiple && this.options.length) this.options[0].selected = true;
			} else if(tag === 'input' && (this.type === 'checkbox' || this.type === 'radio')) {
				this.checked = values.indexOf(this.value) !== -1;
			}
		});
	}
	if(this.length === 0) return [];
	var first = this[0];
	var isselect = first.tagName.toLowerCase() === 'select';
	var tagtype = isselect ? 'select' : String(first.type || '').toLowerCase();
	var r = (tagtype === 'checkbox' || (isselect && first.multiple)) ? [] : '';
	for(var i = 0; i < this.length; i++) {
		var tag = this[i];
		if(tagtype === 'select') {
			if(tag.multiple) {
				for(var j = 0; j < tag.options.length; j++) {
					if(tag.options[j].selected) r.push(tag.options[j].value);
				}
				return r;
			}
			return tag.value;
		} else if(tagtype === 'checkbox') {
			if(tag.checked) r.push(tag.value);
		} else if(tagtype === 'radio') {
			if(tag.checked) return tag.value;
		}
	}
	return r;
};

// 支持 jsubmit.button('loading').delay(1000).button('reset')
$.fn.button = function(status) {
	return this.each(function() {
		var jthis = $(this);
		jthis.queue(function(next) {
			if(status === 'loading') {
				var loading_text = jthis.attr('loading-text') || jthis.attr('data-loading-text');
				jthis.prop('disabled', true).addClass('disabled').attr('default-text', jthis.text());
				if(loading_text !== null && loading_text !== undefined) jthis.html(loading_text);
			} else if(status === 'disabled') {
				jthis.prop('disabled', true).addClass('disabled');
			} else if(status === 'enable') {
				jthis.prop('disabled', false).removeClass('disabled');
			} else if(status === 'reset') {
				jthis.prop('disabled', false).removeClass('disabled');
				var default_text = jthis.attr('default-text');
				if(default_text !== null) jthis.text(default_text);
			} else {
				jthis.text(status);
			}
			next();
		});
	});
};

$.fn.location = function(href) {
	return this.queue(function(next) {
		if(!href) window.location.reload();
		else window.location = href;
		next();
	});
};

// 在控件上标记错误：优先写入同级 .invalid-feedback，否则用 tooltip 显示
$.fn.alert = function(message) {
	return this.each(function() {
		var jthis = $(this);
		jthis.closest('.form-group').addClass('has-danger');
		jthis.addClass('form-control-danger is-invalid');
		var jfeedback = jthis.siblings('.invalid-feedback');
		if(jfeedback.length) {
			jfeedback.text(message);
		} else {
			jthis.attr('data-original-title', message).attr('title', message).tooltip('show');
		}
	});
};

$.fn.attr_name_index = function(rowid) {
	return this.each(function() {
		var jthis = $(this);
		var name = jthis.attr('name');
		if(!name) return;
		name = name.replace(/\[(\d*)\]/, function(all, oldid) {
			var newid = rowid === undefined ? xn.intval(oldid) + 1 : rowid;
			return '[' + newid + ']';
		});
		jthis.attr('name', name);
	});
};

// 重置表单的校验与按钮状态（不清空字段值）
$.fn.reset = function() {
	return this.each(function() {
		var jform = $(this);
		jform.find('button[type="submit"], input[type="submit"]').button('reset');
		jform.find('input,textarea,select').tooltip('dispose');
		jform.find('.is-invalid').removeClass('is-invalid');
		jform.find('.has-danger').removeClass('has-danger');
		jform.find('.form-control-danger').removeClass('form-control-danger');
		jform.find('.invalid-feedback').text('');
	});
};

// 补全相对图片/链接地址，代替 <base href>
$.fn.base_href = function(base) {
	function replace_url(url) {
		return /^https?:\/\//i.test(url) ? url : base + url;
	}
	this.find('img').each(function() {
		var jthis = $(this);
		var src = jthis.attr('src');
		if(src) jthis.attr('src', replace_url(src));
	});
	this.find('a').each(function() {
		var jthis = $(this);
		var href = jthis.attr('href');
		if(href) jthis.attr('href', replace_url(href));
	});
	return this;
};

// 图片文件控件选中后缩略为 base64 并写入隐藏域（name 与原控件相同）
$.fn.base64_encode_file = function(width, height, action) {
	action = action || 'thumb';
	var jform = $(this);
	var jsubmit = jform.find('button[type="submit"], input[type="submit"]');
	jform.on('change', 'input[type="file"]', function(e) {
		var jfile = $(this);
		var jassoc = jfile.data('assoc') ? $('#' + jfile.data('assoc')) : null;
		var obj = e.target;
		jsubmit.button('disabled');
		var jhidden = $('<input type="hidden" name="' + obj.name + '" />').appendTo(jform);
		obj.name = '';
		var reader = new FileReader();
		reader.onload = function() {
			var result = this.result;
			if(width && height && result.indexOf('data:image') === 0) {
				xn.image_resize(result, function(code, message) {
					if(code == 0) {
						if(jassoc) jassoc.attr('src', message.data);
						jhidden.val(message.data);
					} else {
						$.alert(message);
					}
					jsubmit.button('reset');
				}, {width: width, height: height, action: action});
			} else {
				if(jassoc) jassoc.attr('src', result);
				jhidden.val(result);
				jsubmit.button('reset');
			}
		};
		reader.readAsDataURL(obj.files[0]);
	});
};

/* ---------------- 通用工具函数 ---------------- */

$.each = function(obj, fn) {
	if(!obj) return obj;
	if(typeof obj.length === 'number' && typeof obj !== 'function') {
		for(var i = 0; i < obj.length; i++) {
			if(fn.call(obj[i], i, obj[i]) === false) break;
		}
	} else {
		for(var k in obj) {
			if(Object.prototype.hasOwnProperty.call(obj, k) && fn.call(obj[k], k, obj[k]) === false) break;
		}
	}
	return obj;
};
$.inArray = function(value, array) {
	return array && array.indexOf ? array.indexOf(value) : -1;
};
$.trim = function(s) {
	return s === null || s === undefined ? '' : String(s).trim();
};
$.isFunction = function(v) { return typeof v === 'function'; };
$.isPlainObject = function(v) {
	if(!v || typeof v !== 'object') return false;
	var proto = Object.getPrototypeOf(v);
	return proto === null || Object.getPrototypeOf(proto) === null;
};
$.extend = function() {
	var deep = false, i = 0;
	var args = arguments;
	if(typeof args[0] === 'boolean') { deep = args[0]; i = 1; }
	var target = args[i] || {};
	i++;
	for(; i < args.length; i++) {
		var src = args[i];
		if(src === null || src === undefined) continue;
		for(var k in src) {
			if(!Object.prototype.hasOwnProperty.call(src, k)) continue;
			var v = src[k];
			if(deep && v && (Array.isArray(v) || $.isPlainObject(v))) {
				var base = target[k];
				if(Array.isArray(v)) base = Array.isArray(base) ? base : [];
				else base = $.isPlainObject(base) ? base : {};
				target[k] = $.extend(true, base, v);
			} else if(v !== undefined) {
				target[k] = v;
			}
		}
	}
	return target;
};
$.param = function(data) {
	if(typeof data === 'string') return data;
	var out = [];
	function add(value, key) {
		if(value === null || value === undefined) value = '';
		if(Array.isArray(value)) {
			for(var i = 0; i < value.length; i++) add(value[i], key + '[' + i + ']');
		} else if(typeof value === 'object' && !(value instanceof Date)) {
			for(var k in value) {
				if(Object.prototype.hasOwnProperty.call(value, k)) add(value[k], key ? key + '[' + k + ']' : k);
			}
		} else {
			out.push(encodePair(key, value));
		}
	}
	for(var k in data) {
		if(Object.prototype.hasOwnProperty.call(data, k)) add(data[k], k);
	}
	return out.join('&');
};

// 串行执行异步任务：func(index, next)
$.each_sync = function(array, func, callback) {
	var i = 0;
	function next() {
		if(i >= array.length) {
			if(callback) callback(null, 'complete');
			return;
		}
		func(i++, next);
	}
	next();
};

/* ---------------- AJAX ---------------- */

function httpRequest(method, url, data, callback, opts) {
	opts = opts || {};
	var xhr = new XMLHttpRequest();
	xhr.open(method, url, true);
	if(opts.timeout) xhr.timeout = opts.timeout;
	xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
	if(method === 'POST') xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
	if(typeof window.csrf_token === 'string' && window.csrf_token) xhr.setRequestHeader('X-CSRF-Token', window.csrf_token);
	if(opts.progress && xhr.upload) {
		xhr.upload.onprogress = function(e) {
			if(e.lengthComputable) opts.progress(e.loaded / e.total * 100);
		};
	}
	var done = false;
	function finish(err, type) {
		if(done) return;
		done = true;
		callback(err, xhr.responseText || '', xhr, type);
	}
	xhr.onload = function() {
		if(done) return;
		done = true;
		callback(xhr.status >= 200 && xhr.status < 300 ? 0 : -1, xhr.responseText || '', xhr, xhr.status >= 200 && xhr.status < 300 ? 'success' : 'error');
	};
	xhr.onerror = function() { finish(-1, 'error'); };
	xhr.ontimeout = function() { finish(-1, 'timeout'); };
	xhr.onabort = function() { finish(-1, 'abort'); };
	xhr.send(data === null || data === undefined ? null : data);
	return xhr;
}
function xhrError(xhr, type) {
	var code = (xhr.status == 403 || xhr.status == 404 || (type !== 'error' && type !== 'abort')) ? -1000 : -1001;
	return [code, 'xhr.responseText:' + (xhr.responseText || '') + ', type:' + type];
}

$.xget = function(url, callback, retry) {
	retry = retry || 1;
	httpRequest('GET', url, null, function(err, raw, xhr, type) {
		if(err !== 0) {
			if(retry > 1) return $.xget(url, callback, retry - 1);
			var e = xhrError(xhr, type);
			return callback(e[0], e[1]);
		}
		if(!raw) return callback(-100, 'Server Response Empty!');
		var s;
		try {
			s = JSON.parse(raw);
		} catch(e) {
			return callback(-101, raw);
		}
		if(s === null || typeof s !== 'object') return callback(-102, raw);
		if(s.code === undefined) {
			return $.isPlainObject(s) ? callback(0, s) : callback(-102, raw);
		}
		return callback(s.code, s.message);
	}, {timeout: 15000});
};

$.xpost = function(url, postdata, callback, progress_callback) {
	if(typeof postdata === 'function') {
		callback = postdata;
		postdata = null;
	}
	var body = null;
	if(postdata !== null && postdata !== undefined) {
		body = typeof postdata === 'string' ? postdata : $.param(postdata);
	}
	httpRequest('POST', url, body, function(err, raw, xhr, type) {
		if(err !== 0) {
			var e = xhrError(xhr, type);
			return callback(e[0], e[1]);
		}
		if(!raw) return callback(-1, 'Server Response Empty!');
		var s;
		try {
			s = JSON.parse(raw);
		} catch(e) {
			return callback(-1, 'Server Response Not JSON：' + raw);
		}
		if(!s || s.code === undefined) return callback(-1, 'Server Response Not JSON：' + raw);
		return callback(s.code, s.message);
	}, {timeout: 6000000, progress: progress_callback});
};

/* ---------------- 动态脚本/样式加载 ---------------- */

$.required = [];
$.require = function() {
	var args = slice.call(arguments);
	if(Array.isArray(args[0])) {
		var arr = args[0].slice();
		if(typeof args[1] === 'function') arr.push(args[1]);
		args = arr;
	}
	var i = 0;
	function next() {
		while(i < args.length) {
			var item = args[i++];
			if(typeof item === 'string') {
				if($.required.indexOf(item) !== -1) continue;
				$.required.push(item);
				var script = document.createElement('script');
				script.onload = script.onerror = function() { next(); };
				script.src = item;
				document.head.appendChild(script);
				return;
			}
			if(typeof item === 'function') item();
		}
	}
	next();
};
$.require_css = function(filename) {
	var links = document.getElementsByTagName('link');
	for(var i = 0; i < links.length; i++) {
		if(links[i].href && links[i].href.indexOf(filename) !== -1) return;
	}
	var link = document.createElement('link');
	link.rel = 'stylesheet';
	link.href = filename;
	document.head.appendChild(link);
};

/* ---------------- 弹窗、提示、下拉、折叠 ---------------- */

function showModal(el) {
	if(!el) return;
	document.body.classList.add('modal-open');
	el.style.display = 'flex';
	el.classList.add('show');
	if(!el._uiModalBound) {
		el._uiModalBound = true;
		el.addEventListener('click', function(e) {
			if(e.target === el) { disposeModal(el); return; }
			var dismiss = e.target.closest ? e.target.closest('[data-dismiss="modal"]') : null;
			if(dismiss) {
				e.preventDefault();
				disposeModal(el);
			}
		});
	}
	if(!el._uiKeyHandler) {
		el._uiKeyHandler = function(e) {
			if(e.key === 'Escape' || e.keyCode === 27) disposeModal(el);
		};
		document.addEventListener('keydown', el._uiKeyHandler);
	}
}
function hideModal(el) {
	if(!el) return;
	el.classList.remove('show');
	el.style.display = 'none';
	if(el._uiKeyHandler) {
		document.removeEventListener('keydown', el._uiKeyHandler);
		el._uiKeyHandler = null;
	}
	if(!document.querySelector('.modal.show')) document.body.classList.remove('modal-open');
}
function disposeModal(el) {
	hideModal(el);
	if(el && el.parentNode) el.parentNode.removeChild(el);
}
$.fn.modal = function(action) {
	return this.each(function() {
		if(action === 'show') showModal(this);
		else if(action === 'hide') hideModal(this);
		else if(action === 'dispose') disposeModal(this);
	});
};

function showTooltip(el) {
	hideTooltip(el);
	var text = el.getAttribute('data-original-title') || el.getAttribute('title') || '';
	if(!text || !document.body) return;
	var tip = document.createElement('div');
	tip.className = 'ui-tooltip';
	tip.textContent = text;
	document.body.appendChild(tip);
	var rect = el.getBoundingClientRect();
	var left = rect.left + (rect.width - tip.offsetWidth) / 2;
	left = Math.max(4, Math.min(left, window.innerWidth - tip.offsetWidth - 4));
	var top = rect.top - tip.offsetHeight - 6;
	if(top < 4) top = rect.bottom + 6;
	tip.style.left = left + 'px';
	tip.style.top = top + 'px';
	el._uiTooltip = tip;
}
function hideTooltip(el) {
	if(el && el._uiTooltip) {
		if(el._uiTooltip.parentNode) el._uiTooltip.parentNode.removeChild(el._uiTooltip);
		el._uiTooltip = null;
	}
}
$.fn.tooltip = function(action) {
	return this.each(function() {
		if(action === 'show') showTooltip(this);
		else if(action === 'dispose') hideTooltip(this);
	});
};

function buildModalHtml(size, footerHtml) {
	var s = '<div class="modal" tabindex="-1" role="dialog">';
	s += '<div class="modal-dialog modal-' + (size || 'md') + '">';
	s += '<div class="modal-content">';
	s += '<div class="modal-header"><h5 class="modal-title"></h5><button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button></div>';
	s += '<div class="modal-body"></div>';
	if(footerHtml) s += '<div class="modal-footer">' + footerHtml + '</div>';
	s += '</div></div></div>';
	return s;
}
$.alert = function(subject, timeout, options) {
	options = options || {};
	var footer = '<button type="button" class="btn btn-secondary" data-dismiss="modal">' + lang_text('close', 'Close') + '</button>';
	var jmodal = $(buildModalHtml(options.size, footer)).appendTo(document.body);
	jmodal.find('.modal-title').text(lang_text('tips_title', ''));
	jmodal.find('.modal-body').text(subject === null || subject === undefined ? '' : subject);
	jmodal.modal('show');
	if(timeout !== undefined && timeout >= 0) {
		window.setTimeout(function() { jmodal.modal('dispose'); }, timeout * 1000);
	}
	return jmodal;
};

$.confirm = function(subject, ok_callback, options) {
	options = options || {};
	var title = options.body ? subject : lang_text('confirm_title', 'Confirm') + '：';
	var footer = '<button type="button" class="btn btn-primary">' + lang_text('confirm', 'OK') + '</button>'
		+ '<button type="button" class="btn btn-secondary" data-dismiss="modal">' + lang_text('close', 'Close') + '</button>';
	var jmodal = $(buildModalHtml(options.size, footer)).appendTo(document.body);
	jmodal.find('.modal-title').text(title);
	var jbody = jmodal.find('.modal-body');
	if(options.body) {
		jbody.append(options.body);
	} else {
		jbody.append($('<p></p>').text(subject === null || subject === undefined ? '' : subject));
	}
	jmodal.find('.modal-footer .btn-primary').on('click', function() {
		jmodal.modal('dispose');
		if(ok_callback) ok_callback();
	});
	jmodal.modal('show');
	return jmodal;
};

xn.get_loaded_script = function() {
	var arr = [];
	var list = document.querySelectorAll('script[src]');
	for(var i = 0; i < list.length; i++) arr.push(list[i].getAttribute('src'));
	return arr;
};
xn.get_stylesheet_link = function(s) {
	var arr = [];
	var r = String(s).match(/<link[^>]*?href=\s*"([^"]+)"[^>]*>/ig);
	if(!r) return arr;
	for(var i = 0; i < r.length; i++) {
		var r2 = r[i].match(/<link[^>]*?href=\s*"([^"]+)"[^>]*>/i);
		if(r2) arr.push(r2[1]);
	}
	return arr;
};
xn.get_script_src = function(s) {
	var arr = [];
	var r = String(s).match(/<script[^>]*?src=\s*"([^"]+)"[^>]*><\/script>/ig);
	if(!r) return arr;
	for(var i = 0; i < r.length; i++) {
		var r2 = r[i].match(/<script[^>]*?src=\s*"([^"]+)"[^>]*><\/script>/i);
		if(r2) arr.push(r2[1]);
	}
	return arr;
};
xn.get_script_section = function(s) {
	var arr = String(s).match(/<script[^>]+ajax-eval="true"[^>]*>([\s\S]+?)<\/script>/ig);
	return arr || [];
};
xn.strip_script_src = function(s) {
	return String(s).replace(/<script[^>]*?src=\s*"([^"]+)"[^>]*><\/script>/ig, '');
};
xn.strip_script_section = function(s) {
	return String(s).replace(/<script([^>]*)>([\s\S]+?)<\/script>/ig, '');
};
xn.strip_stylesheet_link = function(s) {
	return String(s).replace(/<link[^>]*?href=\s*"([^"]+)"[^>]*>/ig, '');
};
xn.eval_script = function(arr, args) {
	if(!arr) return;
	for(var i = 0; i < arr.length; i++) {
		var code = arr[i].replace(/<script([^>]*)>([\s\S]+?)<\/script>/i, '$2');
		window.__xn_args = args || {};
		var script = document.createElement('script');
		script.textContent = '(function(args){\n' + code + '\n})(window.__xn_args);';
		document.head.appendChild(script);
		if(script.parentNode) script.parentNode.removeChild(script);
		delete window.__xn_args;
	}
};
xn.eval_stylesheet = function(arr) {
	if(!arr) return;
	for(var i = 0; i < arr.length; i++) $.require_css(arr[i]);
};
xn.get_title_body_script_css = function(s) {
	s = $.trim(s);
	var title = '', body = '';
	var script_sections = xn.get_script_section(s);
	var stylesheet_links = xn.get_stylesheet_link(s);
	var loaded = xn.get_loaded_script();
	var script_srcs = xn.get_script_src(s).filter(function(x) { return loaded.indexOf(x) === -1; });
	s = xn.strip_script_src(s);
	s = xn.strip_script_section(s);
	s = xn.strip_stylesheet_link(s);
	var r = s.match(/<title>([^<]+?)<\/title>/i);
	if(r && r[1]) title = r[1];
	r = s.match(/<body[^>]*>([\s\S]+?)<\/body>/i);
	if(r && r[1]) body = r[1];
	var jtmp = $('<div>' + body + '</div>');
	var t = jtmp.find('div.ajax-body');
	if(t.length === 0) t = jtmp.find('#body');
	if(t.length > 0) body = t.html();
	if(!body) body = s;
	if(body.indexOf('<meta ') !== -1) {
		console.log('加载的数据有问题：body: %s: ', body);
		body = '';
	}
	jtmp.remove();
	return {title: title, body: body, script_sections: script_sections, script_srcs: script_srcs, stylesheet_links: stylesheet_links};
};
$.ajax_modal = function(url, title, size, callback, arg) {
	var jmodal = $.alert('正在加载...', -1, {size: size});
	jmodal.find('.modal-title').text(title || '');
	$.xget(url, function(code, message) {
		if(code == -101) {
			var r = xn.get_title_body_script_css(message);
			jmodal.find('.modal-body').html(r.body);
			jmodal.find('.modal-footer').hide();
		} else {
			jmodal.find('.modal-body').text(message === undefined || message === null ? '' : message);
			return;
		}
		xn.eval_stylesheet(r.stylesheet_links);
		jmodal.script_sections = r.script_sections;
		if(r.script_srcs.length > 0) {
			$.require(r.script_srcs, function() {
				xn.eval_script(r.script_sections, {jmodal: jmodal, callback: callback, arg: arg});
			});
		} else {
			xn.eval_script(r.script_sections, {jmodal: jmodal, callback: callback, arg: arg});
		}
	});
	return jmodal;
};

// 点击空白处关闭下拉
document.addEventListener('click', function(e) {
	var toggle = e.target.closest ? e.target.closest('[data-toggle]') : null;
	if(!toggle) {
		var opened = document.querySelectorAll('.dropdown.show');
		for(var i = 0; i < opened.length; i++) opened[i].classList.remove('show');
		return;
	}
	var type = toggle.getAttribute('data-toggle');
	if(type === 'dropdown') {
		e.preventDefault();
		var parent = toggle.closest('.dropdown');
		var isOpen = parent && parent.classList.contains('show');
		var list = document.querySelectorAll('.dropdown.show');
		for(var j = 0; j < list.length; j++) list[j].classList.remove('show');
		if(parent && !isOpen) parent.classList.add('show');
	} else if(type === 'collapse') {
		e.preventDefault();
		var sel = toggle.getAttribute('data-target');
		var box = sel ? document.querySelector(sel) : null;
		if(!box) return;
		var expand = !box.classList.contains('show');
		if(expand) box.classList.add('show'); else box.classList.remove('show');
		toggle.setAttribute('aria-expanded', expand ? 'true' : 'false');
	}
});

// data-modal-* 弹窗入口
document.addEventListener('click', function(e) {
	var trigger = e.target.closest ? e.target.closest('[data-modal-title]') : null;
	if(!trigger) return;
	var url = trigger.getAttribute('data-modal-url') || trigger.getAttribute('href');
	var title = trigger.getAttribute('data-modal-title');
	var arg = trigger.getAttribute('data-modal-arg');
	var callbackName = trigger.getAttribute('data-modal-callback');
	var size = trigger.getAttribute('data-modal-size');
	var callback = callbackName && window[callbackName] ? window[callbackName] : null;
	e.preventDefault();
	if(trigger.ajax_modal) trigger.ajax_modal.modal('dispose');
	trigger.ajax_modal = $.ajax_modal(url, title, size, callback, arg);
});

// 自定义文件控件：选中后显示文件名
document.addEventListener('change', function(e) {
	var target = e.target;
	if(!target || !target.matches || !target.matches('.custom-file-input') || !target.files) return;
	var label = target.parentNode ? target.parentNode.querySelector('.custom-file-label') : null;
	if(!label) return;
	var names = [];
	for(var i = 0; i < target.files.length; i++) names.push(target.files[i].name);
	if(names.length) label.textContent = names.join(', ');
});

})(window, document);
