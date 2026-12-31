<style>
  .dr-fleets { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 1rem; }
  .dr-fleet { display: flex; flex-direction: column; gap: .35rem; padding: .9rem 1rem; border: 1px solid rgba(128,128,128,.3); border-radius: .5rem; color: inherit; background: rgba(128,128,128,.06); }
  .dr-fleet:hover, .dr-fleet:focus { color: inherit; text-decoration: none; border-color: #b03a3b; }
  .dr-big { font-size: 1.7rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
  .dr-big small { font-size: .95rem; font-weight: 400; opacity: .75; }
  .dr-bar { display: flex; gap: 2px; height: 8px; border-radius: 4px; overflow: hidden; }
  .dr-bar i { background: rgba(128,128,128,.35); }
  .dr-bar .ok { background: #3fa35a; } .dr-bar .soon { background: #d9a13b; } .dr-bar .later { background: #a9563f; }
  .dr-lines { display: flex; flex-direction: column; gap: .15rem; font-size: .85rem; margin-top: .25rem; }
  .dr-lines em { font-style: normal; float: right; }
  .dr-num { font-variant-numeric: tabular-nums; }
  .dr-who { columns: 4 160px; }
  .dr-who label { display: block; margin: 0; font-weight: 400; }
</style>
