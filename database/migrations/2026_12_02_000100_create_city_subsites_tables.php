<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('china_regions')) {
            Schema::create('china_regions', function (Blueprint $table): void {
                $table->string('adcode', 12)->primary();
                $table->string('parent_adcode', 12)->nullable()->index();
                $table->string('province_adcode', 12)->index();
                $table->string('city_adcode', 12)->nullable()->index();
                $table->unsignedTinyInteger('level')->index();
                $table->string('region_kind', 32)->index();
                $table->string('name', 64);
                $table->string('short_name', 64);
                $table->string('province_short_name', 32);
                $table->string('pinyin', 100)->index();
                $table->string('pinyin_short', 32)->index();
                $table->string('default_slug', 63)->unique();
                $table->unsignedTinyInteger('tier')->default(4)->index();
                $table->boolean('is_hk_mo_tw')->default(false)->index();
                $table->unsignedInteger('sort_order')->default(0)->index();
                $table->boolean('is_enabled')->default(true)->index();
                $table->timestamps();

                $table->index(['province_adcode', 'level']);
                $table->index(['parent_adcode', 'sort_order']);
            });
        }

        if (! Schema::hasTable('city_subsite_configs')) {
            Schema::create('city_subsite_configs', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120)->default('主站全国城市分站');
                $table->string('target_type', 32)->default('primary')->index();
                $table->unsignedBigInteger('target_channel_id')->nullable()->index();
                $table->boolean('enabled')->default(false)->index();
                $table->string('root_domain', 190)->unique();
                $table->string('scheme', 10)->default('https');
                $table->json('reserved_subdomains')->nullable();
                $table->timestamp('wildcard_verified_at')->nullable();
                $table->json('wildcard_check_result')->nullable();

                // Rollout cadence
                $table->string('rollout_mode', 24)->default('daily_batch');
                $table->unsignedInteger('daily_rollout_limit')->default(10);
                $table->string('rollout_order', 24)->default('tier_first');
                $table->string('rollout_time_window', 16)->default('09:00-22:00');
                $table->boolean('rollout_paused')->default(false);
                $table->boolean('indexing_gate_enabled')->default(false);
                $table->unsignedInteger('min_articles_before_index')->default(3);

                // Theme & homepage
                $table->string('theme_mode', 24)->default('inherit_primary');
                $table->string('template_key', 80)->nullable();
                $table->json('homepage_settings')->nullable();

                // Unified rules
                $table->json('seo_rules')->nullable();
                $table->json('url_rules')->nullable();
                $table->json('interlink_rules')->nullable();
                $table->json('city_intro_template')->nullable();

                $table->unsignedInteger('settings_version')->default(1);
                $table->unsignedBigInteger('created_by_admin_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('city_subsites')) {
            Schema::create('city_subsites', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('config_id')->constrained('city_subsite_configs')->cascadeOnDelete();
                $table->string('region_adcode', 12)->index();
                $table->string('slug', 63);
                $table->string('hostname', 253)->unique();
                $table->string('status', 20)->default('planned')->index();
                $table->string('indexing_status', 16)->default('index')->index();
                $table->date('scheduled_launch_date')->nullable()->index();
                $table->timestamp('launched_at')->nullable()->index();
                $table->timestamp('last_content_at')->nullable()->index();

                // Per-subsite overrides (nullable => inherit global template + variables)
                $table->string('custom_site_name', 120)->nullable();
                $table->string('custom_theme_key', 80)->nullable();
                $table->string('custom_seo_title', 255)->nullable();
                $table->text('custom_seo_description')->nullable();
                $table->string('custom_seo_keywords', 500)->nullable();
                $table->string('intro_title', 200)->nullable();
                $table->text('intro_summary')->nullable();
                $table->longText('intro_content')->nullable();
                $table->string('intro_source', 24)->default('template');
                $table->json('custom_settings')->nullable();

                $table->unsignedInteger('article_count')->default(0);
                $table->unsignedInteger('topic_count')->default(0);
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();

                $table->unique(['config_id', 'region_adcode']);
                $table->index(['config_id', 'status']);
                $table->index(['config_id', 'status', 'scheduled_launch_date']);
            });
        }

        if (! Schema::hasTable('city_subsite_articles')) {
            Schema::create('city_subsite_articles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('city_subsite_id')->constrained('city_subsites')->cascadeOnDelete();
                $table->unsignedBigInteger('article_id')->index();
                $table->unsignedBigInteger('task_id')->nullable()->index();
                $table->string('source_type', 24)->default('manual')->index();
                $table->string('status', 20)->default('published')->index();

                // Per-subsite content overrides (do not mutate primary article)
                $table->string('custom_title', 255)->nullable();
                $table->text('custom_excerpt')->nullable();
                $table->longText('custom_content')->nullable();
                $table->string('custom_keywords', 500)->nullable();
                $table->text('custom_meta_description')->nullable();
                $table->string('title_localized_mode', 24)->default('as_is');

                $table->timestamp('published_at')->nullable()->index();
                $table->softDeletes();
                $table->timestamps();

                $table->unique(['city_subsite_id', 'article_id']);
                $table->index(['city_subsite_id', 'status', 'published_at']);
            });
        }

        if (! Schema::hasTable('city_subsite_rollout_logs')) {
            Schema::create('city_subsite_rollout_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('config_id')->constrained('city_subsite_configs')->cascadeOnDelete();
                $table->string('trigger', 24)->default('scheduled');
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->unsignedInteger('requested_count')->default(0);
                $table->unsignedInteger('launched_count')->default(0);
                $table->json('launched_subsite_ids')->nullable();
                $table->string('status', 24)->default('completed');
                $table->text('message')->nullable();
                $table->timestamps();

                $table->index(['config_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('task_city_subsite_policies')) {
            Schema::create('task_city_subsite_policies', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('task_id')->unique();
                $table->boolean('enabled')->default(false)->index();
                $table->foreignId('config_id')->nullable()->constrained('city_subsite_configs')->nullOnDelete();
                $table->string('scope_mode', 32)->default('all_online');
                $table->json('allowed_levels')->nullable();
                $table->string('routing_strategy', 32)->default('random_balanced');
                $table->unsignedSmallInteger('targets_per_article')->default(1);
                $table->string('localization_mode', 24)->default('as_is');
                $table->string('title_template', 255)->nullable();
                $table->unsignedInteger('daily_limit_per_subsite')->nullable();
                $table->unsignedBigInteger('city_cursor')->default(0);
                $table->json('sync_source_config')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('task_city_subsite_targets')) {
            Schema::create('task_city_subsite_targets', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('policy_id')->constrained('task_city_subsite_policies')->cascadeOnDelete();
                $table->string('target_type', 20)->default('region');
                $table->string('region_adcode', 12)->nullable()->index();
                $table->unsignedBigInteger('city_subsite_id')->nullable()->index();
                $table->boolean('include_descendants')->default(true);
                $table->timestamps();

                $table->index(['policy_id', 'target_type']);
            });
        }

        if (Schema::hasTable('view_logs') && ! Schema::hasColumn('view_logs', 'city_subsite_id')) {
            Schema::table('view_logs', function (Blueprint $table): void {
                $table->unsignedBigInteger('city_subsite_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('lead_submissions') && ! Schema::hasColumn('lead_submissions', 'city_subsite_id')) {
            Schema::table('lead_submissions', function (Blueprint $table): void {
                $table->unsignedBigInteger('city_subsite_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('lead_submissions') && Schema::hasColumn('lead_submissions', 'city_subsite_id')) {
            Schema::table('lead_submissions', function (Blueprint $table): void {
                $table->dropIndex(['city_subsite_id']);
                $table->dropColumn('city_subsite_id');
            });
        }

        if (Schema::hasTable('view_logs') && Schema::hasColumn('view_logs', 'city_subsite_id')) {
            Schema::table('view_logs', function (Blueprint $table): void {
                $table->dropIndex(['city_subsite_id']);
                $table->dropColumn('city_subsite_id');
            });
        }

        Schema::dropIfExists('task_city_subsite_targets');
        Schema::dropIfExists('task_city_subsite_policies');
        Schema::dropIfExists('city_subsite_rollout_logs');
        Schema::dropIfExists('city_subsite_articles');
        Schema::dropIfExists('city_subsites');
        Schema::dropIfExists('city_subsite_configs');
        Schema::dropIfExists('china_regions');
    }
};
