<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An order a guest sent from the QR menu. Staff accept it (items go to the table's order and
 * the kitchen) or reject it with a reason. Prices are taken from the menu at acceptance.
 *
 * @property int $id
 * @property int $dining_table_id
 * @property int|null $service_call_id
 * @property int|null $order_id
 * @property list<array{menu_item_id: int, quantity: int}> $items
 * @property string|null $note
 * @property string $status
 * @property string|null $reason
 */
class GuestOrder extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['items' => 'array', 'handled_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<DiningTable, $this>
     */
    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /**
     * Lines with names and current prices, for the staff banner and the guest.
     *
     * @return array{lines: list<array{name: string, quantity: int, price: string}>, total: string}
     */
    public function summary(): array
    {
        $menu = MenuItem::query()->whereIn('id', array_map(fn (array $l): int => (int) $l['menu_item_id'], $this->items))->get()->keyBy('id');
        $lines = [];
        $total = 0;
        foreach ($this->items as $l) {
            $m = $menu->get((int) $l['menu_item_id']);
            if ($m === null) {
                continue;
            }
            $qty = (int) $l['quantity'];
            $total += Money::toPaisa($m->price) * $qty;
            $lines[] = ['name' => $m->name, 'quantity' => $qty, 'price' => $m->price];
        }

        return ['lines' => $lines, 'total' => Money::fromPaisa($total)];
    }
}
