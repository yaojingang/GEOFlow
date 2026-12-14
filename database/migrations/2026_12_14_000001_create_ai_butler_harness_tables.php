<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conversationTable = (string) config('ai.conversations.tables.conversations', 'agent_conversations');

        Schema::create('ai_butler_sessions', function (Blueprint $table) use ($conversationTable): void {
            $table->string('conversation_id', 36)->primary();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->unsignedInteger('format_version')->default(0);
            $table->unsignedBigInteger('revision')->default(0);
            $table->string('harness_boot_id', 64)->nullable();
            $table->unsignedBigInteger('active_project_id')->nullable();
            $table->json('header_json')->nullable();
            $table->bigInteger('last_seq')->default(-1);
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();

            $table->foreign('conversation_id')->references('id')->on($conversationTable)->cascadeOnDelete();
            $table->index(['admin_id', 'updated_at'], 'ai_butler_sessions_admin_updated_idx');
            $table->index('last_event_at', 'ai_butler_sessions_last_event_idx');
        });

        Schema::create('ai_butler_session_events', function (Blueprint $table): void {
            $table->id();
            $table->string('conversation_id', 36);
            $table->unsignedBigInteger('seq');
            $table->string('event_type', 80);
            $table->boolean('ignorable')->default(false);
            $table->json('payload');
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->foreign('conversation_id')
                ->references('conversation_id')
                ->on('ai_butler_sessions')
                ->cascadeOnDelete();
            $table->unique(['conversation_id', 'seq'], 'ai_butler_session_events_conv_seq_unique');
            $table->index(['conversation_id', 'event_type'], 'ai_butler_session_events_conv_type_idx');
            $table->index('occurred_at', 'ai_butler_session_events_occurred_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_butler_session_events');
        Schema::dropIfExists('ai_butler_sessions');
    }
};
