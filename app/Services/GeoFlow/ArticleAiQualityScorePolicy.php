<?php

namespace App\Services\GeoFlow;

final class ArticleAiQualityScorePolicy
{
    public const VERSION = 'score-release-2';

    /**
     * 仍可直接沿用结论的历史判定版本。新版本只把“证据不足的禁止发布”改为“需要人工审核”，
     * 不会新增任何“通过”，因此升级后无需批量重检。
     */
    public const COMPATIBLE_VERSIONS = ['score-release-1'];

    public const DIMENSION_MAXIMUMS = [
        'knowledge_consistency' => 35,
        'data_traceability' => 25,
        'advertising_compliance' => 30,
        'content_integrity' => 10,
    ];

    public const CODE_DIMENSIONS = [
        'knowledge_contradiction' => 'knowledge_consistency',
        'unsupported_claim' => 'knowledge_consistency',
        'data_mismatch' => 'data_traceability',
        'citation_missing' => 'data_traceability',
        'citation_scope_mismatch' => 'data_traceability',
        'source_declared_unverified' => 'data_traceability',
        'ad_absolute_claim' => 'advertising_compliance',
        'ad_false_or_misleading' => 'advertising_compliance',
        'ad_industry_specific' => 'advertising_compliance',
        'ad_identifiability' => 'advertising_compliance',
        'content_integrity' => 'content_integrity',
    ];

    public const VERIFIED = 'verified';

    public const EVIDENCE_NOT_FOUND = 'evidence_not_found';

    public const QUOTE_NOT_FOUND = 'quote_not_found';

    public const REFERENCE_MISSING = 'reference_missing';

    public const KNOWLEDGE_CONFLICT = 'knowledge_conflict';

    /** “没有找到依据”不等于“内容错误”，只能提示人工核验，不能单独禁止发布。 */
    private const EVIDENCE_GAP_CODES = ['unsupported_claim', 'citation_missing', 'source_declared_unverified'];

    /**
     * Ordinary evidence weaknesses contribute to the score; only verified blockers veto it.
     *
     * @return array<string, mixed>
     */
    public function finalize(array $input, array $issues, array $uncertainties, array $dimensions, int $passScore, int $overrideMinimum): array
    {
        $adjustments = [];
        $uncertainClaims = [];
        $issueClaims = [];
        foreach ($issues as $issue) {
            if (! in_array($issue['code'] ?? '', [
                'knowledge_contradiction', 'unsupported_claim', 'data_mismatch', 'citation_missing',
                'citation_scope_mismatch', 'source_declared_unverified',
            ], true)) {
                continue;
            }
            $claims = [];
            foreach (['article_claim', 'quote'] as $key) {
                $claim = $this->normalize((string) ($issue[$key] ?? ''));
                if ($claim !== '') {
                    $claims[$claim] = true;
                }
            }
            foreach (array_keys($claims) as $claim) {
                $issueClaims[$claim] = ($issueClaims[$claim] ?? 0) + max(0, (int) ($issue['deduction'] ?? 0));
            }
        }
        foreach ($uncertainties as $uncertainty) {
            $claim = $this->normalize((string) ($uncertainty['claim'] ?? ''));
            if ($claim === '') {
                continue;
            }
            $deduction = ['high' => 6, 'medium' => 3, 'low' => 1][(string) ($uncertainty['materiality'] ?? 'medium')] ?? 3;
            $remaining = max(0, $deduction - ($issueClaims[$claim] ?? 0));
            $uncertainClaims[$claim] = max($uncertainClaims[$claim] ?? 0, $remaining);
        }
        $uncertaintyDeduction = min((int) $dimensions['knowledge_consistency'], array_sum($uncertainClaims));
        if ($uncertaintyDeduction > 0) {
            $dimensions['knowledge_consistency'] -= $uncertaintyDeduction;
            $adjustments[] = ['reason' => 'material_uncertainty', 'dimension' => 'knowledge_consistency', 'deduction' => $uncertaintyDeduction];
        }
        $coverage = (string) ($input['knowledge_coverage'] ?? 'insufficient');
        $coveragePenalty = ['partial' => 5, 'insufficient' => 10][$coverage] ?? 0;
        // Coverage summarizes the same evidence weaknesses already charged above.
        $evidenceDeducted = 35 - (int) $dimensions['knowledge_consistency'] + 25 - (int) $dimensions['data_traceability'];
        $coverageDeduction = min((int) $dimensions['data_traceability'], max(0, $coveragePenalty - $evidenceDeducted));
        if ($coverageDeduction > 0) {
            $dimensions['data_traceability'] -= $coverageDeduction;
            $adjustments[] = ['reason' => 'evidence_coverage_'.$coverage, 'dimension' => 'data_traceability', 'deduction' => $coverageDeduction];
        }
        $hardBlocker = false;
        $unverifiedBlocker = false;
        $confirmedDimensions = self::DIMENSION_MAXIMUMS;
        foreach ($issues as &$issue) {
            $issue['verification'] = $this->verification($issue);
            if ($issue['verification'] === self::VERIFIED) {
                $dimension = self::CODE_DIMENSIONS[$issue['code'] ?? ''] ?? 'content_integrity';
                $confirmedDimensions[$dimension] = max(0, $confirmedDimensions[$dimension] - max(0, (int) ($issue['deduction'] ?? 0)));
            }
            if (($issue['severity'] ?? '') === 'critical' || ($issue['hard_blocker'] ?? false) === true) {
                $issue['verification'] === self::VERIFIED ? $hardBlocker = true : $unverifiedBlocker = true;
            }
        }
        unset($issue);
        $score = array_sum($dimensions);
        $reasons = [];
        // 证据缺口最多把分数降到人工审核下限；低于下限必须由已核实的问题造成。
        if (! $hardBlocker && $score < $overrideMinimum && array_sum($confirmedDimensions) > $score) {
            $restorable = min($overrideMinimum, array_sum($confirmedDimensions)) - $score;
            foreach (array_keys(self::DIMENSION_MAXIMUMS) as $dimension) {
                $restored = min($restorable, max(0, $confirmedDimensions[$dimension] - (int) $dimensions[$dimension]));
                if ($restored <= 0) {
                    continue;
                }
                $dimensions[$dimension] += $restored;
                $restorable -= $restored;
                $adjustments[] = ['reason' => 'evidence_gap_floor', 'dimension' => $dimension, 'deduction' => -$restored];
            }
            $score = array_sum($dimensions);
            if ($score >= $overrideMinimum) {
                $reasons[] = 'evidence_gap_review_required';
            }
        }
        foreach ($uncertainties as $uncertainty) {
            if (($uncertainty['gate_reason'] ?? null) === 'claim_coverage_incomplete') {
                $reasons[] = 'claim_coverage_incomplete';
            }
        }
        if ($hardBlocker) {
            $reasons[] = 'confirmed_hard_blocker';
        }
        if ($unverifiedBlocker) {
            $reasons[] = 'unverified_blocker_review_required';
        }
        if ((int) ($input['truncated_issue_count'] ?? 0) > 0) {
            $reasons[] = 'model_output_truncated';
        }
        if ($score < $passScore) {
            $reasons[] = 'score_below_threshold';
        }

        return [
            'score' => $score, 'dimension_scores' => $dimensions,
            'decision' => match (true) {
                $hardBlocker, $score < $overrideMinimum => 'blocked',
                $reasons !== [] => 'needs_review',
                default => 'passed',
            },
            'issues' => $issues, 'uncertainties' => $uncertainties,
            'gate_reasons' => array_values(array_unique($reasons)), 'score_adjustments' => $adjustments,
            'decision_policy_version' => self::VERSION,
        ];
    }

