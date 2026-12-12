/* Product Glide — settings screens: feature cards, switches, live previews,
 * repeaters and the unsaved-changes bar. Works on top of plain form fields, so
 * every value is still posted by the normal form. */
(function () {
	'use strict';
	var form = document.querySelector('.pg-form');
	if (!form) { return; }
	var $ = function (sel, root) { return (root || document).querySelector(sel); };
	var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
	var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
	var BN = '০১২৩৪৫৬৭৮৯';
	var bn = function (s) { return String(s).replace(/[0-9]/g, function (d) { return BN[d]; }); };
	var num = function (v) {
		v = String(v || '').replace(/[০-৯]/g, function (d) { return BN.indexOf(d); }).replace(/[^0-9.]/g, '');
		return v === '' ? null : parseFloat(v);
	};
	var money = function (n) { return '৳' + bn(String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ',')); };
	var dataEl = $('#pg-ui-data');
	var DATA = {};
	try { DATA = dataEl ? JSON.parse(dataEl.textContent) : {}; } catch (e) { DATA = {}; }
	var PRODUCTS = DATA.products || {};
	var tab = (form.querySelector('[name="pg_section"]') || {}).value || '';
	var fire = function (el) { el.dispatchEvent(new Event('input', { bubbles: true })); };

	/* ---------- Plain tabs: group each heading's fields into a card ---------- */
	if (!$('.pg-fx', form)) {
		var kids = Array.prototype.slice.call(form.children);
		var sec = null, groups = [];
		kids.forEach(function (el) {
			if (el.tagName === 'INPUT' && el.type === 'hidden') { return; }
			if (el.classList.contains('pg-form-actions')) { return; }
			if (el.classList.contains('pg-set-h') || !sec) {
				sec = document.createElement('div');
				sec.className = 'pg-sec';
				el.parentNode.insertBefore(sec, el);
				groups.push(sec);
			}
			sec.appendChild(el);
		});
		form.classList.add('pg-form-grouped');
	}

	/* ---------- Feature cards ---------- */
	var KEY = 'pgOpen:' + tab;
	var opened = {};
	try { opened = JSON.parse(sessionStorage.getItem(KEY) || '{}'); } catch (e) { opened = {}; }
	var remember = function () { try { sessionStorage.setItem(KEY, JSON.stringify(opened)); } catch (e) {} };
	var setOpen = function (card, open) {
		card.classList.toggle('is-open', open);
		var h = $('.pg-fx-head', card);
		if (h) { h.setAttribute('aria-expanded', open ? 'true' : 'false'); }
		opened[card.id] = open ? 1 : 0;
		remember();
		if (open) { setTimeout(function () { document.dispatchEvent(new CustomEvent('pg:fx-open', { detail: card })); }, 0); }
	};
	var autoState = function (card) {
		if (!card.hasAttribute('data-fx-auto')) { return; }
		var on = $$('.pg-fx-main input, .pg-fx-main textarea, .pg-fx-main select', card).some(function (el) {
			if (el.type === 'checkbox' || el.type === 'radio') { return el.type === 'checkbox' && el.checked; }
			if (el.type === 'hidden' || el.type === 'button') { return false; }
			return String(el.value || '').trim() !== '';
		});
		card.classList.toggle('is-on', on);
	};
	$$('.pg-fx').forEach(function (card) {
		if (opened[card.id] === 1) { setOpen(card, true); }
		var head = $('.pg-fx-head', card);
		head.addEventListener('click', function (e) {
			if (e.target.closest('.pg-switch')) { return; }
			setOpen(card, !card.classList.contains('is-open'));
		});
		head.addEventListener('keydown', function (e) {
			if ((e.key === 'Enter' || e.key === ' ') && e.target === head) { e.preventDefault(); setOpen(card, !card.classList.contains('is-open')); }
		});
		var sw = $('[data-fx-switch]', card);
		if (sw) {
			sw.addEventListener('change', function () {
				card.classList.toggle('is-on', sw.checked);
				if (sw.checked) { setOpen(card, true); }
			});
		}
		card.addEventListener('input', function () { autoState(card); });
		card.addEventListener('change', function () { autoState(card); });
	});

	/* ---------- Simple text bindings ---------- */
	var paintOut = function (key, val, root) {
		$$('[data-out="' + key + '"]', root || document).forEach(function (o) {
			var v = String(val || '').trim();
			var shown = v !== '' ? v : (o.getAttribute('data-def') || '');
			o.textContent = shown;
			o.classList.toggle('is-blank', shown === '');
		});
	};
	$$('[data-bind]').forEach(function (el) {
		var key = el.getAttribute('data-bind');
		var root = el.closest('.pg-fx') || document;
		var run = function () { paintOut(key, el.value, root); };
		el.addEventListener('input', run);
		run();
	});

	/* ---------- Fill buttons ---------- */
	$$('[data-fill]').forEach(function (b) {
		b.addEventListener('click', function () {
			var map = {};
			try { map = JSON.parse(b.getAttribute('data-fill')); } catch (e) {}
			Object.keys(map).forEach(function (name) {
				var el = form.querySelector('[name="' + name + '"]');
				if (el) { el.value = map[name]; fire(el); }
			});
		});
	});

	/* ---------- Store: add-on at checkout ---------- */
	var bumpSel = $('[data-bump-product]');
	if (bumpSel) {
		var bumpPrice = $('[data-bump-price]');
		var paintBump = function () {
			var p = PRODUCTS[bumpSel.value];
			var box = $('[data-prev="bump"]'), empty = $('[data-prev-empty="bump"]');
			box.hidden = !p; empty.hidden = !!p;
			if (!p) { return; }
			$('[data-out="bump-img"]').src = p.i;
			$('[data-out="bump-name"]').textContent = p.n;
			var offer = num(bumpPrice.value);
			var price = offer === null ? p.p : offer;
			$('[data-out="bump-price"]').innerHTML = (price < p.p ? '<del>' + esc(money(p.p)) + '</del> ' : '') + esc(money(price));
		};
		bumpSel.addEventListener('change', paintBump);
		bumpPrice.addEventListener('input', paintBump);
		paintBump();
	}

	/* ---------- Store: bundles ---------- */
	var chipPicker = function (sel, onChange) {
		sel.classList.add('pg-pick-hidden');
		var wrap = document.createElement('div');
		wrap.className = 'pg-chips-pick';
		sel.parentNode.insertBefore(wrap, sel.nextSibling);
		var paint = function () {
			var html = '';
			$$('option', sel).forEach(function (o) {
				if (!o.selected) { return; }
				var p = PRODUCTS[o.value] || { n: o.textContent, p: 0, i: '' };
				html += '<span class="pg-chip-p">' + (p.i ? '<img src="' + esc(p.i) + '" alt="">' : '') + '<span>' + esc(p.n) + '<small>' + esc(money(p.p)) + '</small></span><button type="button" data-rm="' + esc(o.value) + '" aria-label="Remove">×</button></span>';
			});
			html += '<select class="pg-chip-add"><option value="">+ ' + esc('প্রোডাক্ট যোগ করুন') + '</option>';
			$$('option', sel).forEach(function (o) {
				if (!o.selected) { html += '<option value="' + esc(o.value) + '">' + esc(o.textContent) + '</option>'; }
			});
			html += '</select>';
			wrap.innerHTML = html;
		};
		wrap.addEventListener('click', function (e) {
			var b = e.target.closest('[data-rm]');
			if (!b) { return; }
			var o = sel.querySelector('option[value="' + b.getAttribute('data-rm') + '"]');
			if (o) { o.selected = false; }
			paint(); onChange(); fire(sel);
		});
		wrap.addEventListener('change', function (e) {
			if (!e.target.classList.contains('pg-chip-add') || !e.target.value) { return; }
			var o = sel.querySelector('option[value="' + e.target.value + '"]');
			if (o) { o.selected = true; }
			paint(); onChange(); fire(sel);
		});
		paint();
	};
	$$('.pg-bx').forEach(function (bx) {
		var sel = $('[data-bx-products]', bx), price = $('[data-bx-price]', bx), title = $('[data-bx-title]', bx), sw = $('[data-bx-switch]', bx), sc = $('[data-bx-sc]', bx);
		var n = bx.getAttribute('data-bundle');
		var paint = function () {
			var ids = $$('option', sel).filter(function (o) { return o.selected; }).map(function (o) { return o.value; });
			var reg = 0, names = [];
			ids.forEach(function (id) { var p = PRODUCTS[id]; if (p) { reg += p.p; names.push(p.n); } });
			var pr = num(price.value);
			var name = title.value.trim();
			$('[data-out="bx-name"]', bx).textContent = name || ('Bundle ' + n);
			$('[data-out="bx-title"]', bx).textContent = name || 'একসাথে নিন';
			$('[data-out="bx-items"]', bx).textContent = names.join(' + ');
			var save = pr !== null && reg > 0 && pr < reg ? reg - pr : 0;
			$('[data-out="bx-price"]', bx).innerHTML = pr === null ? '' : (save ? '<del>' + esc(money(reg)) + '</del> ' : '') + '<strong>' + esc(money(pr)) + '</strong>' + (save ? ' <em>' + esc(money(save)) + ' কম</em>' : '');
			var sum = $('[data-out="bx-sum"]', bx);
			if (ids.length < 2) {
				sum.textContent = 'অন্তত ২টা প্রোডাক্ট লাগবে।';
				sum.className = 'pg-fx-hint is-warn';
			} else {
				sum.textContent = 'আলাদা কিনলে ' + money(reg) + (pr !== null ? (save ? ' · সেটে ক্রেতা বাঁচাবেন ' + money(save) + ' (' + bn(Math.round(save * 100 / reg)) + '%)' : (pr > reg ? ' · সেটের দাম আলাদা দামের চেয়ে বেশি!' : '')) : '');
				sum.className = 'pg-fx-hint' + (pr !== null && pr > reg ? ' is-warn' : '');
			}
			var ok = ids.length >= 2 && pr !== null && pr > 0;
			$('.pg-bundle', bx).parentNode.hidden = !ok;
			$('[data-out="bx-empty"]', bx).hidden = ok;
			var badge = $('[data-out="bx-save"]', bx);
			badge.textContent = save ? bn(Math.round(save * 100 / reg)) + '% ছাড়' : '';
			badge.hidden = !save;
			if (sc) { sc.setAttribute('data-copy', ids.length ? '[pg_bundles product="' + ids[0] + '"]' : '[pg_bundles]'); }
		};
		chipPicker(sel, paint);
		price.addEventListener('input', paint);
		title.addEventListener('input', paint);
		sw.addEventListener('change', function () { bx.classList.toggle('is-on', sw.checked); countBundles(); });
		$('.pg-bx-head', bx).addEventListener('click', function (e) {
			if (e.target.closest('.pg-switch')) { return; }
			bx.classList.toggle('is-closed');
		});
		paint();
	});
	var countBundles = function () {
		var card = $('#pg-fx-bundles');
		if (!card) { return; }
		var all = $$('.pg-bx', card), on = all.filter(function (b) { return b.classList.contains('is-on'); }).length;
		$('.pg-fx-count', card).textContent = on + ' / ' + all.length;
		card.classList.toggle('is-on', on > 0);
	};
	var bxAdd = $('[data-bx-add]');
	if (bxAdd) {
		var toggleAdd = function () { bxAdd.hidden = !$('.pg-bx.is-empty'); };
		bxAdd.addEventListener('click', function () {
			var next = $('.pg-bx.is-empty');
			if (next) { next.classList.remove('is-empty'); $('[data-bx-title]', next).focus(); }
			toggleAdd();
		});
		toggleAdd();
	}

	/* ---------- Store: returning-buyer discount ---------- */
	var retAmt = $('[data-ret-amount]');
	if (retAmt) {
		var paintRet = function () {
			var a = num(retAmt.value) || 0;
			$('[data-out="ret-amount"]').textContent = '−' + money(a);
			$('[data-out="ret-total"]').textContent = money(Math.max(0, 1200 - Math.min(a, 1200)) + 60);
		};
		retAmt.addEventListener('input', paintRet);
		paintRet();
	}

	/* ---------- Repeaters synced to a textarea ---------- */
	$$('[data-rep]').forEach(function (rep) {
		var kind = rep.getAttribute('data-rep');
		var ta = document.getElementById(rep.getAttribute('data-target'));
		if (!ta) { return; }
		var opts = {};
		try { opts = JSON.parse(rep.getAttribute('data-opts') || '{}'); } catch (e) {}
		var sep = kind === 'redirects' ? ' => ' : ' = ';
		var parse = function () {
			return ta.value.split(/\r?\n/).map(function (l) {
				var m = kind === 'redirects' ? l.split(/=>?/) : l.split('=');
				if (m.length < 2) { return null; }
				var a = m.shift().trim(), b = m.join('=').replace(/^>/, '').trim();
				return a || b ? [a, b] : null;
			}).filter(Boolean);
		};
		var row = function (a, b) {
			var right;
			if (kind === 'map') {
				right = '<select data-b>' + Object.keys(opts).map(function (k) { return '<option value="' + esc(k) + '"' + (k === b ? ' selected' : '') + '>' + esc(opts[k]) + '</option>'; }).join('') + '</select>';
			} else {
				right = '<input type="text" data-b value="' + esc(b) + '" placeholder="/new-page/">';
			}
			return '<div class="pg-rep-row"><input type="text" data-a value="' + esc(a) + '" placeholder="' + (kind === 'map' ? 'লেখক' : 'old-page') + '"><span class="pg-rep-arrow dashicons dashicons-arrow-right-alt"></span>' + right + '<button type="button" class="pg-rep-x" aria-label="Remove">×</button></div>';
		};
		var paint = function () {
			var rows = parse();
			rep.innerHTML = rows.length ? rows.map(function (r) { return row(r[0], r[1]); }).join('') : '<div class="pg-rep-empty">' + esc(kind === 'map' ? 'কোনো সারি নেই।' : 'এখনো কোনো রিডাইরেক্ট নেই।') + '</div>';
		};
		var write = function () {
			ta.value = $$('.pg-rep-row', rep).map(function (r) {
				var a = $('[data-a]', r).value.trim(), b = $('[data-b]', r).value.trim();
				return a && b ? a + sep + b : '';
			}).filter(Boolean).join('\n');
			fire(ta);
		};
		rep.addEventListener('input', write);
		rep.addEventListener('change', write);
		rep.addEventListener('click', function (e) {
			if (!e.target.classList.contains('pg-rep-x')) { return; }
			e.target.closest('.pg-rep-row').remove();
			write();
			if (!$('.pg-rep-row', rep)) { paint(); }
		});
		ta.addEventListener('change', paint);
		var add = $('[data-rep-add="' + kind + '"]');
		if (add) {
			add.addEventListener('click', function () {
				var empty = $('.pg-rep-empty', rep);
				if (empty) { empty.remove(); }
				rep.insertAdjacentHTML('beforeend', row('', kind === 'map' ? Object.keys(opts)[0] : ''));
				$('.pg-rep-row:last-child [data-a]', rep).focus();
			});
		}
		paint();
	});

	/* ---------- FAQ builder ---------- */
	var faq = $('[data-faq]');
	if (faq) {
		var fta = document.getElementById(faq.getAttribute('data-target'));
		var fparse = function () {
			var groups = [], g = null, q = null;
			fta.value.split(/\r?\n/).forEach(function (l) {
				l = l.trim();
				var m;
				if ((m = l.match(/^\[(.+)\]$/))) { g = { slug: m[1].trim(), items: [] }; groups.push(g); q = null; }
				else if (g && (m = l.match(/^Q\s*[:：]\s*(.+)$/i))) { q = { q: m[1].trim(), a: '' }; g.items.push(q); }
				else if (g && q && (m = l.match(/^A\s*[:：]\s*(.+)$/i))) { q.a = m[1].trim(); q = null; }
			});
			return groups;
		};
		var qrow = function (it) {
			return '<div class="pg-faq-qa"><div class="pg-faq-q"><span>প্রশ্ন</span><input type="text" data-q value="' + esc(it.q) + '"></div><div class="pg-faq-a"><span>উত্তর</span><textarea rows="2" data-a>' + esc(it.a) + '</textarea></div><button type="button" class="pg-rep-x" data-x-q aria-label="Remove">×</button></div>';
		};
		var gcard = function (g) {
			return '<div class="pg-faq-g"><div class="pg-faq-gh"><span class="dashicons dashicons-media-default"></span><span class="pg-faq-url">' + esc((DATA.home || '/').replace(/^https?:\/\//, '')) + '</span><input type="text" data-slug value="' + esc(g.slug) + '" placeholder="about"><span>/</span><button type="button" class="pg-rep-x" data-x-g aria-label="Remove page">×</button></div>' +
				g.items.map(qrow).join('') + '<button type="button" class="pg-btn pg-btn-ghost pg-btn-sm" data-add-q><span class="dashicons dashicons-plus"></span>' + esc('প্রশ্ন যোগ করুন') + '</button></div>';
		};
		var fpaint = function () {
			var gs = fparse();
			faq.innerHTML = gs.length ? gs.map(gcard).join('') : '<div class="pg-rep-empty">' + esc('এখনো কোনো প্রশ্ন নেই।') + '</div>';
			fgrowAll();
			fpreview();
		};
		var fgrow = function (t) { if (t && t.scrollHeight) { t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; } };
		var fgrowAll = function () { $$('[data-a]', faq).forEach(fgrow); };
		var fwrite = function () {
			var out = [];
			$$('.pg-faq-g', faq).forEach(function (g) {
				var slug = $('[data-slug]', g).value.trim().replace(/^\/+|\/+$/g, '');
				if (!slug) { return; }
				var items = $$('.pg-faq-qa', g).map(function (r) { return [$('[data-q]', r).value.replace(/\s+/g, ' ').trim(), $('[data-a]', r).value.replace(/\s+/g, ' ').trim()]; }).filter(function (p) { return p[0] && p[1]; });
				out.push('[' + slug + ']');
				items.forEach(function (p) { out.push('Q: ' + p[0]); out.push('A: ' + p[1]); });
				out.push('');
			});
			fta.value = out.join('\n').trim();
			fire(fta);
			fpreview();
		};
		var fpreview = function () {
			var gs = fparse().filter(function (g) { return g.items.length; });
			var box = $('.pg-serp'), empty = $('[data-out="faq-empty"]');
			if (!box) { return; }
			box.hidden = !gs.length; empty.hidden = !!gs.length;
			if (!gs.length) { return; }
			$('[data-out="faq-url"]').textContent = (DATA.home || '').replace(/^https?:\/\//, '') + gs[0].slug + '/';
			$('[data-out="faq-q"]').innerHTML = gs[0].items.slice(0, 3).map(function (it) { return '<details><summary>' + esc(it.q) + '</summary><p>' + esc(it.a) + '</p></details>'; }).join('');
			var c = 0; gs.forEach(function (g) { c += g.items.length; });
			var cnt = $('#pg-fx-faq .pg-fx-count');
			if (cnt) { cnt.textContent = c + ' Q'; }
		};
		faq.addEventListener('input', function (e) { if (e.target.matches('[data-a]')) { fgrow(e.target); } fwrite(); });
		document.addEventListener('pg:fx-open', fgrowAll);
		faq.addEventListener('click', function (e) {
			if (e.target.closest('[data-add-q]')) {
				var g = e.target.closest('.pg-faq-g');
				e.target.closest('[data-add-q]').insertAdjacentHTML('beforebegin', qrow({ q: '', a: '' }));
				$$('[data-q]', g).pop().focus();
			} else if (e.target.hasAttribute('data-x-q')) {
				e.target.closest('.pg-faq-qa').remove(); fwrite();
			} else if (e.target.hasAttribute('data-x-g')) {
				if (window.confirm('এই পেজের সব প্রশ্ন মুছে যাবে। ঠিক আছে?')) { e.target.closest('.pg-faq-g').remove(); fwrite(); if (!$('.pg-faq-g', faq)) { fpaint(); } }
			}
		});
		fta.addEventListener('change', fpaint);
		var fadd = $('[data-faq-add]');
		if (fadd) {
			fadd.addEventListener('click', function () {
				var empty = $('.pg-rep-empty', faq);
				if (empty) { empty.remove(); }
				faq.insertAdjacentHTML('beforeend', gcard({ slug: '', items: [{ q: '', a: '' }] }));
				$$('[data-slug]', faq).pop().focus();
			});
		}
		fpaint();
	}

	/* ---------- Book check ---------- */
	var bookPick = $('[data-book-pick]');
	if (bookPick) {
		var books = DATA.books || [];
		var L = { author: 'লেখক', isbn: 'ISBN', publisher: 'প্রকাশনী', edition: 'সংস্করণ', pages: 'পৃষ্ঠা', languages: 'ভাষা' };
		bookPick.innerHTML = books.map(function (b, i) { return '<option value="' + i + '">' + esc(b.n) + '</option>'; }).join('');
		var paintBook = function () {
			var b = books[bookPick.value], out = $('[data-out="book-facts"]');
			if (!b) { out.innerHTML = '<div class="pg-prev-empty">' + esc('কোনো প্রোডাক্ট নেই।') + '</div>'; return; }
			var f = b.f || {};
			if (f._set) { out.innerHTML = '<div class="pg-book-st is-skip">' + esc('সেট ক্যাটাগরিতে আছে, বই হিসেবে ধরা হবে না।') + '</div>'; return; }
			var isBook = !!(f.author || f.isbn);
			var rows = Object.keys(L).map(function (k) { return '<div><span>' + esc(L[k]) + '</span><b class="' + (f[k] ? '' : 'is-miss') + '">' + esc(f[k] || 'পাওয়া যায়নি') + '</b></div>'; }).join('');
			out.innerHTML = '<div class="pg-book-st ' + (isBook ? 'is-ok' : 'is-skip') + '">' + esc(isBook ? 'Google-এ বই হিসেবে যাবে' : 'লেখক বা ISBN পাওয়া যায়নি, তাই বই হিসেবে যাবে না') + '</div><div class="pg-book-rows">' + rows + '</div>';
		};
		bookPick.addEventListener('change', paintBook);
		paintBook();
	}

	/* ---------- Organization tags ---------- */
	var knows = $('[data-bind="org-knows"]');
	if (knows) {
		var paintKnows = function () {
			$('[data-out="org-knows"]').innerHTML = knows.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean).map(function (t) { return '<span>' + esc(t) + '</span>'; }).join('');
		};
		knows.addEventListener('input', paintKnows);
		paintKnows();
	}

	/* ---------- llms.txt live view ---------- */
	var llms = $('[data-llms-load]');
	if (llms) {
		llms.addEventListener('click', function () {
			var pre = $('[data-out="llms"]');
			pre.hidden = false;
			pre.textContent = '…';
			fetch(llms.getAttribute('data-llms-load') + '?t=' + Date.now(), { credentials: 'omit' })
				.then(function (r) { return r.text(); })
				.then(function (t) { pre.textContent = t; })
				.catch(function () { pre.textContent = 'ফাইলটা আনা গেল না।'; });
		});
	}

	/* ---------- Unsaved changes ---------- */
	var actions = $('.pg-form-actions', form);
	var dirty = false;
	if (actions) {
		actions.classList.add('pg-savebar');
		actions.insertAdjacentHTML('afterbegin', '<span class="pg-savebar-st"><i></i><span data-st>' + esc('সব সেভ করা আছে') + '</span></span>');
		var st = $('[data-st]', actions);
		var mark = function () {
			if (dirty) { return; }
			dirty = true;
			actions.classList.add('is-dirty');
			st.textContent = 'পরিবর্তন সেভ হয়নি';
		};
		form.addEventListener('input', mark);
		form.addEventListener('change', mark);
		form.addEventListener('submit', function () { dirty = false; st.textContent = 'সেভ হচ্ছে…'; });
		window.addEventListener('beforeunload', function (e) {
			if (!dirty) { return; }
			e.preventDefault();
			e.returnValue = '';
		});
	}
})();
