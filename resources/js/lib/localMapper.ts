/** 1 Jan 2027: the mapper running on this PC, started by the desktop app, without the corp's server. */
export function localMapper(): { key: string; port: number } | null {
    if (typeof window === 'undefined') return null;
    return (window as unknown as { __DR_LOCAL__?: { key: string; port: number } }).__DR_LOCAL__ ?? null;
}
