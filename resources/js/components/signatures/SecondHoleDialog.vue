<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { secondHole } from '@/composables/signatures/secondHole';
import { computed } from 'vue';

/** 30 Dec: two holes to the same system, or one hole with a new ID? See secondHole. */
const ask = computed(() => secondHole.value);
const open = computed({
    get: () => ask.value !== null,
    set: (value: boolean) => {
        if (!value) secondHole.value = null;
    },
});

function choose(kind: 'second' | 'same'): void {
    const current = secondHole.value;
    secondHole.value = null;
    current?.[kind]();
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent v-if="ask" class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle class="font-display">{{ ask.other }} already goes to {{ ask.where }}</DialogTitle>
                <DialogDescription>
                    Is <b>{{ ask.hole }}</b> a second hole to the same system (a loop), or is it {{ ask.other }} with a new ID?
                </DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button variant="secondary" @click="choose('same')">Same hole, new ID</Button>
                <Button class="bg-violet-700 text-violet-50 hover:bg-violet-600" @click="choose('second')">Second hole (loop)</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
