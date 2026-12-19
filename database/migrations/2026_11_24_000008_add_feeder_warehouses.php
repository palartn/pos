<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('feeder_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('feeder_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('feeder_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->decimal('feeder_qty', 12, 3)->default(0);   // الجزء المسحوب من مخزن التغذية
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('feeder_warehouse_id');
            $table->dropColumn('feeder_qty');
        });

        Schema::table('categories', fn (Blueprint $t) => $t->dropConstrainedForeignId('feeder_warehouse_id'));
        Schema::table('products', fn (Blueprint $t) => $t->dropConstrainedForeignId('feeder_warehouse_id'));
    }
};
