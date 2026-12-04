<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Остаток на складе (CSV "stock"). null = остаток неизвестен, в UNAS не отправляется
            $table->decimal('keszlet', 12, 3)->nullable()->after('egyseg');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('keszlet');
        });
    }
};
