<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * A name typed at the table or bill becomes a customer when money is put on due under it:
 * an existing active customer with the same name (any case) is used, otherwise one is created
 * with the default due limit (FR-8.1). Audited like any new customer.
 */
final class CustomerByName
{
    public static function resolve(?int $customerId, ?string $name, User $by): ?int
    {
        if ($customerId !== null) {
            return $customerId;
        }
        $name = trim((string) $name);
        // "Person 1", "Shared", "Guest 2" are seat labels, not people: a due needs a real name.
        if ($name === '' || preg_match('/^(person|guest|shared)\s*\d*$/i', $name) === 1) {
            return null;
        }
        if (mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['payments' => __('That customer name is too long.')]);
        }
        $existing = Customer::query()->where('is_active', true)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->orderBy('id')->first();
        if ($existing !== null) {
            return $existing->id;
        }

        $customer = new Customer(['name' => $name]);
        $customer->forceFill(['credit_limit' => Money::fromPaisa(Money::toPaisa(Settings::string('default_credit_limit'))), 'is_active' => true])->save();
        Audit::record('customer.created', $customer, ['name' => $customer->name, 'from' => 'bill'], $by);

        return $customer->id;
    }
}
