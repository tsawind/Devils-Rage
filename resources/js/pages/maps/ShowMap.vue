<script setup lang="ts">
import Audits from '@/components/audits/Audits.vue';
import NavigationPanel from '@/components/autopilot/NavigationPanel.vue';
import MapCharacters from '@/components/characters/MapCharacters.vue';
import EveScoutConnections from '@/components/eve-scout/EveScoutConnections.vue';
import LayoutEditorToolbar from '@/components/layout/LayoutEditorToolbar.vue';
import MapKillmails from '@/components/map-killmails/MapKillmails.vue';
import MapSkyhooks from '@/components/map-skyhooks/MapSkyhooks.vue';
import CommandPalette from '@/components/map/CommandPalette.vue';
import MapFloatingBar from '@/components/map/MapFloatingBar.vue';
import MapIntroduction from '@/components/map/MapIntroduction.vue';
import MapStatusBar from '@/components/map/MapStatusBar.vue';
import ShipHistory from '@/components/ship-history/ShipHistory.vue';
import FleetWindow from '@/components/fleet/FleetWindow.vue';
import GuestNameDialog from '@/components/map/GuestNameDialog.vue';
import PopOutWindow from '@/components/popout/PopOutWindow.vue';
import Signatures from '@/components/signatures/Signatures.vue';
import SignaturesEmptyState from '@/components/signatures/SignaturesEmptyState.vue';
import SolarsystemDetails from '@/components/solarsystem/SolarsystemDetails.vue';
import SystemInfo from '@/components/solarsystem/SystemInfo.vue';
import SystemInfoEmptyState from '@/components/solarsystem/SystemInfoEmptyState.vue';
import ThreatAnalysis from '@/components/threat-analysis/ThreatAnalysis.vue';
import RemoteDialogs from '@/components/ui/dialog/RemoteDialogs.vue';
import { useDisableTextSelection } from '@/composables/useDisableTextSelection';
import { pulseKill } from '@/composables/useKillPulses';
import { useLocalCopy } from '@/composables/useLocalCopy';
import { useMapCopy } from '@/composables/useMapCopy';
import { useMapBackground } from '@/composables/useMapBackground';
import { useMapEffects } from '@/composables/useMapEffects';
import { getMapChannelName, getUserChannelName } from '@/const/channels';
import { CameraActivityEvent, CameraClientsChangedEvent, CamerasChangedEvent, IntelChangedEvent, KillmailReceivedEvent, KnownHomeConnectedEvent } from '@/const/events';
import CameraPreview from '@/components/cameras/CameraPreview.vue';
import JumpCard from '@/components/cameras/JumpCard.vue';
import useUser from '@/composables/useUser';
import { refreshCameraClients, useCameraClients } from '@/composables/useCameraClients';
import { noteActivity, refreshCamerasSoon, startCameraFeed, stopCameraFeed, type TCameraActivityBroadcast } from '@/composables/useCameras';
import { startWatchBoard, stopWatchBoard, refreshWatchBoardSoon } from '@/composables/useWatchBoard';
import { playActivationTone } from '@/lib/rageSound';
import { playNotice } from '@/lib/rageSound';
import { forgetMutedSystems, isSystemMuted } from '@/lib/mutedSystems';
import { tryUseMapStore } from '@/map/store/mapStore';
import { toast } from 'vue-sonner';
import { useMapLayout } from '@/composables/useMapLayout';
import { useOnClient } from '@/composables/useOnClient';
import { useMapPresence } from '@/composables/useMapPresence';
import usePermission from '@/composables/usePermission';
import { useRallyRoute } from '@/composables/useRallyRoute';
import { useStaticSolarsystems } from '@/composables/useStaticSolarsystems';
import AppLayout from '@/layouts/AppLayout.vue';
import SeoHead from '@/layouts/SeoHead.vue';
import { useIsMapGestureActive } from '@/map/api';
import MapRoot from '@/map/components/MapRoot.vue';
import { TMap, TResolvedMapNavigation, TResolvedSelectedMapSolarsystem, TShowMapProps } from '@/pages/maps/index';
import { router, usePage } from '@inertiajs/vue3';
import { echo, useConnectionStatus, useEcho } from '@laravel/echo-vue';
import { GridItem, GridLayout } from 'grid-layout-plus';
import { computed, onBeforeUnmount, provide, ref, watch } from 'vue';

