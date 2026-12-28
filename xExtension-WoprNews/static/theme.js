'use strict';
// Dunkel ist Standard. Läuft vor dem ersten Zeichnen, damit die helle Ansicht nicht erst dunkel aufblitzt.
{
	const root = document.documentElement;
	const load = () => { try { return localStorage.getItem('theme'); } catch { return null; } };
	const set = t => { root.dataset.theme = t === 'light' ? 'light' : 'dark'; };
	root.dataset.js = '';
	set(load());
	document.addEventListener('click', e => {
		if (!e.target.closest('#theme')) return;
		set(root.dataset.theme === 'light' ? 'dark' : 'light');
		try { localStorage.setItem('theme', root.dataset.theme); } catch { /* nur für diesen Aufruf */ }
	});
}
