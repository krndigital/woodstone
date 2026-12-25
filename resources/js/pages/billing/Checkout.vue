<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Banknote,
    CalendarCheck,
    CreditCard,
    Gift,
    Landmark,
    Star,
    Minus,
    Plus,
    QrCode,
    UserRound,
} from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import BillController from '@/actions/App/Http/Controllers/Billing/BillController';
import CustomerController from '@/actions/App/Http/Controllers/Dues/CustomerController';
import PosController from '@/actions/App/Http/Controllers/Pos/PosController';
import OldDue from '@/components/billing/OldDue.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { computeBill, paisaToInput, splitByWeights } from '@/lib/bill';
import { rs, toPaisa } from '@/lib/money';
import { index as posIndex } from '@/routes/pos';

type Method = 'cash' | 'qr' | 'card' | 'bank' | 'due' | 'points' | 'advance';
type Line = {
    id: number;
    name: string;
    quantity: number;
    unit_price: string;
    line_total: string;
    status: string;
    modifiers: { name: string }[];
    guest: string | null;
};
type Customer = {
    id: number;
    name: string;
    phone: string | null;
    balance: string;
    credit_limit: string;
    points: number;
};
type Person = {
    payer: string;
    method: Method;
    amount: string;
    customer_id: number | null;
    reference: string;
    qr_checked: boolean;
    tendered: string; // cash handed over (change is worked out)
    paid: string; // separate bills: paid now; empty = all
    due_name: string; // separate bills: who owes the rest
};

const props = defineProps<{
    order: {
        id: number;
        number: string;
        label: string;
        subtotal: string;
        guests: number;
        items: Line[];
    };
    vatable: string;
    minSpend: string;
    advanceLeft: string;
    settings: {
        service_percent: string;
        vat_percent: string;
        discount_limit: number;
        methods: { value: Method; label: string }[];
        auto_print: boolean;
        round_off: boolean;
    };
    customers: Customer[];
    can: { discount: boolean; approve: boolean; due: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'POS', href: posIndex() }] },
});

const ICON: Record<Method, typeof Banknote> = {
    cash: Banknote,
    qr: QrCode,
    card: CreditCard,
    bank: Landmark,
    points: Star,
    advance: CalendarCheck,
    due: UserRound,
};
const lines = computed(() =>
    props.order.items.filter((l) => l.status !== 'void'),
);
/* the guest this bill belongs to: visit history and loyalty points (FR-10.4 to 10.6) */
const billCustomer = ref<Customer | null>(null);

/* add a customer right here (name + mobile), then use it for the bill or a due payment */
const newCustomer = reactive<{
    target: 'bill' | number | null;
    name: string;
    phone: string;
    processing: boolean;
    error: string | null;
}>({ target: null, name: '', phone: '', processing: false, error: null });
function openNewCustomer(target: 'bill' | number): void {
    newCustomer.target = target;
    newCustomer.name =
        target === 'bill'
            ? billCustomerQuery.value.replace(/[\d+ ]/g, '').trim()
            : '';
    newCustomer.phone =
        target === 'bill' ? billCustomerQuery.value.replace(/[^\d+]/g, '') : '';
    newCustomer.error = null;
}
function saveNewCustomer(): void {
    const target = newCustomer.target;
    const name = newCustomer.name.trim();
    const phone = newCustomer.phone.trim();
    router.post(
        CustomerController.store().url,
        { name, phone: phone === '' ? null : phone },
        {
            preserveState: true,
            preserveScroll: true,
            onStart: () => (newCustomer.processing = true),
            onFinish: () => (newCustomer.processing = false),
            onError: (errors) => {
                newCustomer.error =
                    errors.phone ??
                    errors.name ??
                    'Could not add the customer.';
            },
            onSuccess: (page) => {
                const list = (page.props.customers ?? []) as Customer[];
                const added = list
                    .filter(
                        (c) =>
                            c.name === name &&
                            (phone === '' || c.phone === phone),
                    )
                    .sort((a, b) => b.id - a.id)[0];
                if (!added) return;
                if (target === 'bill') {
                    billCustomer.value = added;
                    billCustomerQuery.value = '';
                } else if (typeof target === 'number' && people.value[target]) {
                    people.value[target].customer_id = added.id;
                }
                newCustomer.target = null;
            },
        },
    );
}
const billCustomerQuery = ref('');
const billCustomerMatches = computed(() => {
    const q = billCustomerQuery.value.trim().toLowerCase();
    if (q === '') return [];
    return props.customers
        .filter(
            (c) =>
                c.name.toLowerCase().includes(q) || (c.phone ?? '').includes(q),
        )
        .slice(0, 5);
});
const methods = computed(() =>
    props.settings.methods.filter(
        (m) =>
            (m.value !== 'due' || props.can.due) &&
            // separate bills: each pays cash / QR / card / bank / due
            (mode.value !== 'bills' ||
                (m.value !== 'points' && m.value !== 'advance')) &&
            (m.value !== 'points' || billCustomer.value !== null) &&
            (m.value !== 'advance' || toPaisa(props.advanceLeft) > 0),
    ),
);

