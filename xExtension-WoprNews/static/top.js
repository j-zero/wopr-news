'use strict';
// Topthemen für eine fremde Seite, etwa die Landingpage:
//   <div id="wopr-news"></div><script src="https://…/ext.php?f=xExtension-WoprNews/static/top.js" defer></script>
{
	const base = new URL('i/', document.currentScript.src.replace(/ext\.php.*/, ''));
	const box = document.getElementById('wopr-news');
	const el = (tag, props = {}, ...kids) => { const e = Object.assign(document.createElement(tag), props); e.append(...kids); return e; };
	fetch(new URL('?c=news&a=top', base), { credentials: 'omit' }).then(r => r.json()).then(topics => {
		box.replaceChildren(
			el('h2', {}, el('a', { href: new URL('?c=news', base) }, 'Nachrichten')),
			el('ul', {}, ...topics.map(t => el('li', {}, el('a', { href: t.link, target: '_blank', rel: 'noopener noreferrer' }, t.title), ' ', el('small', {}, t.sources.join(', '))))));
	}).catch(() => box.remove());
}