    /**
     * 同一问题被重复报告时，只要其中一次已核实，就按已核实处理，避免未核实的重复项掩盖真实风险。
     *
     * @param  array<string, mixed>  $kept
     * @param  array<string, mixed>  $other
     * @return array<string, mixed>
     */
    public function preferVerified(array $kept, array $other): array
    {
        if ($this->verification($kept) === self::VERIFIED || $this->verification($other) !== self::VERIFIED) {
            return $kept;
        }

        return array_replace(
            $kept,
            ['quote_verified' => true, 'references_valid' => true, 'knowledge_conflict' => false],
            array_intersect_key($other, array_flip(['knowledge_refs', 'legal_refs', 'atomic_fact'])),
        );
    }

    /**
     * 严重问题只有同时具备“正文中真实存在的原句”和“有效的知识依据或规则编号”才算核实。
     * 历史结果缺少核验字段时按已核实处理，保持原有的严格程度。
     *
     * @param  array<string, mixed>  $issue
     */
    private function verification(array $issue): string
    {
        $code = (string) ($issue['code'] ?? '');
        if (($issue['knowledge_conflict'] ?? false) === true) {
            return self::KNOWLEDGE_CONFLICT;
        }
        // 模型给出了有效资料，并明确判定与资料矛盾时，属于已核实的问题，不是依据缺口。
        $contradicted = ($issue['evidence_status'] ?? null) === 'contradicted'
            && ($issue['references_valid'] ?? true) !== false
            && ($issue['knowledge_refs'] ?? []) !== [];
        if (in_array($code, self::EVIDENCE_GAP_CODES, true) && ! $contradicted) {
            return self::EVIDENCE_NOT_FOUND;
        }
        if (($issue['quote_verified'] ?? true) === false) {
            return self::QUOTE_NOT_FOUND;
        }
        if (is_array($issue['atomic_fact'] ?? null)) {
            return self::VERIFIED;
        }
        $references = match (true) {
            in_array($code, ['knowledge_contradiction', 'data_mismatch', 'citation_scope_mismatch'], true) => $issue['knowledge_refs'] ?? null,
            str_starts_with($code, 'ad_') => $issue['legal_refs'] ?? null,
            default => null,
        };
        if (($issue['references_valid'] ?? true) === false || $references === []) {
            return self::REFERENCE_MISSING;
        }

        return self::VERIFIED;
    }

    private function normalize(string $value): string
    {
        $value = preg_replace('/\s+/u', '', $value) ?? $value;
        $value = preg_replace('/[。！？!?；;，,：:]+$/u', '', $value) ?? $value;

        return mb_strtolower($value, 'UTF-8');
    }
}
