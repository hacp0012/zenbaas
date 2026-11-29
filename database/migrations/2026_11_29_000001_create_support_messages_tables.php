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
        Schema::create('support_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('app_id')->nullable()->constrained('apps')->nullOnDelete();
            $table->string('category', 40)->default('support');
            $table->string('priority', 20)->default('normal');
            $table->string('status', 20)->default('open');
            $table->string('subject', 160);
            $table->text('body');
            $table->boolean('sent_via_email')->default(false);
            $table->string('email_recipient', 255)->nullable();
            $table->timestamp('admin_read_at')->nullable();
            $table->timestamp('client_read_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('admin_read_at');
        });

        Schema::create('support_message_replies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_message_id')->constrained('support_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_admin_reply')->default(false);
            $table->text('body');
            $table->timestamps();

            $table->index(['support_message_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('support_message_replies');
        Schema::dropIfExists('support_messages');
    }
};
