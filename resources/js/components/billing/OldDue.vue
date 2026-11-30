<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import CustomerController from '@/actions/App/Http/Controllers/Dues/CustomerController';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { rs, toPaisa } from '@/lib/money';

/* A customer's old due, shown at billing: take some or all of it now (a due receipt, not part of this bill). */
const props = defineProps<{
    customer: { id: number; name: string; balance: string };
}>();

const r = reactive({
    open: false,
    amount: '',
    method: 'cash' as 'cash' | 'qr' | 'card' | 'bank',
    qr_checked: false,
    busy: false,
    error: '',
});

function start(): void {
    r.open = true;
    r.amount = props.customer.balance;
    r.error = '';
}
function receive(): void {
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
        CustomerController.receive(props.customer.id).url,
        { amount: r.amount, method: r.method, qr_checked: r.qr_checked },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (r.busy = true),
            onFinish: () => {
                r.busy = false;
                off();
            },
            onError: (e) =>
                (r.error =
                    e.amount ?? e.method ?? e.qr_checked ?? 'Could not save.'),
            onSuccess: () => {
                r.open = false;
                r.amount = '';
            },
        },
    );
}
</script>

<template>
    <div
        v-if="toPaisa(customer.balance) > 0"
        class="flex flex-col gap-2 rounded-lg border border-amber-400 bg-amber-50 p-2 text-sm dark:bg-amber-950/40"
    >
        <div class="flex items-center justify-between gap-2">
            <span
                ><b>{{ customer.name }}</b> already owes
                <b>{{ rs(customer.balance) }}</b> (old due)</span
            >
            <Button
                v-if="!r.open"
                type="button"
                size="sm"
                variant="outline"
                @click="start"
                >Receive old due</Button
            >
        </div>
        <template v-if="r.open">
            <div class="flex flex-wrap items-center gap-2">
                <Input
                    v-model="r.amount"
                    class="h-9 w-28 text-right tabular-nums"
                    inputmode="decimal"
                    aria-label="Old due amount"
                />
                <select
                    v-model="r.method"
                    class="h-9 rounded-md border bg-background px-2"
                    aria-label="Paid by"
                >
                    <option value="cash">Cash</option>
                    <option value="qr">QR</option>
                    <option value="card">Card</option>
                    <option value="bank">Bank</option>
                </select>
                <label
                    v-if="r.method === 'qr'"
                    class="flex items-center gap-1 text-xs"
                    ><input v-model="r.qr_checked" type="checkbox" /> QR
                    checked</label
                >
                <Button
                    type="button"
                    size="sm"
                    :disabled="r.busy || toPaisa(r.amount) <= 0"
                    @click="receive"
                    >Save</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="r.open = false"
                    >Cancel</Button
                >
            </div>
            <p class="text-xs text-muted-foreground">
                Saved on its own receipt and in the due book; this bill does not
                change.
            </p>
            <p v-if="r.error" class="text-xs text-red-600">{{ r.error }}</p>
        </template>
    </div>
</template>
