#!/usr/bin/env bash
# Devil's Rage: the only thing the GitHub "Server" workflow's SSH key may run.
#
# The key's line in ~/.ssh/authorized_keys starts with
#   command="bash /home/ubuntu/wormholesystems-containers/wormhole-systems/devilsrage/remote/gate.sh",no-port-forwarding,no-agent-forwarding,no-X11-forwarding,no-pty
# so whatever the workflow asks for arrives here as $SSH_ORIGINAL_COMMAND, and only the
# actions below run. No shell, no other commands. One action at a time.
#
# Its output ends up in the workflow log, which is public (the repo is public): nothing
# here may print secrets.
set -euo pipefail

STACK="$HOME/wormholesystems-containers"
REPO="$STACK/wormhole-systems"
C=(docker compose -f docker-compose.yml -f docker-compose.prod.yml -f docker-compose.discord.yml)
ACTION="${SSH_ORIGINAL_COMMAND:-status}"

exec 9>"$HOME/.devilsrage-gate.lock"
if ! flock -n 9; then
    echo "!! Another server action is still running. Try again when it's done."
    exit 1
fi

echo "== $(date -u '+%Y-%m-%d %H:%M UTC') · $ACTION"
case "$ACTION" in
    status)
        echo "== Mapper code on the server"
        git -C "$REPO" log -1 --format='%h %s (%cr)'
        echo "== Containers"
        docker ps --format 'table {{.Names}}\t{{.Status}}'
        echo "== Disk and memory"
        df -h / | tail -1
        free -h | head -2
        echo "== Nightly backups (names and sizes only)"
        crontab -l 2>/dev/null | grep -q 'devilsrage/backup.sh' && echo "scheduled: yes ($(crontab -l | grep 'devilsrage/backup.sh' | cut -d' ' -f1-5))" || echo "scheduled: NO"
        ls -lt --time-style=+%Y-%m-%dT%H:%M "$HOME/backups/nightly" 2>/dev/null | awk 'NR>1 && NR<=7 {print $6, $5, $7}' || echo "no backups folder"
        tail -n 2 "$HOME/backups/nightly.log" 2>/dev/null || true
        echo "== PHP versions (php2shell is fixed in 8.4.27 / 8.3.36 / 8.5.12 and newer)"
        echo "mapper: $(cd "$STACK" && "${C[@]}" exec -T app php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
        echo "SeAT:   $(cd "$HOME/seat-docker" && docker compose exec -T front php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
        ;;
    deploy-mapper)
        # 28 Dec: the image GitHub built (the workflow sends its commit and a pass on stdin).
        bash "$REPO/devilsrage/mapper/deploy-image.sh"
        ;;
    mapper-build-info)
        # What the page is built with (all four are in the page every visitor loads), and whether
        # the server's own recipe still is the one ours follows.
        (cd "$STACK" && "${C[@]}" config --format json) | python3 -c '
import json, sys
args = json.load(sys.stdin)["services"]["app"]["build"]["args"]
for name in ("APP_KEY", "HOST", "PORT", "SCHEME"):
    print(f"VITE_REVERB_{name}={args[f"VITE_REVERB_{name}"]}")
