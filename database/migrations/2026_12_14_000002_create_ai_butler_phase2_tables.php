<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_butler_interactions')) {
            Schema::create('ai_butler_interactions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('conversation_id', 64);
                $table->unsignedBigInteger('admin_id');
                $table->string('kind', 32); // question | plan_review | approval
                $table->string('status', 32)->default('pending'); // pending | approved | rejected | answered | expired
                $table->string('harness_boot_id', 64)->nullable();
                $table->string('tool_name', 64)->nullable();
                $table->string('action_name', 64)->nullable();
                $table->string('title', 255);
                $table->text('summary')->nullable();
                $table->json('payload');
                $table->string('parameter_digest', 64)->nullable();
                $table->string('target_digest', 64)->nullable();
                $table->json('decision_payload')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->index(['conversation_id', 'status']);
                $table->index(['admin_id', 'status']);
                $table->index('expires_at');
                $table->foreign('conversation_id')
                    ->references('id')
                    ->on('agent_conversations')
                    ->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('ai_butler_attachments')) {
            Schema::create('ai_butler_attachments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('conversation_id', 64);
                $table->unsignedBigInteger('admin_id');
                $table->string('direction', 16)->default('inbound'); // inbound | outbound
                $table->string('original_name', 255);
                $table->string('mime_type', 128);
                $table->unsignedBigInteger('size_bytes')->default(0);
                $table->string('storage_disk', 32)->default('local');
                $table->string('storage_path', 512);
                $table->string('sha256', 64)->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('consumed_at')->nullable();
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->index(['conversation_id', 'direction']);
                $table->index(['admin_id', 'direction']);
                $table->index('expires_at');
                $table->foreign('conversation_id')
                    ->references('id')
                    ->on('agent_conversations')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_butler_attachments');
        Schema::dropIfExists('ai_butler_interactions');
    }
};
