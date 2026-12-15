<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->unsignedSmallInteger('leverage')->default(1)->after('average_buy_price');
            $table->decimal('margin_usdt', 24, 8)->default(0)->after('leverage');
            $table->decimal('borrowed_usdt', 24, 8)->default(0)->after('margin_usdt');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedSmallInteger('leverage')->default(1)->after('type');
            $table->decimal('margin_usdt', 24, 8)->default(0)->after('total_usdt');
        });

        DB::table('assets')
            ->where('margin_usdt', 0)
            ->update([
                'margin_usdt' => DB::raw('amount * average_buy_price'),
            ]);

        DB::table('transactions')
            ->where('margin_usdt', 0)
            ->update([
                'margin_usdt' => DB::raw('total_usdt'),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['leverage', 'margin_usdt']);
        });

        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn(['leverage', 'margin_usdt', 'borrowed_usdt']);
        });
    }
};