'
        echo "recipe $(sha256sum "$STACK/dockerfiles/common/frankenPHP/Dockerfile" | cut -c1-16) start $(sha256sum "$STACK/dockerfiles/common/frankenPHP/entrypoint.sh" | cut -c1-16)"
        ;;
    deploy-mapper-offline)
        bash "$REPO/devilsrage/mapper/deploy.sh" --offline
        ;;
    seat-errors|mapper-errors)
        # The newest errors' first lines only (no stack traces, no request data); anything
        # that looks like a key or token is masked, because this log is public.
        if [ "$ACTION" = seat-errors ]; then
            cd "$HOME/seat-docker"
            logs=$(docker compose exec -T front sh -c 'ls -t storage/logs/*.log 2>/dev/null | head -2 | xargs -r tail -n 3000' || true)
        else
            cd "$STACK"
            logs=$("${C[@]}" exec -T app sh -c 'ls -t storage/logs/*.log 2>/dev/null | head -2 | xargs -r tail -n 3000' || true)
        fi
        echo "== Newest errors (first line each)"
        printf '%s\n' "$logs" \
            | grep -E '^\[[0-9-]+ [0-9:]+\] [a-z]+\.(ERROR|CRITICAL|EMERGENCY)' \
            | grep -vE '/markets/[0-9]+/history|404 Not Found' \
            | tail -n 12 \
            | sed -E 's#(/[A-Za-z0-9_.-]+)+/([A-Za-z0-9_.-]+\.php)#\2#g; s/[A-Za-z0-9_+\/=-]{32,}/[masked]/g; s/(password|secret|token|key)=[^ &"]*/\1=[masked]/gi' \
            | cut -c1-400 || echo "(none)"
        ;;
    seat-trace|mapper-trace)
        # The real errors of the last 6 hours (not ESI's [http …] or market-history noise) with a
        # few lines of their trace, oldest first, plus PHP / web server errors from the container
        # output. Anything that looks like a key or token is masked.
        since=$(date -u -d '-6 hours' '+%Y-%m-%d %H:%M:%S')
        if [ "$ACTION" = seat-trace ]; then
            cd "$HOME/seat-docker"
            logs=$(docker compose exec -T front sh -c 'find storage/logs -name "*.log" -mtime -1 -print0 2>/dev/null | xargs -0 -r cat' || true)
            raw=$(docker compose logs --no-color --since 6h front 2>&1 || true)
        else
            cd "$STACK"
            logs=$("${C[@]}" exec -T app sh -c 'find storage/logs -name "*.log" -mtime -1 -print0 2>/dev/null | xargs -0 -r cat' || true)
            raw=$("${C[@]}" logs --no-color --since 6h app 2>&1 || true)
        fi
        mask() { sed -E 's#(/[A-Za-z0-9_.-]+)+/([A-Za-z0-9_.-]+\.php)#\2#g; s/[A-Za-z0-9_+\/=-]{32,}/[masked]/g; s/(password|secret|token|key)=[^ &"]*/\1=[masked]/gi' | cut -c1-300; }
        echo "== Errors since $since UTC (oldest first)"
        printf '%s\n' "$logs" \
            | awk -v since="$since" '/^\[[0-9-]+ [0-9:]+\] / { ts = substr($0, 2, 19); keep = (ts >= since && $0 ~ /\.(ERROR|CRITICAL|EMERGENCY)/ && $0 !~ /\[http [0-9]+|not found on market|RedisException|Connection refused/); if (keep) { print "@@" ts } n = 0 } keep && n < 40 { print; n++ }' \
            | awk '/^@@/ { ts = substr($0, 3); next } { print ts "\t" $0 }' | sort -s -t "$(printf '\t')" -k1,1 | cut -f2- \
            | tail -n 120 | mask || echo "(none)"
        echo "== PHP / web server errors in the container output"
        printf '%s\n' "$raw" | grep -iE 'php (fatal|warning|parse)|fatal error|exception|\] \[(php|proxy_fcgi):error\]|AH0[0-9]+' | tail -n 15 | mask || echo "(none)"
        ;;
    seat-srp-check)
        # Which SRP code SeAT really runs: its version and every place it calls ESI. Code only.
        cd "$HOME/seat-docker"
        docker compose exec -T front sh -c '
            echo "== seat-srp version"; composer show cryptatech/seat-srp 2>/dev/null | grep -E "^(versions|source)" || true
            echo "== Files defining srpPopulateSlots"; grep -rln "function srpPopulateSlots" vendor 2>/dev/null
            echo "== ESI calls in the SRP plugin"; grep -rn "invoke(\|Eseye\|EsiClient\|killmails/" vendor/cryptatech/seat-srp/src --include=*.php 2>/dev/null | cut -c1-220
            f=$(grep -rln "function srpPopulateSlots" vendor 2>/dev/null | head -1)
        ' 2>&1 | cut -c1-240
        echo "== Pricing our losses of the last 3 days (dry run, nothing filed)"
        docker compose exec -T front php artisan tinker --execute='
            echo "SRP mode advanced=", json_encode(setting("cryptatech_seat_srp_advanced_srp", true)), " simple_source=", json_encode(setting("cryptatech_seat_srp_simple_source", true)), " advanced_default_source=", json_encode(setting("cryptatech_seat_srp_advrule_def_source", true)), PHP_EOL;
            echo "Price providers: ", json_encode(RecursiveTree\Seat\PricesCore\Models\PriceProviderInstance::query()->get(["id", "name", "backend"])), PHP_EOL;
            echo "Rules: ", Seat\Eveapi\Models\Killmails\Killmail::query()->getConnection()->table("cryptatech_seat_srp_advrule")->count(), PHP_EOL;
            $ids = Seat\Eveapi\Models\Killmails\KillmailDetail::query()->where("killmail_time", ">=", now()->subDays(3))->pluck("killmail_id");
            $ours = Seat\Eveapi\Models\RefreshToken::query()->pluck("character_id")->all();
            $p = new class { use CryptaTech\Seat\SeatSrp\Helpers\SrpManager; public function run($k) { return $this->srpPopulateSlots($k); } };
            foreach (Seat\Eveapi\Models\Killmails\KillmailVictim::query()->whereIn("killmail_id", $ids)->whereIn("character_id", $ours)->limit(12)->get() as $v) {
                $k = Seat\Eveapi\Models\Killmails\Killmail::query()->find($v->killmail_id);
                $line = $v->killmail_id." hash=".strlen((string) $k?->killmail_hash)." chars ";
                try { $s = $p->run($k); $line .= "ok ".($s["shipType"] ?? "?")." ".json_encode($s["price"]["error"] ?? null); }
                catch (Throwable $e) { $line .= "FAILS ".get_class($e).": ".$e->getMessage()." @ ".basename($e->getFile()).":".$e->getLine()." | ".implode(" < ", array_map(fn ($f) => basename($f["file"] ?? "?").":".($f["line"] ?? "?"), array_slice($e->getTrace(), 0, 8))); }
                echo $line, PHP_EOL;
            }
        ' 2>&1 | cut -c1-400
        ;;
    backup-check)
        # Is the nightly backup scheduled, did it run, and does the mapper know? File names and sizes only.
        echo "== Cron line"; crontab -l 2>/dev/null | grep 'devilsrage/backup.sh' || echo "(none: backup is not scheduled)"
        echo "== Last lines of nightly.log"; tail -n 15 "$HOME/backups/nightly.log" 2>/dev/null | cut -c1-200 || echo "(no log)"
        echo "== Newest backup files"; ls -lt "$HOME/backups/nightly" 2>/dev/null | head -10 || echo "(no folder)"
        echo "== What the mapper has recorded"
        cd "$STACK" && "${C[@]}" exec -T app php artisan tinker --execute="echo App\Actions\Discord\ShowHealthAction::lastBackup()?->toIso8601String() ?? 'never', PHP_EOL;" 2>&1 | cut -c1-200
        echo "== The report call backup.sh makes (output shown this time)"
        ( cd "$STACK" && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T app php artisan devilsrage:backup-done ) 2>&1 | tail -n 8 | cut -c1-200 || true
        ;;
    seat-pi-pins)
        # PI scan tuning: Darkness Holder's buildings and extractor heads on J145735 II (positions only).
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $c = Seat\Eveapi\Models\Character\CharacterInfo::query()->where("name", "Darkness Holder")->value("character_id");
            foreach (["J145735 II", "J145735 III", "J145735 I", "J145735 VI"] as $pname) { $p = DB::table("planets")->where("name", $pname)->value("planet_id"); echo "== ", $pname, PHP_EOL;
            echo "character ", $c, " planet ", $p, PHP_EOL;
            foreach (DB::table("character_planet_pins")->where("character_id", $c)->where("planet_id", $p)->get(["pin_id", "type_id", "latitude", "longitude"]) as $r) {
                echo "pin ", $r->pin_id, " ", $r->type_id, " ", DB::table("invTypes")->where("typeID", $r->type_id)->value("typeName"), " ", $r->latitude, " ", $r->longitude, PHP_EOL;
                foreach (DB::table("character_planet_heads")->where("character_id", $c)->where("extractor_id", $r->pin_id)->get(["head_id", "latitude", "longitude"]) as $h) { echo "  head ", $h->head_id, " ", $h->latitude, " ", $h->longitude, PHP_EOL; }
            } }
        ' 2>&1 | cut -c1-200
        ;;
    seat-asset-routes)
        # 19 Dec (read only): the Assets page's places with the mapper's routes, as Tsawind sees
        # them: checks SeAT → mapper (bot key) works end to end.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $main = Seat\Eveapi\Models\Character\CharacterInfo::query()->where("name", "Tsawind")->value("character_id");
            $u = Seat\Web\Models\User::query()->where("main_character_id", $main)->first(); auth()->login($u);
            $t = microtime(true);
            $d = app()->call([app(DevilsRage\Seat\Http\Controllers\AssetsController::class), "json"])->getData(true);
            echo "assets.json in ", round(microtime(true) - $t, 1), " s; places: ", count($d["places"] ?? []), "; mapper: ", json_encode($d["mapper"] ?? null), PHP_EOL;
            echo "with a route: ", collect($d["places"] ?? [])->filter(fn ($p) => $p["route"] !== null)->count(), "; watched: ", collect($d["places"] ?? [])->filter(fn ($p) => $p["watch"] !== null)->count(), PHP_EOL;
            foreach (array_slice($d["places"] ?? [], 0, 8) as $p) { echo str_pad($p["name"], 14), " ", str_pad(round($p["value"] / 1e9, 1)."b", 8), " home=", $p["home"] ? "y" : "n", " from_home=", $p["route"]["from_home"] ?? "-", " exit=", json_encode($p["route"]["exit"] ?? null), " hub=", json_encode($p["route"]["hub"] ?? null), PHP_EOL; }
        ' 2>&1 | grep -v DEPRECATED | tail -n 15
        ;;
    seat-item-where)
        # Assets page (read only): where things in Daisy actually are, by structure / place and
        # location flag, and where the Organic Mortar Applicators sit.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $main = Seat\Eveapi\Models\Character\CharacterInfo::query()->where("name", "Tsawind")->value("character_id");
            $u = Seat\Web\Models\User::query()->where("main_character_id", $main)->first(); auth()->login($u);
            $d = app()->call([app(DevilsRage\Seat\Http\Controllers\AssetsController::class), "json"])->getData(true);
            $home = collect($d["items"])->where("home", true);
            echo "== places in Daisy (items, ISK)", PHP_EOL;
            foreach ($home->groupBy("place")->map(fn ($g) => [$g->count(), round($g->sum("value") / 1e9, 2)])->sortByDesc(fn ($v) => $v[1]) as $pl => $v) { echo str_pad(substr((string) $pl, 0, 70), 72), " n ", str_pad((string) $v[0], 6), " ", $v[1], "b", PHP_EOL; }
            echo "== flags of top-level items in Daisy", PHP_EOL;
            foreach ($home->groupBy("flag")->map->count()->sortDesc()->take(25) as $f => $n) { echo str_pad($f, 30), " ", $n, PHP_EOL; }
            echo "== Organic Mortar Applicators", PHP_EOL;
            foreach (collect($d["items"])->filter(fn ($x) => str_contains($x["type"], "Organic Mortar")) as $x) { echo $x["owner"], " · qty ", $x["qty"], " · ", $x["place"], " · flag ", $x["flag"], " · in ", $x["in"], " · holder ", $x["holder"] ?? "", " · home ", $x["home"] ? "yes" : "no", PHP_EOL; }
        '
        ;;
    seat-price-check)
        # Assets page prices (read only): which items make the totals, market average vs CCP's
        # adjusted price, and which columns market_prices has.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            echo "columns: ", implode(", ", Schema::getColumnListing("market_prices")), PHP_EOL;
            $main = Seat\Eveapi\Models\Character\CharacterInfo::query()->where("name", "Tsawind")->value("character_id");
            $u = Seat\Web\Models\User::query()->where("main_character_id", $main)->first(); auth()->login($u);
            $d = app()->call([app(DevilsRage\Seat\Http\Controllers\AssetsController::class), "json"])->getData(true);
            $items = collect($d["items"])->filter(fn ($x) => $x["mine"] !== false && (! $x["division"] || $x["division"] === 7));
            $tid = DB::table("invTypes")->whereIn("typeName", $items->pluck("type")->unique())->pluck("typeID", "typeName");
            $mp = DB::table("market_prices")->whereIn("type_id", $tid->values())->get()->keyBy("type_id");
            $rows = $items->groupBy("type")->map(function ($g, $type) use ($tid, $mp) { $p = $mp[$tid[$type] ?? 0] ?? null; $q = $g->sum("qty"); return ["n" => $q, "value" => $g->sum("value"), "avg" => (float) ($p->average_price ?? 0), "adj" => (float) ($p->adjusted_price ?? 0), "sell" => (float) ($p->sell_price ?? 0)]; });
            echo "total now ", round($rows->sum("value") / 1e9, 1), "b · at adjusted ", round($rows->sum(fn ($r) => $r["adj"] * $r["n"]) / 1e9, 1), "b · at average ", round($rows->sum(fn ($r) => $r["avg"] * $r["n"]) / 1e9, 1), "b", PHP_EOL;
            echo "== top 30 types by value", PHP_EOL;
            foreach ($rows->sortByDesc("value")->take(30) as $t => $r) { echo str_pad(substr($t, 0, 38), 40), " n ", str_pad((string) $r["n"], 8), " ", str_pad(round($r["value"] / 1e9, 2)."b", 9), " avg ", str_pad(round($r["avg"] / 1e6, 1)."m", 10), " adj ", str_pad(round($r["adj"] / 1e6, 1)."m", 10), " sell ", round($r["sell"] / 1e6, 1), "m", PHP_EOL; }
            echo "== biggest jumps (avg far above adjusted)", PHP_EOL;
            foreach ($rows->filter(fn ($r) => $r["adj"] > 0 && $r["avg"] > 3 * $r["adj"])->sortByDesc(fn ($r) => ($r["avg"] - $r["adj"]) * $r["n"])->take(20) as $t => $r) { echo str_pad(substr($t, 0, 38), 40), " n ", str_pad((string) $r["n"], 8), " +", round(($r["avg"] - $r["adj"]) * $r["n"] / 1e9, 2), "b  avg ", round($r["avg"] / 1e6, 1), "m adj ", round($r["adj"] / 1e6, 1), "m", PHP_EOL; }
        '
        ;;
    seat-asset-space)
        # Assets page: what takes the space in Daisy (read only). Runs the Assets feed as Tsawind's
        # SeAT user, then: m3 by group, containers, ships rigged / not, packaged sizes, freight
        # container stock and sizes from the SDE.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $main = Seat\Eveapi\Models\Character\CharacterInfo::query()->where("name", "Tsawind")->value("character_id");
            $u = Seat\Web\Models\User::query()->where("main_character_id", $main)->first(); auth()->login($u);
            $d = app()->call([app(DevilsRage\Seat\Http\Controllers\AssetsController::class), "json"])->getData(true);
            $home = collect($d["items"])->where("home", true);
            $mine = $home->where("mine", true);
            echo "items ", $d["count"], " home ", $home->count(), " mine-home ", $mine->count(), PHP_EOL;
            $inside = "/Slot|DroneBay|Cargo|FleetHangar|ShipHangar|Specialized|FighterBay|SubSystem/";
            $top = $mine->filter(fn ($x) => ! preg_match($inside, $x["flag"]) || ($x["ship"] && $x["assembled"]));
            echo "top-level m3 ", round($top->sum("m3")), " value ", round($top->sum("value") / 1e9, 1), "b", PHP_EOL;
            echo "== m3 by group (top 20)", PHP_EOL;
            foreach ($top->groupBy("group")->map(fn ($g) => [round($g->sum("m3")), $g->count(), round($g->sum("value") / 1e6)])->sortByDesc(fn ($v) => $v[0])->take(20) as $g => $v) { echo str_pad($g, 32), " m3 ", str_pad($v[0], 12), " n ", str_pad($v[1], 6), " ", $v[2], "m", PHP_EOL; }
            $ships = $top->filter(fn ($x) => $x["ship"] && $x["assembled"]);
            echo "== assembled ships ", $ships->count(), " m3 ", round($ships->sum("m3")), " rigged ", $ships->where("rigged", true)->count(), " (m3 ", round($ships->where("rigged", true)->sum("m3")), ")", PHP_EOL;
            echo "invVolumes table: ", Schema::hasTable("invVolumes") ? "yes" : "no", PHP_EOL;
            $pk = Schema::hasTable("invVolumes") ? DB::table("invVolumes")->pluck("volume", "typeID") : collect();
            $tid = DB::table("invTypes")->whereIn("typeName", $ships->pluck("type")->unique())->pluck("typeID", "typeName");
            echo "ships packaged m3 (invVolumes) ", round($ships->sum(fn ($x) => (float) ($pk[$tid[$x["type"]] ?? 0] ?? 0))), " missing ", $ships->filter(fn ($x) => ! isset($pk[$tid[$x["type"]] ?? 0]))->count(), PHP_EOL;
            echo "== containers (top level)", PHP_EOL;
            foreach ($top->filter(fn ($x) => str_contains($x["group"], "Container"))->groupBy("type")->map(fn ($g) => [$g->count(), round($g->sum("m3"))]) as $t => $v) { echo str_pad($t, 40), " n ", $v[0], " m3 ", $v[1], PHP_EOL; }
            echo "== items inside containers: m3 ", round($mine->filter(fn ($x) => in_array($x["flag"], ["Unlocked", "Locked"], true))->sum("m3")), PHP_EOL;
            echo "== freight container stock (all of yours + divisions, everywhere)", PHP_EOL;
            foreach (collect($d["items"])->filter(fn ($x) => str_contains($x["type"], "Freight Container"))->groupBy(fn ($x) => $x["type"]." | ".($x["division"] ? "div ".$x["division"] : "personal")." | ".($x["home"] ? "Daisy" : "elsewhere"))->map->sum("qty") as $k => $n) { echo str_pad($k, 60), " ", $n, PHP_EOL; }
            echo "== CARGO (not assembled ships, not big hulls): m3 by group (top 25)", PHP_EOL;
            $big = ["Freighter", "Jump Freighter", "Capital Industrial Ship", "Carrier", "Supercarrier", "Dreadnought", "Lancer Dreadnought", "Force Auxiliary", "Titan"];
            $loose = $top->filter(fn ($x) => ! ($x["ship"] && $x["assembled"]) && ! in_array($x["group"], $big, true));
            foreach ($loose->groupBy("group")->map(fn ($g) => [round($g->sum("m3")), $g->count(), round($g->sum("value") / 1e6)])->sortByDesc(fn ($v) => $v[0])->take(25) as $g => $v) { echo str_pad($g, 34), " m3 ", str_pad($v[0], 11), " n ", str_pad($v[1], 6), " ", $v[2], "m", PHP_EOL; }
            echo "loose total m3 ", round($loose->sum("m3")), " of it inside freight containers ", round($loose->filter(fn ($x) => in_array($x["flag"], ["Unlocked", "Locked"], true))->sum("m3")), PHP_EOL;
            $sub = $ships->filter(fn ($x) => ! in_array($x["group"], $big, true));
            echo "subcap ships ", $sub->count(), " assembled m3 ", round($sub->sum("m3")), " packaged m3 ", round($sub->sum("packaged_m3")), PHP_EOL;
            echo "== top 15 loose items by m3", PHP_EOL;
            foreach ($loose->sortByDesc("m3")->take(15) as $x) { echo str_pad($x["type"], 40), " ", str_pad($x["owner"], 22), " m3 ", str_pad(round($x["m3"]), 10), " in ", $x["in"], " flag ", $x["flag"], PHP_EOL; }
            echo "== freight container sizes (SDE)", PHP_EOL;
            foreach (DB::table("invTypes")->where("typeName", "like", "%Freight Container%")->where("published", 1)->get(["typeID", "typeName", "volume", "capacity"]) as $t) { echo str_pad($t->typeName, 32), " capacity ", $t->capacity, " volume ", $t->volume, " packaged ", $pk[$t->typeID] ?? "-", PHP_EOL; }
        ' 2>&1 | grep -v "deprecated" | cut -c1-200
        ;;
    seat-clone-names)
        # Assets page: are jump clone names stored? Darkness Holder's clones, and a count over everyone.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $c = Seat\Eveapi\Models\Character\CharacterInfo::query()->where("name", "Darkness Holder")->value("character_id");
            foreach (DB::table("character_jump_clones")->where("character_id", $c)->get(["jump_clone_id", "name", "location_id", "updated_at"]) as $r) { echo "clone ", $r->jump_clone_id, " name=[", $r->name, "] at ", $r->location_id, " updated ", $r->updated_at, PHP_EOL; }
            echo "named ", DB::table("character_jump_clones")->whereNotNull("name")->where("name", "<>", "")->count(), " of ", DB::table("character_jump_clones")->count(), PHP_EOL;
            echo "clones job last run ", DB::table("character_jump_clones")->max("updated_at"), PHP_EOL;
        ' 2>&1 | cut -c1-200
        ;;
    seat-pi-scans)
        # PI scan review: every saved scan map (planet, resource, coverage, when) and its cells as base64 lines.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            foreach (DevilsRage\Seat\Models\PiScan::query()->orderBy("planet_id")->orderBy("resource")->get() as $s) {
                echo "scan ", $s->planet_id, " ", DB::table("planets")->where("planet_id", $s->planet_id)->value("name"), " | ", $s->resource, " | ", round($s->coverage, 3), " | ", $s->updated_at, PHP_EOL;
                foreach (str_split(base64_encode($s->cells), 150) as $line) { echo "c ", $line, PHP_EOL; }
            }
        ' 2>&1 | cut -c1-200
        ;;
    seat-pi-maps)
        # Planet scan (remake): the shared sky and bare map per planet: kind, size, coverage, who, when.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            echo "table ", Schema::hasTable("devilsrage_pi_planet_maps") ? "present" : "MISSING", " · rows ever added: ", (DB::table("information_schema.TABLES")->where("TABLE_SCHEMA", DB::getDatabaseName())->where("TABLE_NAME", "devilsrage_pi_planet_maps")->value("AUTO_INCREMENT") ?? 1) - 1, PHP_EOL;
            foreach (DevilsRage\Seat\Models\PiPlanetMap::query()->orderBy("planet_id")->orderBy("kind")->get(["planet_id", "kind", "bytes", "coverage", "character_id", "updated_at"]) as $m) {
                echo "map ", $m->planet_id, " ", DB::table("planets")->where("planet_id", $m->planet_id)->value("name") ?? DB::table("mapDenormalize")->where("itemID", $m->planet_id)->value("itemName"), " | ", $m->kind, " | ", $m->bytes, " B | ", round($m->coverage, 3), " | ", DB::table("character_infos")->where("character_id", $m->character_id)->value("name"), " | ", $m->updated_at, PHP_EOL;
            }
            // What the app is sent (pi/scan-planets) for the user who saved the first map: the maps of each planet.
            $who = DevilsRage\Seat\Models\PiPlanetMap::query()->value("user_id");
            if ($who) {
                auth()->loginUsingId($who);
                $planets = json_decode(app(DevilsRage\Seat\Http\Controllers\PiController::class)->scanPlanets()->getContent(), true)["planets"] ?? [];
                foreach ($planets as $p) {
                    if (! empty($p["maps"])) {
                        echo "sent ", $p["name"], ": ", implode(", ", array_map(fn ($m) => $m["kind"]." at ".$m["at"], $p["maps"])), PHP_EOL;
                    }
                }
                echo "sent ", count($planets), " planets", PHP_EOL;
                foreach (array_slice($planets, 0, 3) as $p) { echo "sent sample ", $p["planet_id"], " ", $p["name"], " maps=", json_encode($p["maps"] ?? "MISSING"), PHP_EOL; }
                echo "sent ids in maps table: ", implode(",", DevilsRage\Seat\Models\PiPlanetMap::query()->pluck("planet_id")->unique()->all()), PHP_EOL;
                // The PI page itself (it holds the corp map), loaded as that user.
                foreach (["devilsrage.pi", "devilsrage.pi.scan.planets"] as $route) {
                    try {
                        $res = app(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create(route($route), "GET"));
                        echo "page ", $route, ": ", $res->getStatusCode(), " (", strlen((string) $res->getContent()), " bytes)", PHP_EOL;
                        if ($res->getStatusCode() >= 500) { echo "page error: ", substr(strip_tags((string) $res->getContent()), 0, 300), PHP_EOL; }
                    } catch (Throwable $e) {
                        echo "page ", $route, ": ", get_class($e), " ", $e->getMessage(), PHP_EOL;
                    }
                }
            }
        ' 2>&1 | cut -c1-200
        ;;
    seat-pi-experiment)
        # PI depletion experiment: for every extractor on a scanned planet, the mean scan heat on
        # each head (within its radius) and in a ring round it (2-4 radii: untouched ground), per dated scan.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $snaps = DevilsRage\Seat\Models\PiScanSnapshot::query()->orderBy("created_at")->get();
            foreach ($snaps->groupBy("planet_id") as $planet => $list) {
                echo "planet ", $planet, " ", DB::table("planets")->where("planet_id", $planet)->value("name"), ": ", $list->count(), " scans", PHP_EOL;
                foreach (DB::table("character_planet_extractors")->where("planet_id", $planet)->get() as $x) {
                    $who = DB::table("character_infos")->where("character_id", $x->character_id)->value("name");
                    $res = DB::table("invTypes")->where("typeID", $x->product_type_id)->value("typeName");
                    $pin = DB::table("character_planet_pins")->where("character_id", $x->character_id)->where("pin_id", $x->pin_id)->first();
                    echo " extractor ", $x->pin_id, " ", $who, " ", $res, " head_radius ", $x->head_radius, " cycle ", $x->cycle_time, "s qty ", $x->qty_per_cycle, " installed ", $pin->install_time ?? "?", " expires ", $pin->expiry_time ?? "?", PHP_EOL;
                    $heads = DB::table("character_planet_heads")->where("character_id", $x->character_id)->where("extractor_id", $x->pin_id)->get();
                    foreach ($list->where("resource", $res) as $s) {
                        $cells = DevilsRage\Seat\Pi\PiScan::despeckle($s->cells);
                        $line = "  scan ".$s->created_at." cov ".round($s->coverage, 2).":";
                        foreach ($heads as $h) {
                            $in = DevilsRage\Seat\Pi\PiScan::meanAround($cells, (float) $h->latitude, (float) $h->longitude, (float) $x->head_radius);
                            $wide = DevilsRage\Seat\Pi\PiScan::meanAround($cells, (float) $h->latitude, (float) $h->longitude, 4 * (float) $x->head_radius);
                            $ring = ($wide["heat"] !== null && $in["heat"] !== null && $wide["cells"] > $in["cells"]) ? ($wide["heat"] * $wide["cells"] - $in["heat"] * $in["cells"]) / ($wide["cells"] - $in["cells"]) : null;
                            $line .= " h".$h->head_id."=".($in["heat"] === null ? "-" : round($in["heat"], 3))."/ring ".($ring === null ? "-" : round($ring, 3));
                        }
                        echo $line, PHP_EOL;
                    }
                }
            }
        ' 2>&1 | cut -c1-400
        ;;
    seat-pi-layout-data)
        # PI layout design data: PI structure fitting (SDE dogma), the J145735 planets (type, radius),
        # who extracts what on each, and Tsawind's colonies (pins, links, CC level).
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $types = DB::table("invTypes as t")->join("invGroups as g", "g.groupID", "=", "t.groupID")->where("g.categoryID", 41)->where("t.published", 1)->get(["t.typeID", "t.typeName", "g.groupName"]);
            $attrNames = DB::table("dgmAttributeTypes")->pluck("attributeName", "attributeID");
            foreach ($types as $t) {
                $a = DB::table("dgmTypeAttributes")->where("typeID", $t->typeID)->get(["attributeID", "valueFloat", "valueInt"]);
                $parts = [];
                foreach ($a as $r) { $n = $attrNames[$r->attributeID] ?? $r->attributeID; $parts[] = $n."=".($r->valueFloat ?? $r->valueInt); }
                echo "type ", $t->typeID, " ", $t->typeName, " [", $t->groupName, "] ", implode(" ", $parts), PHP_EOL;
            }
            $sys = DB::table("mapDenormalize")->where("itemName", "J145735")->value("itemID");
            foreach (DB::table("mapDenormalize")->where("solarSystemID", $sys)->where("groupID", 7)->get(["itemID", "itemName", "typeID", "radius"]) as $p) {
                echo "planet ", $p->itemID, " ", $p->itemName, " type ", $p->typeID, " ", DB::table("invTypes")->where("typeID", $p->typeID)->value("typeName"), " radius_m ", $p->radius, PHP_EOL;
                foreach (DB::table("character_planet_extractors")->where("planet_id", $p->itemID)->get() as $x) {
                    echo "  extracts ", DB::table("invTypes")->where("typeID", $x->product_type_id)->value("typeName"), " by ", DB::table("character_infos")->where("character_id", $x->character_id)->value("name"), PHP_EOL;
                }
            }
            foreach (DB::table("character_infos")->where("name", "like", "Tsawind%")->get(["character_id", "name"]) as $c) {
                echo "char ", $c->character_id, " ", $c->name, PHP_EOL;
                foreach (DB::table("character_planets")->where("character_id", $c->character_id)->get() as $cp) {
                    echo " colony ", $cp->planet_id, " ", DB::table("planets")->where("planet_id", $cp->planet_id)->value("name"), " level ", $cp->upgrade_level, " pins ", $cp->num_pins, PHP_EOL;
                    foreach (DB::table("character_planet_pins")->where("character_id", $c->character_id)->where("planet_id", $cp->planet_id)->get() as $pin) {
                        echo "  pin ", $pin->pin_id, " ", $pin->type_id, " ", DB::table("invTypes")->where("typeID", $pin->type_id)->value("typeName"), " ", $pin->latitude, " ", $pin->longitude, " schematic ", $pin->schematic_id ?? "-", PHP_EOL;
                    }
                    foreach (DB::table("character_planet_links")->where("character_id", $c->character_id)->where("planet_id", $cp->planet_id)->get() as $l) {
                        echo "  link ", $l->source_pin_id, " ", $l->destination_pin_id, " lv ", $l->link_level, PHP_EOL;
                    }
                }
            }
        ' 2>&1 | cut -c1-900
        ;;
    seat-pi-layouts)
        # P1 colony templates for Tsawind's four slots (J145735 I, II, III, IV), drawn on the latest
        # scans and saved to Tsawind's Templates on the PI screen. Planets without a scan are listed.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan devilsrage:pi:layouts Tsawind --planet="J145735 II" --save 2>&1 | cut -c1-6000
        docker compose exec -T front php artisan devilsrage:pi:layouts Tsawind --planet="J145735 VI" --raw="Aqueous Liquids" --save 2>&1 | cut -c1-6000
        ;;
    seat-pi-align-check)
        # Are the saved scans placed right? Players put heads on hot ground, so the mean scan heat
        # under every corp head of a raw should peak with no shift. Tries shifts in longitude and
        # latitude (and the mirrored longitude) and prints the best against no shift.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $byPlanet = DevilsRage\Seat\Models\PiScanSnapshot::query()->orderByDesc("created_at")->get()->groupBy("planet_id");
            foreach ($byPlanet as $planet => $snaps) {
                foreach ($snaps->groupBy("resource") as $res => $list) {
                    $cells = DevilsRage\Seat\Pi\PiScan::despeckle($list->first()->cells);
                    $p0 = DB::table("invTypes")->where("typeName", $res)->value("typeID");
                    $heads = [];
                    foreach (DB::table("character_planet_extractors")->where("planet_id", $planet)->where("product_type_id", $p0)->get() as $x) {
                        foreach (DB::table("character_planet_heads")->where("character_id", $x->character_id)->where("extractor_id", $x->pin_id)->get() as $h) { $heads[] = [(float) $h->latitude, (float) $h->longitude]; }
                    }
                    if (count($heads) < 6) { echo DB::table("planets")->where("planet_id", $planet)->value("name"), " ", $res, ": ", count($heads), " heads, too few", PHP_EOL; continue; }
                    $score = function (float $dLat, float $dLon, bool $mirror) use ($cells, $heads) {
                        $s = 0; $n = 0;
                        foreach ($heads as [$la, $lo]) { $lo2 = $mirror ? 2 * M_PI - $lo : $lo; $v = DevilsRage\Seat\Pi\PiScan::heatAt($cells, max(0.0, min(M_PI - 1e-6, $la + $dLat)), $lo2 + $dLon); if ($v !== null) { $s += $v; $n++; } }
                        return $n ? $s / $n : 0;
                    };
                    $zero = $score(0, 0, false); $best = [0, 0, false, $zero]; $low = [0, 0, false, $zero]; $all = [];
                    foreach ([false, true] as $m) { for ($a = -10; $a <= 10; $a += 1) { for ($o = -30; $o <= 30; $o += 1) { $v = $score($a * M_PI / 180, $o * M_PI / 180, $m); $all[] = $v; if ($v > $best[3]) { $best = [$a, $o, $m, $v]; } if ($v < $low[3]) { $low = [$a, $o, $m, $v]; } } } }
                    sort($all); $median = $all[intdiv(count($all), 2)];
                    echo DB::table("planets")->where("planet_id", $planet)->value("name"), " ", $res, ": ", count($heads), " heads; heat under heads no shift ", round($zero, 3), ", best ", round($best[3], 3), " at lat ", $best[0], "° lon ", $best[1], "°", $best[2] ? " MIRRORED" : "", ", lowest ", round($low[3], 3), " at lat ", $low[0], "° lon ", $low[1], "°", $low[2] ? " MIRRORED" : "", ", typical ", round($median, 3), PHP_EOL;
                }
            }
        ' 2>&1 | cut -c1-300
        ;;
    seat-pi-tie)
        # 17 Dec: where each saved scan sits in EVE's own coordinates. The sky-locked scanner starts
        # each planet's longitude 0 anywhere, so the whole circle is searched (and the mirrored
        # longitude, latitude +-4 deg) for where the corp's extractor heads of that raw (now and the
        # last 180 days of programs) sit hottest. A planet's scans from one sky should all agree.
        # Snapshots of 80 %+ coverage, the newest per planet, raw and day.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $S = DevilsRage\Seat\Pi\PiScan::class;
            $snaps = DevilsRage\Seat\Models\PiScanSnapshot::query()->where("coverage", ">=", 0.8)->orderByDesc("created_at")->get();
            $seen = [];
            foreach ($snaps as $snap) {
                $key = $snap->planet_id."|".$snap->resource."|".substr((string) $snap->created_at, 0, 10);
                if (isset($seen[$key])) { continue; } $seen[$key] = true;
                $p0 = DB::table("invTypes")->where("typeName", $snap->resource)->value("typeID");
                $heads = [];
                foreach (DB::table("character_planet_extractors")->where("planet_id", $snap->planet_id)->where("product_type_id", $p0)->get() as $x) {
                    foreach (DB::table("character_planet_heads")->where("character_id", $x->character_id)->where("extractor_id", $x->pin_id)->get() as $h) { $heads[] = [(float) $h->latitude, (float) $h->longitude]; }
                }
                foreach (DB::table("devilsrage_pi_runs")->where("planet_id", $snap->planet_id)->where("product_type_id", $p0)->where("install_time", ">=", now()->subDays(180))->get(["latitude", "longitude"]) as $r) { $heads[] = [(float) $r->latitude, (float) $r->longitude]; }
                $name = DB::table("planets")->where("planet_id", $snap->planet_id)->value("name");
                if (count($heads) < 6) { echo $name, " ", $snap->resource, " ", $snap->created_at, ": ", count($heads), " heads, too few", PHP_EOL; continue; }
                $cells = $S::despeckle($snap->cells);
                $score = function (float $dLat, float $dLon, bool $m) use ($cells, $heads, $S) { $s = 0; $n = 0; foreach ($heads as [$la, $lo]) { $v = $S::heatAt($cells, max(0.0, min(M_PI - 1e-6, $la + $dLat)), ($m ? 2 * M_PI - $lo : $lo) + $dLon); if ($v !== null) { $s += $v; $n++; } } return $n >= 0.6 * count($heads) ? $s / $n : 0; };
                $found = [];
                foreach ([false, true] as $m) { for ($a = -4; $a <= 4; $a += 2) { for ($o = 0; $o < 360; $o += 2) { $found[] = [$a, $o, $m, $score($a * M_PI / 180, $o * M_PI / 180, $m)]; } } }
                usort($found, fn ($x, $y) => $y[3] <=> $x[3]);
                $best = $found[0];
                for ($a = $best[0] - 1; $a <= $best[0] + 1; $a += 0.5) { for ($o = $best[1] - 2; $o <= $best[1] + 2; $o += 0.5) { $v = $score($a * M_PI / 180, $o * M_PI / 180, $best[2]); if ($v > $best[3]) { $best = [$a, $o, $best[2], $v]; } } }
                $other = 0; foreach ($found as $f) { $d = abs(fmod($f[1] - $best[1] + 540, 360) - 180); if ($f[2] !== $best[2] || $d > 20) { $other = $f[3]; break; } }
                $all = array_column($found, 3); sort($all); $median = $all[intdiv(count($all), 2)];
                echo $name, " | ", $snap->resource, " | ", $snap->created_at, " | cov ", round($snap->coverage, 2), " | heads ", count($heads), " | best lat ", $best[0], " lon ", $best[1], $best[2] ? " MIRRORED" : "", " heat ", round($best[3], 3), " | next ", round($other, 3), " | typical ", round($median, 3), PHP_EOL;
                // One planet, one day, one sky: every raw scored together (each as how far above its own
                // typical, in its own spread), so they must agree on one place.
                $mean = array_sum($all) / count($all); $sd = sqrt(max(1e-9, array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $all)) / count($all)));
                $jkey = $snap->planet_id."|".substr((string) $snap->created_at, 0, 10);
                foreach ($found as $f) { $k = ($f[2] ? "m" : "n").$f[0]."|".$f[1]; $joint[$jkey][$k] = ($joint[$jkey][$k] ?? 0) + ($f[3] - $mean) / $sd; }
                $jname[$jkey] = $name; $jcount[$jkey] = ($jcount[$jkey] ?? 0) + 1;
            }
            echo PHP_EOL, "== Each planet, all its raws together (z = spreads above typical, summed)", PHP_EOL;
            foreach ($joint ?? [] as $jkey => $scores) {
                arsort($scores); $keys = array_keys($scores); $top = $keys[0];
                [$tm, $tla, $tlo] = [substr($top, 0, 1), (float) explode("|", substr($top, 1))[0], (float) explode("|", $top)[1]];
                $next = null; foreach ($keys as $k) { $lo = (float) explode("|", $k)[1]; $d = abs(fmod($lo - $tlo + 540, 360) - 180); if (substr($k, 0, 1) !== $tm || $d > 20) { $next = $scores[$k]; break; } }
                echo $jname[$jkey], " ", explode("|", $jkey)[1], " (", $jcount[$jkey], " raws): lat ", $tla, " lon ", $tlo, $tm === "m" ? " MIRRORED" : "", " z ", round($scores[$top], 2), " | next ", round($next ?? 0, 2), PHP_EOL;
            }
        ' 2>&1 | cut -c1-300
        ;;
    seat-pi-repeat)
        # Two latest scans of each planet's raw compared: how much they differ everywhere (scanner
        # noise), and in the 150 km round Tsawind's J145735 II extractor vs the ring round that.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $S = DevilsRage\Seat\Pi\PiScan::class;
            foreach (DevilsRage\Seat\Models\PiScanSnapshot::query()->orderByDesc("created_at")->get()->groupBy(fn ($r) => $r->planet_id."|".$r->resource) as $key => $list) {
                if ($list->count() < 2) { continue; }
                foreach ($list->slice(1) as $olderSnap) { $list2 = collect([$list[0], $olderSnap]);
                [$new, $old] = [$S::despeckle($list2[0]->cells), $S::despeckle($list2[1]->cells)];
                $n = 0; $d = 0.0; $sa = $sb = $saa = $sbb = $sab = 0.0;
                for ($i = 0; $i < strlen($new); $i++) { $a = ord($old[$i]); $b = ord($new[$i]); if (!$a || !$b) { continue; } $a = ($a - 1) / 250; $b = ($b - 1) / 250; $n++; $d += abs($a - $b); $sa += $a; $sb += $b; $saa += $a*$a; $sbb += $b*$b; $sab += $a*$b; }
                $corr = $n ? ($n*$sab - $sa*$sb) / sqrt(max(1e-12, ($n*$saa - $sa*$sa) * ($n*$sbb - $sb*$sb))) : 0;
                [$planet, $res] = explode("|", $key);
                echo DB::table("planets")->where("planet_id", $planet)->value("name"), " ", $res, ": ", $list2[1]->created_at, " vs ", $list2[0]->created_at, ", cells in both ", $n, ", mean change ", round($d / max(1, $n), 3), ", correlation ", round($corr, 3), PHP_EOL;
                if ((int) $planet === 40467107 && $res === "Felsic Magma") {
                    $spots = [["template extractor", 0.9512, 1.4050]];
                    foreach (DB::table("character_planet_heads as h")->join("character_planet_extractors as x", function ($j) { $j->on("x.character_id", "=", "h.character_id")->on("x.pin_id", "=", "h.extractor_id"); })->where("h.character_id", 1793390976)->where("x.planet_id", 40467107)->get(["h.head_id", "h.latitude", "h.longitude"]) as $h) { $spots[] = ["head ".$h->head_id, (float) $h->latitude, (float) $h->longitude]; }
                    foreach ($spots as [$name, $la, $lo]) {
                        $r = $name === "template extractor" ? 150 / 1990 : 0.012;
                        $ai = $S::meanAround($old, $la, $lo, $r, $new); $bi = $S::meanAround($new, $la, $lo, $r, $old);
                        $aw = $S::meanAround($old, $la, $lo, 3 * $r, $new); $bw = $S::meanAround($new, $la, $lo, 3 * $r, $old);
                        echo "  ", $name, ": inside ", round($ai["heat"] ?? -1, 3), " -> ", round($bi["heat"] ?? -1, 3), " (", $ai["cells"], " cells); wider ", round($aw["heat"] ?? -1, 3), " -> ", round($bw["heat"] ?? -1, 3), PHP_EOL;
                    }
                }
                }
            }
        ' 2>&1 | cut -c1-300
        ;;
    seat-failed-jobs)
        # SeAT's failed jobs of the last day, grouped by job and the first line of the error.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $rows = DB::table("failed_jobs")->where("failed_at", ">=", now()->subDay())->get(["payload", "exception"]);
            echo "Failed in the last day: ", $rows->count(), PHP_EOL;
            $rows->map(fn ($r) => (json_decode($r->payload, true)["displayName"] ?? "?")." | ".mb_strimwidth(strtok((string) $r->exception, "\n"), 0, 170))
                ->countBy()->sortDesc()->take(25)->each(function ($n, $k) { echo str_pad((string) $n, 4), " ", $k, PHP_EOL; });
            $kills = $rows->filter(fn ($r) => str_contains((string) $r->exception, "Invalid killmail_id"))
                ->map(fn ($r) => preg_match("/killmail_id\\\\?\";i:(\\d+)/", (string) $r->payload, $m) ? (int) $m[1] : 0)->countBy()->sortDesc();
            echo "Bad-hash killmails: ", $kills->count(), " distinct", PHP_EOL;
            foreach ($kills->take(8) as $id => $n) {
                $k = Seat\Eveapi\Models\Killmails\Killmail::query()->find($id);
                $hasDetail = Seat\Eveapi\Models\Killmails\KillmailDetail::query()->find($id) !== null;
                echo "  ", $id, " x", $n, " still-in-seat=", $k ? "yes" : "no", " stored-hash=", strlen((string) $k?->killmail_hash), " chars detail=", $hasDetail ? "yes" : "no", " created=", $k?->created_at, PHP_EOL;
            }
        ' 2>&1 | sed -E 's/[A-Za-z0-9_+\/=-]{32,}/[masked]/g' | cut -c1-260
        ;;
    seat-fits-check)
        # 29 Dec: why the Fleet window says "hull only": what the mapper gets when it asks SeAT for a
        # pilot's assets, and what SeAT noted about it. Statuses, counts and times only (public log).
        cd "$STACK"
        "${C[@]}" exec -T app php artisan tinker --execute='
            $url = rtrim((string) config("services.seat.url"), "/");
            echo "set up: ", App\Services\Seat\SeatMains::configured() ? "yes" : "no", ", over ", parse_url($url, PHP_URL_SCHEME), ", mains synced ", ($t = Cache::get(App\Services\Seat\SeatMains::SYNCED_KEY)) ? round((time() - $t) / 60)." min ago" : "not lately", PHP_EOL;
            foreach (["users", "character/assets/1793390976", "character/assets/94414687"] as $path) {
                $at = microtime(true);
                try {
                    $r = Http::timeout(20)->acceptJson()->withHeaders(["X-Token" => (string) config("services.seat.token")])->get($url."/api/v2/".$path);
                    echo $path, ": ", $r->status(), " in ", round((microtime(true) - $at) * 1000), " ms, rows ", count((array) $r->json("data")), ", pages ", $r->json("meta.last_page") ?? "?", ", left this minute ", $r->header("X-RateLimit-Remaining") ?: "?", $r->successful() ? "" : ", says ".mb_substr(preg_replace("/\\s+/", " ", strip_tags($r->body())), 0, 80), PHP_EOL;
                } catch (Throwable $e) {
                    echo $path, ": ", $e::class, " after ", round((microtime(true) - $at) * 1000), " ms", PHP_EOL;
                }
            }
            echo "profiles by source: ", json_encode(App\Models\ShipProfile::query()->selectRaw("source, count(*) n, max(updated_at) newest")->groupBy("source")->get()->toArray()), PHP_EOL;
        ' 2>&1 | sed -E 's/[0-9]{1,3}(\.[0-9]{1,3}){3}/[address]/g' | cut -c1-500
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            foreach (DB::table("api_tokens")->get() as $t) {
                $log = DB::table("api_token_logs")->where("api_token_id", $t->id)->latest("created_at");
                $last = (clone $log)->first();
                echo "token ", $t->id, ": any address ", $t->allowed_src === "0.0.0.0" ? "yes" : "no", ", last use ", $last->created_at ?? "never", " ", $last->action ?? "", ", from the allowed address ", $last && $last->src_ip === $t->allowed_src ? "yes" : "no", PHP_EOL;
                foreach ((clone $log)->where("created_at", ">=", now()->subHours(12))->get(["action", "created_at", "src_ip"])->groupBy(fn ($r) => substr($r->created_at, 0, 13)." ".$r->action." address ".substr(md5($r->src_ip), 0, 4)) as $k => $rows) { echo "   ", $k, ": ", $rows->count(), PHP_EOL; }
            }
        ' 2>&1 | sed -E 's/[0-9]{1,3}(\.[0-9]{1,3}){3}/[address]/g' | cut -c1-300
        ;;
    mapper-migrations)
        # The newest migrations and whether they ran.
        cd "$STACK" && "${C[@]}" exec -T app php artisan migrate:status 2>&1 | tail -n 6 | cut -c1-160
        ;;
    deploy-cameras)
        # The MediaMTX video relay for cameras (its own folder, like SeAT). Run deploy-mapper after
        # the first run so the mapper picks up the camera pass secret.
        bash "$REPO/devilsrage/cameras/setup-cameras.sh"
        ;;
    cameras-check)
        # Patch 62: is the camera relay up and wired to the mapper? Read-only. Addresses masked (public log).
        CAM="$HOME/devilsrage-cameras"
        mask() { sed -E 's/([0-9]{1,3}\.){3}[0-9]{1,3}/[ip]/g; s/[0-9a-f]{0,4}(:[0-9a-f]{0,4}){3,7}/[ip]/gi; s/cam-[a-z0-9]{20,40}/cam-[id]/g; s/[A-Za-z0-9_-]{40,}/[masked]/g'; }
        domain=$(grep -E '^CAMERAS_DOMAIN=' "$CAM/.env" 2>/dev/null | cut -d= -f2-)
        echo "== Relay container"
        (cd "$CAM" 2>/dev/null && docker compose ps --format 'table {{.Name}}\t{{.Status}}') || echo "!! Not installed: run deploy-cameras"
        echo "== Port 8189 listening"
        ss -lntu 2>/dev/null | grep -E ':8189\b' | awk '{print $1, $5}' | mask || echo "!! nothing on 8189"
        echo "== Server firewall (ufw)"
        if sudo -n true 2>/dev/null && command -v ufw >/dev/null 2>&1; then sudo -n ufw status | grep -E 'Status|8189' || true; else echo "(can't read ufw without a password)"; fi
        echo "== Mapper settings"
        cd "$STACK" && "${C[@]}" exec -T app php artisan tinker --execute="echo 'secret set: '.(config('cameras.secret') ? 'yes' : 'NO').PHP_EOL.'relay url: '.config('cameras.rtc_url').PHP_EOL;" 2>&1 | tail -2
        if [ -n "$domain" ]; then
            echo "== Mapper's relay check (expect 401 for an empty pass)"
            curl -s -o /dev/null -w '%{http_code}\n' -X POST -H 'Content-Type: application/json' -d '{"action":"read","path":"cam-check"}' "https://$domain/api/cameras/relay-auth"
            echo "== Through Traefik to the relay and back to the mapper (expect 401: relay up, asked the mapper, refused)"
            curl -s -o /dev/null -w '%{http_code}\n' -X POST -H 'Content-Type: application/sdp' --data 'v=0' "https://$domain/rtc/cam-checkcheckcheckcheckcheck/whep"
        fi
        echo "== Hole watch, last 24 h (counts only)"
        "${C[@]}" exec -T app php artisan tinker --execute="\$e = App\\Models\\MapCameraEvent::query()->where('expires_at', '>', now()); echo 'events: ', (clone \$e)->count(), PHP_EOL; foreach ((clone \$e)->selectRaw('kind, count(*) as n, sum(clip_path is not null) as clips, min(happened_at) as first, max(happened_at) as last')->groupBy('kind')->get() as \$r) { echo \$r->kind, ': ', \$r->n, ' (', \$r->clips, ' with clip) ', \$r->first, ' .. ', \$r->last, PHP_EOL; } \$b = 0; foreach (Illuminate\\Support\\Facades\\Storage::disk('local')->allFiles('camera-events') as \$f) { \$b += Illuminate\\Support\\Facades\\Storage::disk('local')->size(\$f); } echo 'clip storage: ', round(\$b / 1048576), ' MB', PHP_EOL;" 2>&1 | tail -14
        # No pilots, ships or systems (public log): only whether an activation was taken for one of ours.
        echo "== Activations of the last 3 hours: how the mapper judged them, and the tracked jumps on that hole within 30 s"
        "${C[@]}" exec -T app php artisan tinker --execute="foreach (App\\Models\\MapCameraEvent::query()->where('kind', 'activation')->where('happened_at', '>', now()->subHours(3))->orderBy('happened_at')->get() as \$e) { \$j = App\\Models\\MapConnectionJump::query()->where('map_connection_id', \$e->map_connection_id)->whereBetween('created_at', [\$e->happened_at->subSeconds(30), \$e->happened_at->addSeconds(30)])->orderBy('id')->get()->map(fn (\$x) => (int) \$e->happened_at->diffInSeconds(\$x->created_at, false).'s')->implode(' '); echo \$e->happened_at->format('H:i:s'), ' ', \$e->state, ' ', \$e->side ?? 'not ours', ' matched:', \$e->map_connection_jump_id ? 'yes' : 'no', ' jumps:', \$j ?: 'none', PHP_EOL; }" 2>&1 | tail -30
        echo "== Why the mapper refused cameras (last 8)"
        "${C[@]}" exec -T app sh -c 'ls -t storage/logs/*.log 2>/dev/null | head -2 | xargs -r grep -h "Cameras relay refused" 2>/dev/null | tail -n 8' | mask | cut -c1-300 || echo "(none)"
        echo "== Relay log (last 25 lines, addresses masked)"
        (cd "$CAM" 2>/dev/null && docker compose logs --no-color --tail 25 mediamtx 2>&1 | mask | cut -c1-400) || true
        ;;
    capacity)
        # Cameras plan: what the VPS has for a video relay. No addresses or secrets (public log).
        echo "== CPU"
        echo "cores: $(nproc) · $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ *//')"
        echo "load (1/5/15 min): $(cut -d' ' -f1-3 /proc/loadavg)"
        echo "== Memory and disk"
        free -h | head -2
        df -h / | tail -1
        echo "== Network link"
        for nic in /sys/class/net/*; do
            name=$(basename "$nic"); [ "$name" = lo ] && continue
            case "$name" in docker*|br-*|veth*) continue;; esac
            echo "$name: $(cat "$nic/speed" 2>/dev/null || echo '?') Mb/s link"
        done
        if command -v vnstat >/dev/null 2>&1; then
            echo "== Traffic this month (vnstat)"; vnstat -m 2>/dev/null | tail -n 5
        else
            echo "== Traffic: vnstat not installed (monthly totals unknown)"
        fi
        echo "== Firewall"
        (sudo -n ufw status 2>/dev/null | head -n 1) || echo "ufw: not readable without a password"
        echo "== Busiest containers right now"
        docker stats --no-stream --format '{{.Name}}	{{.CPUPerc}}	{{.MemUsage}}' 2>/dev/null | sort -k2 -t$'\t' -rh | head -n 8
        ;;
    seat-pi-summary)
        # 7 Dec (Tsa: "hopefully all the scans I have done were all recorded, all my restarts…"):
        # what was saved, counts and times only (planet names, character names, no cells).
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $since = now()->subDay();
            echo "== Scans (saved maps, newest per planet and resource)", PHP_EOL;
            echo "planets scanned: ", DB::table("devilsrage_pi_scans")->distinct()->count("planet_id"), " · maps: ", DB::table("devilsrage_pi_scans")->count(), " · saved in the last 24 h: ", DB::table("devilsrage_pi_scans")->where("updated_at", ">=", $since)->count(), PHP_EOL;
            echo "snapshots kept: ", DB::table("devilsrage_pi_scan_snapshots")->count(), " · in the last 24 h: ", DB::table("devilsrage_pi_scan_snapshots")->where("created_at", ">=", $since)->count(), PHP_EOL;
            foreach (DB::table("devilsrage_pi_scans")->selectRaw("resource, count(*) n, round(avg(coverage),3) cov, max(updated_at) last")->groupBy("resource")->orderBy("resource")->get() as $r) { echo "  ", $r->resource, ": ", $r->n, " planet(s), avg coverage ", $r->cov, ", last ", $r->last, PHP_EOL; }
            echo "== Extractor programs recorded (hourly, devilsrage_pi_runs)", PHP_EOL;
            echo "all: ", DB::table("devilsrage_pi_runs")->count(), " · started in the last 24 h: ", DB::table("devilsrage_pi_runs")->where("install_time", ">=", $since)->count(), " · newest recorded ", DB::table("devilsrage_pi_runs")->max("created_at"), PHP_EOL;
            foreach (DB::table("devilsrage_pi_runs as r")->join("character_infos as c", "c.character_id", "=", "r.character_id")->where("r.install_time", ">=", $since)->selectRaw("c.name, count(*) n, sum(r.qty_per_cycle * floor(timestampdiff(SECOND, r.install_time, r.expiry_time) / nullif(r.cycle_time,0))) total, max(r.install_time) last")->groupBy("c.name")->orderBy("c.name")->get() as $r) { echo "  ", $r->name, ": ", $r->n, " extractor(s) restarted, ~", number_format((float) $r->total), " units over their programs, last ", $r->last, PHP_EOL; }
            echo "== SeAT colony data", PHP_EOL;
            echo "colonies: ", DB::table("character_planets")->count(), " · extractor pins running now: ", DB::table("character_planet_pins")->whereNotNull("expiry_time")->where("expiry_time", ">", now())->count(), " · stopped: ", DB::table("character_planet_pins")->whereNotNull("expiry_time")->where("expiry_time", "<=", now())->count(), " · newest colony update ", DB::table("character_planets")->max("updated_at"), PHP_EOL;
        ' 2>&1 | cut -c1-220
        ;;
    seat-pi-record)
        # 7 Dec: extractor programs stopped being recorded on 5 Dec. Is the hourly job scheduled,
        # does SeAT's scheduler run, and record now (--dry-run: no Discord messages).
        cd "$HOME/seat-docker"
        echo "== SeAT containers"
        docker compose ps --format '{{.Service}}	{{.Status}}' 2>/dev/null || docker compose ps
        docker compose exec -T front php artisan tinker --execute='
            echo "== Schedules for devilsrage", PHP_EOL;
            foreach (DB::table("schedules")->where("command", "like", "devilsrage:%")->get(["command", "expression"]) as $s) { echo "  ", $s->command, "  ", $s->expression, PHP_EOL; }
            echo "== Other schedules: ", DB::table("schedules")->count(), " in all", PHP_EOL;
            echo "== Failed jobs in the last 3 days: ", DB::table("failed_jobs")->where("failed_at", ">=", now()->subDays(3))->count(), PHP_EOL;
        ' 2>&1 | cut -c1-200
        echo "== Recording now"
        docker compose exec -T front php artisan devilsrage:pi:hourly --dry-run 2>&1 | grep -v "PI message for user" | tail -n 15 | cut -c1-300
        ;;
    seat-pi-who)
        # 30 Nov: Tsa's characters for the PI groups: colonies, extractor expiry, PI skills
        # (names, counts and skill levels only).
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $tsa = DB::table("character_infos")->where("name", "Tsawind")->value("character_id");
            $user = DB::table("refresh_tokens")->where("character_id", $tsa)->value("user_id");
            $ids = DB::table("refresh_tokens")->where("user_id", $user)->whereNull("deleted_at")->pluck("character_id");
            $skill = fn ($c, $s) => (int) DB::table("character_skills")->where("character_id", $c)->where("skill_id", $s)->value("trained_skill_level");
            foreach (DB::table("character_infos")->whereIn("character_id", $ids)->orderBy("name")->get(["character_id", "name"]) as $c) {
                $n = DB::table("character_planets")->where("character_id", $c->character_id)->count();
                $exp = DB::table("character_planet_pins")->where("character_id", $c->character_id)->max("expiry_time");
                echo $c->name, " | colonies ", $n, " | IC ", $skill($c->character_id, 2495), " | CCU ", $skill($c->character_id, 2505), " | Planetology ", $skill($c->character_id, 2406), " | AdvPlan ", $skill($c->character_id, 2403), " | RS ", $skill($c->character_id, 13279), " | last expiry ", $exp ?? "-", PHP_EOL;
            }
        ' 2>&1 | cut -c1-220
        ;;
    seat-pi-routes)
        # 30 Nov: one character's PI layout (default Tsawind): each colony's pins, factory
        # schematics, storage contents and routes, plus the recipes in use. Names and numbers only.
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $cid = DB::table("character_infos")->where("name", "Tsawind")->value("character_id");
            $tn = fn ($t) => DB::table("invTypes")->where("typeID", $t)->value("typeName") ?? "type $t";
            $short = fn ($p) => substr((string) $p, -4);
            $used = [];
            $pick = function (array $names) { foreach ($names as $n) { if (Schema::hasTable($n)) { return $n; } } return null; };
            $col = function ($row, array $names) { $r = (array) $row; foreach ($names as $n) { if (array_key_exists($n, $r)) { return $r[$n]; } } return null; };
            $schT = $pick(["planetSchematics", "planet_schematics"]);
            $mapT = $pick(["planetSchematicsTypeMap", "planet_schematics_type_maps", "planet_schematic_type_maps", "planet_schematics_type_map"]);
            $schRow = fn ($s) => $schT ? DB::table($schT)->where(Schema::hasColumn($schT, "schematicID") ? "schematicID" : "schematic_id", $s)->first() : null;
            $schName = fn ($s) => $col($schRow($s), ["schematicName", "schematic_name"]) ?? "schematic $s";
            foreach (DB::table("character_planets")->where("character_id", $cid)->get() as $pl) {
                $pname = DB::table("planets")->where("planet_id", $pl->planet_id)->value("name") ?? $pl->planet_id;
                echo PHP_EOL, "=== ", $pname, " (", $pl->planet_type, ", CC level ", $pl->upgrade_level, ", pins ", $pl->num_pins, ")", PHP_EOL;
                $pins = DB::table("character_planet_pins")->where("character_id", $cid)->where("planet_id", $pl->planet_id)->get();
                foreach ($pins as $p) {
                    $sch = $p->schematic_id ? $schName($p->schematic_id) : "";
                    if ($p->schematic_id) { $used[$p->schematic_id] = true; }
                    $c = DB::table("character_planet_contents")->where("character_id", $cid)->where("planet_id", $pl->planet_id)->where("pin_id", $p->pin_id)->get()->map(fn ($x) => $tn($x->type_id)." ".$x->amount)->implode(", ");
                    echo " pin ", $short($p->pin_id), " ", $tn($p->type_id), $sch ? " [".$sch."]" : "", $p->last_cycle_start ? " cycle ".$p->last_cycle_start : "", $c ? " holds: ".$c : "", PHP_EOL;
                }
                foreach (DB::table("character_planet_routes")->where("character_id", $cid)->where("planet_id", $pl->planet_id)->get() as $r) {
                    echo " route ", $short($r->source_pin_id), " -> ", $short($r->destination_pin_id), " : ", $tn($r->content_type_id), " x", $r->quantity, PHP_EOL;
                }
            }
            echo PHP_EOL, "=== Recipes (tables ", $schT ?? "none", " / ", $mapT ?? "none", ")", PHP_EOL;
            foreach (array_keys($used) as $s) {
                $sc = $schRow($s);
                $io = $mapT ? DB::table($mapT)->where(Schema::hasColumn($mapT, "schematicID") ? "schematicID" : "schematic_id", $s)->get()->map(fn ($x) => ($col($x, ["isInput", "is_input"]) ? "in " : "OUT ").$tn($col($x, ["typeID", "type_id"]))." ".$col($x, ["quantity"]))->implode(", ") : "(no recipe table)";
                echo " ", $schName($s), " (", $col($sc, ["cycleTime", "cycle_time"]) ?? "?", "s): ", $io, PHP_EOL;
            }
        ' 2>&1 | cut -c1-260
        ;;
    seat-pi-oma-template)
        # 30 Nov: Tsa's P2→P4 Organic Mortar Applicator planets (Tsawind's J145735 V and IX) as
        # templates with new routes: any P2 in any launchpad feeds every advanced factory, P3 and
        # OMA spread one per pad, P0→P1 in the storage. Saved to Tsawind's Templates (not shared).
        cd "$HOME/seat-docker"
        docker compose exec -T front php artisan tinker --execute='
            $cid = DB::table("character_infos")->where("name", "Tsawind")->value("character_id");
            $owner = (int) DB::table("refresh_tokens")->where("character_id", $cid)->value("user_id");
            $tid = fn ($n) => (int) DB::table("invTypes")->where("typeName", $n)->value("typeID");
            $vol = fn ($n) => (float) DB::table("invTypes")->where("typeName", $n)->value("volume");
            $ox = $tid("Oxides"); $co = $tid("Coolant"); $mp = $tid("Mechanical Parts"); $ce = $tid("Consumer Electronics");
            $cond = $tid("Condensates"); $robo = $tid("Robotics"); $oma = $tid("Organic Mortar Applicators");
            echo "volumes m3: P2 ", $vol("Oxides"), " | Condensates ", $vol("Condensates"), " | Robotics ", $vol("Robotics"), " | OMA ", $vol("Organic Mortar Applicators"), " | Bacteria ", $vol("Bacteria"), PHP_EOL;
            // 1 Dec (Tsa): only V (IX was broken), pins + links + schematics, no routes: he adds the
            // routes in game and saves it back. The older OMA templates go.
            DevilsRage\Seat\Models\PiTemplate::query()->where("user_id", $owner)->where("name", "like", "P4 OMA%")->delete();
            foreach (["J145735 V"] as $pname) {
                $pid = DB::table("planets")->where("name", $pname)->value("planet_id");
                $md = DB::table("mapDenormalize")->where("itemID", $pid)->first(["typeID", "radius"]);
                $cp = DB::table("character_planets")->where("character_id", $cid)->where("planet_id", $pid)->first();
                $pins = DB::table("character_planet_pins")->where("character_id", $cid)->where("planet_id", $pid)->orderBy("pin_id")->get();
                $idx = []; $P = []; $kind = [];
                $n = 0;
                foreach ($pins as $p) {
                    $name = (string) DB::table("invTypes")->where("typeID", $p->type_id)->value("typeName");
                    if (str_contains($name, "Command Center")) { continue; }
                    $i = $n++;
                    $idx[$p->pin_id] = $i + 1;
                    $k = str_contains($name, "Launchpad") ? "pad" : (str_contains($name, "Storage") ? "store" : (str_contains($name, "Extractor") ? "ecu" : (str_contains($name, "High-Tech") ? "ht" : (str_contains($name, "Advanced") ? "adv" : (str_contains($name, "Basic") ? "basic" : "cc")))));
                    $kind[$i + 1] = $k;
                    $S = $p->schematic_id ? (int) $p->schematic_id : null;
                    $H = 0;
                    if ($k === "ecu") {
                        $x = DB::table("character_planet_extractors")->where("character_id", $cid)->where("planet_id", $pid)->where("pin_id", $p->pin_id)->first();
                        $S = $x ? (int) $x->product_type_id : null;
                        try { $H = (int) DB::table("character_planet_heads")->where("character_id", $cid)->where("planet_id", $pid)->where("extractor_id", $p->pin_id)->count(); } catch (\Throwable $e) { $H = 0; }
                    }
                    $P[] = ["H" => $H, "La" => round((float) $p->latitude, 5), "Lo" => round((float) $p->longitude, 5), "S" => $S, "T" => (int) $p->type_id];
                }
                $L = []; $adj = [];
                foreach (DB::table("character_planet_links")->where("character_id", $cid)->where("planet_id", $pid)->get() as $l) {
                    $a = $idx[$l->source_pin_id] ?? null; $b = $idx[$l->destination_pin_id] ?? null;
                    if (! $a || ! $b) { continue; }
                    $L[] = ["D" => $b, "Lv" => (int) $l->link_level, "S" => $a];
                    $adj[$a][] = $b; $adj[$b][] = $a;
                }
                $path = function ($a, $b) use ($adj) {
                    $prev = [$a => 0]; $q = [$a];
                    while ($q) { $n = array_shift($q); if ($n === $b) { break; } foreach ($adj[$n] ?? [] as $m) { if (! isset($prev[$m])) { $prev[$m] = $n; $q[] = $m; } } }
                    if (! isset($prev[$b])) { return null; }
                    $out = [$b]; while ($out[0] !== $a) { array_unshift($out, $prev[$out[0]]); }
                    return $out;
                };
                $R = []; $bad = 0;
                $route = function ($a, $b, $t, $q) use (&$R, &$bad, $path) { $p = $path($a, $b); if ($p === null) { $bad++; return; } $R[] = ["P" => $p, "Q" => $q, "T" => $t]; };
                // P0→P1 as it is now (extractor → storage → basic → storage, Bacteria → high-tech).
                $p01 = 0;
                foreach (DB::table("character_planet_routes")->where("character_id", $cid)->where("planet_id", $pid)->get() as $r) {
                    $a = $idx[$r->source_pin_id] ?? null; $b = $idx[$r->destination_pin_id] ?? null;
                    if ($a && $b && in_array($kind[$a], ["ecu", "basic", "store"], true) && in_array($kind[$b], ["store", "basic", "ht"], true)) { $route($a, $b, (int) $r->content_type_id, (int) $r->quantity); $p01++; }
                }
                $pads = array_keys(array_filter($kind, fn ($k) => $k === "pad"));
                $condF = []; $roboF = []; $htF = [];
                foreach ($P as $i => $p) {
                    if ($kind[$i + 1] === "adv" && $p["S"] === 90) { $condF[] = $i + 1; }
                    if ($kind[$i + 1] === "adv" && $p["S"] === 97) { $roboF[] = $i + 1; }
                    if ($kind[$i + 1] === "ht") { $htF[] = $i + 1; }
                }
                // Every pad feeds every advanced factory both of its P2s; outputs one per pad.
                foreach ($condF as $n => $f) { foreach ($pads as $pad) { $route($pad, $f, $ox, 10); $route($pad, $f, $co, 10); } $route($f, $pads[$n % count($pads)], $cond, 3); }
                foreach ($roboF as $n => $f) { foreach ($pads as $pad) { $route($pad, $f, $mp, 10); $route($pad, $f, $ce, 10); } $route($f, $pads[$n % count($pads)], $robo, 3); }
                foreach ($htF as $n => $f) { foreach ($pads as $pad) { $route($pad, $f, $cond, 6); $route($pad, $f, $robo, 6); } $route($f, $pads[$n % count($pads)], $oma, 1); }
                $kindName = DB::table("invTypes")->where("typeID", $md->typeID)->value("typeName");
                $tpl = ["CmdCtrLv" => (int) ($cp->upgrade_level ?? 5), "Cmt" => "DR OMA ".$pname." pins links", "Diam" => round(2 * $md->radius / 1000, 1), "L" => $L, "P" => $P, "Pln" => (int) $md->typeID, "R" => []];
                $body = json_encode($tpl, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                echo PHP_EOL, "=== ", $pname, " (", $kindName, "): ", count($P), " pins, ", count($L), " links, ", count($R), " routes (", $p01, " P0/P1 kept), ", count($pads), " pads, ", count($condF), " Condensates + ", count($roboF), " Robotics + ", count($htF), " OMA plants", $bad ? ", ".$bad." routes with no link path!" : "", PHP_EOL;
                $hops = []; foreach ($R as $r) { for ($j = 1; $j < count($r["P"]); $j++) { $e = min($r["P"][$j-1], $r["P"][$j])."-".max($r["P"][$j-1], $r["P"][$j]); $hops[$e] = ($hops[$e] ?? 0) + 1; } }
                arsort($hops); echo "busiest links (routes over them): ", implode(", ", array_slice(array_map(fn ($k, $v) => $k.":".$v, array_keys($hops), $hops), 0, 8)), PHP_EOL;
                $parsed = DevilsRage\Seat\Pi\PiTemplate::parse($body);
                $name = mb_substr("P4 OMA · ".$pname." · pins + links, no routes", 0, 80);
                DevilsRage\Seat\Models\PiTemplate::query()->where("user_id", $owner)->where("name", $name)->delete();
                DevilsRage\Seat\Models\PiTemplate::query()->updateOrCreate(["user_id" => $owner, "fingerprint" => DevilsRage\Seat\Pi\PiTemplate::fingerprint($parsed)], ["name" => $name, "note" => "Tsawind J145735 V layout: pins, links and each factory schematic, no routes (add them in game, then save it back).", "body" => $body, "planet_type_id" => (int) $md->typeID, "shared" => false]);
                echo "saved to Tsawind Templates: ", $name, PHP_EOL;
            }
        ' 2>&1 | cut -c1-400
        ;;
    disk-usage)
        # 7 Dec (Tsa: "do we have some junk that we should clean up?"): where the disk went.
        # Sizes and folder names only (public log); changes nothing.
        echo "== Disk"
        df -h / | tail -1
        echo "== Docker (images, containers, volumes, build cache)"
        docker system df 2>/dev/null || true
        echo "== Images not used by any container (disk-cleanup removes these)"
        used=$(docker ps -a --format '{{.Image}}' | sort -u)
        docker images --format '{{.Repository}}:{{.Tag}}	{{.Size}}	{{.CreatedSince}}' | while IFS=$'\t' read -r image size age; do
            printf '%s\n' "$used" | grep -qxF "$image" || echo "$image  $size  ($age)"
        done | head -n 30
        echo "== Dangling images: $(docker images -qf dangling=true | wc -l)"
        echo "== Biggest folders in the home folder"
        du -xsh "$HOME"/* "$HOME"/.[!.]* 2>/dev/null | sort -rh | head -n 12
        echo "== Backups"
        echo "nightly: $(ls "$HOME/backups/nightly" 2>/dev/null | wc -l) files, $(du -sh "$HOME/backups/nightly" 2>/dev/null | cut -f1)"
        echo "== App logs"
        cd "$STACK"
        echo "mapper: $("${C[@]}" exec -T app sh -c 'du -sh storage/logs 2>/dev/null | cut -f1; ls storage/logs | wc -l' 2>/dev/null | paste -sd' ' -) (size, files)"
        echo "SeAT:   $(cd "$HOME/seat-docker" && docker compose exec -T front sh -c 'du -sh storage/logs 2>/dev/null | cut -f1; ls storage/logs | wc -l' 2>/dev/null | paste -sd' ' -) (size, files)"
        ;;
    mapper-shrink-killmails)
        # 24 Dec (Tsa: wormhole kills kept 60 days, was 100): purge now, then rebuild the table so
        # the disk gets the space back (InnoDB keeps freed pages otherwise). Reads and writes
        # carry on during the rebuild; it needs free space about the size of what's kept.
        echo "== Free disk before: $(df -BG --output=avail / | tail -1 | tr -d ' G') GB"
        cd "$STACK"
        "${C[@]}" exec -T app php artisan app:purge-old-killmails
        "${C[@]}" exec -T app php artisan tinker --execute='$t = microtime(true); DB::statement("OPTIMIZE TABLE killmails"); echo "rebuilt in ", round(microtime(true) - $t), " s", PHP_EOL; $x = DB::selectOne("SELECT ROUND((data_length+index_length)/1048576) AS mb, table_rows AS r FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = \"killmails\""); echo "killmails now ", $x->mb, " MB, ", $x->r, " rows", PHP_EOL;' 2>&1 | tail -n 3
        echo "== Free disk after: $(df -BG --output=avail / | tail -1 | tr -d ' G') GB"
        ;;
    disk-detail)
        # 19 Dec: where the rest of the disk went (read only): each Docker volume, the biggest
        # tables in the mapper's and SeAT's databases, each container's log file.
        echo "== Docker volumes (size)"
        (docker system df -v 2>/dev/null || true) | sed -n '/^VOLUME NAME/,/^$/p' | head -n 20 || true
        q="foreach (DB::select(\"SELECT table_name AS t, ROUND((data_length+index_length)/1048576) AS mb, table_rows AS r FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY data_length+index_length DESC LIMIT 15\") as \$x) { echo str_pad(\$x->mb.' MB', 10).' '.str_pad(\$x->r.' rows', 14).' '.\$x->t.PHP_EOL; }"
        echo "== Mapper database: biggest tables"
        (cd "$STACK" && "${C[@]}" exec -T app php artisan tinker --execute="$q" 2>/dev/null) || echo "(couldn't ask)"
        echo "== SeAT database: biggest tables"
        (cd "$HOME/seat-docker" && docker compose exec -T front php artisan tinker --execute="$q" 2>/dev/null | grep -v DEPRECATED) || echo "(couldn't ask)"
        echo "== Container log files"
        for id in $(docker ps -aq); do
            f=$(docker inspect --format '{{.LogPath}}' "$id" 2>/dev/null || true)
            n=$(docker inspect --format '{{.Name}}' "$id" 2>/dev/null || true)
            s=$( (sudo -n stat -c %s "$f" 2>/dev/null || stat -c %s "$f" 2>/dev/null) || echo "?")
            echo "$s $n"
        done | sort -rn | head -n 20 || true
        echo "== Log options: $(docker inspect --format '{{.HostConfig.LogConfig.Type}} {{.HostConfig.LogConfig.Config}}' $(docker ps -q) 2>/dev/null | sort | uniq -c | tr '\n' ';' || true)"
        ;;
    disk-cleanup)
        # 7 Dec: safe clean-up only. Never touches databases (volumes), backups or running
        # containers' images: images no container uses, the build cache, app logs over 14 days.
        before=$(df --output=avail -BM / | tail -1 | tr -dc '0-9')
        echo "== Images no container uses"
        docker image prune -af 2>&1 | tail -n 1
        echo "== Build cache"
        docker builder prune -af 2>&1 | tail -n 1
        echo "== App logs older than 14 days"
        cd "$STACK"
        "${C[@]}" exec -T app sh -c 'find storage/logs -name "*.log" -mtime +14 -print -delete | wc -l' 2>/dev/null | sed 's/^/mapper: removed /' || true
        (cd "$HOME/seat-docker" && docker compose exec -T front sh -c 'find storage/logs -name "*.log" -mtime +14 -print -delete | wc -l' 2>/dev/null | sed 's/^/SeAT: removed /') || true
        after=$(df --output=avail -BM / | tail -1 | tr -dc '0-9')
        echo "== Freed about $(( (after - before) / 1024 )) GB"
        df -h / | tail -1
        ;;
    update-gate)
        # Only fetches the newest scripts (this file included): no build, nothing restarts.
        cd "$REPO" && git pull --ff-only && git log --oneline -1
        ;;
    tracking-check)
        # 1 Jan: why a member's pilots aren't on the map. No names, systems or ships (public log): accounts
        # are letters in a random order; the one asked about is found by a hash of a pilot's name.
        cd "$STACK"
        "${C[@]}" exec -T app php artisan tinker --execute="
            \$scopes = [NicolasKion\Esi\Enums\EsiScope::ReadOnlineStatus, NicolasKion\Esi\Enums\EsiScope::ReadShip, NicolasKion\Esi\Enums\EsiScope::ReadLocations];
            \$ago = fn (\$at) => \$at === null ? 'never' : (int) Illuminate\Support\Carbon::parse(\$at)->diffInMinutes(now(), true).' min ago';
            \$asked = '2b4ae08539';
            \$letter = 'A';
            foreach (App\Models\User::query()->whereHas('mapUserSettings', fn (\$q) => \$q->where('tracking_allowed', true))->get()->shuffle() as \$user) {
                \$pilots = App\Models\Character::query()->where('user_id', \$user->id)->with(['characterStatus', 'esiTokens.esiScopes'])->get();
                \$mark = \$pilots->contains(fn (\$c) => str_starts_with(sha1(\$c->name), \$asked)) ? ' <== asked about' : '';
                \$can = App\Models\Character::query()->where('user_id', \$user->id)->hasTokenWithTrackingScopes()->pluck('id');
                echo 'Account ', \$letter++, ': ', \$pilots->count(), ' pilots, active ', \$ago(\$user->last_active_at), ', tracking on for ', \$user->mapUserSettings->where('tracking_allowed', true)->where('is_tracking', true)->count(), ' map(s)', \$mark, PHP_EOL;
                echo '   login with location + ship + online: ', \$can->count(), ', any login: ', \$pilots->filter(fn (\$c) => \$c->esiTokens->isNotEmpty())->count(), ', on the map now: ', \$pilots->filter(fn (\$c) => \$c->characterStatus?->is_online && \$can->contains(\$c->id))->count(), PHP_EOL;
                if (\$mark === '') { continue; }
                foreach (\$pilots->values() as \$i => \$c) {
                    \$st = \$c->characterStatus; \$tk = \$c->esiTokens->sortByDesc('expires_at')->first();
                    echo '   pilot ', \$i + 1, ': login ', \$tk === null ? 'NONE' : (\$can->contains(\$c->id) ? 'ok' : 'without the needed permissions'), \$tk === null ? '' : (\$tk->expires_at?->isPast() ? ', ran out '.\$ago(\$tk->expires_at) : ', fresh'), ' | online: ', \$st === null ? 'no status row' : (\$st->is_online ? 'yes' : 'no'), ', asked ', \$ago(\$st?->online_last_checked_at), ', last online ', \$ago(\$st?->last_online_at), ' | app saw a jump ', \$ago(\$st?->app_location_at), PHP_EOL;
                }
            }
        " 2>&1 | cut -c1-260
        ;;
    mapper-timing)
        # Patch 54: how long ESI location rounds take, when jumps were noticed (ESI or the app's
        # chat logs), and the queue's backlog. Character ids and seconds only.
        cd "$STACK"
        echo "== Containers"
        docker ps --format '{{.Names}}\t{{.Status}}' | grep -iE 'wormhole|app|queue|worker|scheduler|reverb' || true
        "${C[@]}" exec -T app php artisan tinker --execute="
            echo '== Queue: '.config('queue.default').(config('queue.default') === 'database' ? ', waiting jobs: '.DB::table('jobs')->count() : '').PHP_EOL;
            echo '== Location rounds (newest last)'.PHP_EOL.implode(PHP_EOL, array_slice(App\Support\LocationTiming::lines(App\Support\LocationTiming::ROUNDS), -15)).PHP_EOL;
            echo '== Jumps noticed (newest last)'.PHP_EOL.implode(PHP_EOL, array_slice(App\Support\LocationTiming::lines(App\Support\LocationTiming::MOVES), -25)).PHP_EOL;
        " 2>&1 | cut -c1-200
        ;;
    mapper-sde)
        # How new the mapper's EVE data is (renamed systems, ship masses, new gates). Reads only.
        cd "$STACK"
        echo "== How the image gets it"
        grep -rnE "sde|static-data" dockerfiles docker-compose*.yml 2>/dev/null | cut -c1-200 | head -20
        "${C[@]}" exec -T app sh -c 'ls -la --time-style=long-iso resources/static 2>/dev/null | head; find storage -maxdepth 5 -iname "_sde.jsonl" -exec cat {} \; 2>/dev/null | head -3; find storage -maxdepth 5 -name "types.jsonl" -exec ls -la --time-style=long-iso {} \;' || true
        "${C[@]}" exec -T app sh -c 'for n in Arzad Starkman; do echo "map files: $n $(grep -oE "\"$n\"" resources/static/solarsystems.json | wc -l)"; done'
        "${C[@]}" exec -T app php artisan tinker --execute="
            foreach (DB::table('types')->whereIn('name', ['Vargur', 'Paladin', 'Golem', 'Kronos', 'Naglfar', 'Naglfar Fleet Issue', 'Devoter', 'Claymore', 'Oracle Navy Issue'])->get(['id', 'name', 'mass', 'updated_at']) as \$t) { echo \$t->id.' '.\$t->name.' '.number_format((float) \$t->mass).' '.\$t->updated_at.PHP_EOL; }
            foreach (DB::table('solarsystems')->whereIn('name', ['Arzad', 'Starkman', 'Renyn', 'Jufvitte', 'Ienakkamon', 'T-LIWS'])->get(['id', 'name']) as \$s) { echo \$s->id.' '.\$s->name.PHP_EOL; }
            echo 'types '.DB::table('types')->count().', systems '.DB::table('solarsystems')->count().PHP_EOL;
        " 2>&1 | cut -c1-200
        ;;
    mapper-sde-update)
        # EVE's newest static data into the mapper's database (renames, new ships, masses, gates).
        # Backup first; rows are added or updated, never removed. The mapper stays up. The map's own
        # search and route files come with the image (deploy-mapper).
        [ "$(df --output=avail -BG / | tail -1 | tr -dc '0-9')" -ge 5 ] || { echo "!! Less than 5 GB free: not started."; exit 1; }
        bash "$REPO/devilsrage/backup.sh" >/dev/null && ls -lt --time-style=+%Y-%m-%dT%H:%M "$HOME/backups/nightly" | awk 'NR==2 {print "== Backup:", $6, $5, $7}'
        cd "$STACK"
        "${C[@]}" exec -T app php artisan sde:download --no-interaction 2>&1 | grep -iE 'build|success|fail|error' | tail -5
        "${C[@]}" exec -T app php -d memory_limit=1G artisan sde:seed --no-interaction 2>&1 | tail -40 | cut -c1-160
        "${C[@]}" exec -T app sh -c 'rm -f storage/app/private/sde/sde.zip'
        df -h / | tail -1
        ;;
    deploy-seat)
        bash "$REPO/devilsrage/seat/deploy.sh"
        ;;
    seat-sde)
        # Adds missing ships/items to SeAT's static data (character sheets 500 "Undefined array key").
        bash "$REPO/devilsrage/seat/sde-add-missing.sh" --apply
        ;;
    app-admins)
        echo "== APP_ADMIN_CHARACTER_IDS as the mapper sees it"
        cd "$STACK" && "${C[@]}" exec -T app php artisan tinker --execute="echo json_encode(config('access.app_admin_character_ids')), PHP_EOL;"
        echo "== Lines in .env (count): $(grep -c '^APP_ADMIN_CHARACTER_IDS=' "$STACK/.env" || true)"
        ;;
    restart-mapper)
        cd "$STACK" && "${C[@]}" up -d --force-recreate app scheduler
        ;;
    *)
        echo "!! Unknown action: $ACTION"
        echo "   Allowed: mapper-build-info, mapper-shrink-killmails, seat-asset-routes, disk-detail, status, capacity, deploy-cameras, cameras-check, deploy-mapper, deploy-mapper-offline, deploy-seat, app-admins, restart-mapper, seat-errors, mapper-errors, mapper-timing, tracking-check, seat-trace, mapper-trace, update-gate, seat-sde, seat-srp-check, backup-check, seat-failed-jobs, mapper-migrations, seat-pi-pins, mapper-sde, mapper-sde-update"
        exit 2
        ;;
esac
echo "== Done"
