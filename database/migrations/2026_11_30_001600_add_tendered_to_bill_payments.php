<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cash the guest handed over; change = tendered - amount (printed on the bill, daily report).
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->decimal('tendered', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bill_payments', fn (Blueprint $table) => $table->dropColumn('tendered'));
    }
};
