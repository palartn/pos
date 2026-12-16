<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
        });

        // الأسطر السابقة: المخزن الذي حُدِّد في رأس المستند
        DB::table('purchase_items')->whereNull('warehouse_id')->update([
            'warehouse_id' => DB::raw('(select warehouse_id from purchases where purchases.id = purchase_items.purchase_id)'),
        ]);

        DB::table('purchase_return_items')->whereNull('warehouse_id')->update([
            'warehouse_id' => DB::raw('(select warehouse_id from purchase_returns where purchase_returns.id = purchase_return_items.purchase_return_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('purchase_return_items', fn (Blueprint $t) => $t->dropConstrainedForeignId('warehouse_id'));
        Schema::table('purchase_items', fn (Blueprint $t) => $t->dropConstrainedForeignId('warehouse_id'));
    }
};
