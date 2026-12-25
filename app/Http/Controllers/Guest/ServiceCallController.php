<?php

declare(strict_types=1);

namespace App\Http\Controllers\Guest;

use App\Actions\Guest\HandleGuestOrder;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ServiceCall;
use App\Models\User;
use App\Support\Audit;
use App\Support\ItemEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff side of guest calls (FR-16.5 to FR-16.10): the ringing banner polls `pending`;
 * Accept stops the ring everywhere; Done closes it. Kitchen can ping waiters ("food ready").
 */
class ServiceCallController extends Controller
{
    /**
     * Routing (FR-16.5): a waiter sees calls for their own tables and calls nobody has taken for
     * 60 seconds (escalation). Reception, cashier and managers always see every call.
     */
    public function pending(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $seesAll = $user->hasPermission(Permission::TakePayment) || $user->hasPermission(Permission::ApproveOverride);

        $calls = ServiceCall::query()->with(['diningTable', 'acceptor:id,name'])
            ->when(! $seesAll, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('order_id')
                ->orWhereIn('order_id', Order::query()->select('id')->where('waiter_id', $user->id))
                ->orWhere('created_at', '<=', now()->subSeconds(60))
                ->orWhere('accepted_by', $user->id)))
            ->whereIn('status', ['sent', 'accepted'])
            ->where('created_at', '>=', now()->subHours(3))
            ->orderBy('id')->limit(30)->get()
            ->map(function (ServiceCall $c): array {
                $guestOrder = $c->type === 'order' ? GuestOrder::query()->where('service_call_id', $c->id)->first() : null;

                return [
                    'id' => $c->id, 'table' => $c->diningTable->label(), 'place' => $c->diningTable->kind->value, 'type' => $c->type, 'type_label' => $c->typeLabel(),
                    'note' => $c->note, 'status' => $c->status, 'accepted_by' => $c->acceptor?->name,
                    'created_at' => $c->created_at?->toIso8601String(),
                    'order' => $guestOrder === null ? null : ['id' => $guestOrder->id, 'note' => $guestOrder->note] + $guestOrder->summary(),
                ];
            })->values()->all();

        return response()->json(['calls' => $calls, 'ready' => $this->readyFood($user, $seesAll), 'now' => now()->toIso8601String()]);
    }

    /**
     * Food the kitchen marked ready and nobody has served yet: the order's waiter sees their own,
     * cashier and manager see every one (and a waiter sees any left waiting over 2 minutes).
     *
     * @return list<array{order_id: int, label: string, waiter: string|null, ready_at: string|null, items: list<string>}>
     */
    private function readyFood(User $user, bool $seesAll): array
    {
        $items = OrderItem::query()->with(['order.diningTable', 'order.waiter:id,name'])
            ->where('status', OrderItemStatus::Ready)
            ->where('ready_at', '>=', now()->subHours(3))
            ->whereHas('order', fn ($o) => $o->where('status', OrderStatus::Open)
                ->when(! $seesAll, fn ($q) => $q->where(fn ($w) => $w->where('waiter_id', $user->id)->orWhereNull('waiter_id'))))
            ->orderBy('ready_at')->limit(60)->get();
        if (! $seesAll) {
            $items = $items->merge(OrderItem::query()->with(['order.diningTable', 'order.waiter:id,name'])
                ->where('status', OrderItemStatus::Ready)->where('ready_at', '<=', now()->subMinutes(2))->where('ready_at', '>=', now()->subHours(3))
                ->whereHas('order', fn ($o) => $o->where('status', OrderStatus::Open))->limit(60)->get())->unique('id');
        }
        $out = [];
        foreach ($items->groupBy('order_id') as $orderId => $group) {
            $latest = null;
            $lines = [];
            foreach ($group as $i) {
                if ($i->ready_at !== null && ($latest === null || $i->ready_at->greaterThan($latest))) {
                    $latest = $i->ready_at;
                }
                $lines[] = $i->quantity.' × '.$i->name;
            }
            $order = $group->firstOrFail()->order;
            $out[] = [
                'order_id' => (int) $orderId,
                'label' => $order->label(),
                'waiter' => $order->waiter_id === null ? null : $order->waiter->name,
                'ready_at' => $latest?->toIso8601String(),
                'items' => $lines,
            ];
        }

        return $out;
    }

    /**
     * Waiter took the ready food to the table: every ready item of the order becomes served.
     */
    public function served(Request $request, Order $order): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $ids = $order->items()->where('status', OrderItemStatus::Ready)->pluck('id')->all();
        if ($ids !== []) {
            OrderItem::query()->whereIn('id', $ids)->update(['status' => OrderItemStatus::Served->value, 'served_at' => now()]);
            ItemEvents::log($ids, 'served', $user->id);
        }

        return response()->json(['ok' => true, 'served' => count($ids)]);
    }

    public function accept(Request $request, ServiceCall $call): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($call->status !== 'sent') {
            return response()->json(['message' => __('Already taken by :name.', ['name' => $call->acceptor->name ?? 'someone'])], 409);
        }
        $call->forceFill(['status' => 'accepted', 'accepted_by' => $user->id, 'accepted_at' => now()])->save();

        return response()->json(['ok' => true]);
    }

    public function done(Request $request, ServiceCall $call): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $call->forceFill([
            'status' => 'done',
            'accepted_by' => $call->accepted_by ?? $user->id,
            'accepted_at' => $call->accepted_at ?? now(),
            'done_at' => now(),
        ])->save();

        if ($call->type === 'bill') {
            $table = $call->diningTable;
            if ($table->status === TableStatus::Occupied) {
                $table->setStatus(TableStatus::BillAsked);
            }
        }

        return response()->json(['ok' => true]);
    }

    /**
     * QR order: accept = items go to the table's order and the kitchen; reject = guest is told why.
     */
    public function acceptOrder(Request $request, GuestOrder $guestOrder, HandleGuestOrder $handle): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasPermission(Permission::UsePos), 403);
        $result = $handle->accept($guestOrder, $user);

        return response()->json(['ok' => true] + $result);
    }

    public function rejectOrder(Request $request, GuestOrder $guestOrder, HandleGuestOrder $handle): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasPermission(Permission::UsePos), 403);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:120']]);
        $handle->reject($guestOrder, $user, isset($data['reason']) ? (string) $data['reason'] : null);

        return response()->json(['ok' => true]);
    }

    /**
     * POS / kitchen ping to waiters, e.g. "Food ready for C2" (FR-16.10).
     */
    public function ping(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasPermission(Permission::UsePos) || $user->hasPermission(Permission::ViewKitchen), 403);
        $data = $request->validate([
            'dining_table_id' => ['required', 'integer', Rule::exists('dining_tables', 'id')],
            'note' => ['nullable', 'string', 'max:120'],
        ]);

        $call = new ServiceCall;
        $call->forceFill([
            'dining_table_id' => (int) $data['dining_table_id'], 'type' => 'ping',
            'note' => isset($data['note']) ? (string) $data['note'] : 'Food ready', 'status' => 'sent',
            'ip' => $request->ip(), 'public_id' => (string) Str::ulid(),
        ])->save();
        Audit::record('service.ping', DiningTable::query()->find($call->dining_table_id), ['note' => $call->note], $user);

        return response()->json(['ok' => true]);
    }
}
