/* Product Glide — Orders dashboard */
(function () {
	'use strict';
	var A = window.PGA, cfg = A.cfg, esc = A.esc;
	var root = document.getElementById('pg-orders');
	if (!root) { return; }

	var state = { status: 'processing', zone: '', q: '', page: 1, per: 25, orders: {}, order: [], selected: new Set(), open: new Set(), loading: false, req: 0 };
	try {
		var saved = JSON.parse(localStorage.getItem('pg_orders_state') || '{}');
		if (saved.status) { state.status = saved.status; }
		if (saved.per) { state.per = saved.per; }
		if (saved.zone && cfg.areas && cfg.areas[saved.zone]) { state.zone = saved.zone; }
	} catch (e) {}

	var $list = document.getElementById('pg-list');
	var $tabs = document.getElementById('pg-status-tabs');
	var $areas = document.getElementById('pg-area-tabs');
	var $pager = document.getElementById('pg-pager');
	var $q = document.getElementById('pg-q');
	var $per = document.getElementById('pg-per-page');
	var $bar = document.getElementById('pg-bottom-bar');
	var $selbar = document.getElementById('pg-selectbar');
	$per.value = String(state.per);
	var urlQ = new URLSearchParams(window.location.search).get('q');
	if (urlQ) { state.q = urlQ; state.status = 'all'; $q.value = urlQ; }
	var urlTab = new URLSearchParams(window.location.search).get('tab');
	if (urlTab && cfg.tabs[urlTab]) { state.status = urlTab; }

	function persist() {
		try { localStorage.setItem('pg_orders_state', JSON.stringify({ status: state.status, per: state.per, zone: state.zone })); } catch (e) {}
	}

	/* ---------- Loading ---------- */

	function load(keepScroll) {
		var my = ++state.req;
		state.loading = true;
		if (!keepScroll) {
			$list.innerHTML = '<div class="pg-skel"></div><div class="pg-skel"></div><div class="pg-skel"></div>';
		}
		return A.ajax('pg_orders_list', { status: state.status, zone: state.zone, q: state.q, page: state.page, per_page: state.per })
			.then(function (d) {
				if (my !== state.req) { return; }
				state.orders = {};
				state.order = [];
				d.orders.forEach(function (o) { state.orders[o.id] = o; state.order.push(o.id); });
				renderTabs(d.counts);
				renderKpis(d.kpis);
				renderList();
				renderPager(d.page, d.pages, d.total);
				if (!keepScroll) { window.scrollTo({ top: 0 }); }
			})
			.catch(function (e) {
				if (my !== state.req) { return; }
				$list.innerHTML = '<div class="pg-empty">' + esc(e.message) + '</div>';
			})
			.finally(function () { state.loading = false; });
	}

	function renderTabs(counts) {
		var html = '';
		var keep = ['all', 'processing', 'confirmed', 'call'];
		Object.keys(cfg.tabs).forEach(function (k) {
			var c = counts && counts[k] !== undefined ? counts[k] : '';
			// Fewer tabs: an empty tab is hidden (the main ones and the open one always stay).
			if (counts && c === 0 && keep.indexOf(k) === -1 && k !== state.status) { return; }
			html += '<button type="button" class="pg-status-tab' + (k === state.status ? ' is-active' : '') + (k === 'call' ? ' pg-tab-call' + (c ? ' has-items' : '') : '') + '" data-tab="' + esc(k) + '">' +
				esc(cfg.tabs[k]) + (c !== '' ? '<span class="c">' + c + '</span>' : '') + '</button>';
		});
		$tabs.innerHTML = html;
		renderAreas(counts && counts._areas);
	}

	/* Delivery area chips (Inside Dhaka city / Sub-urban / Outside Dhaka): filter inside the open status tab. */
	function countArgs() { return { status: state.status, zone: state.zone }; }

	function renderAreas(a) {
		if (!$areas || !cfg.areas) { return; }
		var keys = Object.keys(cfg.areas);
		if (!keys.length) { $areas.hidden = true; return; }
		function chip(k, label) {
			var c = a && a[k] !== undefined ? a[k] : '';
			return '<button type="button" class="pg-status-tab' + ((k || '') === state.zone ? ' is-active' : '') + '" data-area="' + esc(k) + '">' +
				esc(label) + (c !== '' ? '<span class="c">' + c + '</span>' : '') + '</button>';
		}
		var html = chip('', 'All areas');
		keys.forEach(function (k) { html += chip(k, cfg.areas[k]); });
		$areas.innerHTML = html;
	}

	if ($areas) {
		$areas.addEventListener('click', function (e) {
			var t = e.target.closest('[data-area]');
			if (!t) { return; }
			state.zone = t.getAttribute('data-area') || '';
			state.page = 1;
			state.selected.clear();
			persist();
			load();
		});
	}

	function renderKpis(k) {
		if (!k) { return; }
		document.querySelectorAll('#pg-kpis [data-k]').forEach(function (el) {
			el.textContent = k[el.getAttribute('data-k')];
		});
	}

	function renderPager(page, pages, total) {
		if (pages <= 1) {
			$pager.innerHTML = '<span class="pg-muted">' + total + ' orders</span>';
			return;
		}
		$pager.innerHTML =
			'<button class="pg-btn pg-btn-sm" data-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>‹ Prev</button>' +
			'<span class="pg-muted">Page ' + page + ' / ' + pages + ' · ' + total + ' orders</span>' +
			'<button class="pg-btn pg-btn-sm" data-page="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>Next ›</button>';
	}

	function renderList() {
		if (!state.order.length) {
			$list.innerHTML = '<div class="pg-empty">No orders here.</div>';
			$selbar.hidden = true;
			updateBar();
			return;
		}
		$list.innerHTML = state.order.map(function (id) { return cardHtml(state.orders[id]); }).join('');
		$selbar.hidden = false;
		autoFraud();
		state.open.forEach(function (id) {
			if (state.orders[id]) { openMore(id, true); }
		});
		updateBar();
	}

	/* ---------- Card ---------- */

	/* Both addresses saved by BD Smart Address: what the customer typed + the cleaned-up one. */
	function addrBoth(o) {
		if (!o.addr_typed && !o.addr_clean) { return ''; }
		var zones = { inside: 'Inside Dhaka city', suburb: 'Sub-urban Dhaka', outside: 'Outside Dhaka' };
		var row = function (label, v) {
			return v ? '<div class="pg-addr2-row"><b>' + label + ':</b> ' + esc(v) + ' <button class="pg-chipbtn" data-copy="' + esc(v) + '">Copy</button></div>' : '';
		};
		return '<div class="pg-addr2">' + row('Customer typed', o.addr_typed) + row('System cleaned', o.addr_clean) +
			(o.addr_zone && zones[o.addr_zone] ? '<div class="pg-addr2-row"><b>Zone:</b> ' + zones[o.addr_zone] + '</div>' : '') + '</div>';
	}

	/* Extra order details — only the ones this order actually has. */
	function infoHtml(o) {
		var row = function (label, v, extra) {
			return v ? '<span class="pg-info-item"><b>' + label + '</b> ' + esc(v) + (extra || '') + '</span>' : '';
		};
		var html = '';
		if (o.email) {
			html += '<span class="pg-info-item"><b>Email</b> <a href="mailto:' + esc(o.email) + '">' + esc(o.email) + '</a> <button class="pg-chipbtn" data-copy="' + esc(o.email) + '">Copy</button></span>';
		}
		html += row('Company', o.company) + row('Payment', o.payment) + row('Txn ID', o.txn_id) +
			row('Shipping', o.ship_method) + row('Coupon', o.coupons && o.coupons.length ? o.coupons.join(', ') : '') +
			row('Source', o.source) + row('Account', o.account);
		return html ? '<div class="pg-info">' + html + '</div>' : '';
	}

	function statusPill(s, label) {
		return '<span class="pg-st pg-st-' + esc(s) + '">' + esc(label || cfg.statuses[s] || s) + '</span>';
	}

	/* ---------- Courier report: "should we send a parcel?" ---------- */

	var SKIP_AUTO = ['completed', 'cancelled', 'refunded', 'failed', 'trash'];
	var fraudHtml = A.fraudHtml;

	function courierHtml(o) {
		var c = o.courier;
		if (!c) { return ''; }
		var trk = '';
		if (c.tracking && c.tracking !== c.cid) {
			trk = '<span>Tracking: ' + (c.url ? '<a href="' + esc(c.url) + '" target="_blank" rel="noopener">' + esc(c.tracking) + '</a>' : esc(c.tracking)) + ' <button class="pg-chipbtn" data-copy="' + esc(c.tracking) + '">Copy</button></span>';
		}
		return '<div class="pg-courier pg-courier-' + esc(c.provider || 'steadfast') + '"><b>' + esc(c.label || 'Steadfast') + '</b>' +
			'<span>Status: <b>' + esc(c.status || 'in_review') + '</b></span>' + trk +
			'<span>CID: ' + esc(c.cid) + ' <button class="pg-chipbtn" data-copy="' + esc(c.cid) + '">Copy</button></span><span>COD: ' + A.money(c.cod) + '</span>' +
			(c.charge !== null && c.charge !== undefined ? '<span>Charge: ' + A.money(c.charge) + '</span>' : '') +
			(c.message ? '<span class="pg-muted">' + esc(c.message) + '</span>' : '') + '</div>';
	}

	/* ---------- Copy everything in one go ---------- */

	function copyAllText(o) {
		var L = ['অর্ডার #' + o.number];
		if (o.name) { L.push('নাম: ' + o.name); }
		if (o.phone) { L.push('ফোন: ' + o.phone + (o.alt_phone && o.alt_phone !== o.phone ? ', ' + o.alt_phone : '')); }
		if (o.address) { L.push('ঠিকানা: ' + o.address); }
		L.push('');
		L.push('আইটেম:');
		(o.items || []).forEach(function (it, i) {
			L.push((i + 1) + '. ' + it.name + ' × ' + it.qty + ' = ' + A.money(it.total));
		});
		if (o.discount) { L.push('ডিসকাউন্ট: -' + A.money(o.discount)); }
		if (o.shipping) { L.push('ডেলিভারি চার্জ: ' + A.money(o.shipping)); }
		L.push('মোট: ' + A.money(o.total));
		if (o.cod != null && Math.abs(Number(o.cod) - Number(o.total)) >= 1) { L.push('কুরিয়ারে তুলবে: ' + A.money(o.cod)); }
		if (o.customer_note) { L.push(''); L.push('নোট: ' + o.customer_note); }
		return L.join('\n');
	}

	/* ---------- Returns (partial delivery / exchange) ---------- */

	function bn(n) { return String(n).replace(/\d/g, function (d) { return '০১২৩৪৫৬৭৮৯'[d]; }); }
	function returnsHtml(o) {
		var R = o.returns;
		if (!R) { return ''; }
		var h = '';
		if (R.exchange_of) {
			h += '<div class="pg-ret pg-ret-x"><b>⇄ এক্সচেঞ্জ অর্ডার</b> — অর্ডার <a href="#" data-goto="' + R.exchange_of.id + '">#' + esc(R.exchange_of.number) + '</a>-এর ভুল আইটেমের বদলে যাচ্ছে। রাইডার ভুল আইটেমটা ফেরত আনবে।</div>';
		}
		(R.exchanges || []).forEach(function (x) {
			h += '<div class="pg-ret pg-ret-x">⇄ এক্সচেঞ্জ পাঠানো হয়েছে: অর্ডার <a href="#" data-goto="' + x.id + '">#' + esc(x.number) + '</a> · ' + esc(x.status) + '</div>';
		});
		if (R.resend_of) {
			h += '<div class="pg-ret pg-ret-x"><b>📦 মিসিং আইটেম</b> — অর্ডার <a href="#" data-goto="' + R.resend_of.id + '">#' + esc(R.resend_of.number) + '</a>-এর প্যাকিংয়ে বাদ পড়া আইটেম যাচ্ছে। স্টক আগের অর্ডারেই কমেছে, আবার কমেনি।</div>';
		}
		(R.resends || []).forEach(function (x) {
			h += '<div class="pg-ret pg-ret-x">📦 বাদ পড়া আইটেম আবার পাঠানো হয়েছে: অর্ডার <a href="#" data-goto="' + x.id + '">#' + esc(x.number) + '</a> · ' + esc(x.status) + '</div>';
		});
		var r = R.ret;
		if (!r) {
			if (o.status === 'partial_delivered' && R.short && R.lines && R.lines.length) {
				h += '<div class="pg-ret is-pending"><b>↩ আংশিক ডেলিভারি</b> — কোন আইটেম ফেরত আসছে এখনো বাছা হয়নি। <button class="pg-btn pg-btn-sm" data-act="ret-edit">ফেরত আইটেম বেছে দিন</button></div>';
			}
			return h;
		}
		var list = r.items.map(function (i) { return esc(i.name) + ' <b>×' + i.qty + '</b>'; }).join(', ');
		if (r.state === 'pending') {
			var title = r.source === 'exchange' ? '↩ এক্সচেঞ্জের ভুল আইটেম ফেরত আসছে' : '↩ আংশিক ডেলিভারি: এগুলো ফেরত আসছে';
			var warn = '';
			if (r.note === 'collected_unknown') { warn = 'কুরিয়ার কত টাকা তুলেছে এখনো জানা যায়নি, ফেরত আসা আইটেম নিজে বেছে দিন।'; }
			else if (r.note === 'nothing_missing') { warn = 'তোলা টাকায় সব আইটেমের দাম উঠে গেছে, হয়তো শুধু ডেলিভারি চার্জ কম নিয়েছে। কিছু ফেরত না এলে "ফেরত আসবে না" চাপুন।'; }
			else if (r.note === 'no_exact_match') { warn = 'তোলা টাকার সাথে কোনো আইটেমের দাম হুবহু মেলেনি, সবচেয়ে কাছেরটা ধরা হয়েছে। মিলিয়ে নিন।'; }
			else if (r.guess) { warn = 'কুরিয়ারের তোলা টাকা আর বইয়ের দাম মিলিয়ে আন্দাজ করা হয়েছে। পার্সেল খুলে মিলিয়ে নিন।'; }
			h += '<div class="pg-ret is-pending"><div><b>' + title + '</b></div>' +
				'<div class="pg-ret-items">' + (list || '<span class="pg-muted">কোনো আইটেম বাছা হয়নি</span>') + '</div>' +
				(warn ? '<div class="pg-ret-warn">' + warn + '</div>' : '') +
				'<div class="pg-ret-acts"><button class="pg-btn pg-btn-sm pg-btn-primary" data-act="ret-receive" title="Items are in your hands: put them back in stock">✓ ফেরত বুঝে পেয়েছি</button>' +
				'<button class="pg-btn pg-btn-sm" data-act="ret-edit">✎ আইটেম বদলান</button>' +
				'<button class="pg-btn pg-btn-sm" data-act="ret-close" title="Nothing will come back (lost or kept)">ফেরত আসবে না</button></div></div>';
		} else if (r.state === 'received') {
			h += '<div class="pg-ret is-done">✓ ফেরত বুঝে পাওয়া গেছে, স্টকে যোগ হয়েছে: ' + list + (r.done ? ' <span class="pg-muted">· ' + esc(r.done) + '</span>' : '') + '</div>';
		} else if (r.state === 'closed') {
			h += '<div class="pg-ret is-done pg-muted">ফেরত আসেনি, স্টকে কিছু যোগ হয়নি।</div>';
		}
		return h;
	}

	function qtyRows(lines, pre) {
		return lines.map(function (l) {
			var v = pre[l.item_id] || 0;
			return '<div class="pg-ret-row"><span>' + esc(l.name) + ' <span class="pg-muted">· ' + A.money(l.unit) + '</span></span>' +
				'<span class="pg-ret-q"><button type="button" class="pg-btn pg-btn-sm" data-q="-1">−</button><input type="number" min="0" max="' + l.qty + '" value="' + v + '" data-item="' + l.item_id + '"><button type="button" class="pg-btn pg-btn-sm" data-q="1">+</button><span class="pg-muted">/ ' + l.qty + '</span></span></div>';
		}).join('');
	}
	function bindQty(root, onChange) {
		root.addEventListener('click', function (e) {
			var b = e.target.closest('[data-q]');
			if (!b) { return; }
			var inp = b.parentNode.querySelector('input');
			inp.value = Math.max(0, Math.min(Number(inp.max), Number(inp.value || 0) + Number(b.getAttribute('data-q'))));
			if (onChange) { onChange(); }
		});
		root.addEventListener('input', function () { if (onChange) { onChange(); } });
	}
	function readQty(root) {
		var out = {}, any = false;
		root.querySelectorAll('input[data-item]').forEach(function (i) {
			var q = Math.max(0, Math.min(Number(i.max), parseInt(i.value || '0', 10)));
			if (q > 0) { out[i.getAttribute('data-item')] = q; any = true; }
		});
		return any ? out : null;
	}

	function retItems(id, mode) {
		var o = state.orders[id], R = o.returns, r = R.ret || { items: [], source: 'partial' }, pre = {};
		r.items.forEach(function (i) { pre[i.item_id] = i.qty; });
		var partial = r.source !== 'exchange';
		var m = A.modal(mode === 'receive' ? 'ফেরত বুঝে পেয়েছেন?' : 'কোন আইটেম ফেরত আসছে?',
			'<p class="pg-muted" style="margin:0 0 10px">' + (mode === 'receive'
				? 'হাতে পাওয়া আইটেম আর সংখ্যা মিলিয়ে নিন। এগুলো স্টকে যোগ হবে' + (partial ? ', আর অর্ডারে এগুলোর দাম ফেরত (refund) হিসেবে লেখা হবে, কারণ কাস্টমার এগুলোর টাকা দেয়নি।' : '। টাকার কোনো হিসাব বদলাবে না, টাকা এক্সচেঞ্জ অর্ডারে গেছে।')
				: 'পার্সেলে কোন আইটেম কয়টা ফেরত আসছে বেছে দিন।') + '</p>' +
			'<div class="pg-ret-list">' + qtyRows(R.lines, pre) + '</div>' +
			(mode === 'receive' && partial ? '<p class="pg-ret-sum" data-sum></p>' : '') +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>বাতিল</button><button class="pg-btn pg-btn-primary" data-go>' + (mode === 'receive' ? '✓ স্টকে যোগ করুন' : 'সেভ করুন') + '</button></div>', { center: true });
		function sum() {
			var el = m.body.querySelector('[data-sum]'); if (!el) { return; }
			var q = readQty(m.body) || {}, t = 0, n = 0;
			R.lines.forEach(function (l) { if (q[l.item_id]) { t += l.unit * q[l.item_id]; n += q[l.item_id]; } });
			el.innerHTML = n ? 'স্টকে যোগ হবে <b>' + bn(n) + 'টা</b> · অর্ডারে ফেরত লেখা হবে <b>' + A.money(t) + '</b>' : '';
		}
		bindQty(m.body, sum); sum();
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this, items = readQty(m.body);
			if (!items) { A.toast('অন্তত একটা আইটেম বাছুন', 'bad'); return; }
			A.busy(b, true);
			A.ajax(mode === 'receive' ? 'pg_ret_receive' : 'pg_ret_save', { order_id: id, items: JSON.stringify(items) }).then(function (d) {
				m.close(); replaceCard(d.order);
				A.toast(mode === 'receive' ? 'স্টকে যোগ হয়েছে' : 'সেভ হয়েছে', 'ok');
				A.ajax('pg_orders_counts', countArgs()).then(renderTabs).catch(function () {});
			}).catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
		});
	}

	function retClose(id, el) {
		var m = A.modal('ফেরত আসবে না?', '<p>এই অর্ডারের ফেরত তালিকা বন্ধ হবে, স্টকে কিছু যোগ হবে না। কুরিয়ার আইটেম হারিয়ে ফেললে বা কাস্টমার রেখে দিলে এটা চাপুন।</p>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>বাতিল</button><button class="pg-btn pg-btn-primary" data-go>হ্যাঁ, বন্ধ করুন</button></div>', { center: true });
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this; A.busy(b, true);
			A.ajax('pg_ret_close', { order_id: id }).then(function (d) { m.close(); replaceCard(d.order); A.ajax('pg_orders_counts', countArgs()).then(renderTabs).catch(function () {}); })
				.catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
		});
	}

	function exchange(id) {
		var o = state.orders[id], R = o.returns, picked = [];
		var m = A.modal('⇄ এক্সচেঞ্জ · অর্ডার #' + o.number,
			'<div class="pg-ret-step"><b>১. রাইডার কোন আইটেম ফেরত আনবে?</b> <span class="pg-muted">(ভুল আইটেম)</span></div>' +
			'<div class="pg-ret-list" data-back>' + qtyRows(R.lines, R.lines.length === 1 ? (function () { var p = {}; p[R.lines[0].item_id] = 1; return p; })() : {}) + '</div>' +
			'<div class="pg-ret-step"><b>২. বদলে কী যাবে?</b></div>' +
			'<input type="search" data-psearch placeholder="বইয়ের নাম লিখে খুঁজুন…" autocomplete="off" style="width:100%">' +
			'<div class="pg-ret-results" data-results></div><div class="pg-ret-list" data-send></div>' +
			'<div class="pg-ret-step"><b>৩. কাস্টমার কত টাকা দেবে?</b></div>' +
			'<div class="pg-field" style="margin:0"><input type="number" min="0" step="1" value="0" data-cod><p class="pg-muted" style="margin:4px 0 0">আপনার ভুল হলে ৳০। দামের পার্থক্য বা ডেলিভারি চার্জ নিলে সেটা লিখুন, কুরিয়ার এটুকুই তুলবে।</p></div>' +
			'<p class="pg-muted" style="margin:12px 0 0">একটা নতুন এক্সচেঞ্জ অর্ডার তৈরি হবে (Confirmed), স্বাভাবিক নিয়মে প্রিন্ট আর কুরিয়ারে যাবে। কুরিয়ারের নোটে লেখা থাকবে কোন আইটেম ফেরত আনতে হবে। নতুন আইটেম এখনই স্টক থেকে কমবে, ভুল আইটেম হাতে পেলে "ফেরত বুঝে পেয়েছি" চাপলে স্টকে যোগ হবে।</p>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>বাতিল</button><button class="pg-btn pg-btn-primary" data-go>এক্সচেঞ্জ অর্ডার তৈরি করুন</button></div>', { center: true });
		bindQty(m.body.querySelector('[data-back]'));
		var $res = m.body.querySelector('[data-results]'), $send = m.body.querySelector('[data-send]'), t = null;
		function paintSend() {
			$send.innerHTML = picked.map(function (p, i) {
				return '<div class="pg-ret-row"><span>' + esc(p.name) + ' <span class="pg-muted">· ' + A.money(p.price) + (p.stock !== null ? ' · স্টকে ' + p.stock : '') + '</span></span>' +
					'<span class="pg-ret-q"><input type="number" min="1" value="' + p.qty + '" data-sq="' + i + '"><button type="button" class="pg-btn pg-btn-sm" data-sdel="' + i + '">✕</button></span></div>';
			}).join('');
		}
		m.body.querySelector('[data-psearch]').addEventListener('input', function () {
			var q = this.value.trim(); clearTimeout(t);
			if (q.length < 2) { $res.innerHTML = ''; return; }
			t = setTimeout(function () {
				A.ajax('pg_products_search', { q: q, per_page: 8 }).then(function (d) {
					var items = (d.products || d.items || []);
					$res.innerHTML = items.slice(0, 8).map(function (p) {
						return '<button type="button" class="pg-ret-pick" data-pick=\'' + esc(JSON.stringify({ id: p.id, name: p.name, price: p.price, stock: p.stock })) + '\'>' + esc(p.name) + ' <span class="pg-muted">' + A.money(p.price) + (p.stock !== null ? ' · স্টকে ' + p.stock : '') + '</span></button>';
					}).join('') || '<div class="pg-muted">কিছু পাওয়া যায়নি</div>';
				});
			}, 300);
		});
		m.body.addEventListener('click', function (e) {
			var pk = e.target.closest('[data-pick]');
			if (pk) { var p = JSON.parse(pk.getAttribute('data-pick')); p.qty = 1; picked.push(p); paintSend(); $res.innerHTML = ''; m.body.querySelector('[data-psearch]').value = ''; return; }
			var dl = e.target.closest('[data-sdel]');
			if (dl) { picked.splice(Number(dl.getAttribute('data-sdel')), 1); paintSend(); }
		});
		$send.addEventListener('input', function (e) { var i = e.target.getAttribute('data-sq'); if (i !== null) { picked[Number(i)].qty = Math.max(1, parseInt(e.target.value || '1', 10)); } });
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this, back = readQty(m.body.querySelector('[data-back]'));
			if (!back) { A.toast('কোন আইটেম ফেরত আনবে বেছে দিন', 'bad'); return; }
			if (!picked.length) { A.toast('বদলে কোন আইটেম যাবে বেছে দিন', 'bad'); return; }
			A.busy(b, true);
			A.ajax('pg_ret_exchange', { order_id: id, items: JSON.stringify(back), send: JSON.stringify(picked.map(function (p) { return { id: p.id, qty: p.qty }; })), cod: m.body.querySelector('[data-cod]').value || 0 }).then(function (d) {
				m.close(); replaceCard(d.order);
				A.toast('এক্সচেঞ্জ অর্ডার #' + d.exchange.number + ' তৈরি হয়েছে (Confirmed ট্যাবে)', 'ok');
				A.ajax('pg_orders_counts', countArgs()).then(renderTabs).catch(function () {});
			}).catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
		});
	}

	function resend(id) {
		var o = state.orders[id], R = o.returns, paidFull = o.status === 'completed';
		var m = A.modal('📦 বাদ পড়া আইটেম পাঠান · অর্ডার #' + o.number,
			'<p class="pg-muted" style="margin:0 0 10px">প্যাকিংয়ের ভুলে যে আইটেম পার্সেলে যায়নি, সেটা নতুন পার্সেলে যাবে। স্টক আগের অর্ডারেই কমে গেছে, তাই আবার কমবে না।</p>' +
			'<div class="pg-ret-step"><b>১. কোন আইটেম পার্সেলে যায়নি?</b></div>' +
			'<div class="pg-ret-list" data-miss>' + qtyRows(R.lines, {}) + '</div>' +
			'<div class="pg-ret-step"><b>২. কাস্টমার কত টাকা দেবে?</b></div>' +
			'<div class="pg-field" style="margin:0"><input type="number" min="0" step="1" value="0" data-cod><p class="pg-muted" style="margin:4px 0 0" data-codhint></p></div>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>বাতিল</button><button class="pg-btn pg-btn-primary" data-go>নতুন পার্সেল তৈরি করুন</button></div>', { center: true });
		var $cod = m.body.querySelector('[data-cod]'), touched = false;
		m.body.querySelector('[data-codhint]').textContent = paidFull
			? 'কাস্টমার আগেই পুরো টাকা দিয়েছে, তাই সাধারণত ৳০। ডেলিভারি চার্জ নিতে চাইলে সেটা লিখুন।'
			: 'কাস্টমার এই আইটেমের টাকা এখনো দেয়নি, তাই এর দাম বসানো হয়েছে। দরকার হলে বদলান।';
		$cod.addEventListener('input', function () { touched = true; });
		bindQty(m.body.querySelector('[data-miss]'), function () {
			if (paidFull || touched) { return; }
			var q = readQty(m.body.querySelector('[data-miss]')) || {}, t = 0;
			R.lines.forEach(function (l) { if (q[l.item_id]) { t += l.unit * q[l.item_id]; } });
			$cod.value = Math.round(t);
		});
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this, miss = readQty(m.body.querySelector('[data-miss]'));
			if (!miss) { A.toast('কোন আইটেম যায়নি বেছে দিন', 'bad'); return; }
			A.busy(b, true);
			A.ajax('pg_ret_resend', { order_id: id, items: JSON.stringify(miss), cod: $cod.value || 0 }).then(function (d) {
				m.close(); replaceCard(d.order);
				A.toast('নতুন পার্সেল অর্ডার #' + d.resend.number + ' তৈরি হয়েছে (Confirmed ট্যাবে)', 'ok');
				A.ajax('pg_orders_counts', countArgs()).then(renderTabs).catch(function () {});
			}).catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
		});
	}

	/* ---------- Reschedule ---------- */

	var NO_RESCHED = ['completed', 'cancelled', 'refunded', 'failed', 'partial_delivered'];
	function canReschedule(o) {
		return NO_RESCHED.indexOf(o.status) === -1 && !(o.courier && ['cancelled', 'voided'].indexOf(o.courier.status) === -1);
	}
	function reschedHtml(o) {
		var r = o.resched;
		if (!r) { return ''; }
		var cls = r.due ? (/overdue/.test(r.relative) ? ' is-overdue' : ' is-due') : '';
		return '<div class="pg-rs-banner' + cls + '">' +
			'<div class="pg-rs-when"><span class="pg-rs-ico" aria-hidden="true">&#128197;</span><div><b>' + (r.ts ? 'Follow up ' + esc(r.relative) : 'Follow-up date not set') + '</b>' +
				(r.label ? '<span>' + esc(r.label) + (r.count > 1 ? ' · rescheduled ' + r.count + '×' : '') + '</span>' : '') +
				(r.note ? '<em>' + esc(r.note) + '</em>' : '') + '</div></div>' +
			'<div class="pg-rs-acts"><button class="pg-btn pg-btn-sm" data-act="rs-set">Change date</button>' +
				'<button class="pg-btn pg-btn-sm pg-btn-primary" data-act="rs-done" title="Back to Processing, ready to ship">Ready to ship</button></div>' +
		'</div>';
	}
	function rsSet(id, sel, prev) {
		var o = state.orders[id];
		A.reschedule(o, function (d) { applyCard(d.order); }, function () { if (sel) { sel.value = prev; sel.disabled = false; } });
	}
	function rsDone(id, btn) {
		A.busy(btn, true);
		A.ajax('pg_rs_done', { order_id: id, status: 'processing' }).then(function (d) { A.toast(d.message, 'ok'); applyCard(d.order); document.dispatchEvent(new CustomEvent('pg:rs-changed')); })
			.catch(function (e) { A.toast(e.message, 'bad'); A.busy(btn, false); });
	}
	/* A card left its tab (e.g. rescheduled from Processing): drop it from this view. */
	function applyCard(o) {
		var buckets = ['call', 'later', 'unreachable'];
		var leaves = buckets.indexOf(state.status) > -1 ? o.call_bucket !== state.status : (state.status !== 'all' && o.status !== state.status);
		if (leaves && !state.q) {
			var el = $list.querySelector('.pg-order[data-id="' + o.id + '"]');
			state.orders[o.id] = o;
			if (el) { el.classList.add('pg-leaving'); setTimeout(function () { load(true); }, 500); }
			return;
		}
		replaceCard(o);
	}
	document.addEventListener('pg:rescheduled', function (e) {
		var o = e.detail && e.detail.order;
		if (o && state.orders[o.id]) { applyCard(o); }
	});
	document.addEventListener('pg:rs-order', function (e) {
		var o = e.detail;
		if (o && state.orders[o.id]) { applyCard(o); }
	});

	/* ---------- Confirmation + Call list ---------- */

	var OPEN_ST = ['processing', 'on-hold', 'pending', 'call-later', 'unreachable']; // not confirmed, not at the courier
	function confirmBadge(o) {
		var c = o.confirm;
		if (!c) { return ''; }
		if (c.cancel) { return '<span class="pg-cbadge is-cancel" title="' + esc('Customer wrote: ' + c.cancel) + '">✋ Wants to cancel</span>'; }
		if (c.how === 'wa') { return '<span class="pg-cbadge is-ok" title="' + esc('Customer replied on WhatsApp' + (c.text ? ': "' + c.text + '"' : '') + ' · ' + c.when) + '">✓ WA confirmed <button type="button" data-act="unconfirm" aria-label="Undo confirmation">×</button></span>'; }
		if (c.how === 'call') { return '<span class="pg-cbadge is-ok" title="' + esc('Confirmed by call' + (c.by ? ' — ' + c.by : '') + ' · ' + c.when) + '">✓ Confirmed' + (c.by ? ' · ' + esc(c.by.split(' ')[0]) : '') + ' <button type="button" data-act="unconfirm" aria-label="Undo confirmation">×</button></span>'; }
		if (c.replied) { return '<span class="pg-cbadge is-info" title="Customer replied on WhatsApp — read the chat">💬 Replied ' + esc(c.replied) + '</span>'; }
		return '';
	}
	function callWhyHtml(o) {
		if (!o.call_why || !o.call_why.length) { return ''; }
		var head = { call: '📞 Call now:', later: '⏳ Call later:', unreachable: '❌ Not reachable:' }[o.call_bucket] || '📞 Check:';
		return '<div class="pg-callwhy is-' + esc(o.call_bucket || 'call') + '"><b>' + head + '</b>' + o.call_why.map(function (r) {
			return '<span class="pg-callwhy-chip is-' + esc(r[2]) + '">' + esc(r[1]) + '</span>';
		}).join('') + '</div>';
	}
	function canConfirm(o) {
		return OPEN_ST.indexOf(o.status) > -1 && !(o.confirm && o.confirm.how);
	}
	function setConfirm(id, el, undo) {
		A.busy(el, true);
		A.ajax('pg_confirm_set', { order_id: id, undo: undo ? 1 : 0 }).then(function (d) {
			A.toast(d.message, 'ok');
			applyCard(d.order);
			A.ajax('pg_orders_counts', countArgs()).then(renderTabs).catch(function () {});
		}).catch(function (err) { A.toast(err.message, 'bad'); A.busy(el, false); });
	}

	/** "Send WA": pick which approved template to send to this customer. */
	var WA_NAMES = { pg_order_new: 'Order confirmation', pg_order_reminder: 'Confirmation reminder', pg_call_missed: 'We could not reach you', pg_order_shipped: 'Sent to courier', pg_resched_due: 'Send now? (rescheduled)', pg_delivery_failed: 'Delivery failed — send again?', pg_order_delivered: 'Delivered — thank you', pg_order_cancelled: 'Order cancelled', pg_advance_payment: 'Ask for advance delivery charge' };
	function chooseWa(id) {
		var o = state.orders[id], maps = (cfg.waMaps || []).filter(function (m, i, arr) { return arr.findIndex(function (x) { return x.name === m.name; }) === i; });
		if (!maps.length) { A.toast('No WhatsApp template is set up yet.', 'bad'); return; }
		var m = A.modal('Send WhatsApp to ' + (o && o.name ? o.name : 'customer'),
			'<div class="pg-wa-pick">' + maps.map(function (x) {
				return '<button type="button" class="pg-wa-pick-btn" data-map="' + x.id + '"><b>' + esc(WA_NAMES[x.name] || x.name) + '</b><span>' + esc(x.name) + '</span></button>';
			}).join('') + '</div>', { center: true });
		m.body.addEventListener('click', function (e) {
			var b = e.target.closest('[data-map]');
			if (!b) { return; }
			A.busy(b, true);
			A.ajax('pg_wa_send', { order_id: id, map_id: b.getAttribute('data-map') }).then(function (d) { A.toast(d.message, 'ok'); m.close(); })
				.catch(function (err) { A.toast(err.message, 'bad'); A.busy(b, false); });
		});
	}

	/* ---------- Staff notes on the card ---------- */

	function staffNotesHtml(o) {
		var sn = o.staff_notes;
		if (!sn || !sn.total) { return '<div class="pg-snotes" data-snotes hidden></div>'; }
		return '<div class="pg-snotes" data-snotes>' + sn.notes.map(function (n, i) {
			return '<div class="pg-snote' + (i === 0 ? ' is-latest' : '') + (n.customer ? ' is-cust' : '') + '">' +
				'<div class="pg-snote-text">' + esc(n.content) + '</div>' +
				'<div class="pg-snote-meta">' + esc(n.by) + ' · ' + esc(n.date) + (n.customer ? ' · <span>sent to customer</span>' : '') + '</div></div>';
		}).join('') +
		(sn.total > sn.notes.length ? '<button type="button" class="pg-snote-more" data-act="more">+' + (sn.total - sn.notes.length) + ' more note' + (sn.total - sn.notes.length > 1 ? 's' : '') + '</button>' : '') +
		'</div>';
	}
	/* After notes change in the panel, refresh the notes shown on the card. */
	function syncStaffNotes(id, notes) {
		var o = state.orders[id];
		if (!o) { return; }
		var staff = notes.filter(function (n) { return n.staff; });
		o.staff_notes = { total: staff.length, notes: staff.slice(0, 3).map(function (n) { return { content: n.content, by: n.by, date: n.short || n.date, customer: n.type === 'customer' }; }) };
		var card = $list.querySelector('.pg-order[data-id="' + id + '"]'), box = card && card.querySelector('[data-snotes]');
		if (box) { var t = document.createElement('div'); t.innerHTML = staffNotesHtml(o); box.replaceWith(t.firstChild); }
	}

	function cardHtml(o) {
		var sel = state.selected.has(o.id);
		var dup = '';
		if (o.dup) {
			dup = '<button type="button" class="pg-badge ' + (o.dup.type === 'duplicate' ? 'pg-badge-dup' : 'pg-badge-repeat') + '" data-act="history" title="Show customer history">' +
				(o.dup.type === 'duplicate' ? 'Duplicate' : 'Repeat') + ' · ' + o.dup.count + ' orders</button>';
		}
		var items = o.items.map(function (it) {
			return '<li><span>' + esc(it.name) + ' <b>×' + it.qty + '</b></span><span>' + A.money(it.subtotal) + '</span></li>';
		}).join('');
		var phone = o.phone_bd || o.phone;
		var waPhone = o.phone_bd ? '88' + o.phone_bd : '';

		var sfBtn;
		if (o.courier && o.courier.status !== 'cancelled') {
			var cb = o.courier.provider === 'carrybee';
			sfBtn = '<button class="pg-btn" data-act="sf-refresh" title="Fetch the latest status from ' + esc(o.courier.label) + '">↻ Refresh status</button>' +
				'<button class="pg-btn pg-btn-bad" data-act="sf-void" title="' + (cb ? 'Cancel the parcel with Carrybee and free the order to resend' : 'Use after cancelling the parcel in the Steadfast portal') + '">' + (cb ? 'Cancel / Resend' : 'Void / Resend') + '</button>';
		} else {
			sfBtn = courierKeys().length ? '<button class="pg-btn pg-btn-primary" data-act="sf-send">' + (o.courier ? 'Resend' : 'Send') + ' to ' + esc(courierWord()) + '</button>' : '';
		}
		var statusOpts = Object.keys(cfg.statuses).map(function (s) {
			return '<option value="' + esc(s) + '"' + (s === o.status ? ' selected' : '') + '>' + esc(cfg.statuses[s]) + '</option>';
		}).join('');

		function waChip(o) {
			var w = o.wa, url = cfg.waInboxUrl + (cfg.waInboxUrl.indexOf('?') > -1 ? '&' : '?') + 'phone=' + encodeURIComponent(w.phone || phone);
			var st = {
				none: ['is-nowa', 'No WhatsApp', 'This number has no WhatsApp — the message could not be delivered. Call or SMS.'],
				failed: ['is-bad', 'WA failed', 'The WhatsApp message failed. Open the chat to see why.'],
				read: ['is-read', 'WA ✓✓ Read', 'Customer has read the WhatsApp message'],
				delivered: ['is-ok', 'WA ✓✓', 'Delivered on WhatsApp'],
				sent: ['', 'WA ✓', 'Sent — waiting for delivery']
			}[w.state];
			return '<a class="pg-chipbtn pg-wachip' + (w.unread ? ' has-new' : '') + '" href="' + esc(url) + '" title="Open WhatsApp chat">💬 Chat' + (w.unread ? ' <b>' + w.unread + ' new</b>' : '') + '</a>' +
				(st ? '<span class="pg-wastate ' + st[0] + '" title="' + esc(st[2]) + '">' + esc(st[1]) + '</span>' : '');
		}

		return '<article class="pg-order' + (sel ? ' is-selected' : '') + '" data-id="' + o.id + '">' +
			'<div class="pg-order-top">' +
				'<label class="pg-check"><input type="checkbox" data-act="select"' + (sel ? ' checked' : '') + ' aria-label="Select order ' + esc(o.number) + '"></label>' +
				'<div class="pg-order-main">' +
					'<div class="pg-order-line1"><span class="pg-order-no">#' + esc(o.number) + '</span>' + statusPill(o.status, o.status_label) + confirmBadge(o) + dup +
						'<span class="pg-order-date">' + esc(o.date) + '</span><span class="pg-order-total">' + A.money(o.total) + '</span></div>' +
					'<div class="pg-cust"><div class="pg-cust-name">' + esc(o.name || '—') + '</div>' +
						'<div class="pg-cust-row"><a class="pg-phone" href="tel:' + esc(phone) + '">' + esc(phone) + '</a>' +
							'<a class="pg-chipbtn call" href="tel:' + esc(phone) + '" aria-label="Call">Call</a>' +

							(o.wa ? waChip(o) : (waPhone ? '<a class="pg-chipbtn" href="https://wa.me/' + esc(waPhone) + '" target="_blank" rel="noopener">WhatsApp</a>' : '')) +
							(o.alt_phone && o.alt_phone !== o.phone ? '<a class="pg-chipbtn" href="tel:' + esc(o.alt_phone) + '">Alt: ' + esc(o.alt_phone) + '</a>' : '') +
							'<span class="pg-dd"><button type="button" class="pg-chipbtn pg-copybtn" data-dd aria-expanded="false">📋 কপি ▾</button>' +
								'<span class="pg-menu" hidden>' +
									'<button type="button" data-act="copyall"><b>সব একসাথে</b><small>নাম, ফোন, ঠিকানা, আইটেম</small></button>' +
									'<button type="button" data-copy="' + esc(phone) + '">শুধু ফোন</button>' +
									(o.address ? '<button type="button" data-copy="' + esc(o.address) + '">শুধু ঠিকানা</button>' : '') +
									(o.name ? '<button type="button" data-copy="' + esc(o.name) + '">শুধু নাম</button>' : '') +
								'</span></span>' +
						'</div>' +
						'<div class="pg-cust-addr">' + esc(o.address) + '</div>' +
						addrBoth(o) +
						infoHtml(o) +
					'</div>' +
					'<ul class="pg-items">' + items + (o.discount ? '<li><span class="pg-muted">Discount</span><span>-' + A.money(o.discount) + '</span></li>' : '') + (o.shipping ? '<li><span class="pg-muted">Delivery</span><span>' + A.money(o.shipping) + '</span></li>' : '') + '</ul>' +
					(o.customer_note ? '<div class="pg-custnote"><b>Customer note</b>' + esc(o.customer_note) + '</div>' : '') +
					staffNotesHtml(o) +
					callWhyHtml(o) +
					reschedHtml(o) +
					courierHtml(o) +
					returnsHtml(o) +
					'<div class="pg-fraud" data-fraud>' + fraudHtml(o.fraud, o) + '</div>' +
				'</div>' +
			'</div>' +
			'<div class="pg-order-actions">' +
				(canConfirm(o) ? '<span class="pg-callbtns">' +
					'<button class="pg-btn pg-btn-confirm" data-act="confirm" title="Customer confirmed on the phone">✓ Confirmed</button>' +
					(o.call_bucket === 'unreachable'
						? '<button class="pg-btn" data-act="call" data-out="reset" title="Put it back on the Call now list">↺ Try again</button>'
						: '<button class="pg-btn pg-btn-callout" data-act="call" data-out="noans" title="Called, no answer — remind me to call again">📵 No answer</button>') +
				'</span>' : '') +
				sfBtn +
				'<button class="pg-btn" data-act="edit">Edit</button>' +
				'<button class="pg-btn" data-act="print">Print</button>' +
				'<span class="pg-dd pg-dd-more"><button type="button" class="pg-btn" data-dd aria-expanded="false">⋯ আরও</button>' +
					'<span class="pg-menu pg-menu-up" hidden>' +
						(canConfirm(o) && o.call_bucket !== 'unreachable' ?
							'<button type="button" data-act="call" data-out="off">📴 ফোন বন্ধ</button>' +
							'<button type="button" data-act="call" data-out="busy">⏰ লাইন ব্যস্ত</button><hr>' : '') +
						'<button type="button" data-act="more" aria-expanded="false">📝 নোট</button>' +
						(cfg.waReady ? '<button type="button" data-act="wa">💬 WhatsApp মেসেজ পাঠান</button>' : '') +
						'<button type="button" data-act="jpg">🖼 Invoice ছবি (JPG)</button>' +
						(canReschedule(o) && !o.resched ? '<button type="button" data-act="rs-set">📅 কাস্টমারের দেওয়া তারিখ</button>' : '') +
						(o.returns && (o.returns.can_exchange || o.returns.can_resend) ? '<hr>' : '') +
						(o.returns && o.returns.can_exchange ? '<button type="button" data-act="exchange"><b>⇄ এক্সচেঞ্জ</b><small>ভুল বই গেছে, ফেরত আনতে হবে</small></button>' : '') +
						(o.returns && o.returns.can_resend ? '<button type="button" data-act="resend"><b>📦 বাদ পড়া আইটেম</b><small>একটা বই পার্সেলে যায়নি</small></button>' : '') +
					'</span></span>' +
				'<select data-act="status" aria-label="Change status">' + statusOpts + '</select>' +
			'</div>' +
			'<div class="pg-order-more" hidden></div>' +
		'</article>';
	}

	function replaceCard(o) {
		state.orders[o.id] = Object.assign({}, state.orders[o.id] || {}, o, { fraud: o.fraud || (state.orders[o.id] && state.orders[o.id].fraud) });
		var el = $list.querySelector('.pg-order[data-id="' + o.id + '"]');
		if (!el) { return; }
		var tmp = document.createElement('div');
		tmp.innerHTML = cardHtml(state.orders[o.id]);
		el.replaceWith(tmp.firstChild);
		if (state.open.has(o.id)) { openMore(o.id, true); }
	}

	/* ---------- Notes panel ---------- */

	function openMore(id, force) {
		var card = $list.querySelector('.pg-order[data-id="' + id + '"]');
		if (!card) { return; }
		var more = card.querySelector('.pg-order-more');
		var btn = card.querySelector('[data-act="more"]');
		var show = force || more.hidden;
		more.hidden = !show;
		btn.setAttribute('aria-expanded', show ? 'true' : 'false');
		btn.textContent = show ? 'Notes ▴' : 'Notes ▾';
		if (!show) { state.open.delete(id); return; }
		state.open.add(id);
		var o = state.orders[id];
		more.innerHTML =
			'<div class="pg-chips">' + cfg.quickNotes.map(function (n) {
				return '<button type="button" class="pg-chip" data-act="chip" data-note="' + esc(n) + '">' + esc(n) + '</button>';
			}).join('') + '</div>' +
			'<div class="pg-note-form"><textarea rows="1" placeholder="Write a private note…" data-note-input></textarea>' +
			'<button class="pg-btn pg-btn-primary" data-act="add-note">Save</button></div>' +
			'<label class="pg-check pg-muted" style="margin-bottom:10px"><input type="checkbox" data-note-customer> Send as note to customer (email)</label>' +
			'<div class="pg-notes" data-notes><div class="pg-muted">Loading notes…</div></div>' +
			'<div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap">' +
				(cfg.canWoo ? '<a class="pg-btn pg-btn-sm" href="' + esc(o.edit_url) + '" target="_blank" rel="noopener">Open in WooCommerce ↗</a>' : '') +
				(o.courier ? '<button class="pg-btn pg-btn-sm" data-act="sf-return">Request return</button>' : '') +
				(o.courier && o.courier.provider === 'carrybee' ? '<button class="pg-btn pg-btn-sm" data-act="cb-exchange">Exchange</button>' : '') +
			'</div>';
		A.ajax('pg_orders_notes', { order_id: id }).then(function (d) { renderNotes(id, d.notes); })
			.catch(function (e) { setNotesHtml(id, '<div class="pg-alert pg-alert-bad">' + esc(e.message) + '</div>'); });
	}

	function setNotesHtml(id, html) {
		var box = $list.querySelector('.pg-order[data-id="' + id + '"] [data-notes]');
		if (box) { box.innerHTML = html; }
	}

	function renderNotes(id, notes) {
		syncStaffNotes(id, notes);
		if (!notes.length) { setNotesHtml(id, '<div class="pg-muted">No notes yet.</div>'); return; }
		setNotesHtml(id, notes.map(function (n) {
			return '<div class="pg-note pg-note-' + n.type + '" data-note-id="' + n.id + '"><div class="pg-note-text">' + esc(n.content) + '</div>' +
				'<div class="pg-note-meta"><span>' + esc(n.date) + ' · ' + esc(n.by) + ' · ' + (n.type === 'customer' ? 'to customer' : n.type) + '</span>' +
				(n.editable ? '<span><button data-act="edit-note">Edit</button><button data-act="del-note">Delete</button></span>' : '') +
				'</div></div>';
		}).join(''));
	}

	function addNote(id, text, btn) {
		var card = $list.querySelector('.pg-order[data-id="' + id + '"]');
		var cust = card && card.querySelector('[data-note-customer]');
		A.busy(btn, true);
		return A.ajax('pg_orders_add_note', { order_id: id, note: text, customer: cust && cust.checked ? 1 : 0 })
			.then(function (d) {
				renderNotes(id, d.notes);
				A.toast('Note saved', 'ok');
				var inp = card && card.querySelector('[data-note-input]');
				if (inp && inp.value === text) { inp.value = ''; }
			})
			.catch(function (e) { A.toast(e.message, 'bad'); })
			.finally(function () { A.busy(btn, false); });
	}

	function paintFraud(phone) {
		Object.keys(state.orders).forEach(function (k) {
			var x = state.orders[k];
			if (x.phone_bd === phone) {
				var b = $list.querySelector('.pg-order[data-id="' + k + '"] [data-fraud]');
				if (b) { b.innerHTML = fraudHtml(x.fraud, x); }
			}
		});
	}

	function setFraud(phone, val) {
		Object.keys(state.orders).forEach(function (k) {
			if (state.orders[k].phone_bd === phone) { state.orders[k].fraud = val; }
		});
		paintFraud(phone);
	}

	function fraudCheck(id, force) {
		var o = state.orders[id];
		if (!o || !o.phone_bd) { return Promise.resolve(); }
		var phone = o.phone_bd;
		setFraud(phone, { loading: true });
		return A.ajax('pg_fraud_check', { phone: phone, force: force ? 1 : 0 })
			.then(function (d) { if (force) { cfg.fraudQuota = false; } setFraud(phone, d.data); })
			.catch(function (e) {
				var quota = !!(e.data && e.data.code === 'quota');
				setFraud(phone, { error: e.message || 'error', quota: quota });
				if (quota) { stopAutoFraud(); }
			});
	}

	/* Steadfast says the search limit is used up: stop the automatic queue and leave the rest idle. */
	function stopAutoFraud() {
		cfg.fraudQuota = true;
		var left = fraudQueue;
		fraudQueue = [];
		left.forEach(function (id) {
			var o = state.orders[id];
			if (o && o.fraud && o.fraud.loading) { setFraud(o.phone_bd, null); }
		});
	}

	/* Load courier reports by themselves for orders that still need a decision. */
	var fraudQueue = [], fraudRunning = 0;
	function autoFraud() {
		if (!cfg.sfReady || !cfg.fraudAuto || cfg.fraudQuota) { return; }
		var seen = {};
		fraudQueue = [];
		state.order.forEach(function (id) {
			var o = state.orders[id];
			if (!o || o.fraud || !o.phone_bd || seen[o.phone_bd] || SKIP_AUTO.indexOf(o.status) > -1) { return; }
			seen[o.phone_bd] = true;
			fraudQueue.push(id);
			o.fraud = { loading: true };
			paintFraud(o.phone_bd);
		});
		for (var i = 0; i < 2; i++) { nextFraud(); }
	}
	function nextFraud() {
		if (fraudRunning >= 2 || !fraudQueue.length) { return; }
		var id = fraudQueue.shift();
		if (!state.orders[id]) { nextFraud(); return; }
		fraudRunning++;
		fraudCheck(id, false).then(function () { fraudRunning--; nextFraud(); });
	}

	/* ---------- History ---------- */

	function history(id) {
		var o = state.orders[id];
		var m = A.modal('Customer history · ' + (o.phone_bd || o.phone), '<div class="pg-muted">Loading…</div>');
		A.ajax('pg_orders_history', { phone: o.phone }).then(function (d) {
			m.body.innerHTML = '<p class="pg-muted">' + d.orders.length + ' orders from this number.</p>' + d.orders.map(function (h) {
				return '<div class="pg-hist"' + (h.id === o.id ? ' style="border-color:#2563eb"' : '') + '><div class="pg-hist-top"><b>#' + esc(h.number) + '</b>' + statusPill(h.status, h.status_label) +
					'<span class="pg-muted">' + esc(h.date) + '</span><span class="amt">' + A.money(h.total) + '</span></div>' +
					'<div style="margin-top:4px">' + esc(h.items) + '</div>' +
					'<div class="pg-muted">' + esc(h.name) + ' · ' + esc(h.address) + '</div>' +
					(h.courier ? '<div class="pg-muted">Courier: ' + esc(h.courier) + '</div>' : '') +
					h.notes.map(function (n) { return '<div class="pg-note pg-note-' + n.type + '">' + esc(n.content) + '<div class="pg-note-meta"><span>' + esc(n.date) + ' · ' + esc(n.by) + '</span></div></div>'; }).join('') +
					(cfg.canWoo ? '<div style="margin-top:6px"><a class="pg-btn pg-btn-sm" href="' + esc(h.edit_url) + '" target="_blank" rel="noopener">Open ↗</a></div>' : '') + '</div>';
			}).join('');
		}).catch(function (e) { m.body.innerHTML = '<div class="pg-alert pg-alert-bad">' + esc(e.message) + '</div>'; });
	}

	/* ---------- Courier (Steadfast / Carrybee) ---------- */

	var COURIERS = cfg.couriers && typeof cfg.couriers === 'object' && !Array.isArray(cfg.couriers) ? cfg.couriers : {};
	function courierKeys() { return Object.keys(COURIERS); }
	function courierWord() {
		var k = courierKeys();
		if (k.length === 1) { return k[0] === 'steadfast' ? 'SF' : COURIERS[k[0]]; }
		return 'courier';
	}
	function courierPicker() {
		var k = courierKeys();
		if (k.length < 2) { return ''; }
		var cur = cfg.courier && COURIERS[cfg.courier] ? cfg.courier : k[0];
		return '<div class="pg-field"><label>Courier</label><div class="pg-courier-pick">' + k.map(function (c) {
			return '<label class="pg-check pg-courier-opt"><input type="radio" name="pg-courier" value="' + esc(c) + '"' + (c === cur ? ' checked' : '') + '> ' + esc(COURIERS[c]) + '</label>';
		}).join('') + '</div></div>';
	}
	function pickedCourier(box) {
		var r = box.querySelector('input[name="pg-courier"]:checked');
		return r ? r.value : (courierKeys()[0] || 'steadfast');
	}
	function noCourier() {
		A.toast('Set up Steadfast or Carrybee in Settings first.', 'bad');
	}

	function sfSend(id) {
		var o = state.orders[id];
		if (!courierKeys().length) { noCourier(); return; }
		var warn = '';
		if (o.dup && o.dup.type === 'duplicate') {
			warn = '<div class="pg-alert pg-alert-warn">This number has other recent orders (#' + o.dup.dup_ids.join(', #') + '). Check for a duplicate before sending.</div>';
		}
		if (o.fraud && o.fraud.verdict && o.fraud.verdict.level !== 'safe') {
			var lv = o.fraud.verdict.level;
			warn += '<div class="pg-alert ' + (lv === 'risky' ? 'pg-alert-bad' : (lv === 'new' ? 'pg-alert-info' : 'pg-alert-warn')) + '">' +
				esc(o.fraud.verdict.title) + ' — ' + esc(o.fraud.verdict.advice) + '</div>';
		}
		var m = A.modal('Send #' + o.number + ' to ' + (courierKeys().length === 1 ? COURIERS[courierKeys()[0]] : 'courier'),
			warn + courierPicker() +
			'<div class="pg-field"><label>Invoice</label><input type="text" value="' + esc(o.next_invoice) + '" readonly></div>' +
			'<div class="pg-field"><label>Recipient</label><div>' + esc(o.name) + ' · <b>' + esc(o.phone_bd || o.phone) + '</b></div><div class="pg-muted">' + esc(o.address) + '</div></div>' +
			'<div class="pg-field"><label>COD amount (৳)</label><input type="number" min="0" step="1" data-cod value="' + Math.round(o.cod) + '"></div>' +
			'<div class="pg-field"><label>Note for rider</label><textarea data-note rows="2">' + esc(o.customer_note || '') + '</textarea></div>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>Cancel</button><button class="pg-btn pg-btn-primary" data-go>Book parcel</button></div>',
			{ center: true });
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var btn = this;
			A.busy(btn, true);
			A.ajax('pg_sf_send', { order_id: id, courier: pickedCourier(m.body), cod_amount: m.body.querySelector('[data-cod]').value, note: m.body.querySelector('[data-note]').value })
				.then(function (d) { A.toast(d.message, 'ok'); m.close(); replaceCard(d.order); refreshKpis(); })
				.catch(function (e) { A.toast(e.message, 'bad'); A.busy(btn, false); });
		});
	}

	function sfVoid(id, btn) {
		var o = state.orders[id];
		var cb = o.courier.provider === 'carrybee';
		var m = A.modal(cb ? 'Cancel Carrybee parcel?' : 'Void consignment?',
			(cb
				? '<p>Product Glide asks Carrybee to cancel parcel <b>' + esc(o.courier.cid) + '</b>, then frees the order so you can send it again.</p>' +
					'<div class="pg-field"><label>Cancellation reason</label><input type="text" data-reason value="Cancelled by merchant"></div>'
				: '<p>Use this after the parcel <b>' + esc(o.courier.tracking) + '</b> was cancelled in the Steadfast portal.</p>') +
			'<p class="pg-muted">The order goes back to Processing, and the next booking uses a new invoice suffix (-R1, -R2…).</p>' +
			'<div data-force-box></div>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>Keep</button><button class="pg-btn pg-btn-primary" data-go>' + (cb ? 'Cancel parcel' : 'Void consignment') + '</button></div>',
			{ center: true });
		var force = 0;
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this, r = m.body.querySelector('[data-reason]');
			A.busy(b, true);
			A.ajax('pg_sf_void', { order_id: id, reason: r ? r.value : '', force: force }).then(function (d) { A.toast(d.message, 'ok'); m.close(); replaceCard(d.order); refreshKpis(); })
				.catch(function (e) {
					A.busy(b, false);
					if (e.data && e.data.can_force) {
						force = 1;
						m.body.querySelector('[data-force-box]').innerHTML = '<div class="pg-alert pg-alert-warn">' + esc(e.message) +
							'<br>If the parcel is already cancelled in the Carrybee panel, press the button again to free the order in Product Glide only.</div>';
						b.textContent = 'Free the order anyway';
						return;
					}
					A.toast(e.message, 'bad');
				});
		});
	}

	function cbExchange(id) {
		var o = state.orders[id];
		var m = A.modal('Exchange · ' + o.courier.cid,
			'<p class="pg-muted">Carrybee delivers the replacement and collects the old item. The parcel must already be delivered.</p>' +
			'<div class="pg-grid pg-grid-2"><div class="pg-field"><label>Collect from customer (৳)</label><input type="number" min="0" step="1" data-amt value="0"></div>' +
			'<div class="pg-field"><label>Items</label><input type="number" min="1" step="1" data-qty value="1"></div></div>' +
			'<div class="pg-field"><label>What is being exchanged</label><input type="text" data-desc placeholder="e.g. HSK 1 book → HSK 2 book"></div>' +
			'<div class="pg-field"><label>Note for the rider</label><textarea data-note rows="2"></textarea></div>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>Cancel</button><button class="pg-btn pg-btn-primary" data-go>Create exchange</button></div>',
			{ center: true });
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this;
			A.busy(b, true);
			A.ajax('pg_cb_exchange', { order_id: id, collectable_amount: m.body.querySelector('[data-amt]').value, item_quantity: m.body.querySelector('[data-qty]').value,
				description: m.body.querySelector('[data-desc]').value, note: m.body.querySelector('[data-note]').value })
				.then(function (d) { A.toast(d.message, 'ok'); m.close(); })
				.catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
		});
	}

	function sfReturn(id) {
		var o = state.orders[id];
		if (o.courier && o.courier.provider === 'carrybee') {
			var mc = A.modal('Return pickup · ' + o.courier.cid,
				'<p class="pg-muted">Carrybee picks the item up from the customer and brings it back to your store. The parcel must already be delivered.</p>' +
				'<div class="pg-field"><label>Note for the rider</label><textarea data-reason rows="2"></textarea></div>' +
				'<div class="pg-form-actions"><button class="pg-btn" data-close>Cancel</button><button class="pg-btn pg-btn-primary" data-go>Create return pickup</button></div>',
				{ center: true });
			mc.body.querySelector('[data-go]').addEventListener('click', function () {
				var b = this;
				A.busy(b, true);
				A.ajax('pg_cb_return', { order_id: id, reason: mc.body.querySelector('[data-reason]').value })
					.then(function (d) { A.toast(d.message, 'ok'); mc.close(); })
					.catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
			});
			return;
		}
		var m = A.modal('Return request · ' + o.courier.tracking,
			'<div class="pg-field"><label>Reason</label><textarea data-reason rows="2"></textarea></div>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>Cancel</button><button class="pg-btn pg-btn-primary" data-go>Create return request</button></div>',
			{ center: true });
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this;
			A.busy(b, true);
			A.ajax('pg_sf_return_request', { consignment_id: o.courier.cid, reason: m.body.querySelector('[data-reason]').value })
				.then(function (d) { A.toast(d.message, 'ok'); m.close(); })
				.catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
		});
	}

	function refreshKpis() {
		A.ajax('pg_sf_kpis', {}).then(renderKpis).catch(function () {});
	}

	function bulkSend() {
		var ids = Array.from(state.selected);
		if (!ids.length) { return; }
		if (!courierKeys().length) { noCourier(); return; }
		var m = A.modal('Send ' + ids.length + ' orders to ' + (courierKeys().length === 1 ? COURIERS[courierKeys()[0]] : 'courier'),
			courierPicker() +
			'<p class="pg-muted">Each order is validated first. Orders already booked are skipped.</p>' +
			'<div class="pg-form-actions"><button class="pg-btn" data-close>Cancel</button><button class="pg-btn pg-btn-primary" data-go>Book ' + ids.length + ' parcels</button></div><ul class="pg-bulk-res" data-res></ul>',
			{ center: true });
		m.body.querySelector('[data-go]').addEventListener('click', function () {
			var b = this;
			A.busy(b, true);
			A.ajax('pg_sf_bulk', { order_ids: ids, courier: pickedCourier(m.body) }).then(function (d) {
				var ok = 0;
				m.body.querySelector('[data-res]').innerHTML = d.results.map(function (r) {
					var o = state.orders[r.order_id];
					if (r.ok) { ok++; }
					return '<li class="' + (r.ok ? 'ok' : 'bad') + '">#' + esc(o ? o.number : r.order_id) + ': ' +
						(r.ok ? '✓ ' + esc(r.tracking_code) : '✗ ' + esc((r.errors || []).join('; '))) + '</li>';
				}).join('');
				b.remove();
				A.toast(ok + ' booked, ' + (d.results.length - ok) + ' failed', ok ? 'ok' : 'bad');
				state.selected.clear();
				load(true);
			}).catch(function (e) { A.toast(e.message, 'bad'); A.busy(b, false); });
		});
	}

	(function () {
		var bulkBtn = document.querySelector('[data-bulk="sf"]');
		if (!bulkBtn) { return; }
		var k = courierKeys();
		if (!k.length) { bulkBtn.style.display = 'none'; } else if (k.length === 1) { bulkBtn.textContent = 'Send to ' + COURIERS[k[0]]; }
	})();


	// Bulk status change: pick a status, see what will move, confirm.
	function bulkStatus() {
		var ids = Array.from(state.selected);
		if (!ids.length) { return; }
		var skip = { 'rescheduled': 1, 'checkout-draft': 1, 'failed': 1, 'refunded': 1 };
		var opts = Object.keys(cfg.statuses).filter(function (k) { return !skip[k]; }).map(function (k) {
			return '<option value="' + esc(k) + '">' + esc(cfg.statuses[k]) + '</option>';
		}).join('');
		var nums = ids.map(function (id) { var o = state.orders[id]; return '#' + (o && o.number ? o.number : id); });
		var m = A.modal('Change status of ' + ids.length + ' order' + (ids.length > 1 ? 's' : ''),
			'<div class="pg-field"><label>New status</label><select data-bs><option value="">— Choose —</option>' + opts + '</select></div>' +
			'<p class="pg-muted" style="margin:8px 0 12px;max-height:80px;overflow:auto">' + A.esc(nums.join(', ')) + '</p>' +
			'<label style="display:flex;gap:8px;align-items:flex-start;margin:0 0 14px;font-size:14px"><input type="checkbox" data-bn> <span>Send customers the WhatsApp message set up for this status<br><span class="pg-muted">Leave off for clean-ups (for example cancelling old orders) so customers get no message.</span></span></label>' +
			'<div style="display:flex;gap:8px;justify-content:flex-end"><button type="button" class="pg-btn" data-close>Cancel</button>' +
			'<button type="button" class="pg-btn pg-btn-primary" data-yes disabled>Change status</button></div>', { center: true });
		var sel = m.body.querySelector('[data-bs]'), yes = m.body.querySelector('[data-yes]');
		sel.addEventListener('change', function () {
			yes.disabled = !sel.value;
			yes.textContent = sel.value ? 'Yes, move ' + ids.length + ' to ' + cfg.statuses[sel.value] : 'Change status';
			yes.classList.toggle('pg-btn-danger', sel.value === 'cancelled');
		});
		yes.addEventListener('click', function () {
			if (!sel.value) { return; }
			A.busy(yes, true);
			A.ajax('pg_orders_bulk_status', { ids: ids, status: sel.value, notify: m.body.querySelector('[data-bn]').checked ? 1 : 0 }).then(function (d) {
				m.close();
				A.toast(d.done + ' order(s) moved to ' + d.label + (d.same ? ' · ' + d.same + ' already there' : ''), 'ok');
				state.selected.clear();
				load(true);
				if (typeof refreshKpis === 'function') { refreshKpis(); }
			}).catch(function (e) { A.toast(e.message, 'bad'); A.busy(yes, false); });
		});
	}

	// Moving orders between "Ready to print" and "Printed" always asks first, so a stray click changes nothing.
	function askPrintMove(btn, mode) {
		var ids = Array.from(state.selected);
		if (!ids.length) { return; }
		var undo = mode === 'undo';
		var nums = ids.map(function (id) { var o = state.orders[id]; return '#' + (o && o.number ? o.number : id); });
		var m = A.modal(undo ? 'Back to Ready to print?' : 'Mark as printed?',
			'<p style="font-size:15px;margin:0 0 8px"><b>' + ids.length + ' order' + (ids.length > 1 ? 's' : '') + '</b> will move ' +
			(undo ? 'from <b>Printed</b> back to <b>Ready to print</b>.' : 'from <b>Ready to print</b> to <b>Printed</b>.') + '</p>' +
			'<p class="pg-muted" style="margin:0 0 14px;max-height:90px;overflow:auto">' + A.esc(nums.join(', ')) + '</p>' +
			'<div style="display:flex;gap:8px;justify-content:flex-end">' +
				'<button type="button" class="pg-btn" data-close>Cancel</button>' +
				'<button type="button" class="pg-btn pg-btn-primary" data-yes>' + (undo ? 'Yes, move back ' + ids.length : 'Yes, mark ' + ids.length + ' printed') + '</button>' +
			'</div>', { center: true });
		var yes = m.body.querySelector('[data-yes]');
		setTimeout(function () { var c = m.body.querySelector('[data-close]'); if (c) { c.focus(); } }, 30);
		yes.addEventListener('click', function () {
			A.busy(yes, true);
			A.ajax('pg_print_mark', { ids: ids, mode: mode }).then(function (d) {
				m.close();
				A.toast((d && d.count ? d.count : 0) + (undo ? ' order(s) back in Ready to print' : ' order(s) marked printed'), 'ok');
				state.selected.clear();
				load(true);
				if (typeof refreshKpis === 'function') { refreshKpis(); }
			}).catch(function (e) { A.toast(e.message, 'bad'); A.busy(yes, false); });
		});
	}

	/* ---------- Selection / bulk bar ---------- */

	function updateBar() {
		var n = state.selected.size;
		$bar.hidden = n === 0;
		document.getElementById('pg-bottom-count').textContent = n + ' selected';
		document.getElementById('pg-sel-count').textContent = n;
		var un = document.querySelector('[data-bulk="unprint"]');
		if (un) { un.style.display = state.status === 'printed' ? '' : 'none'; }
		var mp = document.querySelector('[data-bulk="markprinted"]');
		if (mp) { mp.style.display = state.status === 'courier_sent' ? '' : 'none'; }
		var all = document.getElementById('pg-select-all');
		all.checked = state.order.length > 0 && state.order.every(function (id) { return state.selected.has(id); });
	}

	/* ---------- Events ---------- */

	$tabs.addEventListener('click', function (e) {
		var t = e.target.closest('[data-tab]');
		if (!t) { return; }
		state.status = t.getAttribute('data-tab');
		state.page = 1;
		persist();
		load();
	});

	$pager.addEventListener('click', function (e) {
		var b = e.target.closest('[data-page]');
		if (!b || b.disabled) { return; }
		state.page = parseInt(b.getAttribute('data-page'), 10);
		load();
	});

	// Links between an order and its exchange order: show that order.
	document.addEventListener('click', function (e) {
		var g = e.target.closest('[data-goto]');
		if (!g) { return; }
		e.preventDefault();
		$q.value = g.textContent.replace('#', '').trim();
		state.q = $q.value; state.page = 1;
		load();
	});

	$q.addEventListener('input', A.debounce(function () {
		state.q = $q.value.trim();
		state.page = 1;
		load();
	}, 350));

	$per.addEventListener('change', function () {
		state.per = parseInt($per.value, 10);
		state.page = 1;
		persist();
		load();
	});

	document.getElementById('pg-select-all').addEventListener('change', function () {
		var on = this.checked;
		state.order.forEach(function (id) { if (on) { state.selected.add(id); } else { state.selected.delete(id); } });
		renderList();
	});

	$bar.addEventListener('click', function (e) {
		var b = e.target.closest('[data-bulk]');
		if (!b) { return; }
		var act = b.getAttribute('data-bulk');
		if (act === 'clear') { state.selected.clear(); renderList(); }
		if (act === 'print') { window.open(A.printUrl(Array.from(state.selected)), '_blank'); }
		if (act === 'sf') { bulkSend(); }
		if (act === 'unprint' || act === 'markprinted') { askPrintMove(b, act === 'unprint' ? 'undo' : 'printed'); }
		if (act === 'status') { bulkStatus(); }
	});

	$list.addEventListener('change', function (e) {
		var card = e.target.closest('.pg-order');
		if (!card) { return; }
		var id = parseInt(card.getAttribute('data-id'), 10);
		var act = e.target.getAttribute('data-act');
		if (act === 'select') {
			if (e.target.checked) { state.selected.add(id); } else { state.selected.delete(id); }
			card.classList.toggle('is-selected', e.target.checked);
			updateBar();
		}
		if (act === 'status') {
			var sel = e.target, val = sel.value, prev = state.orders[id].status;
			sel.disabled = true;
			if (val === 'rescheduled') { rsSet(id, sel, prev); return; }
			A.ajax('pg_orders_set_status', { order_id: id, status: val })
				.then(function (d) { A.toast('Status → ' + cfg.statuses[val], 'ok'); if (prev === 'rescheduled') { document.dispatchEvent(new CustomEvent('pg:rs-changed')); } replaceCard(d.order); })
				.catch(function (err) { A.toast(err.message, 'bad'); sel.value = prev; sel.disabled = false; });
		}
	});

	// Small drop-down menus on the card (copy, more).
	function closeMenus(except) {
		document.querySelectorAll('.pg-dd .pg-menu:not([hidden])').forEach(function (m) {
			if (m !== except) { m.hidden = true; m.parentNode.querySelector('[data-dd]').setAttribute('aria-expanded', 'false'); }
		});
	}
	document.addEventListener('click', function (e) {
		var t = e.target.closest('[data-dd]');
		if (t) {
			e.preventDefault();
			var m = t.parentNode.querySelector('.pg-menu');
			closeMenus(m);
			m.hidden = !m.hidden;
			t.setAttribute('aria-expanded', m.hidden ? 'false' : 'true');
			return;
		}
		closeMenus(e.target.closest('.pg-menu') && !e.target.closest('.pg-menu button') ? e.target.closest('.pg-menu') : null);
	});
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeMenus(null); } });

	$list.addEventListener('click', function (e) {
		var el = e.target.closest('[data-act]');
		if (!el || el.tagName === 'SELECT' || el.type === 'checkbox') { return; }
		var card = el.closest('.pg-order');
		if (!card) { return; }
		var id = parseInt(card.getAttribute('data-id'), 10);
		var act = el.getAttribute('data-act');
		var o = state.orders[id];
		switch (act) {
			case 'more': openMore(id); break;
			case 'edit': editOrder(id); break;
			case 'rs-set': rsSet(id); break;
			case 'rs-done': rsDone(id, el); break;
			case 'confirm': setConfirm(id, el, false); break;
			case 'call':
				A.busy(el, true);
				A.ajax('pg_call_outcome', { order_id: id, outcome: el.getAttribute('data-out') }).then(function (d) {
					A.toast(d.message, 'ok');
					applyCard(d.order);
					A.ajax('pg_orders_counts', countArgs()).then(renderTabs).catch(function () {});
				}).catch(function (err) { A.toast(err.message, 'bad'); A.busy(el, false); });
				break;
			case 'unconfirm': setConfirm(id, el, true); break;
			case 'history': history(id); break;
			case 'sf-send': sfSend(id); break;
			case 'sf-void': sfVoid(id, el); break;
			case 'sf-return': sfReturn(id); break;
			case 'cb-exchange': cbExchange(id); break;
			case 'exchange': exchange(id); break;
			case 'resend': resend(id); break;
			case 'copyall': A.copy(copyAllText(o)); break;
			case 'ret-receive': retItems(id, 'receive'); break;
			case 'ret-edit': retItems(id, 'save'); break;
			case 'ret-close': retClose(id, el); break;
			case 'sf-refresh':
				A.busy(el, true);
				A.ajax('pg_sf_refresh', { order_id: id }).then(function (d) { A.toast(d.message, 'ok'); replaceCard(d.order); refreshKpis(); })
					.catch(function (err) { A.toast(err.message, 'bad'); A.busy(el, false); });
				break;
			case 'print': window.open(A.printUrl([id]), '_blank'); break;
			case 'jpg': window.PGInvoiceJPG && window.PGInvoiceJPG.open(o); break;
			case 'wa': chooseWa(id); break;
			case 'chip': addNote(id, el.getAttribute('data-note'), el); break;
			case 'add-note':
				var inp = card.querySelector('[data-note-input]');
				if (inp.value.trim()) { addNote(id, inp.value.trim(), el); }
				break;
			case 'fraud-refresh': fraudCheck(id, true); break;
			case 'risk-toggle':
				var box = el.closest('.pg-risk'), det = box && box.querySelector('.pg-risk-detail');
				if (det) {
					det.hidden = !det.hidden;
					box.querySelector('.pg-risk-head').setAttribute('aria-expanded', det.hidden ? 'false' : 'true');
					box.querySelector('.pg-risk-more').textContent = det.hidden ? 'বিস্তারিত ▾' : 'বন্ধ করুন ▴';
				}
				break;
			case 'edit-note':
			case 'del-note':
				var noteEl = el.closest('[data-note-id]');
				var nid = noteEl.getAttribute('data-note-id');
				if (act === 'del-note') {
					if (!window.confirm('Delete this note?')) { return; }
					A.ajax('pg_orders_delete_note', { order_id: id, note_id: nid }).then(function (d) { renderNotes(id, d.notes); A.toast('Deleted', 'ok'); })
						.catch(function (err) { A.toast(err.message, 'bad'); });
				} else {
					var cur = noteEl.querySelector('.pg-note-text').textContent;
					noteEl.querySelector('.pg-note-text').innerHTML = '<textarea rows="2" style="width:100%">' + esc(cur) + '</textarea><div style="margin-top:6px;display:flex;gap:6px"><button class="pg-btn pg-btn-sm pg-btn-primary" data-act="save-note">Save</button></div>';
				}
				break;
			case 'save-note':
				var ne = el.closest('[data-note-id]');
				A.busy(el, true);
				A.ajax('pg_orders_edit_note', { order_id: id, note_id: ne.getAttribute('data-note-id'), note: ne.querySelector('textarea').value })
					.then(function (d) { renderNotes(id, d.notes); A.toast('Updated', 'ok'); })
					.catch(function (err) { A.toast(err.message, 'bad'); A.busy(el, false); });
				break;
		}
	});

	$list.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && !e.shiftKey && e.target.matches('[data-note-input]')) {
			e.preventDefault();
			var card = e.target.closest('.pg-order');
			card.querySelector('[data-act="add-note"]').click();
		}
	});


	/* ---------- Edit order ---------- */

	function editOrder(id) {
		var o = state.orders[id];
		var items = o.items.map(function (it) {
			return { item_id: it.item_id, product_id: it.product_id, name: it.name, qty: it.qty, price: it.unit, thumb: it.thumb };
		});
		var warn = '';
		if (o.courier && o.courier.status !== 'cancelled') {
			warn = '<div class="pg-alert pg-alert-warn">Already booked with ' + esc(o.courier.label || 'Steadfast') + ' (COD ' + A.money(o.courier.cod) + '). If the total changes, update the COD in the ' + esc(o.courier.label || 'Steadfast') + ' panel too.</div>';
		}
		if (o.coupons && o.coupons.length) {
			warn += '<div class="pg-alert pg-alert-warn">Coupon ' + esc(o.coupons.join(', ')) + ' will be replaced by the discount amount below.</div>';
		}
		var m = A.modal('Edit order #' + o.number,
			warn +
			'<div class="pg-edit">' +
			'<div class="pg-card"><div class="pg-card-head"><h2>Customer</h2></div>' +
				'<div class="pg-grid pg-grid-2">' +
					'<div class="pg-field"><label>Name</label><input type="text" data-c="name" value="' + esc(o.name) + '"></div>' +
					'<div class="pg-field"><label>Phone</label><input type="tel" data-c="phone" value="' + esc(o.phone_bd || o.phone) + '"></div>' +
				'</div>' +
				'<div class="pg-field"><label>Address</label><textarea rows="2" data-c="address" data-f="address">' + esc(o.address_1 || o.address) + '</textarea></div>' +
				'<div class="pg-grid pg-grid-2" data-geo-box>' +
					'<div class="pg-field"><label>District</label><select data-c="district" data-geo-d data-val="' + esc(o.geo && o.geo.d != null ? o.geo.d : '') + '"><option value="">…</option></select></div>' +
					'<div class="pg-field"><label>Thana / Upazila <span class="pg-muted">(optional)</span></label><select data-c="thana" data-geo-t data-val="' + esc(o.geo && o.geo.t != null ? o.geo.t : '') + '"><option value="">—</option></select></div>' +
				'</div>' +
				'<div class="pg-geo-zone" data-geo-zone hidden></div>' +
				'<div class="pg-field"><label>Alternative phone</label><input type="tel" data-c="alt_phone" value="' + esc(o.alt_phone) + '"></div>' +
				'<div class="pg-field"><label>Email</label><input type="email" data-c="email" value="' + esc(o.email) + '" placeholder="optional"></div>' +
				'<div class="pg-field"><label>Customer note</label><textarea rows="2" data-c="note">' + esc(o.customer_note) + '</textarea></div>' +
			'</div>' +
			'<div class="pg-card"><div class="pg-card-head"><h2>Products</h2></div>' +
				'<div class="pg-edit-head"><span></span><span>Product</span><span>Price</span><span>Qty</span><span>Total</span><span></span></div>' +
				'<div data-items></div>' +
				'<div class="pg-grid pg-grid-2" style="margin-top:12px">' +
					'<div class="pg-field"><label>Discount (৳)</label><input type="number" min="0" step="1" data-discount value="' + Math.round(o.discount || 0) + '"></div>' +
					'<div class="pg-field"><label>Delivery charge (৳)</label><input type="number" min="0" step="1" data-delivery value="' + Math.round(o.shipping || 0) + '"></div>' +
				'</div>' +
				'<div class="pg-pkg-sum" data-sum></div>' +
			'</div>' +
			'<div class="pg-card"><div class="pg-card-head"><h2>Add products</h2></div><div data-picker></div></div>' +
			'</div>' +
			'<div class="pg-form-actions pg-edit-actions"><button type="button" class="pg-btn" data-close>Cancel</button><button type="button" class="pg-btn pg-btn-primary" data-save>Save changes</button></div>',
			{ center: true, wide: true });
		var body = m.body;

		function renderItems() {
			body.querySelector('[data-items]').innerHTML = items.length ? items.map(function (it, i) {
				return '<div class="pg-edit-row" data-i="' + i + '">' +
					(it.thumb ? '<img src="' + esc(it.thumb) + '" alt="">' : '<span class="pg-thumb-ph"></span>') +
					'<div class="nm">' + esc(it.name) + (it.item_id ? '' : ' <span class="pg-badge pg-badge-info">new</span>') + '</div>' +
					'<input type="number" min="0" step="1" data-price="' + i + '" value="' + esc(it.price) + '" aria-label="Unit price">' +
					'<input type="number" min="1" step="1" data-qty="' + i + '" value="' + esc(it.qty) + '" aria-label="Quantity">' +
					'<div class="lt" data-lt="' + i + '">' + A.money(it.price * it.qty) + '</div>' +
					'<button type="button" class="pg-btn pg-btn-sm pg-btn-bad" data-rm="' + i + '" aria-label="Remove">✕</button></div>';
			}).join('') : '<div class="pg-pp-cart-empty">No products — add at least one from the list below.</div>';
			renderSum();
			if (picker) { picker.refresh(); }
		}
		function renderSum() {
			var sub = items.reduce(function (s, it) { return s + (Number(it.price) || 0) * it.qty; }, 0);
			var disc = Math.min(Number(body.querySelector('[data-discount]').value) || 0, sub);
			var del = Number(body.querySelector('[data-delivery]').value) || 0;
			items.forEach(function (it, i) { var el = body.querySelector('[data-lt="' + i + '"]'); if (el) { el.textContent = A.money((Number(it.price) || 0) * it.qty); } });
			body.querySelector('[data-sum]').innerHTML =
				'<div><span>Subtotal</span><span>' + A.money(sub) + '</span></div>' +
				(disc ? '<div><span>Discount</span><span>-' + A.money(disc) + '</span></div>' : '') +
				'<div><span>Delivery</span><span>' + A.money(del) + '</span></div>' +
				'<div class="total"><span>New total</span><span>' + A.money(sub - disc + del) + '</span></div>' +
				(Math.abs(sub - disc + del - o.total) > 0.5 ? '<div class="pg-muted"><span>Current total</span><span>' + A.money(o.total) + '</span></div>' : '');
		}
		body.addEventListener('input', function (e) {
			var t = e.target, pi = t.getAttribute('data-price'), qi = t.getAttribute('data-qty');
			if (pi !== null) { items[pi].price = Number(t.value); renderSum(); }
			else if (qi !== null) { items[qi].qty = Math.max(1, parseInt(t.value, 10) || 1); renderSum(); }
			else if (t.hasAttribute('data-discount') || t.hasAttribute('data-delivery')) { renderSum(); }
		});
		body.addEventListener('click', function (e) {
			var rm = e.target.closest('[data-rm]');
			if (rm) { items.splice(parseInt(rm.getAttribute('data-rm'), 10), 1); renderItems(); return; }
		});
		var picker = null;
		picker = window.PGProductPicker.mount(body.querySelector('[data-picker]'), {
			onAdd: function (p) {
				var ex = items.find(function (it) { return it.product_id === p.id; });
				if (ex) { ex.qty++; } else { items.push({ item_id: 0, product_id: p.id, name: p.name, qty: 1, price: p.price, thumb: p.thumb }); }
				renderItems();
				A.toast('Added: ' + p.name, 'ok');
			},
			inOrder: function (pid) {
				return items.reduce(function (n, it) { return n + (it.product_id === pid ? it.qty : 0); }, 0);
			}
		});
		body.querySelector('[data-save]').addEventListener('click', function () {
			var b = this, cust = {};
			body.querySelectorAll('[data-c]').forEach(function (el) { cust[el.getAttribute('data-c')] = el.value.trim(); });
			if (!items.length) { A.toast('Add at least one product.', 'bad'); return; }
			A.busy(b, true);
			A.ajax('pg_orders_save', {
				order_id: id, customer: cust,
				items: items.map(function (it) { return { item_id: it.item_id, product_id: it.product_id, qty: it.qty, price: it.price }; }),
				discount: body.querySelector('[data-discount]').value, delivery: body.querySelector('[data-delivery]').value
			}).then(function (d) {
				A.toast(d.message, 'ok');
				if (d.warning) { A.toast(d.warning, 'bad'); }
				m.close();
				replaceCard(d.order);
			}).catch(function (err) { A.toast(err.message, 'bad'); A.busy(b, false); });
		});
		renderItems();
		// District / thana dropdowns; a changed delivery zone updates the delivery charge.
		if (window.PGOrderForm && window.PGOrderForm.initGeo) {
			var geoBox = body.querySelector('.pg-edit'), geoReady = false;
			geoBox.addEventListener('pg:zone', function (e) {
				if (!geoReady || !e.detail) { return; }
				var dl = body.querySelector('[data-delivery]');
				if (dl && Number(dl.value) !== Number(e.detail.fee)) { dl.value = Math.round(e.detail.fee); renderSum(); A.toast('Delivery charge set to ' + A.money(e.detail.fee) + ' (' + e.detail.label + ')', 'ok'); }
			});
			window.PGOrderForm.initGeo(geoBox, { detect: true }).then(function () { geoReady = true; });
		}
	}

	/* ---------- Courier sync ---------- */

	var syncBtn = document.getElementById('pg-sync');
	if (syncBtn) {
		syncBtn.addEventListener('click', function () {
			A.busy(syncBtn, true);
			A.ajax('pg_sf_sync', {}).then(function (d) {
				A.toast(d.message, d.data.changed ? 'ok' : '');
				var note = document.getElementById('pg-sync-note');
				if (note) { note.textContent = 'Courier status last synced: just now (auto-sync every 30 min)'; }
				renderKpis(d.kpis);
				if (d.data.changed) { load(true); }
			}).catch(function (e) { A.toast(e.message, 'bad'); }).finally(function () { A.busy(syncBtn, false); });
		});
	}

	// "New order" opens the screenshot / manual order creator in a modal.
	var newBtn = document.getElementById('pg-new-order');
	if (newBtn) {
		newBtn.addEventListener('click', function () {
			if (!window.PGOcrForm) { window.location.href = cfg.newOrderUrl; return; }
			var m = A.modal('New order', '', { center: true, wide: true });
			window.PGOcrForm.mount(m.body, { onCreated: function () { load(true); } });
		});
	}

	// Refresh when returning to the tab (another device may have changed orders).
	var lastLoad = Date.now();
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'visible' && Date.now() - lastLoad > 60000 && !state.loading) {
			lastLoad = Date.now();
			load(true);
		}
	});

	load();
})();
