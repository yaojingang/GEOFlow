import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import {
    buildAgentPayload,
    enumLabel,
    extractAgentError,
    formatDuration,
    initAiAgents,
    interpolateLabel,
    renderAgentResult,
} from '../../resources/js/admin/ai-agents.js';

const moduleSource = readFileSync(new URL('../../resources/js/admin/ai-agents.js', import.meta.url), 'utf8');
const viewSource = readFileSync(new URL('../../resources/views/admin/ai-agents/index.blade.php', import.meta.url), 'utf8');
const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');

const RESULT_LABELS = {
    title: 'Agent advice',
    model: 'Model',
    duration: 'Duration',
    evidence_count: ':count supporting evidence items',
    truncated: 'Part of the input was truncated',
    disclaimer: 'AI-generated content for human review only.',
    empty: 'The model returned no displayable result.',
    confidence: 'Confidence',
    risk: 'Risk level',
    summary: 'Summary',
    angle: 'Angle',
    audience: 'Audience',
    outline: 'Outline',
    points: 'Points',
    questions: 'Reader questions',
    titles: 'Title candidates',
    gaps: 'Evidence gaps',
    claims: 'Claim checks',
    verdict: 'Verdict',
    severity: 'Severity',
    evidence: 'Evidence',
    reason: 'Reason',
    suggestion: 'Suggestion',
    limitations: 'Scope and limitations',
    answer: 'Answer',
    citations: 'Citations',
    not_covered: 'Not covered',
    follow_ups: 'Follow-up questions',
    recommendations: 'Recommendations',
    risks: 'Risks and cautions',
    checklist: 'Pre-publish checklist',
    channel: 'Channel',
    fit: 'Fit',
    title_suggestion: 'Title suggestion',
    publish_window: 'Publish window',
    headline: 'Headline',
    key_findings: 'Key findings',
    metric: 'Metric',
    priority: 'Priority',
    data_gaps: 'Data gaps',
    diagnosis: 'Diagnosis',
    needs_human: 'Needs human review',
    likely_causes: 'Likely causes',
    cause: 'Cause',
    evidence_ref: 'Evidence reference',
    next_steps: 'Next steps',
    action: 'Action',
    detail: 'Detail',
    risk_notes: 'Risk notes',
    yes: 'Yes',
    no: 'No',
    fit_high: 'High',
    fit_medium: 'Medium',
    fit_low: 'Low',
    priority_high: 'High',
    priority_medium: 'Medium',
    priority_low: 'Low',
    confidence_high: 'High',
    confidence_medium: 'Medium',
    confidence_low: 'Low',
    risk_low: 'Low',
    risk_medium: 'Medium',
    risk_high: 'High',
    verdict_supported: 'Supported',
    verdict_contradicted: 'Contradicted',
    verdict_unverified: 'Unverified',
    severity_low: 'Low',
    severity_medium: 'Medium',
    severity_high: 'High',
};

const LABELS = { result: RESULT_LABELS };

/** Minimal DOM stand-in: enough for renderAgentResult, which only creates elements and sets text. */
class FakeNode {
    constructor(tagName) {
        this.tagName = tagName;
        this.children = [];
        this.className = '';
        this.hidden = false;
        this.attributes = {};
        this.text = '';
    }

    set textContent(value) {
        this.text = String(value ?? '');
        this.children = [];
    }

    get textContent() {
        return this.text + this.children.map((child) => child.textContent).join('');
    }

    appendChild(child) {
        this.children.push(child);
        return child;
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
    }
}

const fakeDocument = { createElement: (tagName) => new FakeNode(tagName) };

function leafTexts(node, output = []) {
    if (node.children.length === 0) {
        if (node.text !== '') output.push(node.text);
        return output;
    }
    for (const child of node.children) leafTexts(child, output);
    return output;
}

function tagsIn(node, output = []) {
    output.push(node.tagName);
    for (const child of node.children) tagsIn(child, output);
    return output;
}

