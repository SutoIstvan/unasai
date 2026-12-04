<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ссылки типа «файл» (/files/…, /assets/…): перенос файла в хранилище UNAS (Fájlkezelő).
 * После загрузки ссылка в описаниях автоматически ведёт на file_unas_url.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legacy_links', function (Blueprint $table): void {
            $table->unsignedBigInteger('file_size')->nullable()->after('usages_count'); // байты (HEAD со старого сайта)
            $table->string('file_status', 20)->nullable()->index()->after('file_size');
            $table->string('file_storage_path')->nullable()->after('file_status');      // папка/имя в UNAS
            $table->string('file_unas_url', 1024)->nullable()->after('file_storage_path');
            $table->text('file_error')->nullable()->after('file_unas_url');
        });
    }

    public function down(): void
    {
        Schema::table('legacy_links', function (Blueprint $table): void {
            $table->dropColumn(['file_size', 'file_status', 'file_storage_path', 'file_unas_url', 'file_error']);
        });
    }
};
