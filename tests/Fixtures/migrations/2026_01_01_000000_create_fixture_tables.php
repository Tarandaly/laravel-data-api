<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 2)->unique();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->default(1);
            $table->foreignId('country_id')->nullable()->constrained('countries')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('email')->nullable()->unique();
            $table->string('phone', 50)->nullable();
            $table->string('status', 20)->default('active');
            $table->json('tags')->nullable();
            $table->decimal('balance', 10, 2)->default(0);
            $table->date('birthday')->nullable();
            $table->time('opens_at')->nullable();
            $table->dateTime('last_visit_at')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->string('secret_note')->nullable();
            $table->boolean('archived')->default(false);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->decimal('price', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->unsignedInteger('quantity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('products');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('countries');
        Schema::dropIfExists('users');
    }
};
