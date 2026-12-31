/* 31 Dec (Tsa: "the mapper on PC"): imported by the generated service worker. Keeps the last map
 * you had open on this PC and shows it when the mapper doesn't answer (a restart, the server or
 * the internet down). The page itself keeps the copy fresh (resources/js/lib/mapCopy.ts).
 *
 * The mapper always comes first: the copy is only used when it doesn't answer, answers with the
 * proxy's error, or takes longer than WAIT_MS.
 */
(() => {
    const CACHE = 'dr-map-copy';
    const WAIT_MS = 10_000;
    const MAP_PAGE = /^\/maps\/[^/]+\/?$/;
    const PAGE_DATA = /(<script data-page="app" type="application\/json">)([\s\S]*?)(<\/script>)/;

    const shellKey = (path) => `/__dr-copy/shell${path.replace(/\/$/, '')}`;
    const pageKey = (path) => `/__dr-copy/page${path.replace(/\/$/, '')}`;

    async function isAway(response) {
        if ([502, 503, 504].includes(response.status)) return true;
        if (response.status !== 404) return false;
        return (await response.clone().text()).trim().toLowerCase() === '404 page not found';
    }

    async function keepShell(path, response) {
        const cache = await caches.open(CACHE);
        const html = await response.text();
        const data = html.match(PAGE_DATA);
        // Drawn on the server already: its page wouldn't fit other data.
        if (!data || html.includes('data-server-rendered')) return;
        let page;
        try {
            page = JSON.parse(data[2]);
        } catch {
            return;
        }
        // Signed in and on a map: anything else is nobody's copy.
        if (page.component !== 'maps/ShowMap' || !page.props?.auth?.user) return;
        await cache.put(shellKey(path), new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'X-Kept-At': new Date().toISOString() } }));
    }

    /** Not yours any more (or gone): neither is its copy. */
    async function forget(path) {
        const cache = await caches.open(CACHE);
        await Promise.all([cache.delete(shellKey(path)), cache.delete(pageKey(path))]);
    }

    /** Every script and style the page needs is on this PC (another version's may be gone). */
    async function hasItsParts(html, more) {
        const parts = [...html.matchAll(/(?:src|href)="([^"]*\/build\/assets\/[^"]+\.(?:js|css))"/g)].map((match) => match[1]).concat(more);
        const found = await Promise.all(parts.map((url) => caches.match(url, { ignoreSearch: true })));
        return parts.length > 0 && found.every(Boolean);
    }

    async function savedPage(path) {
        const cache = await caches.open(CACHE);
        const shell = await cache.match(shellKey(path));
        if (!shell) return null;
        let html = await shell.text();
        let at = shell.headers.get('X-Kept-At');
        const data = html.match(PAGE_DATA);
        // Written by the page once it has everything: without it there's no telling what's missing.
        const kept = await cache.match(pageKey(path));
        if (!data || !kept || !(await hasItsParts(html, JSON.parse(kept.headers.get('X-Parts') ?? '[]')))) return null;
        // Only onto the page of the same build.
        if (kept.headers.get('X-Version') === String(JSON.parse(data[2]).version ?? '')) {
            const text = (await kept.text()).replace(/</g, '\\u003c');
            html = html.replace(PAGE_DATA, (_, open, __, close) => open + text + close);
            at = kept.headers.get('X-Kept-At');
        }
        html = html.replace('<head>', () => `<head><script>window.__DR_SAVED_MAP__=${JSON.stringify({ at })}</script>`);
        return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    }

    async function answer(event, path) {
        const network = fetch(event.request);
        try {
            const late = Symbol('late');
            const first = await Promise.race([network, new Promise((resolve) => setTimeout(() => resolve(late), WAIT_MS))]);
            if (first === late) {
                // Slow: the copy if there is one, else keep waiting.
                const saved = await savedPage(path);
                if (saved) {
                    network.catch(() => undefined);
                    return saved;
                }
                return await network;
            }
            if (await isAway(first)) return (await savedPage(path)) ?? first;
            if (first.ok && (first.headers.get('Content-Type') ?? '').includes('text/html')) event.waitUntil(keepShell(path, first.clone()).catch(() => undefined));
            if (first.status === 403 || first.status === 404) event.waitUntil(forget(path).catch(() => undefined));
            return first;
        } catch (error) {
            const saved = await savedPage(path).catch(() => null);
            if (saved) return saved;
            throw error;
        }
    }

    self.addEventListener('fetch', (event) => {
        if (event.request.method !== 'GET') return;
        const url = new URL(event.request.url);
        // The mapper's own scripts and styles never change under the same name: the kept one will do.
        if (url.origin === self.location.origin && url.pathname.startsWith('/build/assets/')) {
            event.respondWith(caches.match(event.request, { ignoreSearch: true, ignoreVary: true }).then((kept) => kept ?? fetch(event.request)));
            return;
        }
        if (event.request.mode !== 'navigate') return;
        if (url.origin !== self.location.origin || !MAP_PAGE.test(url.pathname) || url.searchParams.has('share_token')) return;
        event.respondWith(answer(event, url.pathname));
    });
})();
