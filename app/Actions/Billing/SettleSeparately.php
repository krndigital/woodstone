<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Actions\Pos\EnsureOrderOpen;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Support\Audit;
use App\Support\BillCalculator;
use App\Support\Money;
use App\Support\NumberSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Separate bills for one table or cabin (FR-4.5): friends or groups sharing a cabin each get
 * their OWN bill (own number, own customer, own payment). The items each person had are moved
 * to a new order for the same seat at payment time, then each order is settled normally,
 * so totals, stock, dues, points and the cash book work exactly as for any bill.
 */
final class SettleSeparately
{
    public function __construct(private readonly SettleOrder $settle) {}

    /**
     * @param  list<array{payer: string|null, customer_id: int|null, items: array<int, int>, method: string, reference: string|null, qr_checked: bool}>  $parts
     * @param  array{username: string|null, secret: string|null}  $approval
     * @return list<Bill>
     */
    public function handle(Order $order, User $cashier, array $parts, array $approval): array
    {
        EnsureOrderOpen::check($order);

        return DB::transaction(function () use ($order, $cashier, $parts, $approval): array {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            EnsureOrderOpen::check($order);
            if ($order->items()->where('status', OrderItemStatus::Draft->value)->exists()) {
                throw ValidationException::withMessages(['order' => __('Send or remove the items not yet sent to the kitchen first.')]);
            }

            /** @var array<int, OrderItem> $items */
            $items = $order->items()->where('status', '!=', OrderItemStatus::Void->value)->get()->keyBy('id')->all();

            // Every unit of every item must go to exactly one bill.
            $given = [];
            foreach ($parts as $i => $part) {
                if (array_sum($part['items']) < 1) {
                    throw ValidationException::withMessages(["parts.$i.items" => __('Bill :n has no items.', ['n' => $i + 1])]);
                }
                foreach ($part['items'] as $itemId => $qty) {
                    if (! isset($items[$itemId])) {
                        throw ValidationException::withMessages(["parts.$i.items" => __('An item is not on this order any more. Reload the page.')]);
                    }
                    $given[$itemId] = ($given[$itemId] ?? 0) + $qty;
                }
            }
            foreach ($items as $id => $item) {
                if (($given[$id] ?? 0) !== $item->quantity) {
                    throw ValidationException::withMessages(['parts' => __(':name: :given of :qty given to a bill. Give every item to one person.', ['name' => $item->name, 'given' => $given[$id] ?? 0, 'qty' => $item->quantity])]);
                }
            }

            // Bill 1 stays on this order; bills 2… get their own order for the same seat.
            $orders = [$order];
            foreach (array_slice($parts, 1) as $i => $part) {
                $new = new Order;
                $new->forceFill([
                    'number' => (string) NumberSequence::next('order'),
                    'type' => $order->type,
                    'dining_table_id' => $order->dining_table_id,
                    'guests' => 1,
                    'status' => OrderStatus::Open,
                    'waiter_id' => $order->waiter_id,
                    'customer_name' => $part['payer'],
                    'note' => 'Separate bill from order #'.$order->number,
                    'subtotal' => '0.00',
                    'opened_at' => $order->opened_at ?? now(),
                ])->save();
                foreach ($part['items'] as $itemId => $qty) {
                    $this->moveUnits($items[$itemId], $new, $qty);
                }
                $new->recalculate();
                $orders[] = $new;
            }
            $order->forceFill(['guests' => max(1, $order->guests - count($parts) + 1), 'customer_name' => $parts[0]['payer'] ?? $order->customer_name])->save();
            $order->recalculate();

            Audit::record('order.split_bills', $order, ['bills' => count($parts), 'orders' => array_map(fn (Order $o): string => $o->number, $orders)], $cashier);

            $bills = [];
            foreach ($parts as $i => $part) {
                $o = $orders[$i]->fresh() ?? $orders[$i];
                $total = BillCalculator::forOrder($o, null, '0')['total'];
                $method = PaymentMethod::from($part['method']);
                $bills[] = $this->settle->handle($o, $cashier, ['type' => null, 'value' => '0', 'reason' => null], [[
                    'payer' => $part['payer'],
                    'method' => $method->value,
                    'amount' => Money::fromPaisa($total),
                    'customer_id' => $method === PaymentMethod::Due ? $part['customer_id'] : null,
                    'reference' => $part['reference'],
                    'qr_checked' => $part['qr_checked'],
                ]], $approval, $part['customer_id']);
            }

            return $bills;
        });
    }

    /** Moves $qty units of an item to another order, splitting the line when only some units go. */
    private function moveUnits(OrderItem $item, Order $to, int $qty): void
    {
        $item->refresh();
        if ($qty >= $item->quantity) {
            $item->forceFill(['order_id' => $to->id])->save();

            return;
        }
        $unit = intdiv(Money::toPaisa($item->line_total), max(1, $item->quantity));
        $moved = $item->replicate();
        $moved->forceFill(['order_id' => $to->id, 'quantity' => $qty, 'line_total' => Money::fromPaisa($unit * $qty)])->save();
        $left = $item->quantity - $qty;
        $item->forceFill(['quantity' => $left, 'line_total' => Money::fromPaisa(Money::toPaisa($item->line_total) - $unit * $qty)])->save();
    }
}
