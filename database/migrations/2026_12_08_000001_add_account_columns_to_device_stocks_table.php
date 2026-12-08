<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('device_stocks', function (Blueprint $table) {
            $table->unsignedBigInteger('inventory_account_id')
                ->nullable()
                ->after('buy_price_base')
                ->comment('FK ke tabel accounts untuk Akun Persediaan barang');
            $table->unsignedBigInteger('revenue_account_id')
                ->nullable()
                ->after('inventory_account_id')
                ->comment('FK ke tabel accounts untuk Akun Pendapatan penjualan barang');

            $table->foreign('inventory_account_id')
                ->references('id')
                ->on('accounts')
                ->onDelete('set null');
            $table->foreign('revenue_account_id')
                ->references('id')
                ->on('accounts')
                ->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('device_stocks', function (Blueprint $table) {
            $table->dropForeign(['inventory_account_id']);
            $table->dropForeign(['revenue_account_id']);
            $table->dropColumn(['inventory_account_id', 'revenue_account_id']);
        });
    }
};
