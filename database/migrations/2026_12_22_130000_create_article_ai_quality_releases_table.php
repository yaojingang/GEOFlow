<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('article_ai_quality_releases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('article_id')->constrained('articles')->cascadeOnDelete();
            $table->unsignedBigInteger('task_id')->nullable();
            $table->unsignedBigInteger('article_ai_quality_check_id')->nullable();
            $table->unsignedBigInteger('carried_from_id')->nullable();
            $table->string('level', 24);
            $table->string('blocker_code', 80);
            $table->char('content_hash', 64);
            $table->string('decision', 24)->nullable();
            $table->unsignedSmallInteger('score')->nullable();
            $table->json('acknowledged')->nullable();
            $table->text('reason');
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('admin_name', 120)->nullable();
            $table->unsignedBigInteger('api_token_id')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 80)->nullable();
            $table->timestamps();

            $table->index(['article_id', 'content_hash'], 'article_quality_release_content_idx');
            $table->index(['created_at'], 'article_quality_release_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('article_ai_quality_releases');
    }
};