function formDataOf(entries) {
    const data = new FormData();
    for (const [name, value] of entries) data.append(name, value);
    return data;
}

test('module imports without a browser document and exposes its helpers', () => {
    for (const helper of [buildAgentPayload, extractAgentError, formatDuration, enumLabel, interpolateLabel, renderAgentResult, initAiAgents]) {
        assert.equal(typeof helper, 'function');
    }
});

test('buildAgentPayload keeps filled fields, drops empty placeholders and adds the shared model', () => {
    const data = formDataOf([
        ['topic', 'GEO 内容'],
        ['keyword', ''],
        ['knowledge_base_id', '3'],
        ['days', '30'],
    ]);

    assert.deepEqual(buildAgentPayload(data, '7'), {
        topic: 'GEO 内容',
        knowledge_base_id: '3',
        days: '30',
        ai_model_id: '7',
    });
});

test('buildAgentPayload keeps non-empty values untouched and accepts a numeric model id', () => {
    const data = formDataOf([['topic', '  spaced value  ']]);
    assert.deepEqual(buildAgentPayload(data, 11), { topic: '  spaced value  ', ai_model_id: 11 });
});

test('extractAgentError prioritizes rate limits and mapped error codes', () => {
    const labels = {
        errors: {
            run_failed: 'run failed',
            throttled: 'slow down',
            invalid_output: 'invalid output',
            model_unavailable: 'model unavailable',
        },
    };

    assert.equal(extractAgentError(429, { error_code: 'model_unavailable', message: 'raw' }, labels), 'slow down');
    assert.equal(extractAgentError(422, { error_code: 'model_unavailable', message: 'raw' }, labels), 'model unavailable');
});

test('extractAgentError falls back through field errors, message and generic failure', () => {
    const labels = {
        errors: {
            run_failed: 'run failed',
            throttled: 'slow down',
            invalid_output: 'invalid output',
            model_unavailable: 'model unavailable',
        },
    };

    assert.equal(
        extractAgentError(422, { errors: { topic: ['The topic field is required.'], keyword: ['second'] }, message: 'Fallback' }, labels),
        'The topic field is required.',
    );
    assert.equal(extractAgentError(422, { errors: { topic: [''] }, message: 'Fallback' }, labels), 'Fallback');
    assert.equal(extractAgentError(500, { message: 'Server exploded' }, labels), 'Server exploded');
    assert.equal(extractAgentError(500, {}, labels), 'run failed');
    assert.equal(extractAgentError(500, null, labels), 'run failed');
    assert.equal(extractAgentError(422, { error_code: 'something_else', message: 'Still shown' }, labels), 'Still shown');
    assert.equal(
        extractAgentError(422, { error_code: 'something_else', errors: { topic: ['Field wins'] }, message: 'Still shown' }, labels),
        'Field wins',
    );
    assert.equal(extractAgentError(422, { errors: { topic: 'string error' } }, labels), 'string error');
    assert.equal(extractAgentError(500, { error_code: 'constructor' }, labels), 'run failed');
});

test('formatDuration renders milliseconds, seconds and minutes', () => {
    assert.equal(formatDuration(0), '0 ms');
    assert.equal(formatDuration(123), '123 ms');
    assert.equal(formatDuration(999), '999 ms');
    assert.equal(formatDuration(1000), '1.0 s');
    assert.equal(formatDuration(1500), '1.5 s');
    assert.equal(formatDuration(60000), '1.0 min');
    assert.equal(formatDuration('250'), '250 ms');
    assert.equal(formatDuration(null), '');
    assert.equal(formatDuration(''), '');
    assert.equal(formatDuration(undefined), '');
    assert.equal(formatDuration(-1), '');
    assert.equal(formatDuration('soon'), '');
});

