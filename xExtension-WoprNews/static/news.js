'use strict';
// Kaputte Bilder ausblenden, Gelesenes merken, vor dem Entfernen nachfragen.
for (const img of document.images) {
	if (img.complete && !img.naturalWidth && img.loading !== 'lazy') img.remove();
}
document.addEventListener('error', e => { if (e.target.tagName === 'IMG') e.target.remove(); }, true);
const { read, csrf } = document.body.dataset;
const mark = e => {
	const a = e.target.closest('a[data-id]');
	if (!a || !read || e.button > 1) return;
	for (const x of document.querySelectorAll(`a[data-id="${a.dataset.id}"]`)) x.classList.add('read'); // Bild und Überschrift
	fetch(read, { method: 'POST', keepalive: true, body: new URLSearchParams({ id: a.dataset.id, _csrf: csrf }) });
};
document.addEventListener('click', mark);
document.addEventListener('auxclick', mark);
document.addEventListener('submit', e => {
	const q = e.target.dataset.confirm;
	if (q && !confirm(q)) e.preventDefault();
});
// Aktive Rubrik in der wischbaren Leiste sichtbar machen.
const tab = document.querySelector('nav [aria-current]');
if (tab) tab.parentElement.scrollLeft = tab.offsetLeft - tab.parentElement.offsetLeft - 40;
// Beim Herunterscrollen ältere Meldungen anhängen. Ohne JavaScript bleibt es ein normaler Link.
const more = document.querySelector('p.next');
if (more?.firstElementChild) {
	const list = document.querySelector('.topics');
	const seen = new Set(Array.from(list.querySelectorAll('h3 a'), a => a.href));
	let busy = false;
	const load = async () => {
		const link = more.querySelector('a');
		if (busy || !link) return;
		busy = true;
		more.classList.add('busy');
		try {
			const r = await fetch(link.href);
			if (!r.ok) throw new Error(r.status);
			const page = new DOMParser().parseFromString(await r.text(), 'text/html');
			for (const card of page.querySelectorAll('.topics > article')) {
				const href = card.querySelector('h3 a').href;
				if (seen.has(href)) continue;
				seen.add(href);
				for (const img of card.querySelectorAll('img')) img.loading = 'lazy';
				list.append(card);
			}
			more.replaceChildren(...(page.querySelector('p.next')?.childNodes ?? []));
			busy = false;
			watch.unobserve(more); // neu beobachten: meldet sich sofort, falls das Ende noch im Bild ist
			watch.observe(more);
		} catch {
			busy = false;
			link.textContent = 'Laden fehlgeschlagen, noch einmal versuchen';
		}
		more.classList.remove('busy');
	};
	const watch = new IntersectionObserver(e => { if (e.at(-1).isIntersecting) load(); }, { rootMargin: '1200px' });
	watch.observe(more);
	more.addEventListener('click', e => { if (e.target.closest('a')) { e.preventDefault(); load(); } });
}
