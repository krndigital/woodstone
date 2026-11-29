<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Separate bills: 2 to 10 people, each with their items, optional customer and one way to pay. */
class SettleSeparateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasPermission(Permission::TakePayment);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'parts' => ['required', 'array', 'min:2', 'max:10'],
            'parts.*.payer' => ['nullable', 'string', 'max:40'],
            'parts.*.customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'parts.*.method' => ['required', Rule::enum(PaymentMethod::class)->except([PaymentMethod::Advance, PaymentMethod::Points])],
            'parts.*.reference' => ['nullable', 'string', 'max:60'],
            'parts.*.qr_checked' => ['boolean'],
            'parts.*.items' => ['required', 'array'],
            'parts.*.items.*' => ['integer', 'min:0', 'max:500'],
            'approver_username' => ['nullable', 'string', 'max:60'],
            'approver_secret' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return list<array{payer: string|null, customer_id: int|null, items: array<int, int>, method: string, reference: string|null, qr_checked: bool}>
     */
    public function parts(): array
    {
        $out = [];
        foreach ((array) $this->validated('parts', []) as $p) {
            /** @var array<string, mixed> $p */
            $items = [];
            foreach ((array) ($p['items'] ?? []) as $id => $qty) {
                if ((int) $qty > 0) {
                    $items[(int) $id] = (int) $qty;
                }
            }
            $payer = isset($p['payer']) ? trim((string) $p['payer']) : '';
            $out[] = [
                'payer' => $payer !== '' ? $payer : null,
                'customer_id' => isset($p['customer_id']) ? (int) $p['customer_id'] : null,
                'items' => $items,
                'method' => (string) $p['method'],
                'reference' => isset($p['reference']) && $p['reference'] !== '' ? (string) $p['reference'] : null,
                'qr_checked' => (bool) ($p['qr_checked'] ?? false),
            ];
        }

        return $out;
    }

    /**
     * @return array{username: string|null, secret: string|null}
     */
    public function approval(): array
    {
        return [
            'username' => $this->filled('approver_username') ? $this->string('approver_username')->toString() : null,
            'secret' => $this->filled('approver_secret') ? $this->string('approver_secret')->toString() : null,
        ];
    }
}
