<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mcp_oauth_clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 255);
            $table->json('redirect_uris');
            $table->string('client_uri', 2048)->nullable();
            $table->string('logo_uri', 2048)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mcp_oauth_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code_hash', 64)->unique();
            $table->foreignUuid('client_id')->constrained('mcp_oauth_clients')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('redirect_uri', 1024);
            $table->string('code_challenge', 255);
            $table->string('code_challenge_method', 16)->default('S256');
            $table->string('scope', 255)->default('mcp:use');
            $table->string('resource', 512)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'expires_at']);
            $table->index(['app_id', 'user_id']);
        });

        Schema::create('mcp_oauth_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->constrained('mcp_oauth_clients')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('access_token_hash', 64)->unique();
            $table->string('refresh_token_hash', 64)->nullable()->unique();
            $table->string('scope', 255)->default('mcp:use');
            $table->string('resource', 512)->nullable();
            $table->timestamp('access_expires_at');
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['app_id', 'revoked_at']);
            $table->index(['user_id', 'app_id']);
            $table->index('access_expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_tokens');
        Schema::dropIfExists('mcp_oauth_codes');
        Schema::dropIfExists('mcp_oauth_clients');
    }
};
