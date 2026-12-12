<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Когда товар временно сделан покупаемым в UNAS для импорта истории заказов
     * (UNAS не создаёт заказ с товаром в статусе 0/3). null — товар в своём обычном состоянии.
     */
    public function up(): void
    {
        Schema::table('legacy_products', function (Blueprint $table) {
            $table->timestamp('unas_order_unlocked_at')->nullable()->after('unas_relations_at');
        });
    }

    public function down(): void
    {
        Schema::table('legacy_products', function (Blueprint $table) {
            $table->dropColumn('unas_order_unlocked_at');
        });
    }
};
