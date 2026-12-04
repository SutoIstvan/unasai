<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Хэш списка картинок, последним отправленного в UNAS. Пока он не совпадает с текущим,
            // при загрузке шлём Images/Version — иначе UNAS не перекачивает уже существующие картинки.
            $table->string('unas_images_hash', 32)->nullable()->after('unas_uploaded_at');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('unas_images_hash');
        });
    }
};