const {
    map,
    selected_map_solarsystem,
    map_killmails,

    map_navigation,
    map_user_settings,
    ignored_systems,
    map_characters,
    eve_scout_connections,
    threat_analysis,
    map_skyhooks,
} = defineProps<TShowMapProps>();

const { isViewer } = usePermission();
// Patch 23: both top bars can fold away for more map.
const page = usePage();

const { resolveSolarsystem } = useStaticSolarsystems();

const resolvedMap = computed<TMap>(() => {
    const solarsystems = map.map_solarsystems?.map((mapSolarsystem) => {
        const resolvedSolarsystem = resolveSolarsystem(mapSolarsystem.solarsystem_id);

        return {
            ...mapSolarsystem,
            solarsystem: resolvedSolarsystem,
        };
    });

    return {
        ...map,
        map_solarsystems: solarsystems ?? map.map_solarsystems,
    };
});

// Initialize rally route calculation
useRallyRoute();

const resolvedSelectedSolarsystem = computed<TResolvedSelectedMapSolarsystem | null>(() => {
    if (!selected_map_solarsystem) {
        return null;
    }

    const resolvedSolarsystem = resolveSolarsystem(selected_map_solarsystem.solarsystem_id);

    return {
        ...selected_map_solarsystem,
        solarsystem: resolvedSolarsystem,
    };
});

const resolvedMapNavigation = computed<TResolvedMapNavigation | null>(() => {
    if (!map_navigation) {
        return null;
    }

    const destinations = map_navigation.destinations.map((destination) => {
        const resolvedSolarsystem = resolveSolarsystem(destination.solarsystem_id);

        return {
            ...destination,
            solarsystem: resolvedSolarsystem,
        };
    });

    return {
        destinations,
    };
});

// Cards unavailable due to permissions (not rendered, should not reserve layout space)
const unavailableCards = computed(() => {
    const cards: string[] = [];
    if (isViewer.value) {
        cards.push('solarsystem', 'audits', 'ship-history', 'fleet');
    }
    if (!map_characters) {
        cards.push('characters');
    }
    return cards;
});

// Initialize layout management with reactive getter
const layout = useMapLayout(
    () => map_user_settings,
    () => map.slug,
    unavailableCards,
);

// Provide layout state for MapPanelHeader hide buttons
provide('layoutEditMode', () => layout.isEditMode.value);
provide('layoutHideCard', layout.hideCard);

// Helper function to get layout item props
const getLayoutItem = (id: string) => {
    return computed(() => {
        const item = layout.currentLayoutItems.value.find((i) => i.i === id);
        const base = item || { x: 0, y: 0, w: 1, h: 1, i: id };
        return { ...base, maxW: layout.currentLayoutCols.value - base.x };
    });
};

// Get user scopes from auth data
const userScopes = computed(() => {
    const user = page.props.auth?.user;
    if (!user?.active_character?.esi_scopes) return [];
    return user.active_character.esi_scopes;
});

// Patch 26: a new killmail flashes its system on the map (even with the Killmails card hidden).
// Patch 37: the background can run full screen, under the side windows (which turn see-through).
const { backgroundImageUrl: fullScreenSourceUrl } = useMapBackground();
const { effects: mapEffects } = useMapEffects();
const fullScreenBackgroundUrl = computed(() => (mapEffects.value.fullScreenBackground ? fullScreenSourceUrl.value : ''));
const fullScreenBackgroundStyle = computed((): Record<string, string> => {
    const url = fullScreenBackgroundUrl.value;
    if (!url) return {};
    const style: Record<string, string> = {};
    style.backgroundImage = `url(${url})`;
    style.backgroundSize = 'cover';
    style.backgroundPosition = 'center center';
    style.backgroundAttachment = 'fixed';
    style['--panel-solidity'] = String(mapEffects.value.panelSolidity);
    return style;
});

// Patch 37: check in as "has the map open" (viewer links too); managers fetch the list.
const { canManageAccess: presenceManager } = usePermission();
useMapPresence(map.slug, () => presenceManager.value);

