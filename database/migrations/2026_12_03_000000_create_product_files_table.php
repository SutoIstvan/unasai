<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_files', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->unsignedBigInteger('csv_product_id')->index();
            $table->string('filename');
            $table->string('title')->nullable();
            $table->string('source_url', 2048);
            $table->string('unas_url', 2048)->nullable();
            $table->string('upload_status', 20)->default('new');
            $table->text('error')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();

            $table->index('filename');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_files');
    }
};
