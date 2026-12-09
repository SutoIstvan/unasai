<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Галереи старого сайта (ci_galleries, /kepgaleria/{id}/{slug}) → страницы UNAS под «Képgaléria»:
 * блок описания (normal) + блок «Képgaléria» (image_gallery) с картинками из хранилища UNAS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_galleries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->string('title');
            $table->string('sef_url')->nullable();
            $table->longText('description')->nullable();
            $table->boolean('active')->default(true);
            $table->json('images')->nullable(); // [{path, alt, title}]
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();

            $table->unsignedBigInteger('unas_page_id')->nullable();
            $table->unsignedBigInteger('unas_content_id')->nullable();          // описание
            $table->unsignedBigInteger('unas_gallery_content_id')->nullable();  // картинки
            $table->string('unas_status', 20)->nullable()->index();
            $table->text('unas_error')->nullable();
            $table->string('unas_description_hash', 32)->nullable();
            $table->timestamp('unas_uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_galleries');
    }
};
