<?php

declare(strict_types=1);

namespace App\Actions\Guest;

use App\Actions\Pos\AddOrderItem;
use App\Actions\Pos\OpenOrder;
use App\Actions\Pos\SendKot;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\ServiceCall;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff accept or reject a QR order (FR-5.3). Accept = the items join the table's open order
 * (opened now if the cabin had none) and go straight to the kitchen / bar as a KOT.
 * Prices come from the menu at this moment; items no longer available are skipped and listed.
 */
final class HandleGuestOrder
{
    public function __construct(
        private readonly OpenOrder $openOrder,
        private readonly AddOrderItem $addItem,
        private readonly SendKot $sendKot,
    ) {}

    /**
     * @return array{order_id: int, added: int, skipped: list<string>}
     */
    public function accept(GuestOrder $guestOrder, User $user): array
    {
        return DB::transaction(function () use ($guestOrder, $user): array {
            $guestOrder = $this->lockPending($guestOrder);
            $table = DiningTable::query()->whereKey($guestOrder->dining_table_id)->lockForUpdate()->firstOrFail();

            $order = Order::query()->where('dining_table_id', $table->id)->where('status', OrderStatus::Open->value)->first();
            if ($order === null) {
                if ($table->status === TableStatus::Cleaning) {
                    $table->setStatus(TableStatus::Free);
                }
                $order = $this->openOrder->handle($user, OrderType::DineIn, $table->id, ['guests' => 1, 'note' => 'Opened from QR order']);
            }

            $added = 0;
            $skipped = [];
            foreach ($guestOrder->items as $line) {
                $menuItem = MenuItem::query()->find((int) $line['menu_item_id']);
                if ($menuItem === null) {
                    continue;
                }
                try {
                    $this->addItem->handle($order, $menuItem, (int) $line['quantity'], [], $guestOrder->note !== null ? mb_substr('QR: '.$guestOrder->note, 0, 100) : 'QR order', $user);
                    $added++;
                } catch (ValidationException) {
                    $skipped[] = $menuItem->name;
                }
            }
            if ($added === 0) {
                throw ValidationException::withMessages(['order' => __('None of these items can be ordered now. Reject the order and tell the guest.')]);
            }
            $this->sendKot->handle($order, $user);

            $guestOrder->forceFill(['status' => 'accepted', 'order_id' => $order->id, 'handled_by' => $user->id, 'handled_at' => now(), 'reason' => $skipped === [] ? null : 'Not available: '.implode(', ', $skipped)])->save();
            $this->closeCall($guestOrder, $user);
            Audit::record('guest_order.accepted', $order, ['table' => $table->code, 'items' => $added, 'skipped' => $skipped], $user);

            return ['order_id' => $order->id, 'added' => $added, 'skipped' => $skipped];
        });
    }

    public function reject(GuestOrder $guestOrder, User $user, ?string $reason): void
    {
        DB::transaction(function () use ($guestOrder, $user, $reason): void {
            $guestOrder = $this->lockPending($guestOrder);
            $guestOrder->forceFill(['status' => 'rejected', 'reason' => $reason, 'handled_by' => $user->id, 'handled_at' => now()])->save();
            $this->closeCall($guestOrder, $user);
            Audit::record('guest_order.rejected', $guestOrder->diningTable, ['reason' => $reason], $user);
        });
    }

    private function lockPending(GuestOrder $guestOrder): GuestOrder
    {
        $fresh = GuestOrder::query()->whereKey($guestOrder->id)->lockForUpdate()->firstOrFail();
        if ($fresh->status !== 'pending') {
            throw ValidationException::withMessages(['order' => __('This QR order was already handled.')]);
        }

        return $fresh;
    }

    private function closeCall(GuestOrder $guestOrder, User $user): void
    {
        if ($guestOrder->service_call_id === null) {
            return;
        }
        ServiceCall::query()->whereKey($guestOrder->service_call_id)->update([
            'status' => 'done', 'accepted_by' => $user->id, 'accepted_at' => now(), 'done_at' => now(),
            'order_id' => $guestOrder->order_id,
        ]);
    }
}