/* discount */
const discountType = ref<'percent' | 'amount' | null>(null);
const discountValue = ref('');
const discountReason = ref('');
const totals = computed(() =>
    computeBill(
        toPaisa(props.order.subtotal),
        toPaisa(props.vatable),
        discountType.value,
        discountValue.value,
        props.settings.service_percent,
        props.settings.vat_percent,
        props.settings.round_off,
    ),
);
/** Complimentary meal: 100 % discount; over the limit, so it needs manager approval. */
function complimentary(): void {
    discountType.value = 'percent';
    discountValue.value = '100';
    discountReason.value = 'Complimentary';
}
function setDiscountType(t: 'percent' | 'amount' | null): void {
    discountType.value = t;
    if (t === null) discountValue.value = '';
}
const overLimit = computed(
    () =>
        totals.value.discount > 0 &&
        totals.value.discountBp > props.settings.discount_limit * 100,
);

/* payers */
type Mode = 'single' | 'mixed' | 'amount' | 'items' | 'bills';
const mode = ref<Mode>('single');
const people = ref<Person[]>([]);
// Putting a share on due uses the bill's customer if one is chosen (single or group bill).
function pickMethod(p: Person, method: Method): void {
    p.method = method;
    if (method === 'due' && p.customer_id === null && billCustomer.value) {
        p.customer_id = billCustomer.value.id;
    }
}
const newPerson = (i: number): Person => ({
    payer: `Person ${i + 1}`,
    method: 'cash',
    amount: '0.00',
    customer_id: null,
    reference: '',
    qr_checked: false,
    tendered: '',
    paid: '',
    due_name: '',
});
/** item split: per line, how many units each person takes */
const itemShare = reactive<Record<number, number[]>>({});

function setPeople(n: number): void {
    const next = Array.from(
        { length: n },
        (_, i) => people.value[i] ?? newPerson(i),
    );
    people.value = next;
    lines.value.forEach((l) => {
        const cur = itemShare[l.id] ?? [];
        itemShare[l.id] = Array.from({ length: n }, (_, i) => cur[i] ?? 0);
    });
    recalcAmounts();
}

function recalcAmounts(): void {
    const total = totals.value.total;
    if (mode.value === 'single') {
        if (people.value.length !== 1)
            people.value = [people.value[0] ?? newPerson(0)];
        people.value[0].payer = '';
        people.value[0].amount = paisaToInput(total);
        return;
    }
    if (mode.value === 'mixed') {
        // One guest pays part cash, part QR (or any two ways): the second part is the rest.
        if (people.value.length !== 2) return;
        const first = Math.min(
            total,
            Math.max(0, toPaisa(people.value[0].amount)),
        );
        people.value[1].amount = paisaToInput(total - first);
        return;
    }
    if (mode.value === 'amount') {
        const shares = splitByWeights(
            total,
            people.value.map(() => 1),
        );
        people.value.forEach((p, i) => (p.amount = paisaToInput(shares[i])));
        return;
    }
    if (mode.value === 'bills') {
        // Separate bills: each person's amount is just what they had (exact total at payment).
        people.value.forEach((p, i) => {
            let v = 0;
            lines.value.forEach((l) => {
                const unit = Math.round(toPaisa(l.line_total) / l.quantity);
                v += (itemShare[l.id]?.[i] ?? 0) * unit;
            });
            p.amount = paisaToInput(v);
        });
        return;
    }
    // by items: weight = value of units each person took; unassigned value is shared equally
    const weights = people.value.map(() => 0);
    let unassigned = 0;
    lines.value.forEach((l) => {
        const unit = Math.round(toPaisa(l.line_total) / l.quantity);
        const shares = itemShare[l.id] ?? [];
        let taken = 0;
        shares.forEach((q, i) => {
            weights[i] += q * unit;
            taken += q;
        });
        unassigned += Math.max(0, l.quantity - taken) * unit;
    });
    const each = weights.map(
        (w) => w + unassigned / Math.max(1, weights.length),
    );
    const shares = splitByWeights(total, each);
    people.value.forEach((p, i) => (p.amount = paisaToInput(shares[i])));
}

watch(
    () => (mode.value === 'mixed' ? people.value[0]?.amount : null),
    () => {
        if (mode.value === 'mixed') recalcAmounts();
    },
);
function chooseMode(m: Mode): void {
    mode.value = m;
    if (m === 'mixed') {
        const total = totals.value.total;
        const half = Math.round(total / 200) * 100; // half, rounded to the rupee
        people.value = [
            {
                ...newPerson(0),
                payer: '',
                method: 'cash',
                amount: paisaToInput(half),
            },
            {
                ...newPerson(1),
                payer: '',
                method: 'qr',
                amount: paisaToInput(total - half),
            },
        ];
        return;
    }
    if (m === 'bills') {
        // Separate bills carry no shared discount; every item must go to one person.
        discountType.value = null;
        discountValue.value = '';
    }
    if (m === 'single') setPeople(1);
    else
        setPeople(
            Math.max(
                2,
                people.value.length > 1
                    ? people.value.length
                    : Math.min(props.order.guests, 10) || 2,
            ),
        );
}
function unitsLeft(line: Line): number {
    return (
        line.quantity - (itemShare[line.id] ?? []).reduce((a, b) => a + b, 0)
    );
}
function take(line: Line, person: number, delta: number): void {
    const arr = itemShare[line.id];
    if (!arr) return;
    if (delta > 0 && unitsLeft(line) <= 0) return;
    arr[person] = Math.max(0, (arr[person] ?? 0) + delta);
    recalcAmounts();
}

