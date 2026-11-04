function resolveLines(...args)
{
	const lines = [];
	for(const arg of args)
	{
		if(typeof arg === 'number')
		{
			lines.push(arg);
		}

		if(typeof arg === 'string' && arg.match(/^\d+$/))
		{
			lines.push(arg);
		}

		if(typeof arg === 'string' && arg.match(/^\d+-\d+$/))
		{
			const [start, end] = arg.split('-').map(Number);
			const range = Array(1 + -start + end).fill(0).map((_, i) => i + start);
			lines.push(...range);
		}
	}

	return lines.map(x => String(-1 + Number(x)));
}

function flicker(element, timeout)
{
	if(element.classList.contains('flickering')) return;
	element.classList.add('flickering');
	setTimeout(() => element.classList.remove('flickering'), timeout);
}

let mousedownNavigationAnchor;
let dispatchingMousedownNavigation = false;

document.addEventListener('click', event => {
	const anchor = event.target.closest?.('a');
	if(dispatchingMousedownNavigation || !anchor || anchor !== mousedownNavigationAnchor) return;

	mousedownNavigationAnchor = null;
	event.preventDefault();
	event.stopImmediatePropagation();
}, true);

document.addEventListener('click', event => {
	let target = event.target;
	let href;

	while(target && target.getAttribute && !href)
	{
		href = target.getAttribute('href');

		if(href)
		{
			const url = new URL(href, location);

			if(url.origin !== window.location.origin)
			{
				window.open(href, '_blank', 'noopener,noreferrer');
				event.preventDefault();
				return;
			}

			if(url.hash)
			{
				const element = document.getElementById(url.hash.substr(1));
				if(element) flicker(element, 200);
			}
		}

		target = target.parentNode;
	}
});

document.addEventListener('mousedown', event => {
	if(event.defaultPrevented || event.button !== 0
		|| event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)
	{
		return;
	}

	const anchor = event.target.closest?.('a[href]');
	if(!anchor) return;

	event.preventDefault();
	mousedownNavigationAnchor = anchor;
	dispatchingMousedownNavigation = true;
	try
	{
		anchor.click();
	}
	finally
	{
		dispatchingMousedownNavigation = false;
	}
});

document.addEventListener('mouseup', () => {
	if(!mousedownNavigationAnchor) return;
	const anchor = mousedownNavigationAnchor;
	setTimeout(() => {
		if(mousedownNavigationAnchor === anchor) mousedownNavigationAnchor = null;
	}, 0);
}, true);

window.addEventListener('blur', () => {
	mousedownNavigationAnchor = null;
});

const prefetchedUrls = new Set();
let prefetchTimer;

document.addEventListener('mouseover', event => {
	const anchor = event.target.closest?.('a[href]');
	if(!anchor || anchor.contains(event.relatedTarget)) return;

	clearTimeout(prefetchTimer);
	prefetchTimer = setTimeout(() => {
		const connection = navigator.connection;
		if(connection?.saveData || /(^|-)2g$/.test(connection?.effectiveType ?? '')) return;
		if(anchor.target || anchor.hasAttribute('download')) return;

		const url = new URL(anchor.href, location.href);
		if(!/^https?:$/.test(url.protocol) || url.origin !== location.origin) return;
		if(url.pathname === location.pathname && url.search === location.search) return;
		url.hash = '';
		if(prefetchedUrls.has(url.href)) return;

		prefetchedUrls.add(url.href);
		const link = document.createElement('link');
		link.rel = 'prefetch';
		link.href = url.href;
		link.as = 'document';
		document.head.append(link);
	}, 75);
});

document.addEventListener('mouseout', event => {
	const anchor = event.target.closest?.('a[href]');
	if(anchor && !anchor.contains(event.relatedTarget)) clearTimeout(prefetchTimer);
});

document.addEventListener('DOMContentLoaded', () => {
	// Small-screen panel toggles: each button names the body class it controls.
	for(const button of document.querySelectorAll('[data-toggle-panel]'))
	{
		button.addEventListener('click', () => {
			const isOpen = document.body.classList.toggle(button.getAttribute('data-toggle-panel'));
			button.setAttribute('aria-expanded', String(isOpen));
			button.setAttribute('data-open', String(isOpen));
		});
	}

	// Section permalinks appear on hover beside each anchored heading.
	for(const heading of document.querySelectorAll('article h2[id], article h3[id], article h4[id]'))
	{
		const anchor = document.createElement('a');
		anchor.className = 'heading-anchor';
		anchor.href = '#' + heading.id;
		anchor.setAttribute('aria-label', 'Link to this section');
		anchor.textContent = '#';
		heading.append(anchor);
	}

	// Highlight the outline entry for the section currently being read.
	const outline = document.querySelector('nav.table-of-contents');
	if(outline)
	{
		const entries = new Map();
		for(const link of outline.querySelectorAll('a[href^="#"]'))
		{
			const id = decodeURIComponent(link.getAttribute('href').slice(1));
			if(id) entries.set(id, link);
		}
		const headings = [...document.querySelectorAll('article [id]')].filter(element => entries.has(element.id));
		let active = null;
		let pending = false;

		const update = () => {
			pending = false;
			const threshold = Math.min(160, window.innerHeight / 4);
			let current = headings[0] ?? null;
			for(const heading of headings)
			{
				if(heading.getBoundingClientRect().top > threshold) break;
				current = heading;
			}
			const id = current ? current.id : null;
			if(id === active) return;
			entries.get(active)?.classList.remove('toc-active');
			entries.get(id)?.classList.add('toc-active');
			active = id;
		};

		const schedule = () => {
			if(pending) return;
			pending = true;
			requestAnimationFrame(update);
		};

		if(headings.length)
		{
			window.addEventListener('scroll', schedule, { passive: true });
			window.addEventListener('resize', schedule);
			update();
		}
	}

	const codeBlocks = document.querySelectorAll('div.sourceCode');

	for(const codeBlock of codeBlocks)
	{
		const lines = [...codeBlock.querySelectorAll('pre > code > span')];

		const start = codeBlock.getAttribute('data-startfrom') ?? codeBlock.getAttribute('start');
		if(start)
		{
			codeBlock.style.setProperty('--startFrom', start);
		}

		const highlight = codeBlock.getAttribute('data-highlight');
		if(highlight)
		{
			const numbers = resolveLines(...highlight.split(',').map(n => n.trim()));

			for(const number of numbers)
			{
				if(!lines[number])
				{
					continue;
				}

				lines[number].classList.add('highlight');
			}
		}

		const attributes = codeBlock.getAttributeNames();
		const prefix = 'data-highlight-';

		for(const attribute of attributes)
		{
			if(attribute.substring(0, prefix.length) === prefix)
			{
				const suffix = attribute.substring(prefix.length);
				const lineSelectors = codeBlock.getAttribute(attribute).split(',');

				if(!lineSelectors.length) continue;

				const numbers = resolveLines(...lineSelectors.map(n => n.trim()));

				for(const number of numbers)
				{
					if(!lines[number])
					{
						continue;
					}

					lines[number].classList.add(suffix);
				}
			}
		}
	}
});
