<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Условие показа стикера в UNAS: manual — только на привязанных товарах,
 * sale — автоматически на всех товарах с акционной ценой, и т.д.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legacy_labels', function (Blueprint $table): void {
            $table->string('auto_condition', 30)->default('manual')->after('visible_on_details');
        });

        // «Akciós» — на товарах с настоящей акционной ценой старого шопа (без постоянных скидок производителя)
        DB::table('legacy_labels')->where('name', 'Akciós')->update(['enabled' => true, 'auto_condition' => 'legacy_action']);
    }

    public function down(): void
    {
        Schema::table('legacy_labels', function (Blueprint $table): void {
            $table->dropColumn('auto_condition');
        });
    }
};
