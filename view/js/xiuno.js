/*
 * xiuno.js — xn 命名空间工具函数：字符串/数字/URL 辅助、图片缩放与上传。
 * 依赖 ui.js 提供的 $.xpost、$.alert。
 */
(function(window, document) {
'use strict';

window.xn = window.xn || {};
var xn = window.xn;

xn.options = {
	water_image_url: 'view/img/water-small.png'
};

xn.htmlspecialchars = function(s) {
	return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
};

xn.urlencode = function(s) {
	s = encodeURIComponent(s);
	return s.replace(/_/g, '%5f').replace(/-/g, '%2d').replace(/\./g, '%2e').replace(/~/g, '%7e')
		.replace(/!/g, '%21').replace(/\*/g, '%2a').replace(/\(/g, '%28').replace(/\)/g, '%29').replace(/'/g, '%27').replace(/%/g, '_');
};

xn.urldecode = function(s) {
	var raw = String(s);
	try {
		return decodeURIComponent(raw.replace(/_/g, '%'));
	} catch(e) {
		return raw;
	}
};

xn.strtolower = function(s) {
	return String(s).toLowerCase();
};

xn.intval = function(s) {
	var i = parseInt(s, 10);
	return isNaN(i) ? 0 : i;
};

xn.empty = function(s) {
	if(s == '0' || !s) return true;
	if(Array.isArray(s)) return s.length === 0;
	if(typeof s === 'object') return Object.keys(s).length === 0;
	return false;
};

xn.is_number = function(v) {
	return typeof v === 'number' ? isFinite(v) : /^-?\d+$/.test(v);
};

// 模拟服务端 url() 函数：u 如 'thread-1'，按 url_rewrite_on 生成 0/1/2/3 四种形式
xn.url = function(u, url_rewrite) {
	var on = window.url_rewrite_on || url_rewrite;
	var pos = u.lastIndexOf('/');
	var path = pos === -1 ? '' : u.slice(0, pos + 1);
	var query = pos === -1 ? u : u.slice(pos + 1);
	var r = '';
	if(!on) {
		r = path + '?' + query + '.htm';
	} else if(on == 1) {
		r = path + query + '.htm';
	} else if(on == 2) {
		r = path + '?' + query.replace(/-/g, '/');
	} else if(on == 3) {
		r = path + query.replace(/-/g, '/');
	}
	return r;
};

// 从 change / paste / drop 事件对象中取出文件列表
xn.get_files_from_event = function(e) {
	if(e.type == 'change' && e.target && e.target.files && e.target.files.length > 0) return e.target.files;
	if(e.type == 'paste') return e.clipboardData && e.clipboardData.items ? e.clipboardData.items : null;
	return e.dataTransfer && e.dataTransfer.files ? e.dataTransfer.files : null;
};

// 解析 JPEG EXIF orientation，非 JPEG 或无 EXIF 时返回 1
function image_orientation(data) {
	try {
		var parts = String(data).split(',');
		if(parts.length < 2) return 1;
		var bstr = atob(parts[1]);
		var len = bstr.length;
		var buf = new Uint8Array(len);
		for(var i = 0; i < len; i++) buf[i] = bstr.charCodeAt(i);
		var view = new DataView(buf.buffer);
		if(view.byteLength < 4 || view.getUint16(0, false) !== 0xFFD8) return 1;
		var offset = 2;
		while(offset + 4 <= view.byteLength) {
			var marker = view.getUint16(offset, false);
			offset += 2;
			if(marker === 0xFFE1) {
				if(offset + 2 > view.byteLength || view.getUint32(offset + 2, false) !== 0x45786966) return 1;
				var tiff = offset + 8;
				if(tiff + 8 > view.byteLength) return 1;
				var little = view.getUint16(tiff, false) === 0x4949;
				var ifd = tiff + view.getUint32(tiff + 4, little);
				if(ifd + 2 > view.byteLength) return 1;
				var count = view.getUint16(ifd, little);
				for(var j = 0; j < count; j++) {
					var entry = ifd + 2 + j * 12;
					if(entry + 10 > view.byteLength) break;
					if(view.getUint16(entry, little) === 0x0112) return view.getUint16(entry + 8, little);
				}
				return 1;
			}
			if((marker & 0xFF00) !== 0xFF00) break;
			if(offset + 2 > view.byteLength) break;
			offset += view.getUint16(offset, false);
		}
	} catch(e) {}
	return 1;
}

// 按 EXIF orientation 摆正图片，返回可绘制的 Image 或 canvas
function oriented_image(img, orientation) {
	if(!orientation || orientation < 2 || orientation > 8) return img;
	var canvas = document.createElement('canvas');
	var swap = orientation >= 5;
	canvas.width = swap ? img.height : img.width;
	canvas.height = swap ? img.width : img.height;
	var ctx = canvas.getContext('2d');
	switch(orientation) {
		case 2: ctx.translate(canvas.width, 0); ctx.scale(-1, 1); break;
		case 3: ctx.translate(canvas.width, canvas.height); ctx.rotate(Math.PI); break;
		case 4: ctx.translate(0, canvas.height); ctx.scale(1, -1); break;
		case 5: ctx.setTransform(0, 1, 1, 0, 0, 0); break;
		case 6: ctx.translate(canvas.width, 0); ctx.rotate(Math.PI / 2); break;
		case 7: ctx.setTransform(0, -1, -1, 0, canvas.width, canvas.height); break;
		case 8: ctx.translate(0, canvas.height); ctx.rotate(-Math.PI / 2); break;
	}
	ctx.drawImage(img, 0, 0);
	return canvas;
}

function load_image(src, callback) {
	if(!src) return callback(null);
	var img = new Image();
	img.onload = function() { callback(img); };
	img.onerror = function() { callback(null); };
	img.src = src;
}

/*
 * 等比缩略（thumb）或居中裁剪（clip）图片，输出 PNG base64。
 * callback(code, {width, height, data})，options: width, height, action, water_image_url
 */
xn.image_resize = function(base64_data, callback, options) {
	options = options || {};
	var thumb_width = options.width || 2560;
	var thumb_height = options.height || 4960;
	var action = options.action || 'thumb';
	if(thumb_width < 1) return callback(-1, '缩略图宽度不能小于 1');
	if(typeof base64_data !== 'string' || base64_data.indexOf('data:image') !== 0) {
		return callback(-1, '传入的 base64 数据有问题');
	}

	var img = new Image();
	img.onload = function() {
		if(base64_data.indexOf('data:image/gif') === 0) {
			return callback(0, {width: img.width, height: img.height, data: base64_data});
		}
		var src = oriented_image(img, image_orientation(base64_data));
		var sw = src.width, sh = src.height;
		var canvas = document.createElement('canvas');
		var ctx = null;
		var dw = 0, dh = 0;
		if(action == 'clip') {
			if(sw <= thumb_width && sh <= thumb_height) {
				dw = sw; dh = sh;
				canvas.width = dw; canvas.height = dh;
				canvas.getContext('2d').drawImage(src, 0, 0);
			} else {
				dw = thumb_width; dh = thumb_height;
				canvas.width = dw; canvas.height = dh;
				var scale = sw / sh > dw / dh ? dh / sh : dw / sw;
				var w = Math.ceil(sw * scale), h = Math.ceil(sh * scale);
				ctx = canvas.getContext('2d');
				ctx.drawImage(src, (dw - w) / 2, (dh - h) / 2, w, h);
			}
		} else {
			if(sw <= thumb_width && sh <= thumb_height) {
				dw = sw; dh = sh;
			} else if(sw / sh > thumb_width / thumb_height) {
				dw = thumb_width; dh = Math.ceil(sh * thumb_width / sw);
			} else {
				dh = thumb_height; dw = Math.ceil(sw * thumb_height / sh);
			}
			canvas.width = dw; canvas.height = dh;
			ctx = canvas.getContext('2d');
			ctx.drawImage(src, 0, 0, dw, dh);
		}
		load_image(options.water_image_url || xn.options.water_image_url, function(water) {
			var c = ctx || canvas.getContext('2d');
			if(water && dw > 400 && dw > water.width && water.width > 4) {
				c.globalAlpha = 0.3;
				c.drawImage(water, dw - water.width - 16, dh - water.height - 16);
				c.globalAlpha = 1;
			}
			callback(0, {width: dw, height: dh, data: canvas.toDataURL('image/png')});
		});
	};
	img.onerror = function() {
		callback(-1, '图片加载失败');
	};
	img.src = base64_data;
};

/*
 * 上传文件：图片先按 postdata 的宽高/裁剪参数转为 base64，再连同 postdata 一起 POST。
 * complete_callback(code, message)；progress_callback(percent)；thumb_callback(base64)
 */
xn.upload_file = function(file, upload_url, postdata, complete_callback, progress_callback, thumb_callback) {
	postdata = postdata || {};
	postdata.width = postdata.width || 2560;
	postdata.height = postdata.height || 4960;

	var upload = function(base64_data) {
		if(thumb_callback) thumb_callback(base64_data);
		var is_image = typeof base64_data === 'string' && base64_data.indexOf('data:image') === 0;
		var filename = file && file.name ? file.name : (is_image && file && file.type == 'image/png' ? 'capture.png' : (is_image ? 'capture.jpg' : ''));
		var send = function(data, w, h) {
			postdata.name = filename;
			postdata.data = data;
			postdata.width = w;
			postdata.height = h;
			$.xpost(upload_url, postdata, function(code, message) {
				if(complete_callback) complete_callback(code, message);
			}, progress_callback);
		};
		if(is_image) {
			xn.image_resize(base64_data, function(code, message) {
				if(code != 0) {
					if(complete_callback) complete_callback(code, message);
					return;
				}
				send(message.data, message.width, message.height);
			}, postdata);
		} else {
			send(base64_data, 0, 0);
		}
	};

	if(typeof file === 'string') {
		upload(file);
		return;
	}
	var reader = new FileReader();
	reader.onload = function() {
		upload(this.result);
	};
	reader.onerror = function() {
		if(complete_callback) complete_callback(-1, '文件读取失败');
	};
	reader.readAsDataURL(file);
};

})(window, document);
