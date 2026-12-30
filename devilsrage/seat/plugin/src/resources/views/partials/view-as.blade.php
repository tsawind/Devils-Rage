{{-- 18 Dec: the admin's "View as" picker and the read-only banner (Services/ViewAs). Needs
     $viewAs = ['admin' => bool, 'viewing' => bool, 'user_id' => int, 'name' => string, 'members' => [id => name]]. --}}
@if(($viewAs['admin'] ?? false))
  <div id="dr-view-as" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0 0 10px;padding:6px 10px;border-radius:8px;{{ ($viewAs['viewing'] ?? false) ? 'background:#2a1a08;border:1px solid #c98a2a' : 'border:1px solid #2c2c33' }}">
    <span style="font-size:13px">{{ ($viewAs['viewing'] ?? false) ? '👁 Viewing as '.$viewAs['name'].' (read only: nothing you click here is saved)' : '👁 View as' }}</span>
    <select id="dr-view-as-pick" style="font-size:13px;background:#101014;color:#e2e2e8;border:1px solid #2c2c33;border-radius:6px;padding:2px 6px;color-scheme:dark">
      <option value="">Me</option>
      @foreach(($viewAs['members'] ?? []) as $id => $name)
        <option value="{{ $id }}" @selected(($viewAs['viewing'] ?? false) && (int) $viewAs['user_id'] === (int) $id)>{{ $name }}</option>
      @endforeach
    </select>
  </div>
  <script>
  (() => {
    const pick = document.getElementById('dr-view-as-pick');
    pick.addEventListener('change', () => {
      const u = new URL(location.href);
      if (pick.value) u.searchParams.set('as', pick.value); else u.searchParams.delete('as');
      location.href = u.toString();
    });
    @if($viewAs['viewing'] ?? false)
    // Read only: nothing is sent (no saves, no asking the app on this PC for anything), and
    // buttons, form fields and drags are stopped, except tabs, links and this picker.
    const getOnly = (m) => !m || String(m).toUpperCase() === 'GET' || String(m).toUpperCase() === 'HEAD';
    const realFetch = window.fetch.bind(window);
    window.fetch = (input, init) => getOnly((init && init.method) || (input && input.method)) ? realFetch(input, init) : Promise.reject(new Error('View as: read only'));
    const realOpen = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function (method, ...rest) { if (!getOnly(method)) { throw new Error('View as: read only'); } return realOpen.call(this, method, ...rest); };
    const realWindowOpen = window.open.bind(window);
    window.open = (url, ...rest) => (String(url || '').includes('dr-app.invalid') ? null : realWindowOpen(url, ...rest));
    window.__DR_VIEW_AS__ = true;
    const allowed = (el) => el.closest('#dr-view-as, nav, [data-tab], a[href], details > summary, .tab, .tabs, [data-currency], [id^="calc-"]');
    document.addEventListener('click', (e) => {
      const t = e.target.closest('button, input, select, textarea, [contenteditable]');
      if (t && !allowed(t)) { e.preventDefault(); e.stopImmediatePropagation(); }
    }, true);
    document.addEventListener('submit', (e) => { e.preventDefault(); e.stopImmediatePropagation(); }, true);
    window.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[draggable="true"]').forEach((el) => el.setAttribute('draggable', 'false')));
    @endif
  })();
  </script>
@endif