test('enumLabel maps known enum values and safely falls back for unknown ones', () => {
    const labels = {
        result: {
            verdict_supported: 'Supported',
            verdict_contradicted: 'Contradicted',
            risk_high: 'High',
            fit_medium: 'Medium',
            priority_low: 'Low',
            confidence_low: 'Low',
            severity_high: 'High',
        },
    };

    assert.equal(enumLabel(labels, 'verdict', 'supported'), 'Supported');
    assert.equal(enumLabel(labels, 'verdict', 'contradicted'), 'Contradicted');
    assert.equal(enumLabel(labels, 'risk', 'high'), 'High');
    assert.equal(enumLabel(labels, 'risk', 'HIGH'), 'High');
    assert.equal(enumLabel(labels, 'fit', 'medium'), 'Medium');
    assert.equal(enumLabel(labels, 'priority', 'low'), 'Low');
    assert.equal(enumLabel(labels, 'confidence', 'low'), 'Low');
    assert.equal(enumLabel(labels, 'severity', 'high'), 'High');
    assert.equal(enumLabel(labels, 'verdict', 'maybe'), 'maybe');
    assert.equal(enumLabel(labels, 'verdict', ''), '');
    assert.equal(enumLabel(labels, 'risk', null), '');
});

test('interpolateLabel fills count placeholders without touching other text', () => {
    assert.equal(interpolateLabel(':count supporting evidence items', { count: 2 }), '2 supporting evidence items');
    assert.equal(interpolateLabel('plain', {}), 'plain');
    assert.equal(interpolateLabel(undefined, { count: 1 }), '');
});

test('content planner result renders model text as text nodes only', () => {
    const container = new FakeNode('div');
    const data = {
        agent: 'content-planner',
        agent_name: '<script>alert("agent")</script>',
        model: { id: 1, name: 'Model <b>X</b>' },
        result: {
            angle: '<img src=x onerror=alert(1)>',
            audience: 'GEO 团队',
            summary: 'Summary text',
            outline: [{ heading: '<b>Heading</b>', points: ['Point one', '<script>point()</script>'], evidence_keys: ['ev-1'] }],
            questions: ['What is GEO?'],
            title_candidates: ['Title A'],
            evidence_gaps: ['Gap A'],
        },
        meta: { request_id: 'r1', duration_ms: 123, evidence_count: 2, channel_count: 0, truncated: true },
    };

    const rendered = renderAgentResult(container, data, LABELS, fakeDocument);

    assert.equal(rendered, 7);
    const texts = leafTexts(container);
    for (const expected of [
        'Agent advice',
        '<script>alert("agent")</script>',
        'Model',
        'Model <b>X</b>',
        '123 ms',
        '2 supporting evidence items',
        'Part of the input was truncated',
        'AI-generated content for human review only.',
        'Angle',
        '<img src=x onerror=alert(1)>',
        'Audience',
        'GEO 团队',
        'Summary',
        'Summary text',
        'Outline',
        '<b>Heading</b>',
        'Points',
        'Point one',
        '<script>point()</script>',
        'Evidence',
        'ev-1',
        'Reader questions',
        'What is GEO?',
        'Title candidates',
        'Title A',
        'Evidence gaps',
        'Gap A',
    ]) {
        assert.ok(texts.includes(expected), `missing text: ${expected}`);
    }

    const tags = tagsIn(container);
    assert.equal(tags.includes('script'), false);
    assert.equal(tags.includes('img'), false);
    assert.equal(tags.includes('b'), false);
    assert.equal(tags.includes('h1'), false);
});

test('unknown or empty results show the empty-result notice', () => {
    const samples = [
        { agent: 'task-triage', agent_name: 'Task Triage Agent', model: { name: 'M' }, result: {}, meta: {} },
        { agent: 'unknown-agent', agent_name: 'Unknown', model: { name: 'M' }, result: { summary: 'hidden text' }, meta: {} },
        { agent: 'fact-checker', agent_name: 'Fact', model: { name: 'M' }, meta: {} },
    ];

    for (const data of samples) {
        const container = new FakeNode('div');
        assert.equal(renderAgentResult(container, data, LABELS, fakeDocument), 0);
        const texts = leafTexts(container);
        assert.ok(texts.includes('The model returned no displayable result.'));
        assert.equal(texts.includes('hidden text'), false);
    }
});

