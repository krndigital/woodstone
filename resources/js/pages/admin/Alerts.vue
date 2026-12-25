<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { BellRing, Play, Trash2, Upload } from '@lucide/vue';
import { ref } from 'vue';
import AlertsController from '@/actions/App/Http/Controllers/Admin/AlertsController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { configureRings, ring, unlockSound } from '@/lib/ring';
import { edit as alertsEdit } from '@/routes/admin/alerts';

type AlertEvent = { key: string; label: string; url: string | null };

const props = defineProps<{
    settings: {
        guest_ordering: boolean;
        guest_call_any_status: boolean;
        ring_volume: number;
    };
    events: AlertEvent[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Alerts & ringtones', href: alertsEdit() }],
    },
});

const form = useForm({ ...props.settings });
function save(): void {
    form.submit(AlertsController.update(), { preserveScroll: true });
}

const uploadError = ref<string | null>(null);
const uploading = ref<string | null>(null);
function upload(key: string, e: Event): void {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    uploadError.value = null;
    router.post(
        AlertsController.uploadRingtone().url,
        { event: key, file },
        {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => (uploading.value = key),
            onFinish: () => {
                uploading.value = null;
                input.value = '';
            },
            onError: (errors) => {
                uploadError.value =
                    errors.file ?? errors.event ?? 'Upload failed.';
            },
        },
    );
}
function remove(key: string): void {
    router.delete(AlertsController.removeRingtone(key).url, {
        preserveScroll: true,
    });
}

// Plays exactly what staff will hear: the uploaded file, or the built-in tone.
const TEST: Record<string, [string, string]> = {
    table: ['waiter', 'table'],
    cabin: ['waiter', 'cabin'],
    order: ['order', 'table'],
    bill: ['bill', 'table'],
    ping: ['ping', 'table'],
};
function test(ev: AlertEvent): void {
    unlockSound();
    configureRings({
        urls: Object.fromEntries(
            props.events
                .filter((x) => x.url)
                .map((x) => [x.key, x.url as string]),
        ),
        volume: form.ring_volume,
    });
    const [type, place] = TEST[ev.key] ?? ['waiter', 'table'];
    ring(type, 1, place);
}
</script>

<template>
    <Head title="Alerts & ringtones" />
    <div class="flex max-w-4xl flex-col gap-6 p-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">
                Alerts &amp; ringtones
            </h1>
            <p class="text-sm text-muted-foreground">
                What guests can do from the table QR, how loud the ring is, and
                which sound each alert plays on staff devices.
            </p>
        </div>

        <form
            class="flex flex-col gap-4 rounded-xl border p-5"
            @submit.prevent="save"
        >
            <h2 class="font-bold">Guest QR</h2>
            <label class="flex items-start gap-3 text-sm">
                <input
                    v-model="form.guest_ordering"
                    type="checkbox"
                    class="mt-0.5 size-5"
                />
                <span
                    ><b>Guests can order from the QR menu</b><br /><span
                        class="text-muted-foreground"
                        >Guests tap Add on items and Send order. Staff accept it
                        before it goes to the kitchen.</span
                    ></span
                >
            </label>
            <label class="flex items-start gap-3 text-sm">
                <input
                    v-model="form.guest_call_any_status"
                    type="checkbox"
                    class="mt-0.5 size-5"
                />
                <span
                    ><b>Guests can call staff from a free table or cabin</b
                    ><br /><span class="text-muted-foreground"
                        >Off = calling works only after the table is opened on
                        the POS.</span
                    ></span
                >
            </label>
            <div class="grid max-w-sm grid-cols-1 gap-2">
                <Label for="vol">Ring volume: {{ form.ring_volume }}%</Label>
                <input
                    id="vol"
                    v-model.number="form.ring_volume"
                    type="range"
                    min="10"
                    max="100"
                    step="5"
                />
                <InputError :message="form.errors.ring_volume" />
            </div>
            <div>
                <Button
                    type="submit"
                    class="h-11 px-6"
                    :disabled="form.processing"
                    >Save</Button
                >
            </div>
        </form>

        <section class="flex flex-col gap-3 rounded-xl border p-5">
            <h2 class="font-bold">Ringtones</h2>
            <p class="text-sm text-muted-foreground">
                Upload an MP3, WAV, OGG or M4A (up to 2 MB, a few seconds long
                works best). No upload = the built-in tone. Tap
                <b>Play</b> to hear exactly what staff will hear.
            </p>
            <div
                v-for="ev in events"
                :key="ev.key"
                class="flex flex-wrap items-center gap-3 border-t pt-3"
            >
                <BellRing class="size-5 text-orange-600" />
                <div class="min-w-48 flex-1">
                    <div class="font-semibold">{{ ev.label }}</div>
                    <div class="text-xs text-muted-foreground">
                        {{ ev.url ? 'Your uploaded sound' : 'Built-in tone' }}
                    </div>
                </div>
                <button
                    type="button"
                    class="flex h-9 items-center gap-1 rounded-md border px-3 text-sm font-semibold"
                    @click="test(ev)"
                >
                    <Play class="size-4" /> Play
                </button>
                <label
                    class="flex h-9 cursor-pointer items-center gap-1 rounded-md border px-3 text-sm font-semibold"
                >
                    <Upload class="size-4" />
                    {{ uploading === ev.key ? 'Uploading…' : 'Upload' }}
                    <input
                        type="file"
                        accept="audio/mpeg,audio/mp3,audio/wav,audio/ogg,audio/mp4,audio/x-m4a,.mp3,.wav,.ogg,.m4a"
                        class="hidden"
                        @change="upload(ev.key, $event)"
                    />
                </label>
                <button
                    v-if="ev.url"
                    type="button"
                    class="flex h-9 items-center gap-1 rounded-md border px-3 text-sm text-red-600"
                    aria-label="Use the built-in tone again"
                    @click="remove(ev.key)"
                >
                    <Trash2 class="size-4" />
                </button>
            </div>
            <InputError :message="uploadError ?? undefined" />
        </section>
    </div>
</template>
