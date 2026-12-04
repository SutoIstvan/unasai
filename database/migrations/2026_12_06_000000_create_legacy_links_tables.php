<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ссылки на старый сайт из описаний (товары, категории): одна строка на уникальный старый URL.
 * Куда ведёт ссылка теперь: target_url (вручную) → автоматически найденный товар/категория в UNAS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_links', function (Blueprint $table): void {
            $table->id();
            $table->char('url_hash', 40)->unique();      // sha1(old_url)
            $table->text('old_url');                     // нормализованный путь: /oldal/xyz
            $table->string('type', 20)->index();         // product, category, page, news, blog, gallery, file, other
            $table->nullableMorphs('target');            // найденный автоматически LegacyProduct / LegacyCategory
            $table->string('target_url', 1024)->nullable(); // вручную: новая ссылка (важнее автоматической)
            $table->boolean('unlink')->default(false);   // убрать <a>, оставить текст
            $table->string('status', 20)->index();
            $table->unsignedInteger('usages_count')->default(0);
            $table->timestamps();
        });

        // Где встречается ссылка — чтобы обновить в UNAS только затронутые описания
        Schema::create('legacy_link_usages', function (Blueprint $table): void {
            $table->foreignId('legacy_link_id')->constrained('legacy_links')->cascadeOnDelete();
            $table->string('source_type', 20); // product, category
            $table->unsignedBigInteger('source_id');
            $table->unsignedSmallInteger('occurrences')->default(1);
            $table->primary(['legacy_link_id', 'source_type', 'source_id']);
            $table->index(['source_type', 'source_id']);
        });

        // Хэш описаний, отправленных в UNAS: повторно отправляем только изменившиеся
        Schema::table('legacy_products', function (Blueprint $table): void {
            $table->string('unas_description_hash', 32)->nullable()->after('unas_images_hash');
        });

        Schema::table('legacy_categories', function (Blueprint $table): void {
            $table->string('unas_description_hash', 32)->nullable()->after('unas_error');
        });
    }

    public function down(): void
    {
        Schema::table('legacy_categories', fn (Blueprint $table) => $table->dropColumn('unas_description_hash'));
        Schema::table('legacy_products', fn (Blueprint $table) => $table->dropColumn('unas_description_hash'));
        Schema::dropIfExists('legacy_link_usages');
        Schema::dropIfExists('legacy_links');
    }
};
