<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Models\ArticleDistribution;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\DistributionChannel;
use App\Models\LinkPoolThemeAdaptation;
use Illuminate\Support\Facades\DB;

final class DistributionTargets
{
    /** Bind the reviewed selection to its current revision. Web services own the final locks and operation leases. */
    public function snapshot(Admin $actor, array $args, bool $lock): array
    {
        $target = $args['target'];
        $form = $args['form'];
        $name = $args['spec']['name'];
        $state = [];
        $channels = str_starts_with($name, 'distribution.sync-settings-selected') ? ($form['channel_ids'] ?? []) : [];
        if (isset($target['distributionId'])) {
            $channels[] = ArticleDistribution::findOrFail($target['distributionId'])->distribution_channel_id;
        }
        if (isset($target['channelId']) || isset($target['hostedSite'])) {
            $channels[] = $target['channelId'] ?? $target['hostedSite'];
        }
        if ($channels || $name === 'distribution.sync-settings-all') {
            $query = DistributionChannel::query()->with('activeSecret')->orderBy('id');
            if ($name === 'distribution.sync-settings-all') {
                $query->where('status', 'active')->where(fn ($q) => $q->whereNull('channel_type')->orWhere('channel_type', DistributionChannel::TYPE_GEOFLOW_AGENT));
            } else {
                $query->whereKey($this->ids($channels));
            }
            $rows = $query->when($lock, fn ($q) => $q->lockForUpdate())->get();
            if (isset($target['channelId']) || isset($target['hostedSite'])) {
                abort_unless($rows->count() === 1, 404);
            }
            foreach ($rows as $row) {
                if (isset($target['hostedSite'])) {
                    abort_unless($row->isHostedSite() && $row->hostedSiteProfile, 404);
                    $state[] = $row->hostedSiteProfile->getRawOriginal();
                }
                $state[] = [$row->getRawOriginal(), $row->activeSecret?->id];
            }
        }
        foreach (['distributionId' => ArticleDistribution::class, 'citySubsite' => CitySubsite::class, 'subsite' => CitySubsite::class, 'item' => CitySubsiteArticle::class, 'adaptationId' => LinkPoolThemeAdaptation::class] as $key => $model) {
            if (isset($target[$key])) {
                $state[] = $model::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($target[$key])->getRawOriginal();
            }
        }
        foreach (['subsite_ids' => CitySubsite::class, 'item_ids' => CitySubsiteArticle::class] as $key => $model) {
            if (in_array($name, ['distribution.city-subsites.batch', 'subsite-contents.articles.batch'], true) && isset($form[$key])) {
                $state[] = $model::query()->whereKey($this->ids($form[$key]))->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->map(fn ($row) => $row->getRawOriginal())->all();
            }
        }
        if (isset($target['batchId'])) {
            $state[] = DB::table('link_pool_import_batches')->where('created_by', $actor->id)->whereNull('undone_at')->where('id', $target['batchId'])->firstOrFail();
        }
        if (isset($target['targetId'])) {
            $state[] = DB::table('link_pool_targets')->where('id', $target['targetId'])->firstOrFail();
        }
        $campaign = $target['campaignId'] ?? ($name === 'link-pool.campaigns.draft' ? ($form['campaign_id'] ?? null) : null);
        if ($campaign) {
            abort_unless(filter_var($campaign, FILTER_VALIDATE_INT), 422);
            $state[] = DB::table('link_campaigns')->where('id', $campaign)->firstOrFail();
            $state[] = DB::table('link_campaign_drafts')->where('campaign_id', $campaign)->first();
        }

        return [hash('sha256', serialize($state))];
    }

    private function ids(mixed $values): array
    {
        validator(['ids' => $values], ['ids' => 'array', 'ids.*' => 'integer|min:1'])->validate();

        return array_values($values);
    }
}