test('fact checker maps verdict, severity and risk enums to translated labels', () => {
    const container = new FakeNode('div');
    renderAgentResult(container, {
        agent: 'fact-checker',
        agent_name: 'Fact Check Agent',
        model: { name: 'M' },
        result: {
            risk_level: 'high',
            summary: 'Risk summary',
            claims: [{
                claim: 'Claim one',
                verdict: 'contradicted',
                severity: 'medium',
                evidence_keys: ['ev-2'],
                reason: 'Because',
                suggestion: 'Fix it',
            }],
            limitations: ['Only one article'],
        },
        meta: { duration_ms: 1500, evidence_count: 0 },
    }, LABELS, fakeDocument);

    const texts = leafTexts(container);
    for (const expected of [
        'Risk level',
        'High',
        'Risk summary',
        'Claim checks',
        'Claim one',
        'Verdict',
        'Contradicted',
        'Severity',
        'Medium',
        'Evidence',
        'ev-2',
        'Reason',
        'Because',
        'Suggestion',
        'Fix it',
        'Scope and limitations',
        'Only one article',
        '1.5 s',
    ]) {
        assert.ok(texts.includes(expected), `missing text: ${expected}`);
    }
    assert.equal(texts.includes('supporting evidence items'), false);
    assert.equal(texts.includes('Part of the input was truncated'), false);
    assert.equal(texts.includes('Low'), false);
});

test('distribution recommendations fall back to channel_id when channel_name is absent', () => {
    const container = new FakeNode('div');
    renderAgentResult(container, {
        agent: 'distribution-advisor',
        agent_name: 'Distribution Advisor Agent',
        model: { name: 'M' },
        result: {
            summary: 'Distribution summary',
            recommendations: [
                { channel_name: 'Primary site', fit: 'high', reason: 'Fits', title_suggestion: 'Better title', publish_window: 'Weekday morning' },
                { channel_id: 9, fit: 'low', reason: 'Weak fit' },
            ],
            risks: ['Risk one'],
            checklist: ['Check one'],
        },
        meta: { duration_ms: 200, evidence_count: 0 },
    }, LABELS, fakeDocument);

    const texts = leafTexts(container);
    for (const expected of [
        'Distribution summary',
        'Recommendations',
        'Channel',
        'Primary site',
        'Fit',
        'High',
        'Fits',
        'Title suggestion',
        'Better title',
        'Publish window',
        'Weekday morning',
        '9',
        'Low',
        'Weak fit',
        'Risks and cautions',
        'Risk one',
        'Pre-publish checklist',
        'Check one',
        '200 ms',
    ]) {
        assert.ok(texts.includes(expected), `missing text: ${expected}`);
    }
});

test('task triage renders the needs-human decision as yes or no', () => {
    for (const [value, expected] of [[true, 'Yes'], [false, 'No']]) {
        const container = new FakeNode('div');
        renderAgentResult(container, {
            agent: 'task-triage',
            agent_name: 'Task Triage Agent',
            model: { name: 'M' },
            result: {
                diagnosis: 'Task stalled',
                needs_human: value,
                likely_causes: [{ cause: 'Queue down', confidence: 'high', evidence: ['run-1'] }],
                next_steps: [{ action: 'Restart worker', detail: 'Wait for queue', priority: 'high' }],
                risk_notes: ['Retry soon'],
            },
            meta: { duration_ms: 10, evidence_count: 0 },
        }, LABELS, fakeDocument);

        const texts = leafTexts(container);
        for (const expectedText of [
            'Diagnosis',
            'Task stalled',
            'Needs human review',
            expected,
            'Likely causes',
            'Cause',
            'Queue down',
            'Confidence',
            'High',
            'Evidence reference',
            'run-1',
            'Next steps',
            'Action',
            'Restart worker',
            'Priority',
            'Detail',
            'Wait for queue',
            'Risk notes',
            'Retry soon',
        ]) {
            assert.ok(texts.includes(expectedText), `missing text: ${expectedText}`);
        }
    }
});

