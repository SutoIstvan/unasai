<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Каталог старого вебшопа (MySQL florapack_webshop) для загрузки в UNAS с нуля:
 * производители (со скидкой), категории (дерево, со скидкой), товары и их связи.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_manufacturers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->string('name');
            $table->decimal('discount', 5, 2)->default(0); // % скидки на все товары производителя
            $table->boolean('active')->default(true);
            $table->text('short_description')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('legacy_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->foreignId('parent_id')->nullable()->constrained('legacy_categories')->nullOnDelete();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->decimal('discount', 5, 2)->default(0); // % скидки на товары категории
            $table->unsignedInteger('lft')->default(0)->index();
            $table->unsignedInteger('rgt')->default(0);
            $table->unsignedTinyInteger('depth')->default(0);
            $table->longText('short_description')->nullable();
            $table->longText('description')->nullable();
            $table->string('image_url', 1024)->nullable();
            $table->string('sef_url')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();

            $table->unsignedBigInteger('unas_id')->nullable();
            $table->string('unas_status', 20)->nullable()->index();
            $table->text('unas_error')->nullable();
            $table->timestamp('unas_uploaded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('legacy_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->index();          // ci_product_defaults.id
            $table->unsignedBigInteger('legacy_version_id')->unique(); // ci_product_versions.id
            $table->string('sku', 50)->unique();                       // нормализованный для UNAS
            $table->string('sku_original')->nullable();                // как в старой базе, если отличался
            $table->string('name');
            $table->foreignId('manufacturer_id')->nullable()->constrained('legacy_manufacturers')->nullOnDelete();
            $table->string('unit', 20)->nullable();
            $table->decimal('weight', 10, 3)->nullable();
            $table->boolean('published')->default(true);
            $table->boolean('available')->default(true);
            $table->boolean('featured')->default(false);

            $table->decimal('price_gross', 12, 2)->default(0);        // versions.price
            $table->decimal('action_price_gross', 12, 2)->nullable(); // versions.action_price (если > 0)
            $table->decimal('stock', 12, 2)->default(0);
            $table->unsignedInteger('reward')->default(0);
            $table->string('stock_info')->nullable();
            $table->string('shipping_time')->nullable();

            $table->longText('short_description')->nullable();
            $table->longText('long_description')->nullable();
            $table->string('youtube_link')->nullable();
            $table->string('sef_url')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();

            $table->json('images')->nullable(); // [{url, filename, alt, default}]
            $table->json('params')->nullable(); // [{name, value}]
            $table->timestamp('legacy_created_at')->nullable();

            $table->unsignedBigInteger('unas_id')->nullable();
            $table->string('unas_status', 20)->nullable()->index();
            $table->text('unas_error')->nullable();
            $table->string('unas_images_hash', 32)->nullable();
            $table->timestamp('unas_uploaded_at')->nullable();
            $table->timestamp('unas_relations_at')->nullable(); // когда отправлены сопутствующие товары
            $table->timestamps();
        });

        // Товар ↔ категории: is_base — основная категория UNAS, остальные — альтернативные
        Schema::create('legacy_category_product', function (Blueprint $table): void {
            $table->foreignId('legacy_product_id')->constrained('legacy_products')->cascadeOnDelete();
            $table->foreignId('legacy_category_id')->constrained('legacy_categories')->cascadeOnDelete();
            $table->boolean('is_base')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->primary(['legacy_product_id', 'legacy_category_id']);
        });

        // Сопутствующие (kiegészítő) товары
        Schema::create('legacy_product_related', function (Blueprint $table): void {
            $table->foreignId('legacy_product_id')->constrained('legacy_products')->cascadeOnDelete();
            $table->foreignId('related_product_id')->constrained('legacy_products')->cascadeOnDelete();
            $table->primary(['legacy_product_id', 'related_product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_product_related');
        Schema::dropIfExists('legacy_category_product');
        Schema::dropIfExists('legacy_products');
        Schema::dropIfExists('legacy_categories');
        Schema::dropIfExists('legacy_manufacturers');
    }
};
