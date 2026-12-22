<?php

namespace App\Data\Admin;

use App\Models\Project;
use Illuminate\Support\Collection;

final class ProjectScope
{
    /**
     * @param  list<int>  $projectIds
     * @param  list<int>  $hostedSiteProfileIds
     * @param  list<int>  $distributionChannelIds
     * @param  list<string>  $siteKeys
     * @param  Collection<int, Project>  $availableProjects
     */
    public function __construct(
        public readonly bool $isUnrestrictedAll,
        public readonly bool $isEmpty,
        public readonly ?Project $selectedProject,
        public readonly array $projectIds,
        public readonly bool $includesPrimarySite,
        public readonly array $hostedSiteProfileIds,
        public readonly array $distributionChannelIds,
        public readonly array $siteKeys,
        public readonly Collection $availableProjects,
        public readonly bool $canSelectAllOption,
        public readonly bool $canExportLeads = true,
    ) {}

    public static function unrestrictedAll(Collection $availableProjects): self
    {
        $projectIds = [];
        $includesPrimary = false;
        $hostedIds = [];
        $channelIds = [];
        $siteKeys = [];

        foreach ($availableProjects as $project) {
            if (! $project instanceof Project) {
                continue;
            }
            $projectIds[] = (int) $project->id;
            if ($project->bindsPrimarySite()) {
                $includesPrimary = true;
            }
            $hostedIds = array_merge($hostedIds, $project->hostedSiteProfileIds());
            $channelIds = array_merge($channelIds, $project->distributionChannelIds());
            $siteKeys = array_merge($siteKeys, $project->siteKeys());
        }

        return new self(
            isUnrestrictedAll: true,
            isEmpty: false,
            selectedProject: null,
            projectIds: array_values(array_unique($projectIds)),
            includesPrimarySite: $includesPrimary,
            hostedSiteProfileIds: array_values(array_unique($hostedIds)),
            distributionChannelIds: array_values(array_unique($channelIds)),
            siteKeys: array_values(array_unique($siteKeys)),
            availableProjects: $availableProjects,
            canSelectAllOption: true,
            canExportLeads: true,
        );
    }

    public static function empty(Collection $availableProjects, bool $canSelectAllOption = false): self
    {
        return new self(
            isUnrestrictedAll: false,
            isEmpty: true,
            selectedProject: null,
            projectIds: [],
            includesPrimarySite: false,
            hostedSiteProfileIds: [],
            distributionChannelIds: [],
            siteKeys: [],
            availableProjects: $availableProjects,
            canSelectAllOption: $canSelectAllOption,
            canExportLeads: false,
        );
    }

    /** 仅限单个项目的范围，用于没有操作者上下文的后台作业。 */
    public static function forProject(Project $project): self
    {
        return new self(
            isUnrestrictedAll: false,
            isEmpty: false,
            selectedProject: $project,
            projectIds: [(int) $project->id],
            includesPrimarySite: $project->bindsPrimarySite(),
            hostedSiteProfileIds: $project->hostedSiteProfileIds(),
            distributionChannelIds: $project->distributionChannelIds(),
            siteKeys: $project->siteKeys(),
            availableProjects: collect([$project]),
            canSelectAllOption: false,
        );
    }

    public function selectedProjectId(): ?int
    {
        return $this->selectedProject instanceof Project ? (int) $this->selectedProject->id : null;
    }

    public function shouldFilterQueries(): bool
    {
        return ! $this->isUnrestrictedAll;
    }

    public function queryParamValue(): string
    {
        return $this->selectedProject instanceof Project
            ? (string) $this->selectedProject->id
            : 'all';
    }
}
