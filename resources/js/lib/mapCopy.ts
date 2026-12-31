/**
 * 31 Dec: the map kept on this PC. While you have a map open, what's on it is written away every
 * now and then (Cache Storage, this PC only); public/sw-map-copy.js shows it when the mapper
 * doesn't answer. Signing out throws it away.
 */
const CACHE = 'dr-map-copy';
/** Scripts and styles the service worker doesn't keep by itself (too big for its list). */
const PARTS = 'dr-map-parts';

export type TPage = { component: string; url: string; version: string | null; props: Record<string, unknown> };
type TMapLike = { slug: string; map_solarsystems?: unknown; map_connections?: unknown };
export type TLiveMap = { systems: Iterable<object>; connections: Iterable<object> };

/** When this page is the kept copy: from when. */
export function savedMapAt(): string | null {
    if (typeof window === 'undefined') return null;
    return (window as unknown as { __DR_SAVED_MAP__?: { at?: string } }).__DR_SAVED_MAP__?.at ?? null;
}

/** The page as it looks now: its data with the live map in it (the props are from the last reload). */
export function pageToKeep(page: TPage, live: TLiveMap): TPage | null {
    const map = page.props.map as TMapLike | undefined;
    if (!map?.slug || !(page.props.auth as { user?: unknown } | undefined)?.user) return null;
    return {
        component: page.component,
        url: page.url,
        version: page.version,
        props: {
            ...page.props,
            // One-time messages and a jump being mapped aren't part of the map.
            notification: null,
            tracking_origin: null,
            tracking_target: null,
            map: {
                ...map,
                // The star system itself comes from the static data on every load.
                map_solarsystems: [...live.systems].map((system) => ({ ...system, solarsystem: undefined })),
                map_connections: [...live.connections],
            },
        },
    };
}

/** The build's files this page has loaded. */
export function loadedParts(entries: readonly { name: string }[], origin: string): string[] {
    const parts = entries.map((entry) => entry.name.split('?')[0]).filter((url) => url.startsWith(`${origin}/build/assets/`) && /\.(js|css)$/.test(url));
    return [...new Set(parts)];
}

let partsKept = '';
async function keepParts(parts: string[]): Promise<void> {
    if (partsKept === parts.join()) return;
    const cache = await caches.open(PARTS);
    for (const url of parts) if (!(await caches.match(url, { ignoreSearch: true }))) await cache.add(url);
    for (const old of await cache.keys()) if (!parts.includes(old.url)) await cache.delete(old);
    partsKept = parts.join();
}

export async function keepPage(page: TPage, text = JSON.stringify(page)): Promise<void> {
    if (typeof caches === 'undefined') return;
    const slug = (page.props.map as TMapLike).slug;
    try {
        const parts = loadedParts(performance.getEntriesByType('resource'), window.location.origin);
        await keepParts(parts);
        const cache = await caches.open(CACHE);
        await cache.put(
            `/__dr-copy/page/maps/${slug}`,
            new Response(text, {
                headers: { 'Content-Type': 'application/json', 'X-Version': String(page.version ?? ''), 'X-Kept-At': new Date().toISOString(), 'X-Parts': JSON.stringify(parts) },
            }),
        );
    } catch {
        // No room, or a private window: then there's just no copy.
    }
}

/** Signed out: nobody's map stays behind on this PC. */
export async function forgetMapCopy(): Promise<void> {
    if (typeof caches === 'undefined') return;
    await caches.delete(CACHE).catch(() => false);
}
