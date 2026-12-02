<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectMember extends Model
{
    protected $fillable = [
        'project_id',
        'admin_id',
        'can_export_leads',
        'assigned_by_admin_id',
    ];

    protected $attributes = [
        'can_export_leads' => true,
    ];

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'admin_id' => 'integer',
            'can_export_leads' => 'boolean',
            'assigned_by_admin_id' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'admin_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_by_admin_id');
    }
}