// Patch 37: the event now carries the kill's system and ship (it carried nothing, so the flash never fired).
useOnClient(() =>
    useEcho<{
        killmail: {
            id?: number;
            solarsystem_id: number;
            ship_name: string | null;
            is_capital: boolean;
            value: number | null;
            highsec?: boolean;
            victim_corporation?: string | null;
            victim_alliance?: string | null;
            attackers?: number;
            final_blow_corporation?: string | null;
        } | null;
    }>(
        getMapChannelName(map.id),
        KillmailReceivedEvent,
        (event) => {
            // Patch 39: high-sec kills still flash, but make no sound.
            if (event.killmail)
                pulseKill(
                    event.killmail.solarsystem_id,
                    Date.now(),
                    {
                        ship: event.killmail.ship_name,
                        capital: event.killmail.is_capital,
                        value: event.killmail.value,
                        // Patch 54: hover details and the zKillboard link on the map's kill marker.
                        id: event.killmail.id ?? null,
                        victimCorporation: event.killmail.victim_corporation ?? null,
                        victimAlliance: event.killmail.victim_alliance ?? null,
                        attackers: event.killmail.attackers ?? null,
                        finalBlowCorporation: event.killmail.final_blow_corporation ?? null,
                    },
                    event.killmail.highsec || killMuted(event.killmail.solarsystem_id) ? { sound: false } : {},
                );
        },
    ),
);

// Patch 45: kill sounds muted on a system (right-click → Mute kill sounds); unmuted when it leaves the map.
function killMuted(solarsystemId: number): boolean {
    const store = tryUseMapStore();
    if (!store) return false;
    for (const system of store.systems.values()) if (system.solarsystem_id === solarsystemId) return isSystemMuted(system.id);
    return false;
}
watch(
    () => [...(tryUseMapStore()?.systems.keys() ?? [])],
    (now, before) => {
        if (!before?.length || !now.length) return;
        const still = new Set(now);
        forgetMutedSystems(before.filter((id) => !still.has(id)));
    },
);

// 31 Dec: a copy of the map on this PC, for when the mapper is away.
useOnClient(() => useMapCopy());
useOnClient(() => useLocalCopy());

const cameraUser = useUser();
// Patch 62: cameras. A camera that sees a hole activate pops a purple Activation on its pipe
// (60 s jump-cloak countdown) for everyone, with a soft tone.
useOnClient(() => {
    startCameraFeed(map.id, map.slug);
    onBeforeUnmount(stopCameraFeed);
    // 28 Dec: structure timers (with a warning before they end) and the latest D-scans.
    startWatchBoard(map.slug, () => mapEffects.value.sounds);
    onBeforeUnmount(stopWatchBoard);
    useEcho(getMapChannelName(map.id), IntelChangedEvent, () => refreshWatchBoardSoon());
    useEcho(getMapChannelName(map.id), CamerasChangedEvent, () => refreshCamerasSoon());
    useEcho<TCameraActivityBroadcast>(getMapChannelName(map.id), CameraActivityEvent, (event) => {
        noteActivity(event);
        // Patch 62f: watch areas on the probe scanner and local: a short notice for arrivals.
        if (event.kind === 'scan_new') toast.info(`👁 ${event.camera_name}: new probe scanner result`, { duration: 8000 });
        if (event.kind === 'local_in') toast.warning(`👁 ${event.camera_name}: someone entered local`, { duration: 10_000 });
        if (event.kind === 'activation' && mapEffects.value.sounds) playActivationTone();
    });
    // Patch 62k: your share window's clients (pilot tabs and the hole watcher run them).
    const me = cameraUser.value?.id;
    if (me) {
        useCameraClients(map.slug);
        useEcho<{ map_id: number }>(getUserChannelName(me), CameraClientsChangedEvent, (event) => {
            if (event.map_id === map.id) void refreshCameraClients();
        });
    }
});

