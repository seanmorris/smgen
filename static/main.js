// Bound highlight ranges to the lines that exist, including malformed metadata.
function resolveLines(lineCount, ...args)
{
	const lines = new Set();
	for(const arg of args)
	{
		const match = String(arg).trim().match(/^(\d+)(?:-(\d+))?$/);
		if(!match) continue;
		const start = Number(match[1]);
		const end = match[2] === undefined ? start : Number(match[2]);
		if(!Number.isSafeInteger(start) || !Number.isSafeInteger(end) || start < 1 || end < start) continue;
		for(let line = start; line <= Math.min(end, lineCount); line++)
		{
			lines.add(String(line - 1));
		}
	}

	return [...lines];
}

function fragmentId(fragment)
{
	try { return decodeURIComponent(fragment); }
	catch { return fragment; }
}

function navigationUrl(href)
{
	try { return new URL(href, location.href); }
	catch { return null; }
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
			const url = navigationUrl(href);
			if(!url) return;

			if(url.origin !== window.location.origin)
			{
				window.open(href, '_blank', 'noopener,noreferrer');
				event.preventDefault();
				return;
			}

			if(url.hash)
			{
				const element = document.getElementById(fragmentId(url.hash.slice(1)));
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

		const url = navigationUrl(anchor.href);
		if(!url || !/^https?:$/.test(url.protocol) || url.origin !== location.origin) return;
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
	const panels = [];
	for(const button of document.querySelectorAll('[data-toggle-panel]'))
	{
		const className = button.getAttribute('data-toggle-panel');
		const panel = document.getElementById(button.getAttribute('aria-controls'));
		if(!className || /\s/.test(className) || !panel) continue;
		const setOpen = isOpen => {
			document.body.classList.toggle(className, isOpen);
			button.setAttribute('aria-expanded', String(isOpen));
			button.setAttribute('data-open', String(isOpen));
		};
		button.addEventListener('click', () => setOpen(!document.body.classList.contains(className)));
		panel.addEventListener('click', event => {
			if(event.target.closest?.('a[href]') && button.getClientRects().length) setOpen(false);
		});
		panels.push({button, className, setOpen});
	}
	// Keep navigation usable when scripts are disabled or fail to load.
	if(panels.length) document.body.classList.add('panels-ready');
	document.addEventListener('keydown', event => {
		if(event.key !== 'Escape') return;
		const open = panels.filter(({button, className}) => button.getClientRects().length && document.body.classList.contains(className));
		if(!open.length) return;
		for(const panel of open) panel.setOpen(false);
		open[0].button.focus();
	});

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
			const id = fragmentId(link.getAttribute('href').slice(1));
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
			const numbers = resolveLines(lines.length, ...highlight.split(','));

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
				if(!suffix || /\s/.test(suffix)) continue;
				const lineSelectors = codeBlock.getAttribute(attribute).split(',');

				if(!lineSelectors.length) continue;

				const numbers = resolveLines(lines.length, ...lineSelectors);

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
