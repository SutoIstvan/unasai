<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->unsignedBigInteger('legacy_user_id')->nullable()->index();
            $table->string('legacy_status', 30)->index();
            $table->string('email')->nullable()->index();
            $table->string('name')->nullable();
            $table->timestamp('ordered_at')->nullable()->index();
            $table->unsignedInteger('payment_option_id')->nullable();
            $table->unsignedInteger('transport_option_id')->nullable();
            $table->unsignedInteger('shipping_cost')->default(0);
            $table->decimal('total_gross', 12, 2)->default(0);
            $table->unsignedInteger('items_count')->default(0);
            $table->json('items');
            $table->json('customer_data');
            $table->text('user_note')->nullable();
            $table->text('admin_note')->nullable();

            $table->string('unas_key', 50)->nullable();
            $table->string('unas_status', 20)->nullable()->index();
            $table->text('unas_error')->nullable();
            $table->timestamp('unas_uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