// Patch 43: a system marked as someone's home was connected: a notice that stays, and a sound.
useOnClient(() =>
    useEcho<{ home_of: string; system_name: string; alias: string | null; way: string | null }>(getMapChannelName(map.id), KnownHomeConnectedEvent, (event) => {
        toast.warning(`🏠 Home of ${event.home_of} is connected`, {
            description: [`${event.alias ? `${event.alias} · ` : ''}${event.system_name}`, event.way].filter(Boolean).join(' — '),
            duration: Infinity,
            closeButton: true,
        });
        if (mapEffects.value.sounds) playNotice(`Home of ${event.home_of} is connected.`);
    }),
);

// Patch 39: when the live connection is down (or never came up), refresh the map every ~20 s
// so a viewer still sees new systems, pipes and the rally point.
useOnClient(() => {
    const status = useConnectionStatus();
    const timer = setInterval(() => {
        if (status.value === 'connected' || document.visibilityState !== 'visible') return;
        router.reload({ only: ['map', 'map_characters'] });
    }, 20_000);
    onBeforeUnmount(() => clearInterval(timer));
});

useOnClient(() =>
    router.on('before', (event) => {
        const id = echo().socketId();
        if (!id) return;
        event.detail.visit.headers['X-Socket-ID'] = id;
    }),
);

// Prevent text selection while in edit mode or while dragging a node / new connection
// (drag events fire too late to prevent it reactively)
const isMapGestureActive = useIsMapGestureActive();
useDisableTextSelection(() => layout.isEditMode.value || isMapGestureActive.value);

const isDragging = ref(false);
const isResizing = ref(false);

const handleDragStart = () => {
    isDragging.value = true;
};

const handleDragEnd = () => {
    isDragging.value = false;
};

const handleResizeStart = () => {
    isResizing.value = true;
};

const handleResizeEnd = () => {
    isResizing.value = false;
};
</script>

