<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who in a shared table / cabin ordered the item, for separate bills (FR-4.5).
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('guest', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('guest'));
    }
};