setPeople(1);

// Items were taken per person on the POS: open Separate bills already filled in.
(() => {
    const names = [
        ...new Set(
            lines.value.map((l) => l.guest).filter((g): g is string => !!g),
        ),
    ];
    if (
        names.length === 0 ||
        (names.length === 1 && lines.value.every((l) => l.guest === names[0]))
    )
        return;
    const shared = lines.value.some((l) => !l.guest);
    chooseMode('bills');
    setPeople(Math.min(10, names.length + (shared ? 1 : 0)));
    names.slice(0, 10).forEach((n, i) => (people.value[i].payer = n));
    people.value.forEach(linkByName);
    if (shared && people.value[names.length])
        people.value[names.length].payer = 'Shared';
    lines.value.forEach((l) => {
        const idx = l.guest ? names.indexOf(l.guest) : names.length;
        if (idx >= 0 && idx < people.value.length) {
            itemShare[l.id] = people.value.map((_, i) =>
                i === idx ? l.quantity : 0,
            );
        }
    });
    recalcAmounts();
})();
watch(() => totals.value.total, recalcAmounts);

const paidSum = computed(() =>
    people.value.reduce((a, p) => a + toPaisa(p.amount), 0),
);
const difference = computed(() => totals.value.total - paidSum.value);

function customerName(id: number | null): string {
    return props.customers.find((c) => c.id === id)?.name ?? '';
}
const customerQuery = ref<Record<number, string>>({});
function customerMatches(i: number): Customer[] {
    const q = (customerQuery.value[i] ?? '').trim().toLowerCase();
    if (q === '') return props.customers.slice(0, 6);
    return props.customers
        .filter(
            (c) =>
                c.name.toLowerCase().includes(q) || (c.phone ?? '').includes(q),
        )
        .slice(0, 6);
}
function overCredit(p: Person): boolean {
    const c = props.customers.find((x) => x.id === p.customer_id);
    return (
        c !== undefined &&
        toPaisa(c.balance) + toPaisa(p.amount) > toPaisa(c.credit_limit)
    );
}
const needsApproval = computed(
    () =>
        (totals.value.discount > 0 &&
            (!props.can.discount || overLimit.value)) ||
        people.value.some((p) => p.method === 'due' && overCredit(p)),
);

