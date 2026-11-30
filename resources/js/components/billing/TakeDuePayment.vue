<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import CustomerController from '@/actions/App/Http/Controllers/Dues/CustomerController';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { rs, toPaisa } from '@/lib/money';

/* Take a due payment straight from the POS: pick who owes, amount, how they paid → receipt prints. */
type Owing = {
    id: number;
    name: string;
    phone: string | null;
    balance: string;
};
const props = defineProps<{ owing: Owing[] }>();
const emit = defineEmits<{ close: [] }>();

const r = reactive({
    query: '',
    id: null as number | null,
    amount: '',
    method: 'cash' as 'cash' | 'qr' | 'card' | 'bank',
    qr_checked: false,
    reference: '',
    busy: false,
    error: '',
});
const matches = computed(() => {
    const q = r.query.trim().toLowerCase();
    return props.owing
        .filter(
            (c) =>
                q === '' ||
                c.name.toLowerCase().includes(q) ||
                (c.phone ?? '').includes(q),
        )
        .slice(0, 12);
});
const picked = computed(() => props.owing.find((c) => c.id === r.id) ?? null);
const left = computed(() =>
    picked.value ? toPaisa(picked.value.balance) - toPaisa(r.amount) : 0,
);

function pick(c: Owing): void {
    r.id = c.id;
    r.amount = c.balance;
    r.error = '';
}
function save(): void {
    if (!picked.value) return;
    const off = router.on('flash', (event) => {
        const id = (event as CustomEvent).detail?.flash?.printReceipt as
            | number
            | undefined;
        if (id)
            window.open(
                CustomerController.receipt(id).url,
                '_blank',
                'width=380,height=700',
            );
    });
    router.post(
        CustomerController.receive(picked.value.id).url,
        {
            amount: r.amount,
            method: r.method,
            qr_checked: r.qr_checked,
            reference: r.reference || null,
        },
        {
            preserveScroll: true,
            onStart: () => (r.busy = true),
            onFinish: () => {
                r.busy = false;
                off();
            },
            onError: (e) =>
                (r.error =
                    e.amount ?? e.method ?? e.qr_checked ?? 'Could not save.'),
            onSuccess: () => emit('close'),
        },
    );
}
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-start justify-center bg-black/50 p-4 pt-16"
        @click.self="emit('close')"
    >
        <div
            class="flex max-h-[85vh] w-full max-w-md flex-col gap-3 overflow-y-auto rounded-xl border bg-background p-4 shadow-xl"
            role="dialog"
            aria-label="Take due payment"
        >
            <div class="flex items-center justify-between">
                <h2 class="text-lg font-bold">Take due payment</h2>
                <button
                    type="button"
                    class="text-sm underline"
                    @click="emit('close')"
                >
                    Close
                </button>
            </div>

            <template v-if="!picked">
                <Input
                    v-model="r.query"
                    class="h-11"
                    placeholder="Search name or mobile"
                    autofocus
                />
                <p
                    v-if="owing.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    Nobody owes anything right now.
                </p>
                <button
                    v-for="c in matches"
                    :key="c.id"
                    type="button"
                    class="flex items-center justify-between rounded-lg border p-3 text-left hover:bg-muted"
                    @click="pick(c)"
                >
                    <span
                        ><b>{{ c.name }}</b>
                        <span class="text-xs text-muted-foreground">
                            {{ c.phone ?? '' }}</span
                        ></span
                    >
                    <span class="font-bold text-red-700 tabular-nums">{{
                        rs(c.balance)
                    }}</span>
                </button>
            </template>

            <template v-else>
                <div
                    class="flex items-center justify-between rounded-lg bg-amber-50 p-3 dark:bg-amber-950/40"
                >
                    <span
                        ><b>{{ picked.name }}</b> owes
                        <b>{{ rs(picked.balance) }}</b></span
                    >
                    <button
                        type="button"
                        class="text-xs underline"
                        @click="r.id = null"
                    >
                        Change
                    </button>
                </div>
                <label class="flex flex-col gap-1 text-sm"
                    >Amount paid now (Rs)
                    <Input
                        v-model="r.amount"
                        class="h-11 text-right text-lg tabular-nums"
                        inputmode="decimal"
                    />
                </label>
                <div class="grid grid-cols-4 gap-2">
                    <Button
                        v-for="m in ['cash', 'qr', 'card', 'bank'] as const"
                        :key="m"
                        type="button"
                        :variant="r.method === m ? 'default' : 'outline'"
                        class="h-11 capitalize"
                        @click="r.method = m"
                        >{{ m === 'qr' ? 'QR' : m }}</Button
                    >
                </div>
                <label
                    v-if="r.method === 'qr'"
                    class="flex items-center gap-2 text-sm font-semibold"
                    ><input
                        v-model="r.qr_checked"
                        type="checkbox"
                        class="size-5"
                    />
                    I have checked the QR payment</label
                >
                <Input
                    v-if="r.method !== 'cash'"
                    v-model="r.reference"
                    class="h-10"
                    placeholder="Reference (optional)"
                />
                <p class="text-sm">
                    <template v-if="left > 0"
                        >Still owes after this: <b>{{ rs(left) }}</b></template
                    >
                    <b v-else-if="left === 0" class="text-green-700"
                        >Fully paid</b
                    >
                    <b v-else class="text-red-600"
                        >More than the due ({{ rs(picked.balance) }})</b
                    >
                </p>
                <p v-if="r.error" class="text-sm text-red-600">{{ r.error }}</p>
                <Button
                    class="h-12 text-base"
                    :disabled="r.busy || toPaisa(r.amount) <= 0 || left < 0"
                    @click="save"
                    >Save and print receipt · {{ rs(r.amount) }}</Button
                >
            </template>
        </div>
    </div>
</template>
