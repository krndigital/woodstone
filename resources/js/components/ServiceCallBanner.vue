<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { BellRing, Check, ShoppingBag, X } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ServiceCallController from '@/actions/App/Http/Controllers/Guest/ServiceCallController';
import { usePermissions } from '@/composables/usePermissions';
import { rs } from '@/lib/money';
import { configureRings, notify, ring } from '@/lib/ring';

type Call = {
    id: number;
    table: string;
    place: 'table' | 'cabin';
    type: string;
    type_label: string;
    note: string | null;
    status: 'sent' | 'accepted';
    accepted_by: string | null;
    created_at: string | null;
    order: {
        id: number;
        note: string | null;
        lines: { name: string; quantity: number; price: string }[];
        total: string;
    } | null;
};

const { can } = usePermissions();
const page = usePage();
watch(
    () => page.props.alerts,
    (a) => configureRings(a),
    { immediate: true },
);
const calls = ref<Call[]>([]);
const now = ref(Date.now());
const hidden = ref(false);
const seen = new Set<number>();
let timer: ReturnType<typeof setInterval> | undefined;
const busy = ref<number | null>(null);
const error = ref<string | null>(null);
function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

async function load(): Promise<void> {
    try {
        const res = await fetch(ServiceCallController.pending().url, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        if (!res.ok) return;
        const data = (await res.json()) as { calls: Call[] };
        calls.value = data.calls;
        now.value = Date.now();
        data.calls.forEach((c) => {
            const age = c.created_at
                ? (Date.now() - new Date(c.created_at).getTime()) / 1000
                : 0;
            // A new call rings long and shows a phone notification; an unanswered one
            // rings again on every check (about every 15 s) until someone accepts it.
            if (c.status === 'sent') {
                const isNew = !seen.has(c.id);
                ring(c.type, isNew ? 4 : 2, c.place);
                if (isNew || Math.floor(age) % 60 < 15) {
                    notify(
                        `${c.table} · ${c.type_label}`,
                        c.order
                            ? c.order.lines
                                  .map((l) => `${l.quantity} × ${l.name}`)
                                  .join(', ')
                            : (c.note ?? 'Tap to open WoodStone'),
                        `call-${c.id}`,
                    );
                }
                hidden.value = false;
            }
            seen.add(c.id);
        });
    } catch {
        /* offline */
    }
}

async function act(c: Call, action: 'accept' | 'done'): Promise<void> {
    const route =
        action === 'accept'
            ? ServiceCallController.accept(c.id)
            : ServiceCallController.done(c.id);
    await fetch(route.url, {
        method: 'PATCH',
        headers: {
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf(),
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
    await load();
}

const age = (c: Call): string => {
    const s = c.created_at
        ? Math.max(
              0,
              Math.round((now.value - new Date(c.created_at).getTime()) / 1000),
          )
        : 0;
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};
const ageSeconds = (c: Call): number =>
    c.created_at ? (now.value - new Date(c.created_at).getTime()) / 1000 : 0;
async function handleOrder(
    c: Call,
    action: 'accept' | 'reject',
): Promise<void> {
    if (!c.order) return;
    let reason: string | null = null;
    if (action === 'reject') {
        reason = window.prompt(
            'Why? The guest will see this.',
            'Not available right now',
        );
        if (reason === null) return;
    }
    busy.value = c.id;
    error.value = null;
    try {
        const route =
            action === 'accept'
                ? ServiceCallController.acceptOrder(c.order.id)
                : ServiceCallController.rejectOrder(c.order.id);
        const res = await fetch(route.url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ reason }),
        });
        const data = (await res.json().catch(() => ({}))) as {
            message?: string;
            skipped?: string[];
        };
        if (!res.ok) {
            error.value = data.message ?? 'Could not save. Try again.';
        } else if (data.skipped?.length) {
            error.value = `Sent to kitchen. Not available: ${data.skipped.join(', ')}`;
        }
        // Show the new items on whatever screen is open (POS grid or the order itself).
        if (res.ok) router.reload();
    } finally {
        busy.value = null;
        await load();
    }
}

const visible = computed(
    () => can('pos.use') && calls.value.length > 0 && !hidden.value,
);

onMounted(() => {
    if (!can('pos.use')) return;
    void load();
    // Keeps checking in the background too, so notifications arrive with the tab hidden.
    timer = setInterval(
        () => (document.hidden ? Date.now() % 30000 < 15000 : true) && load(),
        15000,
    );
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div
        v-if="visible"
        class="fixed right-3 bottom-3 z-50 flex w-80 max-w-[calc(100vw-1.5rem)] flex-col gap-2"
        role="alert"
        aria-live="assertive"
    >
        <div
            class="flex items-center justify-between rounded-lg bg-foreground px-3 py-1.5 text-xs font-semibold text-background"
        >
            <span class="flex items-center gap-1"
                ><BellRing class="size-3.5" /> {{ calls.length }} guest
                call(s)</span
            >
            <span v-if="error" class="text-red-300">{{ error }}</span>
            <button type="button" aria-label="Hide" @click="hidden = true">
                <X class="size-3.5" />
            </button>
        </div>
        <div
            v-for="c in calls"
            :key="c.id"
            class="flex flex-col gap-2 rounded-xl border-2 bg-background p-3 shadow-lg"
            :class="
                c.status === 'accepted'
                    ? 'border-sky-400'
                    : ageSeconds(c) > 180
                      ? 'animate-pulse border-red-500'
                      : c.place === 'cabin'
                        ? 'border-violet-500 bg-violet-50 dark:bg-violet-950/40'
                        : 'border-orange-500'
            "
        >
            <div class="flex items-start justify-between gap-2">
                <div>
                    <div class="text-lg font-bold">
                        {{ c.table }} · {{ c.type_label }}
                    </div>
                    <div
                        class="text-xs font-bold uppercase"
                        :class="
                            c.place === 'cabin'
                                ? 'text-violet-700 dark:text-violet-300'
                                : 'text-orange-700'
                        "
                    >
                        {{
                            c.place === 'cabin'
                                ? 'Cabin · bell ring'
                                : 'Table · beep ring'
                        }}
                    </div>
                    <div v-if="c.order" class="mt-1 flex flex-col text-sm">
                        <span
                            v-for="(l, i) in c.order.lines"
                            :key="i"
                            class="flex justify-between gap-2"
                            ><span>{{ l.quantity }} × {{ l.name }}</span
                            ><span class="tabular-nums">{{
                                rs(
                                    Math.round(Number(l.price) * 100) *
                                        l.quantity,
                                )
                            }}</span></span
                        >
                        <span
                            class="mt-1 flex justify-between border-t pt-1 font-bold"
                            ><span>Total</span
                            ><span class="tabular-nums">{{
                                rs(c.order.total)
                            }}</span></span
                        >
                        <span v-if="c.order.note" class="text-xs italic"
                            >“{{ c.order.note }}”</span
                        >
                    </div>
                    <div v-else-if="c.note" class="text-sm">{{ c.note }}</div>
                    <div v-if="c.accepted_by" class="text-xs text-sky-700">
                        {{ c.accepted_by }} is going
                    </div>
                    <div
                        v-else-if="ageSeconds(c) > 180"
                        class="text-xs font-bold text-red-600"
                    >
                        Nobody accepted for 3 min — manager please check
                    </div>
                </div>
                <span class="font-mono text-sm tabular-nums">{{ age(c) }}</span>
            </div>
            <div v-if="c.order" class="grid grid-cols-2 gap-2">
                <button
                    type="button"
                    class="flex h-10 items-center justify-center gap-1 rounded-md bg-green-700 text-sm font-semibold text-white disabled:opacity-50"
                    :disabled="busy === c.id"
                    @click="handleOrder(c, 'accept')"
                >
                    <ShoppingBag class="size-4" /> Accept &amp; send KOT
                </button>
                <button
                    type="button"
                    class="flex h-10 items-center justify-center gap-1 rounded-md border text-sm font-semibold disabled:opacity-50"
                    :disabled="busy === c.id"
                    @click="handleOrder(c, 'reject')"
                >
                    <X class="size-4" /> Reject
                </button>
            </div>
            <div v-else class="grid grid-cols-2 gap-2">
                <button
                    v-if="c.status === 'sent'"
                    type="button"
                    class="flex h-10 items-center justify-center gap-1 rounded-md bg-orange-600 text-sm font-semibold text-white"
                    @click="act(c, 'accept')"
                >
                    <BellRing class="size-4" /> Accept
                </button>
                <button
                    type="button"
                    class="flex h-10 items-center justify-center gap-1 rounded-md border text-sm font-semibold"
                    :class="c.status === 'sent' ? '' : 'col-span-2'"
                    @click="act(c, 'done')"
                >
                    <Check class="size-4" /> Done
                </button>
            </div>
        </div>
    </div>
</template>
