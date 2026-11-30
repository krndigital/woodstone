<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Customers who owe money right now (due book balance above zero), biggest first.
 */
final class Owing
{
    /**
     * @return list<array{id: int, name: string, phone: string|null, balance: string}>
     */
    public static function list(): array
    {
        $rows = [];
        foreach (DB::table('ledger_entries')->join('customers', 'customers.id', '=', 'ledger_entries.customer_id')
            ->groupBy('ledger_entries.customer_id', 'customers.name', 'customers.phone')
            ->selectRaw('ledger_entries.customer_id as id, customers.name as name, customers.phone as phone, SUM(ledger_entries.amount) as balance')
            ->get() as $r) {
            $paisa = Money::fromDbSum($r->balance);
            if ($paisa > 0) {
                $rows[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'phone' => $r->phone === null ? null : (string) $r->phone, 'balance' => Money::fromPaisa($paisa)];
            }
        }
        usort($rows, fn (array $a, array $b): int => Money::toPaisa($b['balance']) <=> Money::toPaisa($a['balance']));

        return $rows;
    }
}