/* submit */
const form = useForm({
    discount_type: null as 'percent' | 'amount' | null,
    discount_value: '',
    discount_reason: '',
    payments: [] as {
        payer: string | null;
        method: Method;
        amount: string;
        customer_id: number | null;
        reference: string | null;
        qr_checked: boolean;
        tendered: string | null;
        customer_name: string | null;
    }[],
    customer_id: null as number | null,
    approver_username: '',
    approver_secret: '',
});
function errorFor(key: string): string | undefined {
    const sep = sepForm.errors as Record<string, string | undefined>;
    const sepKey = key.replace(/^payments\./, 'parts.');
    return (
        (form.errors as Record<string, string | undefined>)[key] ??
        sep[sepKey] ??
        (key === 'order' ? (sep.order ?? sep.parts) : undefined)
    );
}
/* cash given → change; separate bills: paid now → rest on due */
function payingNow(p: Person): number {
    const amount = toPaisa(p.amount);
    if (partOk.value && p.paid !== '') return Math.min(amount, toPaisa(p.paid));
    return amount;
}
/* "Paying now" (rest on due) works for one payer and for separate bills */
const partOk = computed(
    () => props.can.due && (mode.value === 'bills' || mode.value === 'single'),
);
/* "Person 1", "Shared"… are not real names: a due needs the customer's name */
function realName(n: string): boolean {
    const t = n.trim();
    return t !== '' && !/^(person|guest|shared)\s*\d*$/i.test(t);
}
function dueNameFor(p: Person): string {
    return p.due_name.trim() || p.payer.trim();
}
function customerById(id: number | null): Customer | undefined {
    return id === null ? undefined : props.customers.find((c) => c.id === id);
}
function changeFor(p: Person): number | null {
    if (p.method !== 'cash' || p.tendered === '') return null;
    return toPaisa(p.tendered) - payingNow(p);
}
function restFor(p: Person): number {
    if (!partOk.value || p.method === 'due') return 0;
    return Math.max(0, toPaisa(p.amount) - payingNow(p));
}
/* a typed name that matches a customer links them (suggestions come from the customer list) */
function linkByName(p: Person): void {
    const c = props.customers.find(
        (x) => x.name.toLowerCase() === p.payer.trim().toLowerCase(),
    );
    if (c) p.customer_id = c.id;
}
// Split by amount: change any share and the last person's share takes the rest.
watch(
    () =>
        mode.value === 'amount'
            ? people.value
                  .slice(0, -1)
                  .map((p) => p.amount)
                  .join('|')
            : null,
    () => {
        if (mode.value !== 'amount' || people.value.length < 2) return;
        const others = people.value
            .slice(0, -1)
            .reduce((n, p) => n + toPaisa(p.amount), 0);
        people.value[people.value.length - 1].amount = paisaToInput(
            Math.max(0, totals.value.total - others),
        );
    },
);
const allGiven = computed(() => lines.value.every((l) => unitsLeft(l) === 0));
const sepForm = useForm({
    parts: [] as {
        payer: string | null;
        customer_id: number | null;
        method: Method;
        reference: string | null;
        qr_checked: boolean;
        items: Record<number, number>;
        paid: string | null;
        tendered: string | null;
        due_name: string | null;
    }[],
    approver_username: '',
    approver_secret: '',
});
function paySeparately(): void {
    sepForm.parts = people.value.map((p, i) => ({
        payer: p.payer || null,
        customer_id: p.customer_id,
        method: p.method,
        reference: p.reference || null,
        qr_checked: p.method === 'qr' ? p.qr_checked : false,
        paid: p.method !== 'due' && p.paid !== '' ? p.paid : null,
        tendered: p.method === 'cash' && p.tendered ? p.tendered : null,
        due_name: p.due_name.trim() || null,
        items: Object.fromEntries(
            lines.value.map((l) => [l.id, itemShare[l.id]?.[i] ?? 0]),
        ),
    }));
    sepForm.approver_username = form.approver_username;
    sepForm.approver_secret = form.approver_secret;
    sepForm.submit(BillController.settleSeparately(props.order.id), {
        preserveScroll: true,
        onFinish: () => (form.approver_secret = ''),
    });
}
function pay(): void {
    if (mode.value === 'bills') {
        paySeparately();
        return;
    }
    form.discount_type = totals.value.discount > 0 ? discountType.value : null;
    form.discount_value = totals.value.discount > 0 ? discountValue.value : '';
    form.discount_reason = discountReason.value;
    form.customer_id = billCustomer.value?.id ?? null;
    const one = people.value[0];
    if (mode.value === 'single' && one && restFor(one) > 0) {
        const linked =
            one.due_name.trim() === '' ||
            one.due_name.trim() === one.payer.trim()
                ? (one.customer_id ?? billCustomer.value?.id ?? null)
                : null;
        form.payments = [
            {
                payer: one.payer || null,
                method: one.method,
                amount: paisaToInput(payingNow(one)),
                customer_id: null,
                reference: one.reference || null,
                qr_checked: one.method === 'qr' ? one.qr_checked : false,
                tendered:
                    one.method === 'cash' && one.tendered ? one.tendered : null,
                customer_name: null,
            },
            {
                payer: one.payer || null,
                method: 'due',
                amount: paisaToInput(restFor(one)),
                customer_id: linked,
                reference: null,
                qr_checked: false,
                tendered: null,
                customer_name: linked === null ? dueNameFor(one) || null : null,
            },
        ];
    } else
        form.payments =
            totals.value.total === 0
                ? []
                : people.value
                      .filter((p) => toPaisa(p.amount) > 0)
                      .map((p) => ({
                          payer: p.payer || null,
                          method: p.method,
                          amount: p.amount,
                          customer_id:
                              p.method === 'due' ? p.customer_id : null,
                          reference: p.reference || null,
                          qr_checked: p.method === 'qr' ? p.qr_checked : false,
                          tendered:
                              p.method === 'cash' && p.tendered
                                  ? p.tendered
                                  : null,
                          // due without a picked customer: the typed name becomes the customer
                          customer_name:
                              p.method === 'due' && p.customer_id === null
                                  ? p.payer || null
                                  : null,
                      }));
    form.submit(BillController.settle(props.order.id), {
        preserveScroll: true,
        onFinish: () => (form.approver_secret = ''),
    });
}
</script>

