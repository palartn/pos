<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();   // المخزن الذي يُباع منه الصنف
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();   // المخزن الذي خُصم منه
        });

        $default = DB::table('warehouses')->where('is_default', true)->value('id') ?? DB::table('warehouses')->min('id');

        // الأصناف الحالية: تُربط بالمخزن الذي فيه أكبر رصيد منها، وإلا بالمخزن الافتراضي
        DB::table('products')->orderBy('id')->get(['id'])->each(function ($p) use ($default) {
            $best = DB::table('product_stocks')->where('product_id', $p->id)->where('quantity', '>', 0)
                ->orderByDesc('quantity')->value('warehouse_id');

            DB::table('products')->where('id', $p->id)->update(['warehouse_id' => $best ?? $default]);
        });

        DB::table('sale_items')->whereNull('warehouse_id')->update([
            'warehouse_id' => DB::raw('(select warehouse_id from sales where sales.id = sale_items.sale_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropConstrainedForeignId('warehouse_id'));
        Schema::table('products', fn (Blueprint $t) => $t->dropConstrainedForeignId('warehouse_id'));
    }
};
