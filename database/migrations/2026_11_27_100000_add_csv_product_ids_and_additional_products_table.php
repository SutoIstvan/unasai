<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedBigInteger('csv_id')->nullable();
            $table->unique('csv_id', 'products_csv_id_unique');
        });

        Schema::create('product_additional_products', function (Blueprint $table): void {
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            // Related products may be imported after the source product.
            $table->unsignedBigInteger('related_csv_id');

            $table->primary(['product_id', 'related_csv_id']);
            $table->index('related_csv_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_additional_products');

        Schema::table('products', function (Blueprint $table): void {
            $table->dropUnique('products_csv_id_unique');
            $table->dropColumn('csv_id');
        });
    }
};
