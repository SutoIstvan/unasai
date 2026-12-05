<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Тартальми страницы старого сайта (ci_pages, /oldal/{slug}) → страницы UNAS:
 * setPageContent (блок текста) + setPage (пункт меню с SEO-URL, ссылающийся на блок).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_pages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->string('title');
            $table->string('menu_title')->nullable();
            $table->string('sef_url')->nullable();
            $table->longText('content')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('menu')->default(false);        // в главном меню старого сайта
            $table->boolean('footer_menu')->default(false); // в меню подвала
            $table->boolean('contact_form')->default(false);
            $table->boolean('front_page')->default(false);
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();
            $table->timestamp('legacy_updated_at')->nullable();

            $table->unsignedBigInteger('unas_page_id')->nullable();
            $table->unsignedBigInteger('unas_content_id')->nullable();
            $table->string('unas_status', 20)->nullable()->index();
            $table->text('unas_error')->nullable();
            $table->string('unas_description_hash', 32)->nullable();
            $table->timestamp('unas_uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_pages');
    }
};
