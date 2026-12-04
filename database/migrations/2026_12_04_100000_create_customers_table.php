<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->unique();
            $table->string('email')->unique();
            $table->string('name')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('mobile', 50)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('reward')->default(0);
            $table->decimal('discount', 5, 2)->default(0);
            $table->boolean('newsletter')->default(false);
            $table->unsignedInteger('legacy_group_id')->nullable();

            $table->string('billing_name')->nullable();
            $table->string('billing_zip', 20)->nullable();
            $table->string('billing_city')->nullable();
            $table->string('billing_street')->nullable();
            $table->string('billing_country')->nullable();
            $table->string('tax_number', 50)->nullable();
            $table->string('company_name')->nullable();

            $table->string('shipping_name')->nullable();
            $table->string('shipping_zip', 20)->nullable();
            $table->string('shipping_city')->nullable();
            $table->string('shipping_street')->nullable();
            $table->string('shipping_country')->nullable();

            $table->text('admin_note')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('last_login_at')->nullable();

            $table->unsignedBigInteger('unas_id')->nullable();
            $table->string('unas_status', 20)->nullable()->index();
            $table->text('unas_error')->nullable();
            $table->timestamp('unas_uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