<template>
    <Head :title="`Bill · ${order.label}`" />

    <datalist id="customer-names">
        <option v-for="c in customers" :key="c.id" :value="c.name">
            {{ c.phone ?? '' }}
        </option>
    </datalist>
    <div class="grid grid-cols-1 gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_420px]">
        <section class="flex min-w-0 flex-col gap-4">
            <div class="flex items-center gap-2">
                <Link
                    :href="PosController.show(order.id).url"
                    class="flex size-11 items-center justify-center rounded-lg border"
                    aria-label="Back to order"
                    ><ArrowLeft class="size-5"
                /></Link>
                <div>
                    <h1 class="text-xl font-bold">Bill · {{ order.label }}</h1>
                    <p class="text-xs text-muted-foreground">
                        Order #{{ order.number }} · {{ order.guests }} guests
                    </p>
                </div>
            </div>

            <div
                v-if="(customers.length || can.due) && mode !== 'bills'"
                class="flex flex-col gap-2 rounded-xl border p-3"
            >
                <div class="text-xs font-semibold text-muted-foreground">
                    Customer (optional — needed for due, points and history)
                </div>
                <div
                    v-if="billCustomer"
                    class="flex items-center justify-between text-sm"
                >
                    <span
                        ><b>{{ billCustomer.name }}</b>
                        {{ billCustomer.phone ?? '' }} ·
                        {{ billCustomer.points }} points</span
                    >
                    <button
                        type="button"
                        class="text-xs underline"
                        @click="billCustomer = null"
                    >
                        Remove
                    </button>
                </div>
                <OldDue
                    v-if="
                        billCustomer &&
                        !people.some((x) => x.customer_id === billCustomer?.id)
                    "
                    :customer="customerById(billCustomer.id) ?? billCustomer"
                />
                <template v-else>
                    <Input
                        v-model="billCustomerQuery"
                        class="h-10"
                        placeholder="Customer phone or name (optional, for points and history)"
                    />
                    <button
                        v-for="c in billCustomerMatches"
                        :key="c.id"
                        type="button"
                        class="flex justify-between rounded-md border px-3 py-2 text-left text-sm hover:bg-muted"
                        @click="
                            billCustomer = c;
                            billCustomerQuery = '';
                        "
                    >
                        <span
                            >{{ c.name }}
                            <span class="text-xs text-muted-foreground">{{
                                c.phone
                            }}</span></span
                        ><span class="text-xs">{{ c.points }} pts</span>
                    </button>
                    <div
                        v-if="can.due"
                        class="flex flex-col gap-2 rounded-lg border border-dashed p-2"
                    >
                        <button
                            v-if="newCustomer.target !== 'bill'"
                            type="button"
                            class="self-start text-sm font-semibold text-orange-700"
                            @click="openNewCustomer('bill')"
                        >
                            + New customer
                        </button>
                        <template v-else>
                            <div class="grid grid-cols-2 gap-2">
                                <Input
                                    v-model="newCustomer.name"
                                    placeholder="Name"
                                    aria-label="New customer name"
                                />
                                <Input
                                    v-model="newCustomer.phone"
                                    inputmode="tel"
                                    placeholder="Mobile (optional)"
                                    aria-label="New customer mobile"
                                />
                            </div>
                            <div class="flex gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    :disabled="
                                        newCustomer.processing ||
                                        newCustomer.name.trim() === ''
                                    "
                                    @click="saveNewCustomer"
                                    >Add and use</Button
                                >
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    @click="newCustomer.target = null"
                                    >Cancel</Button
                                >
                            </div>
                            <InputError
                                :message="newCustomer.error ?? undefined"
                            />
                        </template>
                    </div>
                </template>
                <InputError :message="errorFor('customer_id')" />
            </div>

            <!-- how to pay -->
            <div class="flex rounded-lg bg-muted p-1">
                <button
                    v-for="m in [
                        ['single', 'One payment'],
                        ['mixed', 'Cash + QR'],
                        ['amount', 'Split by amount'],
                        ['items', 'Split by items'],
                        ['bills', 'Separate bills'],
                    ] as const"
                    :key="m[0]"
                    type="button"
                    class="h-11 flex-1 rounded-md text-sm font-semibold"
                    :class="
                        mode === m[0]
                            ? 'bg-background shadow-sm'
                            : 'text-muted-foreground'
                    "
                    @click="chooseMode(m[0])"
                >
                    {{ m[1] }}
                </button>
            </div>

            <p v-if="mode === 'mixed'" class="text-sm text-muted-foreground">
                One guest pays in two ways. Type the cash part; the QR part is
                the rest. Tap a method to change it (e.g. Cash + Card).
            </p>
            <div
                v-if="mode === 'amount' || mode === 'items' || mode === 'bills'"
                class="flex items-center gap-3"
            >
                <Label>People</Label>
                <button
                    type="button"
                    class="flex size-10 items-center justify-center rounded-md border"
                    :disabled="people.length <= 2"
                    @click="setPeople(people.length - 1)"
                >
                    <Minus class="size-4" />
                </button>
                <span class="w-6 text-center text-lg font-bold">{{
                    people.length
                }}</span>
                <button
                    type="button"
                    class="flex size-10 items-center justify-center rounded-md border"
                    :disabled="people.length >= 10"
                    @click="setPeople(people.length + 1)"
                >
                    <Plus class="size-4" />
                </button>
                <span class="text-sm text-muted-foreground">{{
                    mode === 'amount'
                        ? 'Equal shares; you can change any amount.'
                        : mode === 'bills'
                          ? 'Each person or group gets their OWN bill. Give every item to one of them (+), pick a customer if needed, and how each pays.'
                          : 'Tap + under a person to give them items. Items nobody takes are shared.'
                }}</span>
            </div>

            <!-- split by items grid -->
            <div
                v-if="mode === 'items' || mode === 'bills'"
                class="overflow-x-auto rounded-xl border"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted text-left">
                        <tr>
                            <th class="p-2">Item</th>
                            <th
                                v-for="(p, i) in people"
                                :key="i"
                                class="p-2 text-center"
                            >
                                {{ p.payer }}
                            </th>
                            <th class="p-2 text-center">Left</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="l in lines" :key="l.id" class="border-t">
                            <td class="p-2">
                                <div class="font-semibold">{{ l.name }}</div>
                                <div class="text-xs text-muted-foreground">
                                    {{ l.quantity }} × {{ rs(l.unit_price) }}
                                </div>
                            </td>
                            <td v-for="(p, i) in people" :key="i" class="p-2">
                                <div
                                    class="flex items-center justify-center gap-1"
                                >
                                    <button
                                        type="button"
                                        class="flex size-8 items-center justify-center rounded border"
                                        @click="take(l, i, -1)"
                                    >
                                        <Minus class="size-3" />
                                    </button>
                                    <span
                                        class="w-5 text-center font-bold tabular-nums"
                                        >{{ itemShare[l.id]?.[i] ?? 0 }}</span
                                    >
                                    <button
                                        type="button"
                                        class="flex size-8 items-center justify-center rounded border"
                                        :disabled="unitsLeft(l) <= 0"
                                        @click="take(l, i, 1)"
                                    >
                                        <Plus class="size-3" />
                                    </button>
                                </div>
                            </td>
                            <td
                                class="p-2 text-center tabular-nums"
                                :class="
                                    unitsLeft(l) > 0
                                        ? 'font-bold text-amber-600'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{ unitsLeft(l) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- payers -->
            <div
                class="grid grid-cols-1 gap-3"
                :class="mode === 'single' ? '' : 'sm:grid-cols-2'"
            >
                <div
                    v-for="(p, i) in people"
                    :key="i"
                    class="flex flex-col gap-3 rounded-xl border p-4"
                >
                    <div class="flex items-center gap-2">
                        <Input
                            v-if="
                                mode === 'amount' ||
                                mode === 'items' ||
                                mode === 'bills'
                            "
                            v-model="p.payer"
                            class="h-9 w-32 font-semibold"
                            list="customer-names"
                            @change="linkByName(p)"
                        />
                        <span
                            v-else-if="mode === 'mixed'"
                            class="font-semibold"
                            >{{ i === 0 ? 'First part' : 'Rest' }}</span
                        >
                        <span v-else class="font-semibold">Payment</span>
                        <div
                            class="ml-auto flex flex-wrap items-center justify-end gap-1"
                        >
                            <span class="text-sm text-muted-foreground"
                                >Rs</span
                            >
                            <Input
                                v-model="p.amount"
                                class="h-10 w-28 text-right font-bold tabular-nums"
                                inputmode="decimal"
                                :readonly="
                                    mode === 'single' ||
                                    mode === 'bills' ||
                                    (mode === 'mixed' && i === 1)
                                "
                            />
                        </div>
                    </div>
                    <div class="grid grid-cols-4 gap-1.5">
                        <button
                            v-for="m in methods"
                            :key="m.value"
                            type="button"
                            class="flex h-14 flex-col items-center justify-center gap-0.5 rounded-lg border text-xs font-semibold"
                            :class="
                                p.method === m.value
                                    ? 'border-foreground bg-foreground text-background'
                                    : ''
                            "
                            @click="pickMethod(p, m.value)"
                        >
                            <component :is="ICON[m.value]" class="size-4" />
                            {{ m.label }}
                        </button>
                    </div>
                    <div
                        v-if="partOk && p.method !== 'due'"
                        class="flex flex-wrap items-center gap-2 text-sm"
                    >
                        <span class="text-muted-foreground">Paying now Rs</span>
                        <Input
                            v-model="p.paid"
                            class="h-9 w-28 text-right tabular-nums"
                            inputmode="decimal"
                            :placeholder="p.amount"
                        />
                        <span class="text-xs text-muted-foreground"
                            >empty = all</span
                        >
                    </div>
                    <div
                        v-if="restFor(p) > 0"
                        class="flex flex-col gap-1 rounded-lg border border-amber-400 bg-amber-50 p-2 text-sm dark:bg-amber-950/40"
                    >
                        <span class="font-semibold"
                            >Rest {{ rs(restFor(p)) }} goes on due to:</span
                        >
                        <Input
                            v-model="p.due_name"
                            class="h-9"
                            list="customer-names"
                            :placeholder="p.payer || 'Customer name'"
                        />
                        <span
                            v-if="!realName(dueNameFor(p))"
                            class="text-xs font-semibold text-red-600"
                            >Type the customer's real name (not “{{
                                dueNameFor(p) || 'empty'
                            }}”).</span
                        >
                        <span v-else class="text-xs text-muted-foreground"
                            >Empty = {{ p.payer }}. A new name is saved as a
                            customer.</span
                        >
                    </div>
                    <div
                        v-if="p.method === 'cash'"
                        class="flex flex-wrap items-center gap-2 text-sm"
                    >
                        <span class="text-muted-foreground">Cash given Rs</span>
                        <Input
                            v-model="p.tendered"
                            class="h-9 w-28 text-right tabular-nums"
                            inputmode="decimal"
                            placeholder="optional"
                        />
                        <span
                            v-if="changeFor(p) !== null"
                            class="rounded-md px-2 py-1 font-bold"
                            :class="
                                (changeFor(p) ?? 0) < 0
                                    ? 'bg-red-100 text-red-700'
                                    : 'bg-green-100 text-green-800'
                            "
                            >{{
                                (changeFor(p) ?? 0) < 0
                                    ? `Short ${rs(-(changeFor(p) ?? 0))}`
                                    : `Return ${rs(changeFor(p) ?? 0)}`
                            }}</span
                        >
                    </div>
                    <OldDue
                        v-if="customerById(p.customer_id)"
                        :customer="customerById(p.customer_id)!"
                    />
                    <p
                        v-if="
                            p.method === 'due' &&
                            p.customer_id === null &&
                            !realName(p.payer)
                        "
                        class="text-xs font-semibold text-red-600"
                    >
                        Pick the customer below, or type their real name in
                        place of “{{ p.payer || 'empty' }}”.
                    </p>
                    <p
                        v-if="
                            p.method === 'due' &&
                            p.customer_id === null &&
                            realName(p.payer)
                        "
                        class="text-xs text-muted-foreground"
                    >
                        No customer picked: “{{ p.payer }}” will be saved as a
                        customer with this due.
                    </p>
                    <InputError
                        :message="
                            errorFor(`payments.${i}.method`) ||
                            errorFor(`payments.${i}.amount`) ||
                            errorFor(`payments.${i}.tendered`) ||
                            errorFor(`parts.${i}.due_name`)
                        "
                    />

                    <template v-if="p.method === 'qr'">
                        <label
                            class="flex items-center gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm font-semibold text-amber-900 dark:bg-amber-950/40 dark:text-amber-100"
                        >
                            <input
                                v-model="p.qr_checked"
                                type="checkbox"
                                class="size-5"
                            />
                            I have checked the payment in the Fonepay / eSewa
                            app
                        </label>
                        <Input
                            v-model="p.reference"
                            placeholder="Transaction ID (optional)"
                        />
                        <InputError
                            :message="errorFor(`payments.${i}.qr_checked`)"
                        />
                    </template>
                    <Input
                        v-if="p.method === 'card'"
                        v-model="p.reference"
                        placeholder="Card slip no. (optional)"
                    />

                    <p
                        v-if="mode === 'bills' && p.method !== 'due'"
                        class="text-xs text-muted-foreground"
                    >
                        Customer for this bill (optional, for points and
                        history):
                    </p>
                    <template v-if="p.method === 'due' || mode === 'bills'">
                        <div
                            v-if="p.customer_id"
                            class="flex items-center justify-between rounded-lg border p-2 text-sm"
                        >
                            <span
                                ><b>{{ customerName(p.customer_id) }}</b></span
                            >
                            <button
                                type="button"
                                class="text-xs underline"
                                @click="p.customer_id = null"
                            >
                                Change
                            </button>
                        </div>
                        <template v-else>
                            <Input
                                v-model="customerQuery[i]"
                                placeholder="Search customer name or phone"
                            />
                            <div class="flex flex-col gap-1">
                                <button
                                    v-for="c in customerMatches(i)"
                                    :key="c.id"
                                    type="button"
                                    class="flex justify-between rounded-md border px-3 py-2 text-left text-sm hover:bg-muted"
                                    @click="p.customer_id = c.id"
                                >
                                    <span
                                        >{{ c.name }}
                                        <span
                                            class="text-xs text-muted-foreground"
                                            >{{ c.phone }}</span
                                        ></span
                                    >
                                    <span class="text-xs tabular-nums"
                                        >Due {{ rs(c.balance) }}</span
                                    >
                                </button>
                            </div>
                            <div
                                class="flex flex-col gap-2 rounded-lg border border-dashed p-2"
                            >
                                <button
                                    v-if="newCustomer.target !== i"
                                    type="button"
                                    class="self-start text-sm font-semibold text-orange-700"
                                    @click="openNewCustomer(i)"
                                >
                                    + New customer
                                </button>
                                <template v-else>
                                    <div class="grid grid-cols-2 gap-2">
                                        <Input
                                            v-model="newCustomer.name"
                                            placeholder="Name"
                                            aria-label="New customer name"
                                        />
                                        <Input
                                            v-model="newCustomer.phone"
                                            inputmode="tel"
                                            placeholder="Mobile (optional)"
                                            aria-label="New customer mobile"
                                        />
                                    </div>
                                    <div class="flex gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            :disabled="
                                                newCustomer.processing ||
                                                newCustomer.name.trim() === ''
                                            "
                                            @click="saveNewCustomer"
                                            >Add and use</Button
                                        >
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            @click="newCustomer.target = null"
                                            >Cancel</Button
                                        >
                                    </div>
                                    <InputError
                                        :message="
                                            newCustomer.error ?? undefined
                                        "
                                    />
                                </template>
                            </div>
                        </template>
                        <p
                            v-if="overCredit(p)"
                            class="text-sm font-semibold text-red-600"
                        >
                            Over this customer's due limit — needs manager
                            approval.
                        </p>
                        <InputError
                            :message="errorFor(`payments.${i}.customer_id`)"
                        />
                    </template>
                </div>
            </div>
        </section>

        <!-- totals -->
        <aside
            class="flex flex-col gap-3 rounded-xl border p-4 lg:sticky lg:top-4 lg:self-start"
        >
            <div class="flex max-h-56 flex-col gap-1 overflow-y-auto text-sm">
                <div
                    v-for="l in lines"
                    :key="l.id"
                    class="flex justify-between gap-2"
                >
                    <span class="truncate">{{ l.quantity }} × {{ l.name }}</span
                    ><span class="tabular-nums">{{ rs(l.line_total) }}</span>
                </div>
            </div>

            <div
                v-if="(can.discount || can.approve) && mode !== 'bills'"
                class="flex flex-col gap-2 border-t pt-3"
            >
                <div class="flex items-center gap-2">
                    <Label class="mr-auto">Discount</Label>
                    <div class="flex rounded-md bg-muted p-0.5 text-sm">
                        <button
                            v-for="t in [
                                [null, 'None'],
                                ['percent', '%'],
                                ['amount', 'Rs'],
                            ] as const"
                            :key="String(t[0])"
                            type="button"
                            class="h-8 rounded px-3 font-semibold"
                            :class="
                                discountType === t[0]
                                    ? 'bg-background shadow-sm'
                                    : 'text-muted-foreground'
                            "
                            @click="setDiscountType(t[0])"
                        >
                            {{ t[1] }}
                        </button>
                    </div>
                </div>
                <button
                    v-if="can.discount || can.approve"
                    type="button"
                    class="flex h-9 items-center justify-center gap-1 rounded-md border text-xs font-semibold"
                    @click="complimentary"
                >
                    <Gift class="size-3.5" /> Complimentary (100 %)
                </button>
                <template v-if="discountType">
                    <div class="flex gap-1.5">
                        <Input
                            v-model="discountValue"
                            class="h-10"
                            inputmode="decimal"
                            :placeholder="
                                discountType === 'percent'
                                    ? 'e.g. 10'
                                    : 'e.g. 100'
                            "
                        />
                        <template v-if="discountType === 'percent'">
                            <button
                                v-for="v in ['5', '10', '15']"
                                :key="v"
                                type="button"
                                class="h-10 rounded-md border px-3 text-sm font-semibold"
                                @click="discountValue = v"
                            >
                                {{ v }}%
                            </button>
                        </template>
                    </div>
                    <InputError :message="form.errors.discount_value" />
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="r in [
                                'Regular customer',
                                'Staff',
                                'Owner guest',
                                'Complaint',
                            ]"
                            :key="r"
                            type="button"
                            class="h-8 rounded-full border px-3 text-xs"
                            :class="
                                discountReason === r
                                    ? 'border-foreground bg-foreground text-background'
                                    : ''
                            "
                            @click="discountReason = r"
                        >
                            {{ r }}
                        </button>
                    </div>
                    <Input v-model="discountReason" placeholder="Reason" />
                    <InputError :message="form.errors.discount_reason" />
                    <p
                        v-if="overLimit"
                        class="text-sm font-semibold text-amber-700 dark:text-amber-400"
                    >
                        Above {{ settings.discount_limit }}% — needs manager
                        approval.
                    </p>
                </template>
            </div>

            <div class="flex flex-col gap-1 border-t pt-3 text-sm">
                <div class="flex justify-between">
                    <span>Subtotal</span
                    ><span class="tabular-nums">{{ rs(totals.subtotal) }}</span>
                </div>
                <div
                    v-if="totals.discount"
                    class="flex justify-between text-green-700 dark:text-green-400"
                >
                    <span>Discount</span
                    ><span class="tabular-nums"
                        >− {{ rs(totals.discount) }}</span
                    >
                </div>
                <div class="flex justify-between text-muted-foreground">
                    <span>Service charge ({{ settings.service_percent }}%)</span
                    ><span class="tabular-nums">{{ rs(totals.service) }}</span>
                </div>
                <div class="flex justify-between text-muted-foreground">
                    <span>VAT ({{ settings.vat_percent }}%)</span
                    ><span class="tabular-nums">{{ rs(totals.vat) }}</span>
                </div>
                <div
                    v-if="
                        toPaisa(minSpend) > 0 &&
                        totals.subtotal < toPaisa(minSpend)
                    "
                    class="rounded-md bg-amber-50 p-2 text-xs font-semibold text-amber-900 dark:bg-amber-950/40 dark:text-amber-100"
                >
                    Below this seat's minimum spend of {{ rs(minSpend) }}
                </div>
                <div
                    v-if="toPaisa(advanceLeft) > 0"
                    class="rounded-md bg-sky-50 p-2 text-xs font-semibold text-sky-900 dark:bg-sky-950/40 dark:text-sky-100"
                >
                    Booking advance available: {{ rs(advanceLeft) }}. Pay with
                    "Booking advance".
                </div>
                <div
                    v-if="totals.roundOff"
                    class="flex justify-between text-muted-foreground"
                >
                    <span>Round off</span
                    ><span class="tabular-nums">{{ rs(totals.roundOff) }}</span>
                </div>
                <div class="flex justify-between pt-1 text-2xl font-bold">
                    <span>Total</span
                    ><span class="tabular-nums">{{ rs(totals.total) }}</span>
                </div>
                <div
                    v-if="difference !== 0"
                    class="flex justify-between font-semibold text-red-600"
                >
                    <span>{{
                        difference > 0 ? 'Still to pay' : 'Paying too much'
                    }}</span
                    ><span class="tabular-nums">{{
                        rs(Math.abs(difference))
                    }}</span>
                </div>
            </div>

            <template v-if="needsApproval && !can.approve">
                <p class="text-sm font-semibold">Manager approval</p>
                <Input
                    v-model="form.approver_username"
                    placeholder="Manager username"
                    autocomplete="off"
                />
                <Input
                    v-model="form.approver_secret"
                    type="password"
                    placeholder="Manager PIN or password"
                    autocomplete="off"
                />
            </template>
            <InputError
                :message="
                    form.errors.approver_username ||
                    form.errors.payments ||
                    errorFor('order')
                "
            />

            <Button
                class="h-14 text-base"
                :disabled="
                    form.processing ||
                    sepForm.processing ||
                    (mode === 'bills' ? !allGiven : difference !== 0)
                "
                @click="pay"
                >{{
                    mode === 'bills'
                        ? allGiven
                            ? `Pay ${people.length} separate bills · ${rs(totals.total)}`
                            : 'Give every item to someone first'
                        : `Take payment · ${rs(totals.total)}`
                }}</Button
            >
            <p class="text-center text-xs text-muted-foreground">
                {{
                    settings.auto_print
                        ? 'The bill prints after payment.'
                        : 'Print the bill from Bills after payment.'
                }}
            </p>
        </aside>
    </div>
</template>
