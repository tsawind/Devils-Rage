<script setup lang="ts">
import { AllianceLogo, CharacterImage, CorporationLogo } from '@/components/images';
import { ROLE_LABELS, rolesText, sortPilots, type TLocalScan } from '@/lib/localList';
import { computed, ref } from 'vue';

/** 31 Dec: who was in Local: by group, then each pilot with what it was last seen flying. */
const { scan, short = false } = defineProps<{ scan: TLocalScan; /** Groups only (the intel log). */ short?: boolean }>();

const picked = ref<string | null>(null);
const keyOf = (type: string, id: number) => `${type}:${id}`;
const pilots = computed(() =>
    sortPilots(scan.pilots).filter((pilot) => !picked.value || picked.value === (pilot.alliance_id ? keyOf('alliance', pilot.alliance_id) : keyOf('corporation', pilot.corporation_id))),
);

function ago(iso: string): string {
    const hours = Math.max(0, (Date.now() - Date.parse(iso)) / 3_600_000);
    return hours < 1 ? `${Math.round(hours * 60)} min ago` : hours < 48 ? `${Math.round(hours)} h ago` : `${Math.round(hours / 24)} d ago`;
}
const ROLE_CLASSES: Record<string, string> = {
    capital: 'bg-red-900/70 text-red-100',
    'black ops': 'bg-violet-900/70 text-violet-100',
    tackle: 'bg-amber-900/70 text-amber-100',
    cloaky: 'bg-sky-900/60 text-sky-100',
    logi: 'bg-green-900/60 text-green-100',
};
</script>

<template>
    <div class="flex min-w-0 flex-col gap-3 text-xs">
        <p v-if="scan.change && (scan.change.came.length || scan.change.went.length)">
            <span class="text-muted-foreground">Since the list {{ ago(scan.change.since) }}: </span>
            <span v-if="scan.change.came.length" class="text-red-300">+ {{ scan.change.came.slice(0, 8).join(', ') }}<template v-if="scan.change.came.length > 8"> and {{ scan.change.came.length - 8 }} more</template></span>
            <template v-if="scan.change.came.length && scan.change.went.length"> · </template>
            <span v-if="scan.change.went.length" class="text-sky-300">− {{ scan.change.went.slice(0, 8).join(', ') }}<template v-if="scan.change.went.length > 8"> and {{ scan.change.went.length - 8 }} more</template></span>
        </p>

        <div class="flex flex-col gap-1">
            <component
                :is="short ? 'div' : 'button'"
                v-for="group in short ? scan.groups.slice(0, 5) : scan.groups"
                :key="keyOf(group.type, group.id)"
                :type="short ? undefined : 'button'"
                :aria-pressed="short ? undefined : picked === keyOf(group.type, group.id)"
                class="flex flex-wrap items-center gap-2 rounded-md border px-2 py-1 text-left"
                :class="[picked === keyOf(group.type, group.id) ? 'border-red-700 bg-red-950/40' : 'border-border bg-muted/30', short ? '' : 'hover:bg-muted/60']"
                @click="!short && (picked = picked === keyOf(group.type, group.id) ? null : keyOf(group.type, group.id))"
            >
                <b class="w-6 text-right text-sm tabular-nums">{{ group.count }}</b>
                <AllianceLogo v-if="group.type === 'alliance'" :alliance_id="group.id" :alliance_name="group.name" :size="32" class="size-5 shrink-0 rounded" />
                <CorporationLogo v-else :corporation_id="group.id" :corporation_name="group.name" :size="32" class="size-5 shrink-0 rounded" />
                <span class="font-semibold">{{ group.name }}</span>
                <span v-if="group.farm" class="rounded bg-violet-950 px-1.5 text-[11px] font-semibold text-violet-200">{{ group.farm }}</span>
                <span v-if="group.structures.length" class="rounded bg-red-950 px-1.5 text-[11px] font-semibold text-red-200">lives here: {{ group.structures.slice(0, 2).join(', ') }}</span>
                <span v-if="rolesText(group.roles)" class="text-muted-foreground">flew {{ rolesText(group.roles) }}</span>
            </component>
            <p v-if="!scan.groups.length" class="text-muted-foreground">{{ scan.ours ? 'Only our own pilots.' : 'Nobody.' }}</p>
        </div>

        <div v-if="!short && scan.pilots.length" class="flex max-h-[50vh] flex-col overflow-y-auto rounded-md border border-border">
            <div v-for="pilot in pilots" :key="pilot.id" class="grid grid-cols-[1.5rem_minmax(8rem,1fr)_minmax(0,2fr)] items-center gap-2 border-b border-border/40 px-2 py-1 last:border-b-0">
                <CharacterImage :character_id="pilot.id" :character_name="pilot.name" :size="32" class="size-6 rounded" />
                <div class="min-w-0">
                    <a :href="`https://zkillboard.com/character/${pilot.id}/`" target="_blank" rel="noopener" class="block truncate font-semibold hover:underline">{{ pilot.name }}</a>
                    <span class="block truncate text-[11px] text-muted-foreground">{{ pilot.corporation ?? 'corp unknown' }}</span>
                </div>
                <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5">
                    <span v-for="role in pilot.roles" :key="role" class="rounded px-1.5 text-[11px] font-semibold" :class="ROLE_CLASSES[role]">{{ ROLE_LABELS[role] ?? role }}</span>
                    <span v-if="pilot.ships.length">{{ pilot.ships.map((ship) => `${ship.name}${ship.count > 1 ? ` ×${ship.count}` : ''}`).join(', ') }}</span>
                    <span v-else class="text-muted-foreground">no kills lately</span>
                    <span v-if="pilot.last_at" class="text-muted-foreground">{{ ago(pilot.last_at) }}</span>
                    <span v-if="pilot.here" class="text-amber-300">fought in {{ pilot.here }}</span>
                </div>
            </div>
        </div>
        <p v-if="!short" class="text-[11px] text-muted-foreground">
            Ships are from the kills each pilot was on that the mapper has. No kills lately doesn't mean harmless.
            <template v-if="scan.unknown.length"> EVE doesn't know: {{ scan.unknown.slice(0, 5).join(', ') }}.</template>
        </p>
    </div>
</template>
