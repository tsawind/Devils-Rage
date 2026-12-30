/**
 * 29 Dec: the mapper on a side screen kept the browser drawing 60 times a second (pulses, glows)
 * while its reader was in EVE: about 10% of a full CPU. While a window doesn't have the focus it
 * is "calm": what pulses without end runs once and then stands still (see app.css).
 */
export function followFocus(target: Window): void {
    const show = (focused: boolean): void => void target.document.documentElement.classList.toggle('calm', !focused);
    show(target.document.hasFocus());
    target.addEventListener('focus', () => show(true));
    target.addEventListener('blur', () => show(target.document.hasFocus()));
}
