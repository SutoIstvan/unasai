<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Прикреплённые к товару документы старого шопа (ci_product_files): [{name, title}]. */
    public function up(): void
    {
        Schema::table('legacy_products', function (Blueprint $table) {
            $table->json('attachments')->nullable()->after('images');
        });
    }

    public function down(): void
    {
        Schema::table('legacy_products', function (Blueprint $table) {
            $table->dropColumn('attachments');
        });
    }
};
