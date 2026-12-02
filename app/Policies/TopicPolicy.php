<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\Topic;
use App\Services\Admin\ProjectContextResolver;

final class TopicPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->status === 'active' && $admin->hasPermission('topics.view');
    }

    public function create(Admin $admin): bool
    {
        return $this->viewAny($admin) && $admin->hasPermission('topics.manage');
    }

    public function view(Admin $admin, Topic $topic): bool
    {
        if (! $this->viewAny($admin)) {
            return false;
        }

        if ($admin->isClient() && $topic->public_revision_id === null) {
            return false;
        }

        return app(ProjectContextResolver::class)->canAccessSiteKey($admin, (string) $topic->site_key);
    }

    public function update(Admin $admin, Topic $topic): bool
    {
        return $admin->hasPermission('topics.manage') && $this->view($admin, $topic) && ! $topic->trashed();
    }

    public function delete(Admin $admin, Topic $topic): bool
    {
        return $this->update($admin, $topic);
    }

    public function restore(Admin $admin, Topic $topic): bool
    {
        return $admin->hasPermission('topics.manage') && $this->view($admin, $topic) && $topic->trashed();
    }

    public function publish(Admin $admin, Topic $topic): bool
    {
        return $this->update($admin, $topic);
    }

    public function approve(Admin $admin, Topic $topic): bool
    {
        return $this->update($admin, $topic);
    }
}
