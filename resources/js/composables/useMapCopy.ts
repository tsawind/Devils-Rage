import { keepPage, pageToKeep, savedMapAt, type TPage } from '@/lib/mapCopy';
import { serverAway } from '@/lib/serverReconnect';
import { tryUseMapStore } from '@/map/store/mapStore';
import { usePage } from '@inertiajs/vue3';
import { onBeforeUnmount } from 'vue';

const FIRST_MS = 10_000;
const EVERY_MS = 30_000;

/**
 * 31 Dec: keeps a copy of the open map on this PC, for when the mapper doesn't answer
 * (public/sw-map-copy.js). Written when the PC has a moment, and only when something changed.
 */
export function useMapCopy(): void {
    // Without the service worker nothing could show it.
    if (typeof caches === 'undefined' || !navigator.serviceWorker) return;
    const page = usePage();
    let last = '';

    const keep = (): void => {
        if (serverAway.value || savedMapAt() || !navigator.serviceWorker.controller) return;
        if (new URLSearchParams(window.location.search).has('share_token')) return;
        const store = tryUseMapStore();
        if (!store) return;
        const copy = pageToKeep({ component: page.component, url: page.url, version: page.version, props: page.props } as TPage, {
            systems: store.systems.values(),
            connections: store.connections.values(),
        });
        if (!copy) return;
        const text = JSON.stringify(copy);
        if (text === last) return;
        last = text;
        void keepPage(copy, text);
    };
    const whenIdle = (): void => {
        if (typeof requestIdleCallback === 'function') requestIdleCallback(keep, { timeout: 5_000 });
        else keep();
    };
    const first = setTimeout(whenIdle, FIRST_MS);
    const timer = setInterval(whenIdle, EVERY_MS);
    onBeforeUnmount(() => {
        clearTimeout(first);
        clearInterval(timer);
    });
}
