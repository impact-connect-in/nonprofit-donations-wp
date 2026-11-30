/* Impact Connect Nonprofits Donation - donate form. No dependencies. */
(function () {
	'use strict';
	var cfg = window.ICND || {};
	var t = cfg.i18n || {};

	function post(path, data) {
		return fetch(cfg.api + path, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(data)
		}).then(function (r) {
			return r.json().then(function (j) {
				if (!r.ok) { throw new Error((j && j.message) || t.error); }
				return j;
			});
		});
	}

	function setup(wrap) {
		var form = wrap.querySelector('.icnd-form');
		var msg = form.querySelector('.icnd-msg');
		var btn = form.querySelector('.icnd-submit');
		var other = form.querySelector('.icnd-other');
		var want = form.querySelector('[name=want_80g]');
		var panRow = form.querySelector('.icnd-pan');
		var addrRow = form.querySelector('.icnd-addr');

		var steps = wrap.querySelectorAll('.icnd-steps li');
		var panels = form.querySelectorAll('.icnd-step');
		function goStep(n) {
			panels.forEach(function (p) { p.hidden = (String(n) !== p.getAttribute('data-step')); });
			steps.forEach(function (li) {
				var k = parseInt(li.getAttribute('data-s'), 10);
				li.className = k === n ? 'is-on' : (k < n ? 'is-done' : '');
			});
			if (wrap.scrollIntoView && n !== 1) { wrap.scrollIntoView({ block: 'start', behavior: 'smooth' }); }
		}
		var nextBtn = form.querySelector('.icnd-next'), backBtn = form.querySelector('.icnd-back'), err1 = form.querySelector('.icnd-msg1');
		if (nextBtn) {
			nextBtn.addEventListener('click', function () {
				if (amount() < (t.min || 1)) { err1.textContent = t.minErr; err1.hidden = false; return; }
				err1.hidden = true;
				fillImpact();
				goStep(2);
			});
		}
		function inr(n) { return '\u20B9' + Number(n).toLocaleString('en-IN'); }
		var range = form.querySelector('.icnd-range'), STEP = 50, rangeMax = 0, rangeMin = t.min || 1;
		function slideAmt(v) { v = parseInt(v, 10) || 0; return v <= 0 ? rangeMin : Math.max(rangeMin, v * STEP); }
		function setAmount(n) {
			var o = form.querySelector('[name=amount_choice][value=other]');
			if (o) { o.checked = true; var w = other.closest('.icnd-other-wrap') || other; w.hidden = false; other.value = n; }
		}
		function drawImpact() {
			var box = form.querySelector('.icnd-impact'); if (!box) { return; }
			var amt = amount(), d = causeSel ? form.querySelector('.icnd-cdetail[data-for="' + causeSel.value + '"]') : null;
			var tiers = []; try { tiers = d ? JSON.parse(d.getAttribute('data-impact') || '[]') : []; } catch (x) { tiers = []; }
			var goal = d ? parseInt(d.getAttribute('data-goal'), 10) || 0 : 0, got = d ? parseInt(d.getAttribute('data-got'), 10) || 0 : 0;
			var a = box.querySelector('.icnd-imp-amt'), ul = box.querySelector('.icnd-imp-list'), sh = box.querySelector('.icnd-imp-share'), hint = box.querySelector('.icnd-imp-hint');
			var title = d && causeSel.selectedOptions[0] ? causeSel.selectedOptions[0].textContent : '';
			a.textContent = '';
			var b = document.createElement('strong'); b.textContent = inr(amt);
			a.appendChild(document.createTextNode((t.impHelp || '') + ' ')); a.appendChild(b);
			a.appendChild(document.createTextNode(' ' + (title ? '\u2192 ' + title : (t.impGen || ''))));
			ul.innerHTML = '';
			var open = 0;
			tiers.forEach(function (x) {
				var on = amt >= x[0]; if (on) { open++; }
				var li = document.createElement('li'); li.className = on ? 'is-on' : 'is-lock';
				var k = document.createElement('b'); k.textContent = on ? '\u2713 ' + inr(x[0]) : inr(x[0]);
				li.appendChild(k);
				var n = on ? Math.floor(amt / x[0]) : 0;
				li.appendChild(document.createTextNode(' ' + x[1] + (n > 1 ? '  (\u00D7' + n + ')' : '')));
				ul.appendChild(li);
			});
			if (tiers.length) {
				hint.hidden = false;
				var nxt = tiers.filter(function (x) { return amt < x[0]; })[0];
				hint.textContent = open === 0 ? (t.impFrom || 'From') + ' ' + inr(tiers[0][0]) + ': ' + tiers[0][1] : (nxt ? (t.impMore || 'Slide to') + ' ' + inr(nxt[0]) + ' ' + (t.impUnlock || 'to add') + ': ' + nxt[1] : (t.impAll || 'Every line above is covered by your donation.'));
			} else { hint.hidden = true; }
			var need = goal - got;
			if (goal > 0 && need > 0) {
				sh.hidden = false;
				var pct = Math.min(100, amt / need * 100);
				sh.querySelector('.icnd-bar span').style.width = Math.max(2, pct) + '%';
				sh.querySelector('p').textContent = (pct < 1 ? '<1' : Math.round(pct * 10) / 10) + '% ' + (t.impNeed || '');
			} else { sh.hidden = true; }
		}
		function fillImpact() {
			var box = form.querySelector('.icnd-impact'); if (!box) { return; }
			box.hidden = false;
			var amt = amount(), d = causeSel ? form.querySelector('.icnd-cdetail[data-for="' + causeSel.value + '"]') : null, tiers = [];
			try { tiers = d ? JSON.parse(d.getAttribute('data-impact') || '[]') : []; } catch (x) { tiers = []; }
			var top = tiers.length ? tiers[tiers.length - 1][0] : 0;
			var mx = Math.max(top * 2, amt, 5000); mx = Math.min(Math.ceil(mx / STEP) * STEP, 100000);
			rangeMax = mx / STEP;
			if (range) {
				range.max = rangeMax; range.value = Math.min(rangeMax, Math.round(amt / STEP));
				box.querySelector('.icnd-s-min').textContent = inr(rangeMin); box.querySelector('.icnd-s-max').textContent = inr(mx);
			}
			drawImpact();
		}
		if (range) {
			range.addEventListener('input', function () {
				var n = slideAmt(range.value);
				setAmount(n);
				drawImpact();
			});
		}
		if (backBtn) { backBtn.addEventListener('click', function () { goStep(1); }); }
		var causeSel = form.querySelector('select[name=cause]');
		function chosenCause() {
			return causeSel ? causeSel.value : (wrap.getAttribute('data-campaign') || '');
		}
		if (causeSel) {
			causeSel.addEventListener('change', function () {
				form.querySelectorAll('.icnd-cdetail').forEach(function (d) { d.hidden = (d.getAttribute('data-for') !== causeSel.value); });
				var shown = form.querySelector('.icnd-cdetail:not([hidden])');
				if (shown && shown.scrollIntoView) { shown.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
			});
		}

		function say(text, isError) {
			msg.textContent = text || '';
			msg.className = 'icnd-msg' + (isError ? ' is-error' : '');
		}
		if (form.pan) {
			var panErr = form.querySelector('.icnd-pan-err');
			var PANRE = /^[A-Z]{3}[PCHFATBLJG][A-Z][0-9]{4}[A-Z]$/;
			form.pan.addEventListener('input', function () {
				var v = form.pan.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
				if (v !== form.pan.value) { form.pan.value = v; }
				if (panErr && (v.length < 10 || PANRE.test(v))) { panErr.hidden = true; form.pan.removeAttribute('aria-invalid'); }
			});
			form.pan.addEventListener('blur', function () {
				var v = form.pan.value;
				if (panErr && v.length === 10 && !PANRE.test(v)) { panErr.textContent = t.panErr; panErr.hidden = false; form.pan.setAttribute('aria-invalid', 'true'); }
			});
		}
		if (form.declare) {
			form.declare.addEventListener('change', function () {
				var de = form.querySelector('.icnd-decl'), dm = form.querySelector('.icnd-decl-err');
				if (form.declare.checked) { if (de) { de.classList.remove('icnd-bad'); } if (dm) { dm.hidden = true; dm.textContent = ''; } say(''); }
			});
		}
		function busy(on) {
			btn.disabled = on;
			btn.textContent = on ? t.working : t.donate;
		}
		function amount() {
			var c = form.querySelector('[name=amount_choice]:checked');
			if (!c) { return 0; }
			return c.value === 'other' ? parseInt(other.value, 10) || 0 : parseInt(c.value, 10);
		}

		form.querySelectorAll('[name=amount_choice]').forEach(function (r) {
			r.addEventListener('change', function () {
				var wrapO = other.closest('.icnd-other-wrap') || other;
				wrapO.hidden = (r.value !== 'other' || !r.checked);
				if (!wrapO.hidden) { other.focus(); if (other.scrollIntoView) { other.scrollIntoView({ block: 'center', behavior: 'smooth' }); } }
			});
		});
		if (want && panRow) {
			want.addEventListener('change', function () { panRow.hidden = !want.checked; if (addrRow) { addrRow.hidden = !want.checked; } });
		}

		function thanks(box, res, d) {
			function el(tag, cls, txt) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (txt) { e.textContent = txt; } return e; }
			var det = causeSel ? form.querySelector('.icnd-cdetail[data-for="' + causeSel.value + '"]') : null, uses = t_uses(det);
			var cname = det && causeSel.selectedOptions[0] ? causeSel.selectedOptions[0].textContent : '';
			box.appendChild(el('h3', 'icnd-thx-h', t.thxHead));
			box.appendChild(el('p', '', t.upiDone));
			if (form.monthly && form.monthly.checked) { box.appendChild(el('p', 'icnd-thx-sm', t.monthlyOn)); }
			var cert = el('div', 'icnd-thx-card');
			cert.appendChild(el('p', '', t.certNote));
			if (res.status_url) { var ca = el('a', 'icnd-thx-btn', t.certBtn); ca.href = res.status_url; cert.appendChild(ca); }
			box.appendChild(cert);
			var pref = el('div', 'icnd-thx-card');
			pref.appendChild(el('h4', '', t.useHead)); pref.appendChild(el('p', 'icnd-thx-sm', t.useNote));
			var sel = '';
			uses.forEach(function (u) {
				var lb = el('label', 'icnd-use'); var r = document.createElement('input'); r.type = 'radio'; r.name = 'icnd_use'; r.value = u;
				r.addEventListener('change', function () { sel = u; }); lb.appendChild(r); lb.appendChild(el('span', '', u)); pref.appendChild(lb);
			});
			var note = document.createElement('input'); note.type = 'text'; note.maxLength = 180; note.placeholder = t.usePh; note.className = 'icnd-use-note'; pref.appendChild(note);
			var sv = el('button', 'icnd-thx-btn', t.useSave); sv.type = 'button'; var st = el('p', 'icnd-thx-sm');
			sv.addEventListener('click', function () {
				if (!res.key) { return; }
				sv.disabled = true;
				post('use-pref', { key: res.key, choice: sel, note: note.value }).then(function () { st.textContent = t.useSaved; }).catch(function (e) { sv.disabled = false; st.textContent = e.message; });
			});
			pref.appendChild(sv); pref.appendChild(st); box.appendChild(pref);
			var sh = el('div', 'icnd-thx-card'); sh.appendChild(el('h4', '', t.shareHead));
			var url = location.origin + location.pathname;
			var msg = t.shareText + ' ' + (cname || cfg.org || '') + '. ' + t.shareJoin + ' ' + url;
			var wa = el('a', 'icnd-thx-btn icnd-wa', t.shareWa); wa.href = 'https://wa.me/?text=' + encodeURIComponent(msg); wa.target = '_blank'; wa.rel = 'noopener'; sh.appendChild(wa);
			var cp = el('button', 'icnd-thx-btn icnd-alt', t.shareCopy); cp.type = 'button';
			cp.addEventListener('click', function () { if (navigator.clipboard) { navigator.clipboard.writeText(url); } cp.textContent = t.shareCopied; });
			sh.appendChild(cp);
			if (navigator.share) { var nm = el('button', 'icnd-thx-btn icnd-alt', t.shareMore); nm.type = 'button'; nm.addEventListener('click', function () { navigator.share({ title: cfg.org || '', text: msg, url: url }).catch(function () {}); }); sh.appendChild(nm); }
			box.appendChild(sh);
		}
		function t_uses(det) {
			var u = []; try { u = det ? JSON.parse(det.getAttribute('data-uses') || '[]') : []; } catch (x) { u = []; }
			return u.length ? u : (cfg.uses || []);
		}
		function showUpi(d) {
			busy(false);
			form.hidden = true; wrap.classList.add('icnd-paying');
			steps.forEach(function (li) { var k = parseInt(li.getAttribute('data-s'), 10); li.className = k === 3 ? 'is-on' : 'is-done'; });
			var ns = wrap.querySelector('.icnd-steps'); if (ns && ns.parentNode === form) { wrap.insertBefore(ns, wrap.firstChild); }
			var box = document.createElement('div');
			box.className = 'icnd-upi';
			var h = document.createElement('p');
			h.textContent = d.vpa ? t.upiVpa + ' ' + d.vpa + ' - Rs ' + d.amount : 'Rs ' + d.amount;
			var a = document.createElement('div');
			a.className = 'icnd-apps';
			var ua = navigator.userAgent || '';
			var isAndroid = /Android/i.test(ua);
			var isIOS = /iPhone|iPad|iPod/i.test(ua);
			var q = d.upi_link.indexOf('?') > -1 ? d.upi_link.slice(d.upi_link.indexOf('?') + 1) : '';
			function appLink(app) {
				if (isAndroid) {
					var pkg = { gpay: 'com.google.android.apps.nbu.paisa.user', phonepe: 'com.phonepe.app', paytm: 'net.one97.paytm', bhim: 'in.org.npci.upiapp' }[app];
					return 'intent://pay?' + q + '#Intent;scheme=upi;' + (pkg ? 'package=' + pkg + ';' : '') + 'end';
				}
				if (isIOS) {
					var sc = { gpay: 'gpay://upi/pay?', phonepe: 'phonepe://pay?', paytm: 'paytmmp://pay?', bhim: 'upi://pay?' }[app];
					return sc ? sc + q : d.upi_link;
				}
				return d.upi_link;
			}
			var apps = [['gpay', 'Google Pay'], ['phonepe', 'PhonePe'], ['paytm', 'Paytm'], ['bhim', 'BHIM'], ['any', t.upiAny || 'Any UPI app']];
			if (!d.vpa) { apps = []; }
			apps.forEach(function (x) {
				var b = document.createElement('a');
				b.className = 'icnd-app icnd-app-' + x[0];
				b.href = appLink(x[0]);
				b.textContent = x[1];
				a.appendChild(b);
			});
			var qrNote = document.createElement('p');
			qrNote.textContent = t.upiScan;
			var qrBox = document.createElement('div');
			qrBox.className = 'icnd-qr';
			if (!d.vpa) { qrNote.hidden = true; }
			if (window.qrcode && d.vpa) {
				var q = window.qrcode(0, 'M');
				q.addData(d.upi_link);
				q.make();
				qrBox.innerHTML = q.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
			}
			var lab = document.createElement('label');
			lab.textContent = t.upiUtr;
			lab.className = 'icnd-optional';
			var inp = document.createElement('input');
			inp.type = 'text';
			inp.inputMode = 'numeric';
			inp.autocomplete = 'off';
			inp.maxLength = 30;
			lab.appendChild(inp);
			var go = document.createElement('button');
			go.type = 'button';
			go.className = 'wp-element-button icnd-submit';
			go.textContent = t.upiSend;
			var out = document.createElement('p');
			out.className = 'icnd-msg';
			out.setAttribute('role', 'status');
			go.addEventListener('click', function () {
				go.disabled = true;
				post('upi-submit', { donation_id: d.donation_id, token: d.token, utr: inp.value }).then(function (res) {
					box.textContent = '';
					box.className = 'icnd-thanks';
					thanks(box, res || {}, d);
				}).catch(function (err) {
					go.disabled = false;
					out.textContent = err.message;
					out.className = 'icnd-msg is-error';
				});
			});
			var shotHost = document.createElement('div');
			var bankBox = document.createElement('div');
			if (d.bank) {
				bankBox.className = 'icnd-bank';
				bankBox.style.cssText = 'margin:14px 0;padding:12px;border:1px solid #bbb;border-radius:8px';
				var bh = document.createElement('p');
				bh.innerHTML = '<strong></strong>';
				bh.firstChild.textContent = t.bankHead;
				bankBox.appendChild(bh);
				[[t.bankName, d.bank.name], [t.bankNo, d.bank.no], ['IFSC', d.bank.ifsc], [t.bankBank, (d.bank.bank + ' ' + d.bank.branch).trim()], [t.bankRemark, d.ref]].forEach(function (r) {
					if (!r[1]) { return; }
					var row = document.createElement('p');
					row.style.cssText = 'display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:4px 0';
					var l = document.createElement('span');
					l.textContent = r[0] + ': ';
					var v = document.createElement('strong');
					v.textContent = r[1];
					var cp = document.createElement('button');
					cp.type = 'button';
					cp.textContent = t.bankCopy;
					cp.addEventListener('click', function () {
						if (navigator.clipboard) { navigator.clipboard.writeText(r[1]); }
						cp.textContent = t.bankCopied;
					});
					row.appendChild(l); row.appendChild(v); row.appendChild(cp);
					bankBox.appendChild(row);
				});
				var bhelp = document.createElement('small');
				bhelp.textContent = t.bankHelp;
				bankBox.appendChild(bhelp);
			}
			var det0 = causeSel ? form.querySelector('.icnd-cdetail[data-for="' + causeSel.value + '"]') : null;
			var cn0 = det0 && causeSel.selectedOptions[0] ? causeSel.selectedOptions[0].textContent : '';
			var bits0 = []; if (cn0) { bits0.push(cn0); } if (form.monthly && form.monthly.checked) { bits0.push(t.monthlyOn); }
			var pi = document.createElement('p'); pi.className = 'icnd-pay-info'; pi.textContent = bits0.join(' \u00B7 '); pi.hidden = !bits0.length;
			var isMobile = isAndroid || isIOS, parts;
			var idRow = document.createElement('div'); idRow.className = 'icnd-idrow'; idRow.hidden = !d.vpa;
			if (d.vpa) {
				var il = document.createElement('p'); il.className = 'icnd-id-l'; il.textContent = t.payOr;
				var iv = document.createElement('p'); iv.className = 'icnd-id-v';
				var ib = document.createElement('strong'); ib.textContent = d.vpa;
				var ic = document.createElement('button'); ic.type = 'button'; ic.className = 'icnd-id-copy'; ic.textContent = t.bankCopy;
				ic.addEventListener('click', function () { if (navigator.clipboard) { navigator.clipboard.writeText(d.vpa); } ic.textContent = t.bankCopied; });
				iv.appendChild(ib); iv.appendChild(ic);
				var ir = document.createElement('p'); ir.className = 'icnd-id-r'; ir.textContent = t.payRef + ' ' + d.ref;
				idRow.appendChild(il); idRow.appendChild(iv); idRow.appendChild(ir);
			}
			var big = isMobile && d.vpa;
			if (big) {
				var gd = document.createElement('div'); gd.className = 'icnd-guide';
				var gh = document.createElement('p'); gh.className = 'icnd-guide-h'; gh.textContent = t.bigHead; gd.appendChild(gh);
				function crow(label, val) {
					var r = document.createElement('p'); r.className = 'icnd-guide-r';
					var l = document.createElement('span'); l.textContent = label;
					var v = document.createElement('strong'); v.textContent = val;
					var c = document.createElement('button'); c.type = 'button'; c.className = 'icnd-id-copy'; c.textContent = t.bankCopy;
					c.addEventListener('click', function () { if (navigator.clipboard) { navigator.clipboard.writeText(String(val)); } c.textContent = t.bankCopied; });
					r.appendChild(l); r.appendChild(v); r.appendChild(c); gd.appendChild(r);
				}
				crow(t.bigId, d.vpa); crow(t.bigAmt, d.amount); crow(t.bigRem, d.ref);
				var gs = document.createElement('ol'); gs.className = 'icnd-guide-s';
				[t.bigS1, t.bigS2, t.bigS3].forEach(function (x) { var li = document.createElement('li'); li.textContent = x; gs.appendChild(li); });
				gd.appendChild(gs);
				idRow.hidden = true;
				var main2 = document.createElement('a'); main2.className = 'icnd-pay-alt'; main2.href = d.upi_link; main2.textContent = t.bigTry;
				var al2 = document.createElement('p'); al2.className = 'icnd-id-r'; al2.textContent = t.payApps;
				a.hidden = true;
				var det2 = document.createElement('details'); det2.className = 'icnd-qrdet';
				var sm2 = document.createElement('summary'); sm2.textContent = t.payQr; det2.appendChild(sm2); det2.appendChild(qrNote); det2.appendChild(qrBox);
				parts = [h, pi, gd, main2, det2, bankBox, shotHost, lab, go, out];
			} else if (isMobile && d.vpa && d.upi_link) {
				var main = document.createElement('a'); main.className = 'icnd-pay-main'; main.href = d.upi_link; main.textContent = t.payMain + ' \u2013 Rs ' + d.amount;
				var al = document.createElement('p'); al.className = 'icnd-id-r'; al.textContent = t.payApps;
				Array.prototype.slice.call(a.querySelectorAll('.icnd-app-any')).forEach(function (x) { x.parentNode.removeChild(x); });
				var det = document.createElement('details'); det.className = 'icnd-qrdet';
				var sm = document.createElement('summary'); sm.textContent = t.payQr; det.appendChild(sm); det.appendChild(qrNote); det.appendChild(qrBox);
				var tip = document.createElement('p'); tip.className = 'icnd-id-r'; tip.textContent = t.payCheck;
				var tr = document.createElement('details'); tr.className = 'icnd-qrdet';
				var ts = document.createElement('summary'); ts.textContent = t.payTrouble; tr.appendChild(ts);
				var tu = document.createElement('ul'); tu.className = 'icnd-trouble';
				[t.payT1, t.payT2, t.payT3].forEach(function (x) { var li = document.createElement('li'); li.textContent = x; tu.appendChild(li); }); tr.appendChild(tu);
				parts = [h, pi, main, tip, idRow, al, a, det, tr, bankBox, shotHost, lab, go, out];
			} else {
				a.hidden = true;
				parts = [h, pi, qrNote, qrBox, idRow, bankBox, shotHost, lab, go, out];
			}
			parts.forEach(function (n) { box.appendChild(n); });
			if (ICND.shot) {
				var ss = document.createElement('script');
				ss.src = ICND.shot.base + 'icnd-shot.js';
				ss.onload = function () { window.icndShot.attach({ input: inp, host: shotHost, rupees: parseFloat(d.amount), base: ICND.shot.base, t: ICND.shot.t }); };
				document.head.appendChild(ss);
			}
			wrap.appendChild(box);
		}

		var rep = '';
		try { rep = new URLSearchParams(location.search).get('icnd_repeat') || ''; } catch (e3) { rep = ''; }
		if (rep && cfg.upi) {
			form.hidden = true;
			var rc = document.createElement('div');
			rc.className = 'icnd-rep';
			rc.textContent = t.working;
			wrap.appendChild(rc);
			post('repeat-info', { key: rep }).then(function (info) {
				rc.textContent = '';
				var h1 = document.createElement('p');
				h1.innerHTML = '<strong></strong>';
				h1.firstChild.textContent = t.repHead + ': Rs ' + info.amount + (info.cause ? ' - ' + info.cause : '');
				var go2 = document.createElement('button');
				go2.type = 'button';
				go2.className = 'wp-element-button icnd-submit';
				go2.textContent = t.repGo;
				var o2 = document.createElement('p');
				o2.className = 'icnd-msg';
				go2.addEventListener('click', function () {
					go2.disabled = true;
					post('repeat', { key: rep }).then(function (d) { wrap.removeChild(rc); showUpi(d); }).catch(function (er) { go2.disabled = false; o2.textContent = er.message; o2.className = 'icnd-msg is-error'; });
				});
				rc.appendChild(h1); rc.appendChild(go2); rc.appendChild(o2);
			}).catch(function () { rc.textContent = t.repBad; });
		}

		var stIn = form.state, stList = document.getElementById('icnd-states');
		var cityIn = form.city, cityList = document.getElementById('icnd-cities'), cityMap = {}, allCities = '';
		try { cityMap = JSON.parse(cityIn.getAttribute('data-cities') || '{}'); } catch (err) { cityMap = {}; }
		if (cityList) { allCities = cityList.innerHTML; }
		function fillCities(st) {
			if (!cityList) { return; }
			var list = cityMap[st], h = '', i;
			if (!list || !list.length) { cityList.innerHTML = allCities; return; }
			for (i = 0; i < list.length; i++) { h += '<option value="' + list[i].replace(/"/g, '&quot;') + '"></option>'; }
			cityList.innerHTML = h;
		}
		function pinRule() {
			var abroad = stIn.value === 'Outside India';
			form.pincode.required = !abroad;
			if (abroad) { form.pincode.removeAttribute('pattern'); } else { form.pincode.setAttribute('pattern', '[1-9][0-9]{5}'); }
		}
		form.pincode.addEventListener('input', function () { form.pincode.value = form.pincode.value.replace(/\D/g, '').slice(0, 6); });
		function canonState() {
			var v = stIn.value.trim().toLowerCase(), hit = '', i, o;
			if (stList) { for (i = 0; i < stList.options.length; i++) { o = stList.options[i].value; if (o.toLowerCase() === v) { hit = o; break; } } }
			if (hit) { stIn.value = hit; stIn.setCustomValidity(''); fillCities(hit); pinRule(); }
			else { stIn.setCustomValidity(v ? 'Please pick your state from the list.' : ''); }
			return hit;
		}
		if (stIn && stIn.tagName === 'INPUT') { stIn.addEventListener('input', canonState); stIn.addEventListener('change', function () { if (canonState() && cityIn && !cityIn.value) { cityIn.focus(); } }); stIn.addEventListener('blur', canonState); }

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			say('');
			if (form.want_80g && form.want_80g.checked && form.pan) {
				var pv = form.pan.value.toUpperCase().replace(/\s+/g, '');
				if (!/^[A-Z]{3}[PCHFATBLJG][A-Z][0-9]{4}[A-Z]$/.test(pv)) {
					var pe = form.querySelector('.icnd-pan-err');
					if (pe) { pe.textContent = t.panErr; pe.hidden = false; }
					form.pan.setAttribute('aria-invalid', 'true');
					form.pan.scrollIntoView({ block: 'center', behavior: 'smooth' });
					form.pan.focus();
					return;
				}
			}
			if (form.declare && !form.declare.checked) {
				var de = form.querySelector('.icnd-decl'), dm = form.querySelector('.icnd-decl-err');
				if (de) { de.classList.add('icnd-bad'); if (dm) { dm.textContent = t.declareErr; dm.hidden = false; } if (de.scrollIntoView) { de.scrollIntoView({ block: 'center', behavior: 'smooth' }); } }
				return;
			}
			var payload = {
				amount: amount(),
				name: form.name.value,
				email: form.email.value,
				phone: form.phone.value,
				city: form.city.value,
				state: form.state.value,
				pincode: form.pincode.value,
				consent: form.consent.checked ? 1 : 0,
				website: form.website.value,
				ts: form.ts.value,
				campaign: chosenCause(),
				monthly: form.monthly && form.monthly.checked ? 1 : 0,
				page: location.pathname,
				want_80g: want && want.checked ? 1 : 0,
				pan: form.pan ? form.pan.value : '',
				address: form.address ? form.address.value : ''
			};
			busy(true);
			post('donate', payload).then(function (d) {
				return showUpi(d);
			}).catch(function (err) { busy(false); say(err.message, true); });
		});
	}

	document.querySelectorAll('.icnd-wrap').forEach(setup);
})();
