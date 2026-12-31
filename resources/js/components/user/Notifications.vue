<script setup lang="ts">
import SignatureToasts from '@/components/user/SignatureToasts.vue';
import { Toaster } from '@/components/ui/sonner';
import { useNotifications } from '@/composables/useNotifications';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import 'vue-sonner/style.css';

useNotifications();

/** 31 Dec (Tsa): on a map they came up over its toolbar and the signature list. Now under the toolbar, left of the pilots. */
const page = usePage();
const onMap = computed(() => page.component === 'maps/ShowMap');
</script>

<template>
    <Toaster v-if="onMap" position="top-left" :offset="{ top: '52px', left: 'max(8px, calc(50% - 600px))' }" />
    <Toaster v-else position="top-center" />
    <!-- Patch 21: signature popups in their own column, just right of these -->
    <SignatureToasts :on-map="onMap" />
</template>

<style scoped></style>
