<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Метки товаров старого шопа (ci_labels) → стикеры (matricák) UNAS.
 * Настройки отображения (позиция, размер, видимость) можно поменять во вкладке перед загрузкой.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_labels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->string('name');
            $table->string('image')->nullable();
            $table->string('image_url', 1024)->nullable();
            $table->unsignedTinyInteger('legacy_position')->default(0);

            // Настройки стикера в UNAS
            $table->boolean('enabled')->default(true);
            $table->string('position', 20)->default('on_top_left');
            $table->string('sticker_size', 20)->default('original');
            $table->boolean('visible_on_list')->default(true);
            $table->boolean('visible_on_details')->default(true);

            $table->unsignedBigInteger('unas_id')->nullable();
            $table->string('unas_status', 20)->nullable();
            $table->text('unas_error')->nullable();
            $table->timestamp('unas_uploaded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('legacy_label_product', function (Blueprint $table): void {
            $table->foreignId('legacy_label_id')->constrained('legacy_labels')->cascadeOnDelete();
            $table->foreignId('legacy_product_id')->constrained('legacy_products')->cascadeOnDelete();
            $table->primary(['legacy_label_id', 'legacy_product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_label_product');
        Schema::dropIfExists('legacy_labels');
    }
};