test('every agent key renders its structured sections', () => {
    const samples = {
        'content-planner': {
            angle: 'Angle text',
            audience: 'Audience text',
            summary: 'Summary text',
            outline: [{ heading: 'Heading text', points: ['Point text'], evidence_keys: ['ev-1'] }],
            questions: ['Question text'],
            title_candidates: ['Title text'],
            evidence_gaps: ['Gap text'],
        },
        'fact-checker': {
            risk_level: 'low',
            summary: 'Summary text',
            claims: [{ claim: 'Claim text', verdict: 'supported', severity: 'low', evidence_keys: ['ev-2'], reason: 'Reason text', suggestion: 'Suggestion text' }],
            limitations: ['Limitation text'],
        },
        'knowledge-qa': {
            answer: 'Answer text',
            confidence: 'high',
            citations: [{ evidence_key: 'ev-3', quote: 'Quote text' }],
            not_covered: ['Not covered text'],
            follow_up_questions: ['Follow up text'],
        },
        'distribution-advisor': {
            summary: 'Summary text',
            recommendations: [{ channel_name: 'Channel name', fit: 'medium', reason: 'Reason text', title_suggestion: 'Title text', publish_window: 'Window text' }],
            risks: ['Risk text'],
            checklist: ['Checklist text'],
        },
        'analytics-insight': {
            headline: 'Headline text',
            key_findings: [{ title: 'Finding title', detail: 'Finding detail', metric: 'Finding metric' }],
            recommendations: [{ action: 'Action text', reason: 'Reason text', priority: 'medium' }],
            data_gaps: ['Data gap text'],
        },
        'task-triage': {
            diagnosis: 'Diagnosis text',
            needs_human: false,
            likely_causes: [{ cause: 'Cause text', confidence: 'low', evidence: ['ev-4'] }],
            next_steps: [{ action: 'Next action', detail: 'Next detail', priority: 'high' }],
            risk_notes: ['Risk note text'],
        },
    };

    for (const [agent, result] of Object.entries(samples)) {
        const container = new FakeNode('div');
        const rendered = renderAgentResult(container, {
            agent,
            agent_name: `${agent} agent`,
            model: { name: 'Model' },
            result,
            meta: { duration_ms: 50, evidence_count: 1 },
        }, LABELS, fakeDocument);

        assert.ok(rendered > 0, `${agent} should render structured sections`);
        const texts = leafTexts(container);
        assert.ok(texts.includes('Agent advice'), `${agent} should render the result title`);
        assert.ok(texts.includes('Model'), `${agent} should render the model`);
        assert.ok(texts.includes('50 ms'), `${agent} should render the duration`);
        assert.ok(texts.includes('1 supporting evidence items'), `${agent} should render the evidence count`);
    }
});

