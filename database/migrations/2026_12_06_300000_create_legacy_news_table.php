<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Новости старого сайта (ci_news, /hir/{id}/{slug}) → записи блога UNAS (setPageContent, тип blog)
 * на странице «Hírek».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_news', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->string('title');
            $table->string('sef_url')->nullable();
            $table->longText('teaser')->nullable();
            $table->longText('body')->nullable();
            $table->boolean('published')->default(true);
            $table->timestamp('published_at')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();
            $table->timestamp('legacy_updated_at')->nullable();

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
        Schema::dropIfExists('legacy_news');
    }
};
