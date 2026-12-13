/*
 * Streamline WooCommerce Plugin: the WooCommerce -> Streamline screen.
 * Plain JavaScript, no build step. The page arrives with the website's side
 * (window.STREAMLINE_BOOT); Streamline's side is fetched through the plugin's own REST
 * routes, which hold the secret key server-side.
 */
(function () {
	'use strict';

	var B = window.STREAMLINE_BOOT;
	var root = document.getElementById('streamline-app');
	if (!B || !root) {
		return;
	}

	/* ---------- helpers ---------- */
	function $(sel, el) { return (el || root).querySelector(sel); }
	function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function money(c) { return c === null || c === undefined ? '' : '$' + (c / 100).toFixed(2); }
	function norm(s) { return String(s || '').trim().toLowerCase(); }
	function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
	function url(path) {
		var parts = path.split('?');
		var u = B.rest + parts[0];
		return parts[1] ? u + (u.indexOf('?') >= 0 ? '&' : '?') + parts[1] : u;
	}
	function api(path, opts) {
		opts = opts || {};
		return fetch(url(path), {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': B.nonce, 'Content-Type': 'application/json', Accept: 'application/json' },
			body: opts.body ? JSON.stringify(opts.body) : undefined
		}).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (data) {
				if (!res.ok) {
					var err = new Error(data && data.message ? data.message : 'The request failed (' + res.status + ').');
					err.status = res.status;
					throw err;
				}
				return data;
			});
		});
	}
	var toastTimer = null;
	function toast(text) {
		var t = $('.stl-toast');
		if (!t) {
			t = document.createElement('div');
			t.className = 'stl-toast';
			t.setAttribute('role', 'status');
			root.appendChild(t);
		}
		t.textContent = text;
		t.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { t.hidden = true; }, 3200);
	}
	var ICON_SEARCH = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';
	var ICON_CHEV = '<svg class="it-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>';

	/* ---------- state ---------- */
	var state = {
		tab: (location.hash || '').replace('#', '') || (B.has_key ? 'items' : 'overview'),
		filter: 'all',
		q: '',
		register: null,
		registerError: '',
		status: null,
		matches: B.matches || {},
		settings: B.settings,
		hasKey: !!B.has_key,
		helpAt: 0,
		drawer: null
	};
	if (['overview', 'items', 'settings', 'help'].indexOf(state.tab) < 0) {
		state.tab = 'overview';
	}

	/* One row per thing a customer buys: a simple product, or each variation. */
	var rows = [];
	(B.products || []).forEach(function (p) {
		var group = (p.categories && p.categories[0]) || 'Other';
		group = group.charAt(0).toUpperCase() + group.slice(1);
		if (p.variations && p.variations.length) {
			p.variations.forEach(function (v, i) {
				// The first variation shares the product's line; a label that only repeats the product's name adds nothing there.
				var variant = i === 0 && norm(v.label) === norm(p.name) ? '' : v.label;
				rows.push({ key: String(v.id), product: p, group: group, child: i > 0, label: p.name, variant: variant, price_cents: v.price_cents });
			});
		} else {
			rows.push({ key: String(p.id), product: p, group: group, child: false, label: p.name, variant: '', price_cents: p.price_cents });
		}
	});

	function registerProduct(id) {
		if (!state.register || !state.register.products) { return null; }
		for (var i = 0; i < state.register.products.length; i++) {
			if (state.register.products[i].id === id) { return state.register.products[i]; }
		}
		return null;
	}

	/* Which of the website's choice groups and choices the register item already has, by name. */
	function coverage(fields, regProduct) {
		var groups = {};
		((regProduct && regProduct.groups) || []).forEach(function (g) {
			var set = {};
			g.choices.forEach(function (c) { set[norm(c)] = true; });
			groups[norm(g.label)] = set;
		});
		var missingGroups = 0, missingChoices = 0;
		var detail = fields.map(function (f) {
			var have = groups[norm(f.label)];
			var seen = {};
			var choices = [];
			f.choices.forEach(function (c) {
				if (seen[norm(c)]) { return; }
				seen[norm(c)] = true;
				var ok = !!(have && have[norm(c)]);
				if (!ok) { missingChoices++; }
				choices.push({ label: c, have: ok });
			});
			if (!have) { missingGroups++; }
			return { label: f.label, kind: f.kind, have: !!have, choices: choices, dupes: f.choices.length - choices.length };
		});
		return { detail: detail, complete: missingGroups === 0 && missingChoices === 0, missingGroups: missingGroups, missingChoices: missingChoices };
	}

	function rowState(r) {
		var vid = state.matches[r.key];
		if (!vid) { return { kind: 'web' }; }
		if (!state.register) { return { kind: 'loading', vid: vid }; }
		var reg = state.register.variants[String(vid)];
		if (!reg) { return { kind: state.register.source === 'catalog' ? 'missing' : 'unknown', vid: vid }; }
		if (reg.price_cents !== r.price_cents) { return { kind: 'price', vid: vid, reg: reg }; }
		if (r.product.fields.length && state.register.source === 'catalog') {
			var cov = coverage(r.product.fields, registerProduct(reg.product_id));
			if (!cov.complete) { return { kind: 'todo', vid: vid, reg: reg }; }
		}
		return { kind: 'ok', vid: vid, reg: reg };
	}
	var BUCKET = { ok: 'ok', unknown: 'ok', todo: 'look', price: 'look', missing: 'look', web: 'web', loading: 'ok' };

	/* ---------- shell ---------- */
	function render() {
		var name = state.status && state.status.account && state.status.account.site ? state.status.account.site.name : B.site.name;
		var site = state.status && state.status.account && state.status.account.site;
		var place = site ? [site.city, site.state].filter(Boolean).join(', ') : B.site.host;
		var live;
		if (!state.hasKey) {
			live = '<span class="stl-live off" role="status">Not connected yet</span>';
		} else if (state.status === null) {
			live = '<span class="stl-live wait" role="status">Checking the connection</span>';
		} else if (!state.status.connected) {
			live = '<span class="stl-live off" role="status">Not connected</span>';
		} else if (!state.settings.enabled) {
			live = '<span class="stl-live wait" role="status">Sending is paused</span>';
		} else {
			live = '<span class="stl-live" role="status"><span class="stl-pulse" aria-hidden="true"></span>Sending orders to the registers</span>';
		}
		var look = rows.filter(function (r) { return BUCKET[rowState(r).kind] === 'look'; }).length;
		var tabs = [['overview', 'Overview'], ['items', 'Items'], ['settings', 'Settings'], ['help', 'Help']].map(function (t) {
			var count = t[0] === 'items' && look ? ' <span class="count">' + look + '</span>' : '';
			return '<button class="stl-tab" role="tab" data-tab="' + t[0] + '" aria-selected="' + (state.tab === t[0]) + '">' + t[1] + count + '</button>';
		}).join('');
		if (!$('#stl-band')) {
			root.innerHTML = '<header class="stl-band" id="stl-band"></header><div class="stl-page"><section class="stl-panel" role="tabpanel" id="stl-panel"></section></div>' +
				'<div class="stl-scrim" id="stl-scrim"></div><aside class="stl-drawer" id="stl-drawer" role="dialog" aria-modal="true" aria-labelledby="dr-title" aria-hidden="true"></aside>';
		}
		$('#stl-band').innerHTML =
			'<div class="stl-band-top">' +
			'<span class="stl-mark" aria-label="Streamline"><svg width="148" height="34" viewBox="0 0 148 34" aria-hidden="true"><path d="M3 27 C 28 1, 104 -4, 145 17" fill="none" stroke="#6aa8ee" stroke-width="1.6" stroke-linecap="round"/><circle cx="145" cy="17" r="2.6" fill="#6aa8ee"/><text x="2" y="26" fill="#fff" font-family="system-ui, -apple-system, Segoe UI, sans-serif" font-size="21" font-weight="700" letter-spacing="-0.4">Streamline</text></svg></span>' +
			'<span class="stl-divider" aria-hidden="true"></span>' +
			'<div class="stl-store"><b>' + esc(name) + '</b><span>' + esc(place) + '</span></div>' +
			'<span class="grow"></span><span class="stl-version">Version ' + esc(B.version) + '</span>' + live +
			'</div><nav class="stl-tabs" role="tablist" aria-label="Streamline">' + tabs + '</nav>';
		renderPanel();
		if (state.drawer) { renderDrawer(true); }
	}

	function renderPanel() {
		var panel = $('#stl-panel');
		if (state.tab === 'overview') { panel.innerHTML = overviewHtml(); }
		if (state.tab === 'items') { panel.innerHTML = itemsHtml(); }
		if (state.tab === 'settings') { panel.innerHTML = settingsHtml(); }
		if (state.tab === 'help') { panel.innerHTML = helpHtml(); }
	}

	/* ---------- overview ---------- */
	function overviewHtml() {
		var counts = { ok: 0, look: 0, web: 0 };
		rows.forEach(function (r) { counts[BUCKET[rowState(r).kind]]++; });
		var checks = [];
		var st = state.status;
		if (!state.hasKey) {
			checks.push(['todo', 'Connect this website to Streamline', 'Paste the key made in Streamline, Online Center, Website & API.', 'settings', 'Add the key']);
		} else if (st === null) {
			checks.push(['wait', 'Checking the connection', 'Asking Streamline now.', '', '']);
		} else if (!st.connected) {
			var why = st.reason === 'key_refused' ? 'Streamline refused the key. It may have been revoked: paste a new one in Settings.' : st.reason === 'unreachable' ? 'Streamline could not be reached from this website. Orders are retried until it can.' : 'Streamline did not accept the request (' + esc(st.reason || 'unknown') + ').';
			checks.push(['bad', 'Not connected', why, 'settings', 'Open Settings']);
		} else {
			var acct = st.account;
			checks.push(['ok', 'Connected to ' + (acct && acct.site ? acct.site.name : 'Streamline'), 'With the key ' + state.settings.key_masked + '.', '', '']);
			if (acct && acct.online_ordering) {
				checks.push(acct.online_ordering.enabled
					? ['ok', 'Online ordering is on in Streamline', acct.online_ordering.accepting_now ? 'Taking orders now. Orders paid after hours go in at opening.' : 'Closed right now. Orders paid now go in when it opens.', '', '']
					: ['todo', 'Online ordering is off in Streamline', 'Orders wait until it is turned on in Streamline, Online Center.', '', '']);
			}
		}
		if (!state.settings.enabled) {
			checks.push(['todo', 'Sending is paused', 'Paid orders stay on the website until it is turned back on.', 'settings', 'Turn it on']);
		}
		checks.push([counts.web ? 'todo' : 'ok', (rows.length - counts.web) + ' of ' + rows.length + ' website items are matched to register items', counts.web ? plural(counts.web, 'goes', 'go') + ' in as a Website item at the website\'s price.' : 'Every website item goes onto its own register item.', counts.web ? 'items' : '', counts.web ? 'Match them' : '']);
		if (counts.look) {
			checks.push(['todo', plural(counts.look, 'item needs', 'items need') + ' a look', 'Choices that are not on the register yet, or a price that differs.', 'items', 'Show them']);
		}
		checks.push(['ok', 'Version ' + B.version, state.settings.auto_update ? 'New versions install automatically.' : 'New versions are offered on the Plugins screen.', '', '']);

		var orders = (B.orders || []).map(function (o) {
			var where;
			if (o.ticket) { where = '<span class="stl-chip ok">Ticket ' + esc(o.ticket) + '</span>'; }
			else if (o.attempts > 0) { where = '<span class="stl-chip todo">Not in yet: see the order\'s notes</span>'; }
			else if (B.connected_at && o.paid_at && o.paid_at < B.connected_at) { where = '<span class="before">Paid before Streamline was connected</span>'; }
			else { where = '<span class="before">Not sent</span>'; }
			return '<tr><td><a href="' + esc(o.url) + '">#' + esc(o.number) + '</a></td><td class="num">' + money(o.total_cents) + '</td><td>' + where + '</td></tr>';
		}).join('');

		return '<div class="ov-hero"><div><h1>Website orders go straight to your registers.</h1>' +
			'<p>Every paid order on ' + esc(B.site.host) + ' lands in the registers\' Online Orders list, already paid, with the customer\'s note and choices. Nobody retypes anything.</p></div>' +
			'<svg class="ov-flow" viewBox="0 0 420 150" role="img" aria-label="Website to Streamline registers"><rect x="1" y="38" width="128" height="74" rx="14" fill="#fff" stroke="#dfe3e9"/><text x="65" y="70" text-anchor="middle" font-size="13" font-weight="600" fill="#1c2430" font-family="system-ui">Website</text><text x="65" y="90" text-anchor="middle" font-size="12" fill="#5b6675" font-family="system-ui">Paid order</text><path d="M132 75 C 190 8, 230 8, 288 75" fill="none" stroke="#2a6fc0" stroke-width="2" stroke-linecap="round"/><rect x="291" y="38" width="128" height="74" rx="14" fill="#111a26"/><text x="355" y="70" text-anchor="middle" font-size="13" font-weight="600" fill="#fff" font-family="system-ui">Registers</text><text x="355" y="90" text-anchor="middle" font-size="12" fill="#9fb0c4" font-family="system-ui">Online Orders</text><text x="210" y="136" text-anchor="middle" font-size="12" fill="#5b6675" font-family="system-ui">Usually within seconds of payment</text></svg></div>' +
			'<div class="ov-grid"><div><h2>Setup</h2><p class="ov-sub">Checked against Streamline when this page opened.</p><ul class="ov-list">' +
			checks.map(function (c) {
				var icon = c[0] === 'ok' ? '✓' : c[0] === 'wait' ? '…' : '!';
				var cls = c[0] === 'ok' ? 'ok' : c[0] === 'bad' ? 'bad' : 'todo';
				return '<li><span class="ov-icon ' + cls + '" aria-hidden="true">' + icon + '</span><span><b>' + esc(c[1]) + '</b><span class="why">' + esc(c[2]) + '</span></span>' + (c[3] ? '<button class="stl-link" data-goto="' + c[3] + '"' + (c[3] === 'items' && c[4] === 'Show them' ? ' data-filter="look"' : '') + '>' + esc(c[4]) + '</button>' : '<span></span>') + '</li>';
			}).join('') +
			'</ul></div><div><h2>Recent paid orders</h2><p class="ov-sub">The register ticket for each website order.</p>' +
			(orders ? '<table class="ov-orders"><thead><tr><th>Order</th><th>Total</th><th>On the register</th></tr></thead><tbody>' + orders + '</tbody></table>' : '') +
			'<p class="ov-empty">' + (orders ? 'The next paid order shows here with its register ticket number, usually within seconds.' : 'No paid orders yet. The first one shows here with its register ticket number.') + '</p></div></div>' +
			paymentsHtml();
	}

	/* ---------- payments & security ---------- */
	/*
	 * Card (Streamline) always shows, as the recommended way to take cards; greyed out with
	 * Streamline's reason while the account can't take cards online. The findings are what
	 * this website shows about how it takes payments, never a compliance verdict.
	 */
	function paymentsHtml() {
		var P = B.payments || { methods: [], findings: [], card_on: false, card_settings: '' };
		var st = state.status;
		var card = st && st.card ? st.card : null;
		var mode;
		var why;
		var action = '';
		if (!state.hasKey) {
			mode = 'off'; why = 'Connect this website to Streamline first.';
		} else if (st === null) {
			mode = 'wait'; why = 'Asking Streamline whether your account can take cards online.';
		} else if (!st.connected) {
			mode = 'off'; why = 'Streamline could not be reached, so whether your account can take cards online is not known yet.';
		} else if (!card) {
			mode = 'off'; why = 'This Streamline does not offer it yet.';
		} else if (card.ready && P.card_on) {
			mode = 'on'; why = 'On. Customers pay by card in Datacap\'s secure frame, and orders reach the registers already paid.';
			action = '<a class="stl-link" href="' + esc(P.card_settings) + '">Settings</a>';
		} else if (card.ready) {
			mode = 'ready'; why = 'Your Streamline account is ready. Switch it on next to your other payment methods; none of them is switched off.';
			action = '<a class="stl-btn primary" href="' + esc(P.card_settings) + '">Switch it on</a>';
		} else {
			mode = 'off'; why = card.problem + (P.card_on ? ' It is switched on, but not offered at checkout until then.' : '');
		}
		var label = { on: 'On', ready: 'Ready to switch on', wait: 'Checking', off: 'Not available' }[mode];
		var chip = mode === 'on' ? 'ok' : mode === 'ready' ? 'info' : mode === 'wait' ? 'web' : 'bad';

		var cardHtml = '<div class="pay-card' + (mode === 'off' ? ' is-off' : '') + '">' +
			'<div class="pay-card-head"><b>Card (Streamline)</b><span class="stl-chip info">Recommended</span><span class="grow"></span><span class="stl-chip ' + chip + '">' + label + '</span></div>' +
			'<p class="pay-card-what">Card numbers are typed into Datacap\'s secure frame and charged through Streamline\'s Pay API, so Streamline and Datacap carry the card-data side of PCI compliance. Your website never sees a card number.</p>' +
			'<p class="pay-card-why">' + esc(why) + '</p>' + (action ? '<div class="pay-card-act">' + action + '</div>' : '') + '</div>';

		var KIND = { page: ['todo', 'On your page'], frame: ['ok', 'Secure form'], none: ['web', 'No card online'], unknown: ['web', 'Check with your provider'] };
		var methods = (P.methods || []).map(function (m) {
			var k = KIND[m.kind] || KIND.unknown;
			return '<tr><td><b>' + esc(m.title) + '</b><span class="why">' + esc(m.how) + '</span></td><td><span class="stl-chip ' + k[0] + '">' + k[1] + '</span></td></tr>';
		}).join('');

		var findings = (P.findings || []).map(function (f) {
			var cls = f.status === 'good' ? 'ok' : f.status === 'critical' ? 'bad' : 'todo';
			var icon = f.status === 'good' ? '✓' : '!';
			var body = (f.paragraphs || []).map(function (t) { return '<span class="why">' + esc(t) + '</span>'; }).join('');
			var link = f.url && f.status !== 'good' ? '<a class="stl-link pay-act" href="' + esc(f.url) + '">' + esc(f.action.label) + '</a>' : '';
			return '<li><span class="ov-icon ' + cls + '" aria-hidden="true">' + icon + '</span><span><b>' + esc(f.label) + '</b>' + body + link + '</span></li>';
		}).join('');

		return '<section class="pay" aria-labelledby="pay-h"><h2 id="pay-h">Payments &amp; security</h2>' +
			'<p class="ov-sub">How this website takes payments, from what this plugin can see. Also in Tools, Site Health.</p>' +
			'<div class="ov-grid"><div>' + cardHtml +
			(methods ? '<table class="ov-orders pay-methods"><thead><tr><th>Payment methods switched on</th><th>Card details</th></tr></thead><tbody>' + methods + '</tbody></table>' : '<p class="ov-empty">No payment method is switched on.</p>') +
			'</div><div><ul class="ov-list">' + findings + '</ul>' +
			'<p class="ov-empty">These checks report what this plugin can see. They are not a PCI compliance assessment: PCI compliance is the merchant\'s responsibility.</p></div></div></section>';
	}

	/* ---------- items ---------- */
	function orbit(kind) {
		var color = kind === 'ok' || kind === 'unknown' ? '#2a6fc0' : kind === 'todo' ? '#c98a2e' : kind === 'price' || kind === 'missing' ? '#c62f33' : '#b8c0cb';
		var dash = kind === 'web' || kind === 'loading' ? ' stroke-dasharray="3 5"' : '';
		return '<svg class="it-orbit" viewBox="0 0 120 34" aria-hidden="true" preserveAspectRatio="none"><path d="M6 28 C 34 2, 86 2, 114 28" fill="none" stroke="' + color + '" stroke-width="1.8" stroke-linecap="round"' + dash + '/><circle cx="6" cy="28" r="3" fill="' + color + '"/><circle cx="114" cy="28" r="3" fill="' + (kind === 'web' ? '#fff' : color) + '" stroke="' + color + '" stroke-width="1.6"/></svg>';
	}
	function choiceSummary(p) {
		if (!p.fields.length) { return ''; }
		var n = 0;
		p.fields.forEach(function (f) { var seen = {}; f.choices.forEach(function (c) { if (!seen[norm(c)]) { seen[norm(c)] = 1; n++; } }); });
		return plural(p.fields.length, 'choice group', 'choice groups') + ', ' + plural(n, 'choice', 'choices');
	}
	var CHIP = {
		ok: '<span class="stl-chip ok">Ready</span>',
		unknown: '<span class="stl-chip info">Matched</span>',
		todo: '<span class="stl-chip todo">Choices to set up</span>',
		price: '<span class="stl-chip bad">Price differs</span>',
		missing: '<span class="stl-chip bad">Not sold online</span>',
		web: '<span class="stl-chip web">Not matched</span>',
		loading: '<span class="skel" style="width:70px"></span>'
	};

	function itemsHtml() {
		var counts = { all: rows.length, look: 0, web: 0, ok: 0 };
		rows.forEach(function (r) { counts[BUCKET[rowState(r).kind]]++; });
		var q = norm(state.q);
		var note = '';
		if (state.register && state.register.source !== 'catalog') {
			note = state.register.reason === 'permission'
				? '<p class="stl-note warn"><b>Search is off.</b> This website\'s key cannot read your Streamline items yet. In Streamline, open Online Center, Website &amp; API, and give the key <b>Read the catalog</b>. Until then, match an item by its number.</p>'
				: '<p class="stl-note">Searching your register items arrives with the next Streamline update. Until then, match an item by its number.</p>';
		}
		if (state.registerError) {
			note += '<p class="stl-note bad">' + esc(state.registerError) + '</p>';
		}
		var groups = [];
		rows.forEach(function (r) { if (groups.indexOf(r.group) < 0) { groups.push(r.group); } });
		var listHtml = groups.map(function (g) {
			var list = rows.filter(function (r) {
				var s = rowState(r);
				var reg = s.reg ? s.reg.product : '';
				return r.group === g && (state.filter === 'all' || BUCKET[s.kind] === state.filter) && (!q || norm(r.label + ' ' + r.variant + ' ' + reg).indexOf(q) >= 0);
			});
			if (!list.length) { return ''; }
			return '<div class="it-group"><h3>' + esc(g) + '</h3><div class="it-list">' + list.map(rowHtml).join('') + '</div></div>';
		}).join('');
		if (!listHtml) {
			listHtml = rows.length ? '<p class="ov-empty">No website product matches "' + esc(state.q) + '".</p>' : '<p class="ov-empty">This website has no published products yet.</p>';
		}
		return '<div class="it-head"><div class="grow"><h2>Your website menu, matched to your registers</h2><p>Each website product goes onto the register as the item it is matched to, with the customer\'s choices under it. Products you haven\'t matched still go through, as Website items at the website\'s price.</p></div>' +
			'<button class="stl-btn quiet" data-action="refresh">Check prices again</button></div>' + note +
			'<div class="it-tools"><div class="seg" role="group" aria-label="Show">' +
			[['all', 'All'], ['look', 'Needs a look'], ['web', 'Website items'], ['ok', 'Ready']].map(function (f) {
				return '<button aria-pressed="' + (state.filter === f[0]) + '" data-filter="' + f[0] + '">' + f[1] + '<span class="n">' + counts[f[0]] + '</span></button>';
			}).join('') +
			'</div><label class="it-search">' + ICON_SEARCH + '<input type="search" id="it-q" value="' + esc(state.q) + '" placeholder="Find a website product" aria-label="Find a website product"></label></div>' + listHtml;
	}

	function rowHtml(r) {
		var s = rowState(r), p = r.product;
		var web = '<div><div class="it-name">' + (r.child ? '' : esc(r.label)) + (r.variant ? (r.child ? '' : ' ') + '<span class="it-variant">' + esc(r.variant) + '</span>' : '') + '</div><div class="it-meta">' + money(r.price_cents) + (p.fields.length && !r.child ? ', ' + esc(choiceSummary(p)) : '') + '</div></div>';
		var reg;
		if (s.kind === 'web') {
			reg = '<div class="it-reg"><div class="it-webcopy">Website item, at the website\'s price</div></div>';
		} else if (s.kind === 'loading') {
			reg = '<div class="it-reg"><span class="skel"></span></div>';
		} else if (!s.reg) {
			reg = '<div class="it-reg"><div class="it-name">Register item #' + esc(s.vid) + '</div><div class="it-meta">' + (s.kind === 'missing' ? 'Not found among the items sold online' : '') + '</div></div>';
		} else {
			reg = '<div class="it-reg"><div class="it-name">' + esc(s.reg.product) + (s.reg.variant ? '<span class="it-variant">' + esc(s.reg.variant) + '</span>' : '') + '</div><div class="it-meta">' + money(s.reg.price_cents) + (s.reg.category ? ', ' + esc(s.reg.category) : '') + '</div></div>';
		}
		var img = r.child ? '<span class="it-thumb"></span>' : p.image ? '<img class="it-thumb" src="' + esc(p.image) + '" alt="" loading="lazy">' : monogram('it-thumb', p.name);
		return '<button class="it-row' + (r.child ? ' child' : '') + '" data-row="' + esc(r.key) + '" aria-label="' + esc(r.label + (r.variant ? ', ' + r.variant : '')) + '">' + img + web + orbit(s.kind) + reg + '<div class="it-status">' + CHIP[s.kind] + '</div>' + ICON_CHEV + '</button>';
	}

	/** A product without a photo gets its first letter on a tint picked from its name, so rows stay easy to scan. */
	function monogram(cls, name) {
		var text = String(name || '').replace(/^[^A-Za-z0-9]+/, '');
		var hue = 0;
		for (var i = 0; i < text.length; i++) { hue = (hue * 31 + text.charCodeAt(i)) % 360; }
		return '<span class="' + cls + ' mono" style="--mono-h:' + hue + '" aria-hidden="true">' + esc(text.charAt(0).toUpperCase() || '?') + '</span>';
	}

	/* ---------- match drawer ---------- */
	function openDrawer(key) {
		var r = rows.filter(function (x) { return x.key === key; })[0];
		if (!r) { return; }
		var vid = state.matches[r.key];
		var reg = vid && state.register ? state.register.variants[String(vid)] : null;
		state.drawer = { row: r, picked: vid ? { variant_id: vid, product_id: reg ? reg.product_id : 0, product: reg ? reg.product : 'Register item #' + vid, variant: reg ? reg.variant : '', price_cents: reg ? reg.price_cents : null } : null, q: reg ? reg.product : r.label, prices: null, busy: false, error: '', lastFocus: document.activeElement };
		renderDrawer();
		var d = $('#stl-drawer');
		d.classList.add('open');
		d.setAttribute('aria-hidden', 'false');
		$('#stl-scrim').classList.add('open');
		loadPrices();
		setTimeout(function () { var i = $('#dr-q') || $('#dr-num'); if (i) { i.focus({ preventScroll: true }); } }, 80);
	}
	function closeDrawer() {
		var focus = state.drawer && state.drawer.lastFocus;
		state.drawer = null;
		var d = $('#stl-drawer');
		d.classList.remove('open');
		d.setAttribute('aria-hidden', 'true');
		$('#stl-scrim').classList.remove('open');
		if (focus && focus.focus) { focus.focus(); }
	}
	function loadPrices() {
		var dr = state.drawer;
		if (!dr || !dr.picked) { return; }
		dr.prices = 'loading';
		api('price', { method: 'POST', body: { website_id: Number(dr.row.key), variant_id: dr.picked.variant_id } }).then(function (res) {
			if (state.drawer === dr) { dr.prices = res.rows; renderDrawer(true); }
		}).catch(function (e) {
			if (state.drawer === dr) { dr.prices = { error: e.message }; renderDrawer(true); }
		});
	}
	function searchRegister(q) {
		var products = (state.register && state.register.products) || [];
		var words = norm(q).split(/\s+/).filter(Boolean);
		var hits = products.filter(function (p) {
			var hay = norm(p.name + ' ' + p.category);
			return words.every(function (w) { return hay.indexOf(w) >= 0; });
		});
		return hits.slice(0, 8);
	}
	function pick(product, variant) {
		var dr = state.drawer;
		dr.picked = { variant_id: variant.variant_id, product_id: product.id, product: product.name, variant: variant.label, price_cents: variant.price_cents };
		dr.prices = null;
		renderDrawer(true);
		loadPrices();
	}

	function renderDrawer(keepScroll) {
		var dr = state.drawer, d = $('#stl-drawer');
		if (!dr || !d) { return; }
		var body = $('#dr-body', d);
		var scroll = keepScroll && body ? body.scrollTop : 0;
		var active = document.activeElement && document.activeElement.id;
		var caret = active === 'dr-q' ? document.activeElement.selectionStart : null;
		var r = dr.row, p = r.product, picked = dr.picked;
		var catalog = state.register && state.register.source === 'catalog';
		var regProduct = picked && catalog ? registerProduct(picked.product_id) : null;
		var html = '';

		html += '<div class="dr-sec"><h3>Register item</h3><p>What this goes onto the register as.</p>';
		if (catalog) {
			var hits = searchRegister(dr.q);
			html += '<label class="dr-search">' + ICON_SEARCH + '<input id="dr-q" type="search" value="' + esc(dr.q) + '" placeholder="Search your register items" aria-label="Search your register items" autocomplete="off"></label>';
			html += '<ul class="dr-results">' + (hits.length ? hits.map(function (h) {
				var on = picked && picked.product_id === h.id;
				var labels = h.variants.map(function (v) { return v.label; }).filter(Boolean).join(', ');
				return '<li><button data-pick="' + h.id + '" aria-pressed="' + on + '"><span><b>' + esc(h.name) + '</b><span class="cat">' + esc([h.category, labels].filter(Boolean).join(', ')) + '</span></span><span class="price">' + money(h.variants[0] ? h.variants[0].price_cents : null) + '</span></button></li>';
			}).join('') : '<li style="padding:12px 14px;color:var(--muted)">No register item sold online has that name. Try a shorter word.</li>') + '</ul>';
			var current = regProduct;
			if (current && current.variants.length > 1) {
				html += '<div class="dr-variants"><span class="lab">Variant</span>' + current.variants.map(function (v) {
					return '<button data-variant="' + v.variant_id + '" aria-pressed="' + (picked.variant_id === v.variant_id) + '">' + esc(v.label || 'Regular') + ' ' + money(v.price_cents) + '</button>';
				}).join('') + '</div>';
			}
		} else {
			html += (picked ? '<p class="stl-note"><b>' + esc(picked.product) + (picked.variant ? ' / ' + esc(picked.variant) : '') + '</b>' + (picked.price_cents !== null ? ', ' + money(picked.price_cents) : '') + '</p>' : '') +
				'<div class="dr-number"><input id="dr-num" inputmode="numeric" placeholder="Item number" aria-label="Register item number"><button class="stl-btn quiet" data-action="lookup">Find</button></div>' +
				'<p class="small" style="color:var(--muted);font-size:13px;margin-top:6px">The item number is in Streamline, on the item\'s page.</p>';
		}
		html += '<p style="margin-top:12px"><button class="stl-link" data-action="unmatch">Sell it as a Website item instead</button></p></div>';

		if (p.fields.length) {
			html += '<div class="dr-sec"><h3>Choices</h3><p>What the customer picks on the website. Each order sends them with the item as add-ons, by name, and lists them in the order\'s notes.</p>';
			if (!picked) {
				html += '<p class="stl-note">Pick a register item first. Its add-on groups then receive these choices.</p>';
			} else if (catalog) {
				var cov = coverage(p.fields, regProduct);
				if (cov.complete) {
					html += '<div class="dr-callout done"><p><b>On the register.</b> ' + esc(picked.product) + ' has every group and choice, named as on the website.</p></div>';
				} else {
					html += '<div class="dr-callout"><p><b>' + esc(picked.product) + (cov.missingGroups === p.fields.length ? ' has no add-on groups for these yet.' : ' is missing some of these.') + '</b> Add the website\'s ' + plural(p.fields.length, 'group', 'groups') + ' to it, named exactly as they are here.</p><button class="stl-btn primary" data-action="add-groups"' + (dr.busy ? ' disabled' : '') + '>' + (dr.busy ? 'Adding…' : 'Add to ' + esc(picked.product)) + '</button></div>';
				}
				if (dr.error) { html += '<p class="stl-note bad">' + esc(dr.error) + '</p>'; }
				html += cov.detail.map(function (g, i) {
					var have = g.choices.filter(function (c) { return c.have; }).length;
					var chip = g.have && have === g.choices.length ? '<span class="stl-chip ok">Matched</span>' : g.have ? '<span class="stl-chip todo">' + (g.choices.length - have) + ' new</span>' : '<span class="stl-chip todo">New on the register</span>';
					var hint = g.kind === 'multi' ? 'pick any' : g.kind === 'text' ? 'typed answer' : 'pick one';
					return '<details class="grp"' + (i === 0 ? ' open' : '') + '><summary><svg class="tw" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg><span><span class="gname">' + esc(g.label) + '</span><span class="ghint">' + hint + (g.choices.length ? ', ' + plural(g.choices.length, 'choice', 'choices') : '') + '</span></span>' + chip + '</summary>' +
						'<div class="grp-map"><span class="h">On the website</span><span></span><span class="h">On the register</span>' +
						g.choices.map(function (c) {
							return '<span class="c">' + esc(c.label) + '</span><span class="c to" aria-hidden="true">→</span><span class="c ' + (c.have ? 'have' : 'new') + '">' + esc(c.label) + '</span>';
						}).join('') + (g.dupes ? '<span class="c dupe" style="grid-column:1/-1">Listed twice on the website: the register keeps one.</span>' : '') + '</div></details>';
				}).join('');
			} else {
				html += '<p class="stl-note">Sent by name. Where ' + esc(picked.product) + ' has add-on groups named like these, the choices land on the line. The order\'s notes list them too; on a big order, the ones that do not fit are counted there.</p>';
				html += p.fields.map(function (g, i) {
					var hint = g.kind === 'multi' ? 'pick any' : g.kind === 'text' ? 'typed answer' : 'pick one';
					return '<details class="grp"' + (i === 0 ? ' open' : '') + '><summary><svg class="tw" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg><span><span class="gname">' + esc(g.label) + '</span><span class="ghint">' + hint + (g.choices.length ? ', ' + plural(g.choices.length, 'choice', 'choices') : '') + '</span></span></summary>' +
						(g.choices.length ? '<div class="grp-list">' + g.choices.map(function (c) { return '<span>' + esc(c) + '</span>'; }).join('') + '</div>' : '<p class="grp-text">The customer types an answer.</p>') + '</details>';
				}).join('');
			}
			html += '</div>';
		}

		if (picked) {
			html += '<div class="dr-sec"><h3>Price check</h3><p>Priced by Streamline right now, the way an order would be.</p>';
			if (dr.prices === 'loading' || dr.prices === null) {
				html += '<p style="margin-top:12px"><span class="skel"></span></p>';
			} else if (dr.prices.error) {
				html += '<p class="stl-note bad">' + esc(dr.prices.error) + '</p>';
			} else {
				var allSame = true;
				var firstSame = !!dr.prices[0] && dr.prices[0].register_cents === dr.prices[0].website_cents;
				html += '<table class="prc"><thead><tr><th>Quantity</th><th>Website</th><th>Register</th><th></th></tr></thead><tbody>' + dr.prices.map(function (x) {
					var same = x.register_cents === x.website_cents;
					if (!same) { allSame = false; }
					return '<tr><td>' + x.quantity + '</td><td>' + money(x.website_cents) + '</td><td>' + (x.register_cents === null ? esc(x.error) : money(x.register_cents)) + '</td><td class="' + (same ? 'ok' : firstSame ? 'web' : '') + '">' + (same ? 'Same' : firstSame ? 'Website price' : 'Differs') + '</td></tr>';
				}).join('') + '</tbody></table>';
				if (!allSame && firstSame) {
					html += '<p style="margin-top:8px;color:var(--muted);font-size:13px">At 2 or more the register adds tax a cent differently, so those orders charge the website price for this line. The total always matches what the customer paid.</p>';
				} else if (!allSame) {
					html += '<p class="stl-note warn">The prices differ. Change one of them so the register charges what the website does.</p>';
				}
			}
			html += '</div>';
		}

		var title = picked ? picked.product + (picked.variant ? ' / ' + picked.variant : '') : r.label;
		var price = picked && picked.price_cents !== null ? picked.price_cents : r.price_cents;
		var lines = [(B.site.name || '').toUpperCase().slice(0, 38), 'Online order   Pickup', 'Example ticket', '--------------------------------------', ('1  ' + title).slice(0, 29).padEnd(30) + (price / 100).toFixed(2).padStart(8)];
		if (!picked) { lines.push('   Website item'); }
		p.fields.slice(0, 5).forEach(function (f) {
			var sample = f.kind === 'text' ? ['(their answer)'] : f.choices.slice(0, f.kind === 'multi' ? 2 : 1);
			if (sample.length) { lines.push(('   ' + f.label + ': ' + sample.join(', ')).slice(0, 38)); }
		});
		lines.push('--------------------------------------', 'Paid     Website');
		html += '<div class="dr-sec"><h3>On the register</h3><p>How a website order for this will read once the registers show add-ons under the item. Until then, staff read the choices in the order\'s notes.</p><div class="ticket"><div><pre>' + esc(lines.join('\n')) + '</pre><span class="cap">Example, with the first choices of each group.</span></div></div></div>';

		d.innerHTML = '<div class="dr-head">' + (p.image ? '<img src="' + esc(p.image) + '" alt="">' : monogram('dr-mono', p.name)) + '<div><h2 id="dr-title">' + esc(r.label + (r.variant ? ', ' + r.variant : '')) + '</h2><p>Website product, ' + money(r.price_cents) + (p.fields.length ? ', ' + esc(choiceSummary(p)) : '') + '</p></div><button class="dr-close" data-action="close" aria-label="Close">×</button></div>' +
			'<div class="dr-body" id="dr-body">' + html + '</div>' +
			'<div class="dr-foot"><span class="grow">' + (picked ? 'Goes in as ' + esc(title) : 'Not matched: goes in as a Website item') + '</span><button class="stl-btn quiet" data-action="close">Cancel</button><button class="stl-btn primary" data-action="save"' + (dr.saving ? ' disabled' : '') + '>Save match</button></div>';
		var nb = $('#dr-body', d);
		if (nb) { nb.scrollTop = scroll; }
		if (active === 'dr-q') { var qi = $('#dr-q', d); if (qi) { qi.focus(); if (caret !== null) { qi.setSelectionRange(caret, caret); } } }
	}

	/* ---------- settings ---------- */
	function settingsHtml() {
		var s = state.settings;
		var key = s.key_fixed
			? '<div class="set-row"><div><b>Secret key</b><span class="why">Set in wp-config.php.</span></div><span class="set-key">' + esc(s.key_masked) + '</span></div>'
			: state.hasKey && !state.replacingKey
				? '<div class="set-row"><div><b>Connected with a store key</b><span class="why">Made in Streamline, Online Center, Website &amp; API. Revoking it there stops orders at once.</span></div><span class="set-key">' + esc(s.key_masked) + '</span></div>' +
				  '<div class="set-row"><div><b>Replace the key</b><span class="why">Paste a new key from Streamline. It is never shown again here.</span></div><button class="stl-btn quiet" data-action="replace-key">Paste a new key</button></div>'
				: '<div class="set-row"><div><b>Secret key</b><span class="why">In Streamline: Online Center, Website &amp; API, Server API. Make a key with Read orders, Place orders and Record payments, then paste it here once.</span><div class="set-key-form" style="margin-top:10px"><input id="set-secret" type="password" autocomplete="off" placeholder="sk_…" aria-label="Secret key"><button class="stl-btn primary" data-action="save-key">Save the key</button></div></div><span></span></div>';
		var base = s.api_base_fixed
			? '<div class="set-row"><div><b>Streamline address</b><span class="why">Set in wp-config.php.</span></div><span class="set-key">' + esc(s.api_base) + '</span></div>'
			: '<div class="set-row"><div><b>Streamline address</b><span class="why">Change only if Streamline support asks you to.</span><div class="set-key-form" style="margin-top:10px"><input id="set-base" value="' + esc(s.api_base) + '" aria-label="Streamline address"><button class="stl-btn quiet" data-action="save-base">Save</button></div></div><span></span></div>';
		return '<div class="set">' +
			'<div class="set-card"><h2>Connection</h2><p>How this website signs in to Streamline.</p>' + key + '<details><summary>Advanced</summary>' + base + '</details></div>' +
			'<div class="set-card"><h2>Orders</h2><p>What happens when a customer pays on the website.</p>' +
			'<div class="set-row"><div><b>Send paid orders to the registers</b><span class="why">Turn off to pause. Orders paid while paused stay on the website only.</span></div><button class="switch" role="switch" data-setting="enabled" aria-checked="' + !!s.enabled + '" aria-label="Send paid orders to the registers"></button></div>' +
			'<div class="set-row"><div><b>Orders arrive as</b><span class="why">Pickup orders, paid, in the registers\' Online Orders list.</span></div><span class="fixed">Pickup</span></div>' +
			'<div class="set-row"><div><b>When the store is closed</b><span class="why">The order waits and goes in when online ordering opens.</span></div><span class="fixed">Sent at opening</span></div>' +
			'<div class="set-row"><div><b>Alerts on the register</b><span class="why">Never a pop-up. Website orders wait quietly in Online Orders.</span></div><span class="fixed">None</span></div></div>' +
			'<div class="set-card"><h2>Updates</h2><p>New versions come from Streamline\'s public releases and keep your settings.</p>' +
			'<div class="set-row"><div><b>Install updates automatically</b><span class="why">WordPress installs each new version within about 12 hours, and rolls back if the site breaks. Some hosts manage updates themselves and may decide instead.</span></div><button class="switch" role="switch" data-setting="auto_update" aria-checked="' + !!s.auto_update + '" aria-label="Install updates automatically"></button></div></div>' +
			'</div>';
	}

	/* ---------- help ---------- */
	var HELP = [
		['How an order reaches the register', '<p>When a customer pays, the order goes to Streamline the moment the payment is approved. It appears in every register\'s <b>Online Orders</b> list as a paid pickup order, with the website order number, the customer\'s note and the items with their choices.</p><p>Nothing pops up on the register. Staff open Online Orders, make the order, and mark it picked up.</p><p>If the store is closed, the order waits and goes in when online ordering opens.</p>'],
		['Matching website products', '<p>Open <b>Items</b>. Each row is one website product: its photo and price on the left, the register item it goes onto on the right.</p><ol><li>Click a product.</li><li>Search for the register item by name and pick it. Pick the variant, such as Medium or Large, if it has one.</li><li>Check that the price check says <b>Same</b>, then click <b>Save match</b>.</li></ol><p>A product you don\'t match still goes through, as a Website item at the website\'s price.</p>'],
		['Choices and add-ons', '<p>Choices the customer picks on the website, such as dressing or toppings, are sent with each item as add-ons. Streamline keeps the ones whose names match the register item\'s add-on groups. Click <b>Add to</b> the register item once, and the plugin creates the groups with the same names. A choice the register item has no group for is kept on the line as a note. Keeping add-ons on website orders needs a Streamline update.</p><p>The order\'s notes list every item and its choices too, right after the customer\'s note: up to 10,000 characters once Streamline has its update, 1,000 before. On an order bigger than that, the choices that do not fit are counted under their item ("+43 more choices"), and the last line names the website order that has them all.</p>'],
		['An order says "Not sent"', '<p>The website order\'s notes say why, in plain words. The usual reasons are a key that was revoked in Streamline, or an item that is no longer sold online.</p><p>Fix the reason, then use <b>Send to the Streamline register</b> in the order\'s actions. An order is never sent twice.</p>'],
		['Turning it off', '<p>In Settings, switch off <b>Send paid orders to the registers</b> to pause. To remove it completely, deactivate the plugin on the Plugins screen. Nothing else on the website changes.</p>']
	];
	function helpHtml() {
		return '<div class="help"><nav aria-label="Help topics">' + HELP.map(function (h, i) {
			return '<button data-help="' + i + '" aria-current="' + (i === state.helpAt) + '">' + esc(h[0]) + '</button>';
		}).join('') + '</nav><article aria-live="polite"><h2>' + esc(HELP[state.helpAt][0]) + '</h2>' + HELP[state.helpAt][1] + '<p style="margin-top:18px"><a href="https://github.com/Platinum-Relations/streamline-woocommerce-plugin#readme" target="_blank" rel="noopener">The full guide, with pictures</a></p></article></div>';
	}

	/* ---------- actions ---------- */
	function saveSettings(body, done) {
		return api('settings', { method: 'POST', body: body }).then(function (res) {
			state.settings = res.settings;
			if (body.secret) { state.hasKey = true; state.replacingKey = false; loadStatus(); loadRegister(true); }
			render();
			toast(done);
		}).catch(function (e) { toast(e.message); });
	}

	root.addEventListener('click', function (e) {
		var t = e.target.closest('[data-tab]');
		if (t) { state.tab = t.getAttribute('data-tab'); history.replaceState(null, '', '#' + state.tab); render(); return; }
		var g = e.target.closest('[data-goto]');
		if (g) { state.tab = g.getAttribute('data-goto'); if (g.getAttribute('data-filter')) { state.filter = g.getAttribute('data-filter'); } history.replaceState(null, '', '#' + state.tab); render(); return; }
		var f = e.target.closest('[data-filter]');
		if (f) { state.filter = f.getAttribute('data-filter'); renderPanel(); return; }
		var row = e.target.closest('[data-row]');
		if (row) { openDrawer(row.getAttribute('data-row')); return; }
		var h = e.target.closest('[data-help]');
		if (h) { state.helpAt = Number(h.getAttribute('data-help')); renderPanel(); return; }
		var pk = e.target.closest('[data-pick]');
		if (pk) {
			var prod = registerProduct(Number(pk.getAttribute('data-pick')));
			if (prod && prod.variants.length) {
				var dr = state.drawer, best = prod.variants[0];
				prod.variants.forEach(function (v) { if (v.price_cents === dr.row.price_cents) { best = v; } });
				dr.q = prod.name;
				pick(prod, best);
			}
			return;
		}
		var vb = e.target.closest('[data-variant]');
		if (vb) {
			var cur = registerProduct(state.drawer.picked.product_id);
			var vid = Number(vb.getAttribute('data-variant'));
			cur.variants.forEach(function (v) { if (v.variant_id === vid) { pick(cur, v); } });
			return;
		}
		var sw = e.target.closest('[data-setting]');
		if (sw) {
			var key = sw.getAttribute('data-setting'), on = sw.getAttribute('aria-checked') !== 'true', body = {};
			body[key] = on;
			saveSettings(body, key === 'enabled' ? (on ? 'Sending paid orders to the registers.' : 'Sending is paused.') : (on ? 'Updates install automatically.' : 'Updates are offered on the Plugins screen.'));
			return;
		}
		if (e.target.id === 'stl-scrim') { closeDrawer(); return; }
		var a = e.target.closest('[data-action]');
		if (!a) { return; }
		var action = a.getAttribute('data-action'), d = state.drawer;
		if (action === 'close') { closeDrawer(); }
		if (action === 'refresh') { a.disabled = true; loadRegister(true).then(function () { toast('Prices checked with Streamline.'); }); }
		if (action === 'unmatch' && d) { d.picked = null; d.prices = null; renderDrawer(true); }
		if (action === 'replace-key') { state.replacingKey = true; renderPanel(); var si = $('#set-secret'); if (si) { si.focus(); } }
		if (action === 'save-key') { saveSettings({ secret: ($('#set-secret') || {}).value || '' }, 'Key saved.'); }
		if (action === 'save-base') { saveSettings({ api_base: ($('#set-base') || {}).value || '' }, 'Address saved.'); }
		if (action === 'lookup' && d) {
			var num = Number(($('#dr-num') || {}).value || 0);
			if (!num) { return; }
			api('lookup', { method: 'POST', body: { variant_id: num } }).then(function (res) {
				d.picked = { variant_id: res.variant_id, product_id: res.product_id, product: res.product, variant: res.variant, price_cents: res.price_cents };
				renderDrawer(true);
				loadPrices();
			}).catch(function (err) { toast(err.message); });
		}
		if (action === 'add-groups' && d && d.picked) {
			d.busy = true; d.error = ''; renderDrawer(true);
			var copies = 0;
			api('option-groups', { method: 'POST', body: { website_id: d.row.product.id, product_id: d.picked.product_id } }).then(function (res) {
				copies = (res && res.website_copies) || 0;
				return loadRegister(true);
			}).then(function () {
				d.busy = false; renderDrawer(true); toast('Added to ' + d.picked.product + (copies ? ' and its Website copy' : '') + '.');
			}).catch(function (err) {
				d.busy = false; d.error = err.message; renderDrawer(true);
			});
		}
		if (action === 'save' && d) {
			d.saving = true; renderDrawer(true);
			api('match', { method: 'POST', body: { website_id: Number(d.row.key), variant_id: d.picked ? d.picked.variant_id : 0 } }).then(function (res) {
				state.matches = res.matches || {};
				var label = d.row.label + (d.row.variant ? ', ' + d.row.variant : '');
				var msg = d.picked ? 'Saved: ' + label + ' goes in as ' + d.picked.product + (d.picked.variant ? ' / ' + d.picked.variant : '') + '.' : 'Saved: ' + label + ' goes in as a Website item.';
				closeDrawer();
				renderPanel();
				toast(msg);
			}).catch(function (err) { d.saving = false; renderDrawer(true); toast(err.message); });
		}
	});
	root.addEventListener('input', function (e) {
		if (e.target.id === 'it-q') {
			state.q = e.target.value;
			var pos = e.target.selectionStart;
			renderPanel();
			var i = $('#it-q');
			i.focus();
			i.setSelectionRange(pos, pos);
		}
		if (e.target.id === 'dr-q' && state.drawer) { state.drawer.q = e.target.value; renderDrawer(true); }
	});
	root.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && e.target.id === 'dr-num') { var b = $('[data-action="lookup"]'); if (b) { b.click(); } }
		if (e.key === 'Enter' && e.target.id === 'set-secret') { var s = $('[data-action="save-key"]'); if (s) { s.click(); } }
	});
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && state.drawer) { closeDrawer(); } });

	/* ---------- data ---------- */
	function loadStatus() {
		if (!state.hasKey) { return Promise.resolve(); }
		return api('status').then(function (res) { state.status = res; }).catch(function (e) { state.status = { connected: false, reason: 'unreachable', message: e.message }; }).then(render);
	}
	function loadRegister(fresh) {
		if (!state.hasKey) { return Promise.resolve(); }
		return api('register' + (fresh ? '?fresh=1' : '')).then(function (res) {
			state.register = res;
			state.registerError = '';
		}).catch(function (e) {
			state.register = { source: 'none', variants: {}, products: [] };
			state.registerError = 'Could not read your register items: ' + e.message;
		}).then(function () {
			if (state.drawer) {
				var dr = state.drawer, vid = dr.picked && dr.picked.variant_id;
				var reg = vid ? state.register.variants[String(vid)] : null;
				if (reg) { dr.picked.product_id = reg.product_id; dr.picked.product = reg.product; dr.picked.variant = reg.variant; dr.picked.price_cents = reg.price_cents; }
			}
			render();
		});
	}

	render();
	// Back, forward and pasted links (#items, #settings) switch tabs without a reload.
	window.addEventListener('hashchange', function () {
		var tab = (location.hash || '').replace('#', '');
		if (tab && tab !== state.tab) {
			if (state.drawer) { closeDrawer(); }
			state.tab = tab;
			render();
		}
	});

	loadStatus();
	loadRegister(false);
})();
