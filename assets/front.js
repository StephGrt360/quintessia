(function () {
	var done = false;

	function run() {
		if (done) return;
		done = true;

		var summary = document.querySelector('.quintessia-summary-wrap');
		var faq     = document.querySelector('.quintessia-faq-wrap');

		var content = document.querySelector('[data-elementor-type="wp-post"]')
			|| document.querySelector('.entry-content')
			|| document.querySelector('.page-content')
			|| document.querySelector('main');
		if (!content) return;

		/* ── Article h2s (exclude QuintessIA's own) ── */
		var h2s = content.querySelectorAll('h2');
		var articleH2s = [];
		for (var i = 0; i < h2s.length; i++) {
			if (!h2s[i].closest('[class*="quintessia"]')) {
				articleH2s.push(h2s[i]);
			}
		}

		/* ── Summary: always at the very top of the content area ── */
		if (summary) {
			var isElementor = content.matches('[data-elementor-type]');
			if (isElementor && articleH2s.length) {
				articleH2s[0].before(summary);
			} else {
				content.prepend(summary);
			}
		}

		/* ── FAQ: replace existing FAQ section or place at end ── */
		if (faq) {
			var existing = content.querySelector('.elementor-widget-n-accordion')
				|| content.querySelector('.vc_tta-accordion');

			var faqH2 = null;
			if (!existing) {
				for (var k = 0; k < articleH2s.length; k++) {
					if (/question|faq/i.test(articleH2s[k].textContent)) {
						faqH2 = articleH2s[k];
						existing = faqH2.closest('.e-con.e-parent')
							|| faqH2.closest('.elementor-widget');
						break;
					}
				}
			}

			if (existing) {
				existing.before(faq);
				existing.style.display = 'none';
			} else if (faqH2) {
				faqH2.before(faq);
				var el = faqH2;
				while (el && !(el !== faqH2 && /^H[1-2]$/.test(el.tagName)) && !el.closest('[class*="quintessia"]')) {
					var nxt = el.nextElementSibling;
					el.style.display = 'none';
					el = nxt;
				}
			} else if (articleH2s.length) {
				var lastH2 = articleH2s[articleH2s.length - 1];
				var widget = lastH2.closest('.elementor-widget')
					|| lastH2;
				var anchor = widget;
				var next = anchor.nextElementSibling;
				while (next && !next.closest('[class*="quintessia"]')) {
					anchor = next;
					next = anchor.nextElementSibling;
				}
				anchor.after(faq);
			} else {
				content.appendChild(faq);
			}
		}

		/* ── Match content width when placed in an Elementor flex section ── */
		function fitWidth() {
			[summary, faq].forEach(function (el) {
				if (!el || !el.parentElement) return;
				el.style.width = '';
				el.style.alignSelf = '';
				var parent = el.parentElement;
				if (!parent.matches || !parent.matches('.e-con, .e-con-inner, [data-elementor-type]')) return;
				var ref = null;
				for (var j = 0; j < parent.children.length; j++) {
					var sib = parent.children[j];
					if (sib !== el && !sib.closest('[class*="quintessia"]') && sib.classList.contains('elementor-widget')) {
						ref = sib;
						break;
					}
				}
				if (!ref) return;
				var w = ref.offsetWidth;
				if (w > 0 && w < parent.offsetWidth * 0.98) {
					el.style.width = w + 'px';
					el.style.maxWidth = '100%';
					el.style.alignSelf = getComputedStyle(ref).alignSelf || '';
				}
			});
		}
		fitWidth();
		window.addEventListener('resize', fitWidth);
	}

	/* Run after page builders finish DOM setup */
	if (document.readyState === 'complete') {
		setTimeout(run, 300);
	} else {
		window.addEventListener('load', function () { setTimeout(run, 300); });
	}
})();