<template>
    <!-- Patch 41: the map page has one slim bar (MapStatusBar); the site header is gone here -->
    <AppLayout hide-header>
        <SeoHead
            :title="map.name"
            :description="`Explore the ${map.name} wormhole mapping network. Navigate dangerous wormhole space with real-time intel, signature tracking, and collaborative mapping tools.`"
            keywords="wormhole map, eve online navigation, wormhole signatures, space exploration, real-time intel"
        />

        <!-- Introduction Modal -->
        <MapIntroduction
            :mapUserSettings="map_user_settings"
            :userScopes="userScopes"
            :isVisible="!map_user_settings.introduction_confirmed_at && !isViewer"
            :mapSlug="map.slug"
        />

        <!-- Status Bar -->
        <MapStatusBar
            :map="resolvedMap"
            :map_user_settings="map_user_settings"
            :layout="layout"
            :map_navigation="resolvedMapNavigation"
            :map_characters="map_characters ?? null"
            :selected_map_solarsystem="resolvedSelectedSolarsystem"
            :ignored_systems="ignored_systems"
        />

        <!-- Command Palette (Cmd/Ctrl+K) -->
        <CommandPalette />

        <!-- Grid Layout Container -->
        <GridLayout
            :ref="layout.gridLayoutRef"
            :class="['overflow-x-clip', fullScreenBackgroundUrl ? 'map-fullscreen-bg map-bg-image' : '']"
            :style="{ ...(layout.isEditMode.value ? { minHeight: '4000px' } : {}), ...fullScreenBackgroundStyle }"
            :layout="layout.currentLayoutItems.value"
            :col-num="layout.currentLayoutCols.value"
            :row-height="layout.currentLayoutRowHeight.value"
            :is-draggable="layout.isEditMode.value"
            :is-resizable="layout.isEditMode.value"
            :vertical-compact="true"
            :use-css-transforms="true"
            :margin="[0, 0]"
            @layout-updated="layout.updateLayout"
            @item-move="handleDragStart"
            @item-moved="handleDragEnd"
            @item-resize="handleResizeStart"
            @item-resized="handleResizeEnd"
        >
            <!-- Map Section -->
            <GridItem v-bind="getLayoutItem('map').value" @resize="handleResizeStart" @resized="handleResizeEnd">
                <div class="relative h-full w-full">
                    <MapRoot :map="resolvedMap" :config="config" />
                    <MapFloatingBar />
                </div>
            </GridItem>

            <!-- System Info Section -->
            <GridItem @resize="handleResizeStart" @resized="handleResizeEnd" v-bind="getLayoutItem('system-info').value">
                <SystemInfo v-if="resolvedSelectedSolarsystem" :map_solarsystem="resolvedSelectedSolarsystem" />
                <SystemInfoEmptyState v-else />
            </GridItem>

            <!-- Notes Section -->
            <GridItem @resize="handleResizeStart" @resized="handleResizeEnd" v-if="!isViewer" v-bind="getLayoutItem('solarsystem').value">
                <SolarsystemDetails v-if="resolvedSelectedSolarsystem" :map_solarsystem="resolvedSelectedSolarsystem" />
                <SignaturesEmptyState v-else />
            </GridItem>

            <!-- Signatures Section -->
            <GridItem @resize="handleResizeStart" @resized="handleResizeEnd" v-bind="getLayoutItem('signatures').value">
                <Signatures :map_solarsystem="resolvedSelectedSolarsystem" />
            </GridItem>

            <!-- Audits Section -->
            <GridItem
                v-if="!isViewer && !layout.isCardHidden('audits')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('audits').value"
            >
                <Audits :audits="resolvedSelectedSolarsystem?.audits ?? []" />
            </GridItem>

            <!-- Ship History Section -->
            <GridItem
                v-if="!isViewer && !layout.isCardHidden('ship-history')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('ship-history').value"
            >
                <ShipHistory />
            </GridItem>

            <!-- Patch 37: the Fleet window (wings, squads, masses, rolling plans) -->
            <GridItem
                v-if="!isViewer && $page.props.auth?.user && !layout.isCardHidden('fleet')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('fleet').value"
            >
                <FleetWindow :map-slug="map.slug" />
            </GridItem>

            <!-- Map Characters Section -->
            <GridItem
                v-if="map_characters && !layout.isCardHidden('characters')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('characters').value"
            >
                <MapCharacters :map_characters :map="resolvedMap" :selected_map_solarsystem="resolvedSelectedSolarsystem" :ignored_systems />
            </GridItem>

            <!-- Killmails Section -->
            <GridItem
                v-if="!layout.isCardHidden('killmails')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('killmails').value"
            >
                <MapKillmails :map_killmails="map_killmails" :map_id="map.id" :map_slug="map.slug" :map_user_settings="map_user_settings" />
            </GridItem>

            <!-- Navigation Section -->
            <GridItem
                v-if="resolvedMapNavigation && !layout.isCardHidden('autopilot')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('autopilot').value"
            >
                <NavigationPanel
                    :map_navigation="resolvedMapNavigation"
                    :map="resolvedMap"
                    :selected_map_solarsystem="resolvedSelectedSolarsystem"
                    :map_characters="map_characters"
                    :ignored_systems
                />
            </GridItem>

            <!-- EVE Scout Connections Section -->
            <GridItem
                v-if="!layout.isCardHidden('eve-scout')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('eve-scout').value"
            >
                <EveScoutConnections :eve_scout_connections />
            </GridItem>

            <!-- Threat Analysis Section -->
            <GridItem
                v-if="!layout.isCardHidden('threat-analysis')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('threat-analysis').value"
            >
                <ThreatAnalysis :threat_analysis="threat_analysis" />
            </GridItem>

            <!-- Raidable Skyhooks Section -->
            <GridItem
                v-if="!layout.isCardHidden('skyhooks')"
                @resize="handleResizeStart"
                @resized="handleResizeEnd"
                v-bind="getLayoutItem('skyhooks').value"
            >
                <MapSkyhooks :map_skyhooks="map_skyhooks" />
            </GridItem>
        </GridLayout>
        <!-- Layout Edit Controls -->
        <LayoutEditorToolbar :layout="layout" />
        <!-- Patch 39: a guest names themselves once -->
        <GuestNameDialog />
        <RemoteDialogs />
        <!-- Patch 39: the scanner pop-out (drawn into its always-on-top window) -->
        <PopOutWindow :map="resolvedMap" :config="config" />
        <!-- Patch 62: a camera's little live window (from a 📹) -->
        <CameraPreview />
        <JumpCard />
    </AppLayout>
</template>
