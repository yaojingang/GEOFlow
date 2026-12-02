<?php

/**
 * 后台管理员（表 `admins`）。
 *
 * Blade 后台与 API 审计共用；会话登录使用 `admin` guard。密码 `hashed` cast；`name` 访问器供界面展示。
 */

namespace App\Models;

use App\Enums\AdminRole;
use App\Services\Admin\AdminAuthorizationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class Admin extends Authenticatable
{
    use HasApiTokens;

    public const AUTH_VERSION_SESSION_KEY = 'admin_auth_version';

    protected $table = 'admins';

    protected $attributes = [
        'role' => 'admin',
        'project_scope_mode' => 'all',
        'status' => 'active',
        'auth_version' => 1,
        'ai_config_access_version' => 1,
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $fillable = [
        'username',
        'password',
        'email',
        'display_name',
        'role',
        'project_scope_mode',
        'status',
        'created_by',
        'last_login',
        'auth_version',
        'welcome_seen_version',
        'welcome_dismissed_at',
    ];

    protected function casts(): array
    {
        return [
            'last_login' => 'datetime',
            'welcome_dismissed_at' => 'datetime',
            'created_by' => 'integer',
            'auth_version' => 'integer',
            'shared_ai_config_owner_id' => 'integer',
            'ai_config_access_version' => 'integer',
            'password' => 'hashed',
        ];
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    /**
     * 顶栏等使用 `name` 展示。
     */
    public function getNameAttribute(): string
    {
        $display = trim((string) $this->display_name);

        return $display !== '' ? $display : (string) $this->username;
    }

    public function adminRole(): AdminRole
    {
        return AdminRole::fromRaw($this->role);
    }

    public function roleLabel(): string
    {
        return $this->adminRole()->label();
    }

    /**
     * 统一判断超级管理员角色，兼容历史脏值 superadmin。
     */
    public function isSuperAdmin(): bool
    {
        return $this->adminRole() === AdminRole::SuperAdmin;
    }

    public function isAdmin(): bool
    {
        return $this->adminRole() === AdminRole::Admin;
    }

    public function isStaff(): bool
    {
        return $this->adminRole() === AdminRole::Staff;
    }

    public function isClient(): bool
    {
        return $this->adminRole() === AdminRole::Client;
    }

    public function isInternalOperator(): bool
    {
        return ! $this->isClient();
    }

    public function effectiveProjectScopeMode(): string
    {
        if ($this->isSuperAdmin()) {
            return 'all';
        }

        if ($this->adminRole()->enforcesAssignedProjectScope()) {
            return 'assigned';
        }

        return strtolower(trim((string) ($this->project_scope_mode ?? 'all'))) === 'assigned'
            ? 'assigned'
            : 'all';
    }

    public function usesAssignedProjectScope(): bool
    {
        return $this->effectiveProjectScopeMode() === 'assigned';
    }

    public function canUseAiExecution(): bool
    {
        return $this->adminRole()->supportsAiExecution();
    }

    public function canUseApiTokens(): bool
    {
        return $this->adminRole()->supportsApiTokens() && ! $this->usesAssignedProjectScope();
    }

    public function canUseBrowserOperations(): bool
    {
        return $this->adminRole()->supportsBrowserOperations();
    }

    public function homeRoute(): string
    {
        return $this->adminRole()->homeRoute();
    }

    public function hasPermission(string $permission): bool
    {
        return app(AdminAuthorizationService::class)->allows($this, $permission);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function scopeSuperAdmins(Builder $query): Builder
    {
        return $query->whereIn('role', ['super_admin', 'superadmin']);
    }

    public function canManageProtectedWorkflows(): bool
    {
        return $this->isSuperAdmin();
    }

    public function revokeAuthenticationCredentials(): void
    {
        DB::transaction(function (): void {
            /** @var self $admin */
            $admin = self::query()
                ->whereKey($this->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $admin->forceFill([
                'auth_version' => (int) $admin->auth_version + 1,
                'remember_token' => Str::random(60),
            ])->save();
            $admin->tokens()->delete();

            $this->setRawAttributes($admin->getAttributes(), true);
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(self::class, 'created_by');
    }

    public function sharedAiConfigOwner(): BelongsTo
    {
        return $this->belongsTo(self::class, 'shared_ai_config_owner_id');
    }

    public function aiConfigDependents(): HasMany
    {
        return $this->hasMany(self::class, 'shared_ai_config_owner_id');
    }

    public function ownedAiModels(): HasMany
    {
        return $this->hasMany(AiModel::class, 'owner_admin_id');
    }

    public function aiSettings(): HasOne
    {
        return $this->hasOne(AdminAiSetting::class);
    }

    public function updatedAiSettings(): HasMany
    {
        return $this->hasMany(AdminAiSetting::class, 'updated_by_admin_id');
    }

    public function ownedAiModelUsageEvents(): HasMany
    {
        return $this->hasMany(AiModelUsageEvent::class, 'config_owner_admin_id');
    }

    public function executedAiModelUsageEvents(): HasMany
    {
        return $this->hasMany(AiModelUsageEvent::class, 'execution_admin_id');
    }

    public function aiExecutionTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'model_access_admin_id');
    }

    public function aiExecutionTaskRuns(): HasMany
    {
        return $this->hasMany(TaskRun::class, 'model_access_admin_id');
    }

    public function aiExecutionUrlImportJobs(): HasMany
    {
        return $this->hasMany(UrlImportJob::class, 'model_access_admin_id');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(AdminActivityLog::class, 'admin_id');
    }

    public function articleReviews(): HasMany
    {
        return $this->hasMany(ArticleReview::class, 'admin_id');
    }

    public function aiWorkspaceRuns(): HasMany
    {
        return $this->hasMany(AiWorkspaceRun::class, 'admin_id');
    }

    public function projectMemberships(): HasMany
    {
        return $this->hasMany(ProjectMember::class, 'admin_id');
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_members', 'admin_id', 'project_id')
            ->withPivot(['can_export_leads', 'assigned_by_admin_id'])
            ->withTimestamps();
    }
}
