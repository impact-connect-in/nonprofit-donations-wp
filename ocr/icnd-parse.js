/* Reads a UPI reference and amount out of OCR text from a payment-success screen.
 * Pure function. The result only fills the reference box for the donor to check; it never confirms anything. */
(function (root) {
	'use strict';
	function parse(text, expectedRupees) {
		var t = String(text || '').replace(/[Oo](?=\d{3})/g, '0');
		// Paytm and some others print the reference in groups, like 2177 0746 2671.
		t = t.replace(/(^|[^\d])(\d{4})[ \-](\d{4})[ \-](\d{4})(?!\d)/g, '$1$2$3$4');
		var lines = t.split(/\r?\n/).filter(function (l) { return l.trim() !== ''; });
		// OCR often reads 0 as O and 1 as l or I inside a long number.
		t = t.replace(/(^|[^A-Za-z0-9])([0-9OoIl]{12})(?![A-Za-z0-9])/g, function (m0, pre, tok) { return (tok.replace(/[^0-9]/g, '').length >= 9) ? pre + tok.replace(/[Oo]/g, '0').replace(/[Il]/g, '1') : m0; });
		var D12 = /(?:^|[^\w.@])(\d{12})(?![\w@])/;
		var D12g = /(?:^|[^\w.@])(\d{12})(?![\w@])/g;
		var ref = '', how = '';
		// 1. A label (UTR / UPI ref / transaction ID) followed by the number on the same or next line.
		var lab = /(rrn|bank\s*ref|utr|upi\s*(ref|transaction|txn)[a-z .]*|ref(erence)?\s*(no|number|id)?|transaction\s*id|txn\s*id)/i;
		var strong = /(utr|upi\s*ref|rrn|upi\s*(transaction|txn))/i;
		for (var pass = 0; pass < 2 && !ref; pass++) {
		for (var i = 0; i < lines.length && !ref; i++) {
			if (!lab.test(lines[i]) || (pass === 0 && !strong.test(lines[i]))) { continue; }
			var seg = lines[i] + ' ' + (lines[i + 1] || '');
			var m = seg.match(D12);
			if (m) { ref = m[1]; how = 'label'; }
		}
		}
		// 2. Any lone 12-digit number (UPI reference numbers are 12 digits).
		if (!ref) {
			var all = [], mm;
			while ((mm = D12g.exec(t)) !== null) { all.push(mm[1]); D12g.lastIndex = mm.index + mm[0].length - 1; }
			var uniq = all.filter(function (v, i2) { return all.indexOf(v) === i2 && !/^91[6-9]\d{9}$/.test(v); });
			if (uniq.length === 1) { ref = uniq[0]; how = 'twelve'; }
		}
		// 3. Letters+digits ids some apps print (for example a UTR starting with a bank code).
		if (!ref) {
			var m3 = t.match(/\b(?:UTR|Ref(?:erence)?(?:\s*(?:No|Number|ID))?|Transaction\s*ID|Txn\s*ID)[^A-Za-z0-9]{0,4}([A-Z0-9]{10,30})\b/i);
			if (m3) { ref = m3[1]; how = 'alnum'; }
		}
		// 4. Generic fallback for an app we have never seen: collect every long number or mixed id, score it, take the best.
		var alts = [];
		if (!ref) {
			var cands = [], kw = /(ref|utr|rrn|txn|transaction|trans\s*id|id\b|number|no\b|#)/i, bad = /(order|account|a\/c|acct|card|mobile|phone|contact|invoice|customer|merchant|vpa|upi\s*id)/i, okw = /(success|paid|sent|complete|done|debited|received|credited)/i;
			lines.forEach(function (ln, li) {
				var re = /(^|[^A-Za-z0-9@.])((?:\d{12,22})|(?=[A-Z0-9]*\d{6})(?=[A-Z0-9]*[A-Z])[A-Z0-9]{12,30})(?![A-Za-z0-9@])/g, mt;
				while ((mt = re.exec(ln)) !== null) {
					var v = mt[2], sc = 0;
					if (/^[6-9]\d{9}$/.test(v) || /^91[6-9]\d{9}$/.test(v)) { continue; }          // phone number
					if (/^(19|20)\d{2}[01]\d[0-3]\d/.test(v) && v.length <= 14) { continue; }       // a timestamp
					if (/[\u20b9]|rs\.?\s*$|inr\s*$/i.test(ln.slice(Math.max(0, mt.index - 4), mt.index + 1))) { continue; } // an amount
					var near = ln + ' ' + (lines[li - 1] || '');
					if (kw.test(near)) { sc += 3; }
					if (/\d{12}/.test(v) && v.length === 12) { sc += 2; }
					if (/^\d+$/.test(v)) { sc += 1; }
					if (bad.test(ln)) { sc -= 4; }
					for (var k = Math.max(0, li - 4); k <= Math.min(lines.length - 1, li + 4); k++) { if (okw.test(lines[k])) { sc += 1; break; } }
					cands.push({ v: v, sc: sc });
				}
			});
			cands.sort(function (a, b) { return b.sc - a.sc; });
			var seen = {};
			cands.forEach(function (c) { if (!seen[c.v]) { seen[c.v] = 1; alts.push(c.v); } });
			if (cands.length && cands[0].sc >= 3 && (cands.length === 1 || cands[0].sc > cands[1].sc || cands[0].v === cands[1].v)) { ref = cands[0].v; how = 'ranked'; }
		}
		// Amount check: the expected rupee figure appears next to a currency mark or on its own big line.
		var ok = false;
		if (expectedRupees) {
			var want = String(expectedRupees).replace(/,/g, '');
			var nums = t.replace(/,/g, '').match(/\d+(?:\.\d{1,2})?/g) || [];
			ok = nums.some(function (n) { return n.length < 10 && ( parseFloat(n) === parseFloat(want) || ( /^[2-9]\d*\.\d{2}$/.test(n) && parseFloat(n.slice(1)) === parseFloat(want) ) ); }); // the rupee mark is often read as a 2, 7 or 3
		}
		return { ref: ref, how: how, amountOk: ok, alts: alts.slice(0, 3) };
	}
	if (typeof module !== 'undefined' && module.exports) { module.exports = { parse: parse }; }
	root.icndParseShot = parse;
})(typeof window !== 'undefined' ? window : this);
