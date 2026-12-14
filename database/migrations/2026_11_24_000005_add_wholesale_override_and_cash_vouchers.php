<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('price_override_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->string('number')->nullable()->unique();
            $table->string('status')->default('active');           // active | cancelled
            $table->unsignedBigInteger('reverses_id')->nullable();  // سند العكس يشير إلى السند الملغى
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
        });

        // ترقيم الحركات النقدية الموجودة بالترتيب
        $counters = ['expense' => 0, 'income' => 0];

        DB::table('cash_movements')->orderBy('id')->get()->each(function ($m) use (&$counters) {
            $k = $m->type === 'income' ? 'income' : 'expense';
            $counters[$k]++;

            DB::table('cash_movements')->where('id', $m->id)->update([
                'number' => ($k === 'income' ? 'IV-' : 'EV-') . str_pad((string) $counters[$k], 6, '0', STR_PAD_LEFT),
            ]);
        });

        $now = now();

        DB::table('document_sequences')->insertOrIgnore([
            ['key' => 'expense_voucher', 'label' => 'سندات صرف المصروفات', 'prefix' => 'EV-', 'padding' => 6,
                'next_number' => $counters['expense'] + 1, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'income_voucher', 'label' => 'سندات قبض الإيرادات', 'prefix' => 'IV-', 'padding' => 6,
                'next_number' => $counters['income'] + 1, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'internal_barcode', 'label' => 'الباركود الداخلي', 'prefix' => '2', 'padding' => 11,
                'next_number' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        DB::table('document_sequences')->whereIn('key', ['expense_voucher', 'income_voucher', 'internal_barcode'])->delete();

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['number', 'status', 'reverses_id', 'cancelled_at', 'cancel_reason']);
        });

        Schema::table('sales', fn (Blueprint $t) => $t->dropConstrainedForeignId('price_override_by'));
    }
};
