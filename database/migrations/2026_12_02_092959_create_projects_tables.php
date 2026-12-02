<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('projects')) {
            Schema::create('projects', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120);
                $table->string('slug', 80)->unique();
                $table->string('client_name', 120)->nullable();
                $table->text('description')->nullable();
                $table->string('status', 20)->default('active')->index();
                $table->boolean('is_default')->default(false)->index();
                $table->foreignId('created_by_admin_id')
                    ->nullable()
                    ->constrained('admins')
                    ->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('project_site_bindings')) {
            Schema::create('project_site_bindings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('project_id')
                    ->constrained('projects')
                    ->cascadeOnDelete();
                $table->string('binding_type', 32)->index();
                $table->string('binding_key', 64)->unique();
                $table->foreignId('distribution_channel_id')
                    ->nullable()
                    ->unique()
                    ->constrained('distribution_channels')
                    ->cascadeOnDelete();
                $table->foreignId('hosted_site_profile_id')
                    ->nullable()
                    ->unique()
                    ->constrained('hosted_site_profiles')
                    ->cascadeOnDelete();
                $table->boolean('is_primary_binding')->default(false);
                $table->timestamps();

                $table->index(['project_id', 'binding_type'], 'project_site_bindings_project_type_idx');
            });
        }

        if (! Schema::hasTable('project_members')) {
            Schema::create('project_members', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('project_id')
                    ->constrained('projects')
                    ->cascadeOnDelete();
                $table->foreignId('admin_id')
                    ->constrained('admins')
                    ->cascadeOnDelete();
                $table->boolean('can_export_leads')->default(true);
                $table->foreignId('assigned_by_admin_id')
                    ->nullable()
                    ->constrained('admins')
                    ->nullOnDelete();
                $table->timestamps();

                $table->unique(['project_id', 'admin_id'], 'project_members_project_admin_unique');
                $table->index(['admin_id', 'project_id'], 'project_members_admin_project_idx');
            });
        }

        $this->seedDefaultProjectIfMissing();
    }

    public function down(): void
    {
        Schema::dropIfExists('project_members');
        Schema::dropIfExists('project_site_bindings');
        Schema::dropIfExists('projects');
    }

    private function seedDefaultProjectIfMissing(): void
    {
        if (! Schema::hasTable('projects') || ! Schema::hasTable('project_site_bindings')) {
            return;
        }

        $existingId = DB::table('projects')->where('is_default', true)->value('id');
        if ($existingId !== null) {
            return;
        }

        $siteName = '';
        if (Schema::hasTable('site_settings')) {
            $rawSiteName = DB::table('site_settings')->where('setting_key', 'site_name')->value('setting_value');
            $siteName = trim((string) ($rawSiteName ?? ''));
        }
        if ($siteName === '') {
            $siteName = trim((string) config('geoflow.site_name', 'GEOFlow')) ?: 'GEOFlow';
        }

        $now = now();
        $projectId = DB::table('projects')->insertGetId([
            'name' => $siteName,
            'slug' => 'default-primary-site',
            'client_name' => null,
            'description' => null,
            'status' => 'active',
            'is_default' => true,
            'created_by_admin_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('project_site_bindings')->insert([
            'project_id' => $projectId,
            'binding_type' => 'primary',
            'binding_key' => 'primary',
            'distribution_channel_id' => null,
            'hosted_site_profile_id' => null,
            'is_primary_binding' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
