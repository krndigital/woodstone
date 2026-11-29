<?php

declare(strict_types=1);

namespace App\Http\Requests\Guest;

use Illuminate\Foundation\Http\FormRequest;

/** Guest order from the QR menu: public, so only item ids and quantities are accepted. */
class GuestOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.menu_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return list<array{menu_item_id: int, quantity: int}>
     */
    public function lines(): array
    {
        /** @var list<array{menu_item_id: int|string, quantity: int|string}> $items */
        $items = (array) $this->input('items', []);

        return array_values(array_map(fn (array $l): array => ['menu_item_id' => (int) $l['menu_item_id'], 'quantity' => (int) $l['quantity']], $items));
    }
}