test('module renders model output through text nodes without raw HTML sinks', () => {
    assert.doesNotMatch(moduleSource, /\binnerHTML\b/);
    assert.doesNotMatch(moduleSource, /\bouterHTML\b/);
    assert.doesNotMatch(moduleSource, /\binsertAdjacentHTML\b/);
    assert.doesNotMatch(moduleSource, /\binsertAdjacentText\b/);
    assert.doesNotMatch(moduleSource, /\bdocument\.write\b/);
    assert.doesNotMatch(moduleSource, /\beval\s*\(/);
    assert.doesNotMatch(moduleSource, /\bnew Function\b/);
    assert.match(moduleSource, /function createElement\(doc, tag, className, text\) \{[\s\S]*?node\.textContent = String\(text\);/);
    assert.match(moduleSource, /container\.textContent = ''/);
    assert.match(moduleSource, /doc\.createElement\(/);
    assert.match(moduleSource, /X-CSRF-TOKEN/);
    assert.match(moduleSource, /meta\[name="csrf-token"\]/);
    assert.match(moduleSource, /new FormData\(form\)/);
    assert.match(moduleSource, /payload\.ai_model_id = modelId/);
    assert.match(moduleSource, /Accept: 'application\/json'/);
    assert.match(moduleSource, /'Content-Type': 'application\/json'/);
    assert.match(moduleSource, /typeof document !== 'undefined'/);
    assert.ok((moduleSource.match(/textContent/g) || []).length >= 10);
});

test('view is a single-h1 agent trial page with the shared model and per-agent forms', () => {
    assert.match(viewSource, /@extends\('admin\.layouts\.app'\)/);
    assert.match(viewSource, /@section\('content'\)/);
    assert.equal((viewSource.match(/<h1\b/g) || []).length, 1);
    assert.match(viewSource, /<h1[^>]*>\{\{ __\('ai-agents\.page\.title'\) \}\}<\/h1>/);
    assert.match(viewSource, /data-ai-agents\b/);
    assert.match(viewSource, /data-default-model-id="\{\{ \$defaultModelId \?\? '' \}\}"/);
    assert.match(viewSource, /<script type="application\/json" data-ai-agents-labels>\{!! \\Illuminate\\Support\\Js::encode\(__\('ai-agents'\)\) !!\}<\/script>/);
    assert.match(viewSource, /id="ai-agents-model"/);
    assert.match(viewSource, /data-ai-agent-model/);
    assert.match(viewSource, /@disabled\(empty\(\$context\['models'\]\)\)/);
    assert.match(viewSource, /data-agent-card/);
    assert.match(viewSource, /data-agent-key="\{\{ \$agent\['key'\] \}\}"/);
    assert.match(viewSource, /data-agent-form/);
    assert.match(viewSource, /data-agent-submit/);
    assert.match(viewSource, /data-agent-status role="status" aria-live="polite"/);
    assert.match(viewSource, /data-agent-error role="alert" hidden/);
    assert.match(viewSource, /data-agent-result hidden/);
    assert.match(viewSource, /data-agent-empty/);
    assert.match(viewSource, /action="\{\{ route\('admin\.ai-agents\.run', \['agent' => \$agent\['key'\]\]\) \}\}"/);
    assert.match(viewSource, /route\('admin\.ai-workspace'\)/);
    assert.match(viewSource, /route\('admin\.ai-models\.index'\)/);
    assert.match(viewSource, /data-lucide="\{\{ \$agent\['icon'\] \}\}"/);
    assert.match(viewSource, /__\('ai-agents\.page\.advisory_note'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.no_models'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.no_models_link'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.workspace_link'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.model_placeholder'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.model_hint'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.run'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.reset'\)/);
    assert.match(viewSource, /__\('ai-agents\.page\.empty_result'\)/);
    // The controller already localizes agent metadata and field copy; only day options are translated in the view.
    assert.match(viewSource, /\{\{ \$agent\['name'\] \}\}/);
    assert.match(viewSource, /\{\{ \$agent\['description'\] \}\}/);
    assert.match(viewSource, /\{\{ \$agent\['category'\] \}\}/);
    assert.match(viewSource, /\{\{ \$fieldLabel \}\}/);
    assert.match(viewSource, /\{\{ \$fieldPlaceholder \}\}/);
    assert.match(viewSource, /\{\{ \$fieldHint \}\}/);
    assert.doesNotMatch(viewSource, /__\('ai-agents\.agents\./);
    assert.doesNotMatch(viewSource, /__\('ai-agents\.categories\./);
    assert.equal((viewSource.match(/ai-agents\.fields\./g) || []).length, 1);
    assert.match(viewSource, /__\('ai-agents\.fields\.days_options\.'\.\$option\)/);
});

test('app shell loads the agents module only on pages that opt in', () => {
    assert.match(appSource, /loadPageModule\('\[data-ai-agents\]', \(\) => import\('\.\/admin\/ai-agents'\)\);/);
});
