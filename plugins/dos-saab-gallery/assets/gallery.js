/*
 * DoS SAAB Gallery: lightbox, "Show more photos", and the gallery index filters. No jQuery, no dependencies.
 *
 * Lightbox: any a[data-saab-lightbox] opens it, grouped by the nearest [data-saab-lightbox-group]. With
 * window.saabGalleryContent set (Lightbox::enqueue() on posts), links in the post body that point straight at an
 * image file join in too, one group per post. Arrow keys, Escape, swipe left/right, swipe down to close,
 * double-tap or double-click to zoom. On a gallery page the address follows the open photo (#photo-12), so a photo
 * can be shared and reopens on load.
 */
(function () {
	'use strict';

	var IMG_RE = /\.(jpe?g|png|gif|webp|avif)(\?.*)?$/i;
	var box, imgEl, countEl, items = [], index = 0, opener = null, zoomed = false, hashMode = false;

	function el(tag, cls, html) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (html) { e.innerHTML = html; }
		return e;
	}

	function build() {
		if (box) { return; }
		box = el('div', 'saab-lb');
		box.setAttribute('role', 'dialog');
		box.setAttribute('aria-modal', 'true');
		box.setAttribute('aria-label', 'Photo viewer');
		box.hidden = true;
		var stage = el('div', 'saab-lb-stage');
		imgEl = el('img', 'saab-lb-img');
		imgEl.alt = '';
		stage.appendChild(imgEl);
		var close = el('button', 'saab-lb-btn saab-lb-close', '&times;');
		close.type = 'button';
		close.setAttribute('aria-label', 'Close');
		var prev = el('button', 'saab-lb-btn saab-lb-prev', '&#8249;');
		prev.type = 'button';
		prev.setAttribute('aria-label', 'Previous photo');
		var next = el('button', 'saab-lb-btn saab-lb-next', '&#8250;');
		next.type = 'button';
		next.setAttribute('aria-label', 'Next photo');
		countEl = el('p', 'saab-lb-count');
		countEl.setAttribute('aria-live', 'polite');
		box.appendChild(stage);
		box.appendChild(close);
		box.appendChild(prev);
		box.appendChild(next);
		box.appendChild(countEl);
		document.body.appendChild(box);

		close.addEventListener('click', hide);
		prev.addEventListener('click', function () { go(-1); });
		next.addEventListener('click', function () { go(1); });
		stage.addEventListener('click', function (e) { if (e.target === stage) { hide(); } });
		imgEl.addEventListener('dblclick', toggleZoom);
		document.addEventListener('keydown', function (e) {
			if (box.hidden) { return; }
			if (e.key === 'Escape') { hide(); }
			else if (e.key === 'ArrowLeft') { go(-1); }
			else if (e.key === 'ArrowRight') { go(1); }
			else if (e.key === 'Tab') { trap(e); }
		});
		touch(stage);
	}

	function trap(e) {
		var f = box.querySelectorAll('button');
		var first = f[0], last = f[f.length - 1];
		if (e.shiftKey && document.activeElement === first) { last.focus(); e.preventDefault(); }
		else if (!e.shiftKey && document.activeElement === last) { first.focus(); e.preventDefault(); }
	}

	function touch(stage) {
		var x0 = null, y0 = null, lastTap = 0;
		stage.addEventListener('touchstart', function (e) {
			if (e.touches.length !== 1) { x0 = null; return; }
			x0 = e.touches[0].clientX;
			y0 = e.touches[0].clientY;
		}, { passive: true });
		stage.addEventListener('touchend', function (e) {
			var now = Date.now();
			if (now - lastTap < 300) { toggleZoom(); lastTap = 0; return; }
			lastTap = now;
			if (x0 === null || zoomed) { return; }
			var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
			if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) { go(dx < 0 ? 1 : -1); }
			else if (dy > 80 && Math.abs(dy) > Math.abs(dx)) { hide(); }
			x0 = null;
		}, { passive: true });
	}

	function toggleZoom() {
		zoomed = !zoomed;
		box.classList.toggle('is-zoomed', zoomed);
	}

	function show(list, i, from) {
		build();
		items = list;
		opener = from || document.activeElement;
		box.hidden = false;
		document.documentElement.classList.add('saab-lb-open');
		render(i);
		box.querySelector('.saab-lb-close').focus();
	}

	function render(i) {
		index = (i + items.length) % items.length;
		var a = items[index], thumb = a.querySelector('img');
		zoomed = false;
		box.classList.remove('is-zoomed');
		imgEl.src = a.href;
		imgEl.alt = thumb ? thumb.alt : '';
		countEl.textContent = (index + 1) + ' / ' + items.length;
		box.classList.toggle('is-single', items.length < 2);
		// Warm the neighbours so swiping feels instant.
		[1, -1].forEach(function (d) {
			var n = items[(index + d + items.length) % items.length];
			if (n) { (new Image()).src = n.href; }
		});
		if (hashMode) {
			var li = a.closest('[id^="photo-"]');
			if (li && history.replaceState) { history.replaceState(null, '', '#' + li.id); }
		}
	}

	function go(d) { if (items.length > 1) { render(index + d); } }

	function hide() {
		if (!box || box.hidden) { return; }
		box.hidden = true;
		imgEl.removeAttribute('src');
		document.documentElement.classList.remove('saab-lb-open');
		if (hashMode && history.replaceState) { history.replaceState(null, '', location.pathname + location.search); }
		if (opener && opener.focus) { opener.focus(); }
	}

	function groupOf(a) {
		var g = a.closest('[data-saab-lightbox-group]');
		var scope = g || a.closest('.entry-content') || document;
		// Photos behind "Show more" stay in the set: swiping walks the whole gallery.
		return Array.prototype.slice.call(scope.querySelectorAll('a[data-saab-lightbox]'));
	}

	function bindContent() {
		if (!window.saabGalleryContent) { return; }
		document.querySelectorAll('.entry-content a[href], .post-content a[href]').forEach(function (a) {
			if (IMG_RE.test(a.getAttribute('href')) && a.querySelector('img') && !a.closest('.foogallery')) {
				a.setAttribute('data-saab-lightbox', '');
			}
		});
	}

	document.addEventListener('click', function (e) {
		var a = e.target.closest && e.target.closest('a[data-saab-lightbox]');
		if (!a || e.metaKey || e.ctrlKey || e.shiftKey || e.button > 0) { return; }
		e.preventDefault();
		var list = groupOf(a);
		hashMode = !!a.closest('.saab-g:not(.saab-g-embed)');
		show(list, Math.max(0, list.indexOf(a)), a);
	});

	/* ---------------------------------------------------------------- "Show more photos" */

	function bindMore() {
		var article = document.querySelector('.saab-g[data-per-page]');
		var btn = article && article.querySelector('.saab-g-more');
		if (!btn) { return; }
		var per = parseInt(article.getAttribute('data-per-page'), 10) || 48;
		btn.addEventListener('click', function () {
			var hidden = article.querySelectorAll('.saab-g-item[hidden]');
			for (var i = 0; i < hidden.length && i < per; i++) { hidden[i].hidden = false; }
			var left = hidden.length - per;
			if (left > 0) { btn.textContent = btn.textContent.replace(/\d+/, left); }
			else { btn.parentNode.removeChild(btn); }
		});
	}

	/** #photo-120 on load: reveal enough photos to reach it, scroll there and open it. */
	function openFromHash() {
		var m = /^#photo-(\d+)$/.exec(location.hash);
		var li = m && document.getElementById('photo-' + m[1]);
		if (!li) { return; }
		var all = document.querySelectorAll('.saab-g-item');
		for (var i = 0; i < all.length; i++) {
			all[i].hidden = false;
			if (all[i] === li) { break; }
		}
		var a = li.querySelector('a[data-saab-lightbox]');
		if (a) {
			hashMode = true;
			li.scrollIntoView();
			var list = groupOf(a);
			show(list, list.indexOf(a), a);
		}
	}

	/* ---------------------------------------------------------------- index filters */

	function bindIndex() {
		var root = document.querySelector('.saab-g-index');
		if (!root) { return; }
		var q = root.querySelector('[data-saab-g-q]');
		var city = root.querySelector('[data-saab-g-city]');
		var cuisine = root.querySelector('[data-saab-g-cuisine]');
		var cards = root.querySelectorAll('.saab-g-card');
		var empty = root.querySelector('.saab-g-empty');

		function norm(s) { return (s || '').toLowerCase().replace(/[’']/g, '').replace(/&/g, 'and').replace(/[^a-z0-9]+/g, ' ').trim(); }

		function apply() {
			var term = norm(q && q.value), c = city ? city.value : '', cu = cuisine ? cuisine.value : '', shown = 0;
			cards.forEach(function (card) {
				var ok = (!term || norm(card.getAttribute('data-name')).indexOf(term) !== -1)
					&& (!c || card.getAttribute('data-city') === c)
					&& (!cu || ('|' + card.getAttribute('data-cuisines') + '|').indexOf('|' + cu + '|') !== -1);
				card.hidden = !ok;
				if (ok) { shown++; }
			});
			if (empty) { empty.hidden = shown > 0; }
		}

		[q, city, cuisine].forEach(function (x) {
			if (x) { x.addEventListener(x.tagName === 'SELECT' ? 'change' : 'input', apply); }
		});
	}

	function ready() {
		bindContent();
		bindMore();
		bindIndex();
		openFromHash();
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', ready); }
	else { ready(); }
}());
