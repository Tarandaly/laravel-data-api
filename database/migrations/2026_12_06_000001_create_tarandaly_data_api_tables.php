<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('tarandaly-data-api.connection');
    }

    public function up(): void
    {
        $tables = config('tarandaly-data-api.tables');

        // Tokens of devices and integrations: only a SHA-256 hash is kept.
        Schema::create($tables['tokens'], function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->char('token_hash', 64)->unique();
            $table->json('abilities');
            $table->string('tenant', 191)->nullable();
            $table->string('user_id', 64)->nullable()->index();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        // The change feed: one row per change of a published record.
        Schema::create($tables['changes'], function (Blueprint $table) {
            $table->id();
            $table->string('table_name', 64);
            $table->string('record_key', 255);
            $table->string('op', 8);
            $table->string('tenant', 191)->nullable();
            // UTC, written by the application (not the database clock).
            $table->dateTime('created_at', 6);
            $table->index(['table_name', 'id']);
            $table->index('created_at');
        });

        // Answers of creations sent with an Idempotency-Key.
        Schema::create($tables['idempotency'], function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('token_id');
            $table->string('idempotency_key', 128);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('status');
            $table->longText('response');
            $table->dateTime('created_at');
            $table->unique(['token_id', 'idempotency_key']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        $tables = config('tarandaly-data-api.tables');

        Schema::dropIfExists($tables['idempotency']);
        Schema::dropIfExists($tables['changes']);
        Schema::dropIfExists($tables['tokens']);
    }
};
