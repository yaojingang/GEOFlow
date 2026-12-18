/**
 * AI Agents trial page: shared model selection, JSON submission and safe result rendering.
 *
 * Model output is untrusted text. Every rendered value goes through DOM nodes and
 * `textContent`; model content is never interpreted as markup.
 */

const BADGE_BASE = 'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset';

const BADGE_TONES = {
    blue: 'bg-blue-50 text-blue-800 ring-blue-600/20',
    green: 'bg-emerald-50 text-emerald-800 ring-emerald-600/20',
    amber: 'bg-amber-50 text-amber-800 ring-amber-600/20',
    red: 'bg-red-50 text-red-800 ring-red-600/20',
    gray: 'bg-gray-100 text-gray-700 ring-gray-500/20',
};

const ENUM_TONES = {
    verdict: { supported: 'green', contradicted: 'red', unverified: 'amber' },
    fit: { high: 'green', medium: 'amber', low: 'gray' },
    priority: { high: 'red', medium: 'amber', low: 'gray' },
    confidence: { high: 'green', medium: 'amber', low: 'red' },
    risk: { high: 'red', medium: 'amber', low: 'green' },
    severity: { high: 'red', medium: 'amber', low: 'green' },
};

/** Convert a scalar model value to display text; objects and arrays are handled by callers. */
function textOf(value) {
    if (value === null || value === undefined) return '';
    if (typeof value === 'string') return value;
    if (typeof value === 'number' || typeof value === 'boolean') return String(value);
    return '';
}

/** Treat an array or a single string as a list of entries. */
function listOf(value) {
    if (Array.isArray(value)) return value;
    if (typeof value === 'string' && value.trim() !== '') return [value];
    return [];
}

/** Keep only non-empty string entries from a list-like model value. */
function stringItems(value) {
    return listOf(value)
        .map((item) => textOf(item))
        .filter((item) => item.trim() !== '');
}

/**
 * Build the JSON body for an agent run.
 *
 * Empty strings (for example an untouched optional select placeholder) are omitted;
 * every other value is forwarded as-is. The shared model select is outside the
 * form, so its value is attached explicitly as `ai_model_id` (the request field
 * validated by RunAiAgentRequest).
 */
export function buildAgentPayload(formData, modelId) {
    const payload = {};
    for (const [name, value] of formData.entries()) {
        if (typeof value !== 'string') continue;
        if (value === '') continue;
        if (name === 'ai_model_id' || name === 'model_id') continue;
        payload[name] = value;
    }
    if (modelId !== null && modelId !== undefined && String(modelId) !== '') {
        payload.ai_model_id = modelId;
    }
    return payload;
}

function firstErrorMessage(errors) {
    if (!errors || typeof errors !== 'object' || Array.isArray(errors)) return '';
    for (const key of Object.keys(errors)) {
        const value = errors[key];
        if (Array.isArray(value)) {
            const first = value.find((item) => typeof item === 'string' && item.trim() !== '');
            if (first) return first;
        } else if (typeof value === 'string' && value.trim() !== '') {
            return value;
        }
    }
    return '';
}

/**
 * Resolve the user-facing message for a failed run.
 *
 * 429 always means rate limiting. Otherwise a known `error_code` maps to a
 * localized `errors.*` label, then the first validation message, then the
 * server message, then the generic run failure label.
 */
export function extractAgentError(status, payload, labels) {
    const errors = labels && labels.errors && typeof labels.errors === 'object' ? labels.errors : {};
    if (Number(status) === 429) return textOf(errors.throttled);

    const body = payload && typeof payload === 'object' && !Array.isArray(payload) ? payload : {};
    const code = textOf(body.error_code);
    if (code !== '' && Object.prototype.hasOwnProperty.call(errors, code) && textOf(errors[code]).trim() !== '') {
        return textOf(errors[code]);
    }

    const fieldMessage = firstErrorMessage(body.errors);
    if (fieldMessage !== '') return fieldMessage;

    const message = textOf(body.message);
    if (message.trim() !== '') return message;

    return textOf(errors.run_failed);
}

/** Format a millisecond duration for the result meta row. */
export function formatDuration(milliseconds) {
    if (milliseconds === null || milliseconds === undefined || milliseconds === '') return '';
    const value = Number(milliseconds);
    if (!Number.isFinite(value) || value < 0) return '';
    if (value < 1000) return `${Math.round(value)} ms`;
    if (value < 60000) return `${(value / 1000).toFixed(1)} s`;
    return `${(value / 60000).toFixed(1)} min`;
}

/** Replace `:name` placeholders in a translated label. */
export function interpolateLabel(template, replacements = {}) {
    let output = typeof template === 'string' ? template : '';
    for (const [key, value] of Object.entries(replacements || {})) {
        output = output.split(`:${key}`).join(String(value));
    }
    return output;
}

/**
 * Map an enum value such as `supported` or `high` to `result.{group}_{value}`.
 * Unknown or empty values fall back to the raw string or an empty string.
 */
export function enumLabel(labels, group, value) {
    const raw = value === null || value === undefined ? '' : String(value).trim();
    if (raw === '') return '';
    const resultLabels = labels && labels.result && typeof labels.result === 'object' ? labels.result : {};
    const key = `${group}_${raw.toLowerCase()}`;
    if (Object.prototype.hasOwnProperty.call(resultLabels, key) && typeof resultLabels[key] === 'string' && resultLabels[key] !== '') {
        return resultLabels[key];
    }
    return raw;
}

function enumTone(group, value) {
    const raw = value === null || value === undefined ? '' : String(value).trim().toLowerCase();
    const tones = Object.prototype.hasOwnProperty.call(ENUM_TONES, group) ? ENUM_TONES[group] : ENUM_TONES.risk;
    return Object.prototype.hasOwnProperty.call(tones, raw) ? tones[raw] : 'gray';
}

function createElement(doc, tag, className, text) {
    const node = doc.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null && text !== '') node.textContent = String(text);
    return node;
}

function createBadge(doc, text, tone = 'gray', extraClass = '') {
    const toneClasses = BADGE_TONES[tone] || BADGE_TONES.gray;
    const className = `${BADGE_BASE} ${toneClasses}${extraClass ? ` ${extraClass}` : ''}`;
    return createElement(doc, 'span', className, text);
}

function buildSection(doc, title) {
    const section = doc.createElement('section');
    section.className = 'mt-5';
    const titleText = textOf(title);
    if (titleText.trim() !== '') {
        section.appendChild(createElement(doc, 'h4', 'text-sm font-semibold leading-6 text-gray-900', titleText));
    }
    return section;
}

function appendSection(body, doc, title) {
    const section = buildSection(doc, title);
    body.appendChild(section);
    return section;
}

function appendList(doc, items) {
    const list = createElement(doc, 'ul', 'mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-gray-700');
    for (const item of items) list.appendChild(createElement(doc, 'li', 'break-words', item));
    return list;
}

function appendLabeledText(parent, doc, label, value, strong = false) {
    const text = textOf(value);
    if (text.trim() === '') return false;
    const labelText = textOf(label);
    if (labelText.trim() !== '') {
        parent.appendChild(createElement(doc, 'p', 'mt-2 text-xs font-medium text-gray-500', labelText));
    }
    parent.appendChild(createElement(
        doc,
        'p',
        `mt-0.5 whitespace-pre-line break-words text-sm leading-6 ${strong ? 'font-semibold text-gray-900' : 'text-gray-700'}`,
        text,
    ));
    return true;
}

function appendLabeledValue(parent, doc, label, value) {
    if (Array.isArray(value)) {
        const items = stringItems(value);
        if (items.length === 0) return false;
        const labelText = textOf(label);
        if (labelText.trim() !== '') {
            parent.appendChild(createElement(doc, 'p', 'mt-2 text-xs font-medium text-gray-500', labelText));
        }
        parent.appendChild(appendList(doc, items));
        return true;
    }
    return appendLabeledText(parent, doc, label, value);
}

function appendKeyRow(parent, doc, label, keys) {
    const items = stringItems(keys);
    if (items.length === 0) return false;
    const row = doc.createElement('div');
    row.className = 'mt-2 flex flex-wrap items-center gap-1.5';
    const labelText = textOf(label);
    if (labelText.trim() !== '') {
        row.appendChild(createElement(doc, 'span', 'text-xs font-medium text-gray-500', labelText));
    }
    for (const key of items) row.appendChild(createBadge(doc, key, 'gray', 'font-mono'));
    parent.appendChild(row);
    return true;
}

function appendBadgeRow(parent, doc, label, badgeText, tone) {
    const text = textOf(badgeText);
    if (text.trim() === '') return false;
    const row = doc.createElement('div');
    row.className = 'mt-2 flex flex-wrap items-center gap-1.5';
    const labelText = textOf(label);
    if (labelText.trim() !== '') {
        row.appendChild(createElement(doc, 'span', 'text-xs font-medium text-gray-500', labelText));
    }
    row.appendChild(createBadge(doc, text, tone));
    parent.appendChild(row);
    return true;
}

function appendInlineMeta(parent, doc, label, value, className = 'inline-flex items-baseline gap-1') {
    const text = textOf(value);
    if (text.trim() === '') return false;
    const item = doc.createElement('span');
    item.className = className;
    const labelText = textOf(label);
    if (labelText.trim() !== '') item.appendChild(createElement(doc, 'span', 'text-gray-500', labelText));
    item.appendChild(createElement(doc, 'span', 'font-medium text-gray-800', text));
    parent.appendChild(item);
    return true;
}

function textBlock(doc, value) {
    const text = textOf(value);
    if (text.trim() === '') return null;
    return createElement(doc, 'p', 'mt-2 whitespace-pre-line break-words text-sm leading-6 text-gray-700', text);
}

function addTextField(body, doc, label, value) {
    const text = textOf(value);
    if (text.trim() === '') return 0;
    const section = appendSection(body, doc, label);
    section.appendChild(createElement(doc, 'p', 'mt-2 whitespace-pre-line break-words text-sm leading-6 text-gray-700', text));
    return 1;
}

function addBadgeSection(body, doc, label, badgeText, tone) {
    const text = textOf(badgeText);
    if (text.trim() === '') return 0;
    const section = appendSection(body, doc, label);
    section.appendChild(createBadge(doc, text, tone));
    return 1;
}

function addStringListSection(body, doc, label, value) {
    const items = stringItems(value);
    if (items.length === 0) return 0;
    const section = appendSection(body, doc, label);
    section.appendChild(appendList(doc, items));
    return 1;
}

function addTextOrListSection(body, doc, label, value) {
    if (Array.isArray(value)) return addStringListSection(body, doc, label, value);
    return addTextField(body, doc, label, value);
}

function renderOutline(body, doc, labelResult, outline) {
    const blocks = [];
    for (const entry of listOf(outline)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            const heading = textOf(entry.heading);
            if (heading.trim() !== '') {
                block.appendChild(createElement(doc, 'h5', 'break-words text-sm font-semibold leading-6 text-gray-900', heading));
                hasContent = true;
            }
            const points = stringItems(entry.points);
            if (points.length > 0) {
                const pointsLabel = textOf(labelResult.points);
                if (pointsLabel.trim() !== '') {
                    block.appendChild(createElement(doc, 'p', 'mt-2 text-xs font-medium text-gray-500', pointsLabel));
                }
                block.appendChild(appendList(doc, points));
                hasContent = true;
            }
            if (appendKeyRow(block, doc, labelResult.evidence, entry.evidence_keys)) hasContent = true;
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.outline);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderClaims(body, doc, labels, claims) {
    const labelResult = labels?.result ?? {};
    const blocks = [];
    for (const entry of listOf(claims)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            const claimText = textOf(entry.claim);
            if (claimText.trim() !== '') {
                block.appendChild(createElement(doc, 'p', 'break-words text-sm font-semibold leading-6 text-gray-900', claimText));
                hasContent = true;
            }
            const verdict = enumLabel(labels, 'verdict', entry.verdict);
            if (appendBadgeRow(block, doc, labelResult.verdict, verdict, enumTone('verdict', entry.verdict))) hasContent = true;
            const severity = enumLabel(labels, 'severity', entry.severity);
            if (appendBadgeRow(block, doc, labelResult.severity, severity, enumTone('severity', entry.severity))) hasContent = true;
            if (appendKeyRow(block, doc, labelResult.evidence, entry.evidence_keys)) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.reason, entry.reason)) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.suggestion, entry.suggestion)) hasContent = true;
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.claims);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderCitations(body, doc, labels, citations) {
    const labelResult = labels?.result ?? {};
    const blocks = [];
    for (const entry of listOf(citations)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            const keys = stringItems(entry.evidence_key !== undefined && entry.evidence_key !== null ? entry.evidence_key : entry.evidence_keys);
            if (appendKeyRow(block, doc, labelResult.evidence, keys)) hasContent = true;
            const quote = textOf(entry.quote);
            if (quote.trim() !== '') {
                block.appendChild(createElement(doc, 'blockquote', 'mt-2 border-l-2 border-blue-200 pl-3 whitespace-pre-line break-words text-sm leading-6 text-gray-700', quote));
                hasContent = true;
            }
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.citations);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderChannelRecommendations(body, doc, labels, recommendations) {
    const labelResult = labels?.result ?? {};
    const blocks = [];
    for (const entry of listOf(recommendations)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            const channelName = textOf(entry.channel_name);
            const channel = channelName.trim() !== '' ? channelName : textOf(entry.channel_id);
            if (channel.trim() !== '') {
                const row = doc.createElement('div');
                row.className = 'flex flex-wrap items-center gap-2';
                const channelLabel = textOf(labelResult.channel);
                if (channelLabel.trim() !== '') {
                    row.appendChild(createElement(doc, 'span', 'text-xs font-medium text-gray-500', channelLabel));
                }
                row.appendChild(createElement(doc, 'span', 'break-words text-sm font-semibold leading-6 text-gray-900', channel));
                block.appendChild(row);
                hasContent = true;
            }
            const fit = enumLabel(labels, 'fit', entry.fit);
            if (appendBadgeRow(block, doc, labelResult.fit, fit, enumTone('fit', entry.fit))) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.reason, entry.reason)) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.title_suggestion, entry.title_suggestion)) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.publish_window, entry.publish_window)) hasContent = true;
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.recommendations);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderKeyFindings(body, doc, labels, findings) {
    const labelResult = labels?.result ?? {};
    const blocks = [];
    for (const entry of listOf(findings)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            const title = textOf(entry.title);
            if (title.trim() !== '') {
                block.appendChild(createElement(doc, 'p', 'break-words text-sm font-semibold leading-6 text-gray-900', title));
                hasContent = true;
            }
            if (appendInlineMeta(block, doc, labelResult.metric, entry.metric, 'mt-1 inline-flex items-baseline gap-1 text-xs')) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.detail, entry.detail)) hasContent = true;
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.key_findings);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderInsightRecommendations(body, doc, labels, recommendations) {
    const labelResult = labels?.result ?? {};
    const blocks = [];
    for (const entry of listOf(recommendations)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            if (appendLabeledText(block, doc, labelResult.action, entry.action, true)) hasContent = true;
            const priority = enumLabel(labels, 'priority', entry.priority);
            if (appendBadgeRow(block, doc, labelResult.priority, priority, enumTone('priority', entry.priority))) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.reason, entry.reason)) hasContent = true;
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.recommendations);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderLikelyCauses(body, doc, labels, causes) {
    const labelResult = labels?.result ?? {};
    const blocks = [];
    for (const entry of listOf(causes)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            if (appendLabeledText(block, doc, labelResult.cause, entry.cause, true)) hasContent = true;
            const confidence = enumLabel(labels, 'confidence', entry.confidence);
            if (appendBadgeRow(block, doc, labelResult.confidence, confidence, enumTone('confidence', entry.confidence))) hasContent = true;
            if (appendLabeledValue(block, doc, labelResult.evidence_ref, entry.evidence)) hasContent = true;
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.likely_causes);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderNextSteps(body, doc, labels, steps) {
    const labelResult = labels?.result ?? {};
    const blocks = [];
    for (const entry of listOf(steps)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const block = doc.createElement('div');
            block.className = 'mt-3 rounded-lg border border-gray-200 bg-white px-3 py-3';
            let hasContent = false;
            if (appendLabeledText(block, doc, labelResult.action, entry.action, true)) hasContent = true;
            const priority = enumLabel(labels, 'priority', entry.priority);
            if (appendBadgeRow(block, doc, labelResult.priority, priority, enumTone('priority', entry.priority))) hasContent = true;
            if (appendLabeledText(block, doc, labelResult.detail, entry.detail)) hasContent = true;
            if (hasContent) blocks.push(block);
        } else {
            const fallback = textBlock(doc, entry);
            if (fallback) blocks.push(fallback);
        }
    }
    if (blocks.length === 0) return 0;
    const section = appendSection(body, doc, labelResult.next_steps);
    blocks.forEach((block) => section.appendChild(block));
    return 1;
}

function renderContentPlanner(body, doc, result, labels) {
    const labelResult = labels?.result ?? {};
    let count = 0;
    count += addTextField(body, doc, labelResult.angle, result.angle);
    count += addTextField(body, doc, labelResult.audience, result.audience);
    count += addTextField(body, doc, labelResult.summary, result.summary);
    count += renderOutline(body, doc, labelResult, result.outline);
    count += addStringListSection(body, doc, labelResult.questions, result.questions);
    count += addStringListSection(body, doc, labelResult.titles, result.title_candidates);
    count += addTextOrListSection(body, doc, labelResult.gaps, result.evidence_gaps);
    return count;
}

function renderFactChecker(body, doc, result, labels) {
    const labelResult = labels?.result ?? {};
    let count = 0;
    count += addBadgeSection(body, doc, labelResult.risk, enumLabel(labels, 'risk', result.risk_level), enumTone('risk', result.risk_level));
    count += addTextField(body, doc, labelResult.summary, result.summary);
    count += renderClaims(body, doc, labels, result.claims);
    count += addTextOrListSection(body, doc, labelResult.limitations, result.limitations);
    return count;
}

function renderKnowledgeQa(body, doc, result, labels) {
    const labelResult = labels?.result ?? {};
    let count = 0;
    count += addTextField(body, doc, labelResult.answer, result.answer);
    count += addBadgeSection(body, doc, labelResult.confidence, enumLabel(labels, 'confidence', result.confidence), enumTone('confidence', result.confidence));
    count += renderCitations(body, doc, labels, result.citations);
    count += addTextOrListSection(body, doc, labelResult.not_covered, result.not_covered);
    count += addStringListSection(body, doc, labelResult.follow_ups, result.follow_up_questions);
    return count;
}

function renderDistributionAdvisor(body, doc, result, labels) {
    const labelResult = labels?.result ?? {};
    let count = 0;
    count += addTextField(body, doc, labelResult.summary, result.summary);
    count += renderChannelRecommendations(body, doc, labels, result.recommendations);
    count += addTextOrListSection(body, doc, labelResult.risks, result.risks);
    count += addStringListSection(body, doc, labelResult.checklist, result.checklist);
    return count;
}

function renderAnalyticsInsight(body, doc, result, labels) {
    const labelResult = labels?.result ?? {};
    let count = 0;
    count += addTextField(body, doc, labelResult.headline, result.headline);
    count += renderKeyFindings(body, doc, labels, result.key_findings);
    count += renderInsightRecommendations(body, doc, labels, result.recommendations);
    count += addTextOrListSection(body, doc, labelResult.data_gaps, result.data_gaps);
    return count;
}

function renderTaskTriage(body, doc, result, labels) {
    const labelResult = labels?.result ?? {};
    let count = 0;
    count += addTextField(body, doc, labelResult.diagnosis, result.diagnosis);
    if (typeof result.needs_human === 'boolean') {
        const answer = result.needs_human ? textOf(labelResult.yes) : textOf(labelResult.no);
        count += addBadgeSection(body, doc, labelResult.needs_human, answer, result.needs_human ? 'amber' : 'green');
    }
    count += renderLikelyCauses(body, doc, labels, result.likely_causes);
    count += renderNextSteps(body, doc, labels, result.next_steps);
    count += addTextOrListSection(body, doc, labelResult.risk_notes, result.risk_notes);
    return count;
}

const AGENT_RENDERERS = {
    'content-planner': renderContentPlanner,
    'fact-checker': renderFactChecker,
    'knowledge-qa': renderKnowledgeQa,
    'distribution-advisor': renderDistributionAdvisor,
    'analytics-insight': renderAnalyticsInsight,
    'task-triage': renderTaskTriage,
};

/**
 * Render a successful agent response into `container`.
 *
 * @param {HTMLElement} container
 * @param {{agent?: string, agent_name?: string, model?: {name?: string}, result?: object, meta?: object}} data
 * @param {object} labels Translated `ai-agents` labels.
 * @param {Document} [documentRef]
 * @returns {number} Number of structured body sections rendered.
 */
export function renderAgentResult(container, data, labels, documentRef) {
    const doc = documentRef || container?.ownerDocument;
    if (!container || !doc) return 0;

    const resultLabels = labels?.result && typeof labels.result === 'object' ? labels.result : {};
    const result = data?.result && typeof data.result === 'object' && !Array.isArray(data.result) ? data.result : null;
    const meta = data?.meta && typeof data.meta === 'object' && !Array.isArray(data.meta) ? data.meta : {};
    const model = data?.model && typeof data.model === 'object' && !Array.isArray(data.model) ? data.model : {};
    container.textContent = '';

    const header = doc.createElement('div');
    header.className = 'flex flex-wrap items-start justify-between gap-3';
    const titleBlock = doc.createElement('div');
    titleBlock.className = 'min-w-0';
    const titleRow = doc.createElement('div');
    titleRow.className = 'flex flex-wrap items-center gap-2';
    const titleText = textOf(resultLabels.title);
    if (titleText.trim() !== '') {
        titleRow.appendChild(createElement(doc, 'h3', 'text-base font-semibold leading-6 text-gray-900', titleText));
    }
    const agentName = textOf(data?.agent_name);
    if (agentName.trim() !== '') titleRow.appendChild(createBadge(doc, agentName, 'blue'));
    titleBlock.appendChild(titleRow);

    const metaRow = doc.createElement('div');
    metaRow.className = 'mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-600';
    let metaAdded = false;
    if (appendInlineMeta(metaRow, doc, resultLabels.model, textOf(model.name))) metaAdded = true;
    if (appendInlineMeta(metaRow, doc, resultLabels.duration, formatDuration(meta.duration_ms))) metaAdded = true;
    const evidenceCount = Number(meta.evidence_count);
    if (Number.isFinite(evidenceCount) && evidenceCount > 0) {
        const evidenceText = interpolateLabel(resultLabels.evidence_count, { count: evidenceCount });
        if (evidenceText.trim() !== '') {
            metaRow.appendChild(createBadge(doc, evidenceText, 'blue'));
            metaAdded = true;
        }
    }
    if (meta.truncated === true) {
        const truncatedText = textOf(resultLabels.truncated);
        if (truncatedText.trim() !== '') {
            metaRow.appendChild(createBadge(doc, truncatedText, 'amber'));
            metaAdded = true;
        }
    }
    if (metaAdded) titleBlock.appendChild(metaRow);

    const disclaimer = textOf(resultLabels.disclaimer);
    if (disclaimer.trim() !== '') {
        titleBlock.appendChild(createElement(doc, 'p', 'mt-3 rounded-md bg-white px-3 py-2 text-xs leading-5 text-gray-500 ring-1 ring-inset ring-gray-200', disclaimer));
    }
    header.appendChild(titleBlock);
    container.appendChild(header);

    const body = doc.createElement('div');
    body.className = 'mt-3';
    const agentKey = textOf(data?.agent);
    const renderer = Object.prototype.hasOwnProperty.call(AGENT_RENDERERS, agentKey) ? AGENT_RENDERERS[agentKey] : null;
    let rendered = 0;
    if (result && renderer) rendered = renderer(body, doc, result, labels);
    let hasBody = rendered > 0;
    if (rendered === 0) {
        const emptyText = textOf(resultLabels.empty);
        if (emptyText.trim() !== '') {
            body.appendChild(createElement(doc, 'p', 'text-sm leading-6 text-gray-500', emptyText));
            hasBody = true;
        }
    }
    if (hasBody) container.appendChild(body);
    return rendered;
}

function readLabels(root, doc) {
    const script = root.querySelector('script[data-ai-agents-labels]') || doc.querySelector('script[data-ai-agents-labels]');
    if (!script) return {};
    try {
        const parsed = JSON.parse(script.textContent || '{}');
        return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
    } catch {
        return {};
    }
}

function readCsrfToken(doc) {
    const meta = doc.querySelector('meta[name="csrf-token"]');
    return meta && typeof meta.getAttribute === 'function' ? meta.getAttribute('content') || '' : '';
}

function showError(errorElement, message) {
    if (!errorElement) return;
    const text = textOf(message);
    if (text.trim() !== '') {
        errorElement.textContent = text;
        errorElement.hidden = false;
    } else {
        errorElement.textContent = '';
        errorElement.hidden = true;
    }
}

function setStatus(statusElement, message) {
    if (statusElement) statusElement.textContent = textOf(message);
}

/**
 * Bind one `[data-ai-agents]` section: shared model selection plus one form per agent.
 * Re-running it would bind duplicate listeners, so the app loads the module once per page.
 */
export function initAiAgents(root) {
    if (!root) return;
    const doc = root.ownerDocument || (typeof document !== 'undefined' ? document : null);
    if (!doc) return;

    const labels = readLabels(root, doc);
    const pageLabels = labels.page && typeof labels.page === 'object' ? labels.page : {};
    const errorLabels = labels.errors && typeof labels.errors === 'object' ? labels.errors : {};
    const modelSelect = root.querySelector('[data-ai-agent-model]');
    const csrfToken = readCsrfToken(doc);

    root.querySelectorAll('[data-agent-form]').forEach((form) => {
        const submitButton = form.querySelector('[data-agent-submit]');
        const resetButton = form.querySelector('[data-agent-reset]');
        const statusElement = form.querySelector('[data-agent-status]');
        const errorElement = form.querySelector('[data-agent-error]');
        const resultElement = form.querySelector('[data-agent-result]');
        const emptyElement = form.querySelector('[data-agent-empty]');
        if (!submitButton || !resultElement) return;

        const initialLabel = (submitButton.textContent || '').trim() || textOf(pageLabels.run);
        let busy = false;

        const resetOutput = () => {
            resultElement.textContent = '';
            resultElement.hidden = true;
            showError(errorElement, '');
            setStatus(statusElement, '');
            if (emptyElement) emptyElement.hidden = false;
        };

        if (resetButton) {
            resetButton.addEventListener('click', () => {
                if (busy) return;
                resetOutput();
            });
        }

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (busy) return;

            const modelId = modelSelect ? String(modelSelect.value ?? '') : '';
            if (modelId.trim() === '') {
                showError(errorElement, textOf(pageLabels.model_required));
                setStatus(statusElement, '');
                resultElement.textContent = '';
                resultElement.hidden = true;
                if (emptyElement) emptyElement.hidden = false;
                if (modelSelect && typeof modelSelect.focus === 'function') modelSelect.focus();
                return;
            }

            busy = true;
            const runningLabel = textOf(pageLabels.running);
            showError(errorElement, '');
            setStatus(statusElement, runningLabel);
            resultElement.textContent = '';
            resultElement.hidden = true;
            if (emptyElement) emptyElement.hidden = true;
            submitButton.disabled = true;
            submitButton.textContent = runningLabel || initialLabel;
            if (resetButton) resetButton.disabled = true;

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify(buildAgentPayload(new FormData(form), modelId)),
                });
                let payload = null;
                try {
                    payload = await response.json();
                } catch {
                    payload = null;
                }
                if (!response.ok) {
                    showError(errorElement, extractAgentError(response.status, payload, labels) || textOf(errorLabels.run_failed));
                    return;
                }
                const data = payload && typeof payload === 'object' ? payload.data : null;
                if (!data || typeof data !== 'object' || Array.isArray(data)) {
                    showError(errorElement, textOf(errorLabels.run_failed));
                    return;
                }
                renderAgentResult(resultElement, data, labels, doc);
                resultElement.hidden = false;
                if (emptyElement) emptyElement.hidden = true;
            } catch {
                showError(errorElement, textOf(errorLabels.run_failed));
            } finally {
                busy = false;
                submitButton.disabled = false;
                submitButton.textContent = initialLabel;
                if (resetButton) resetButton.disabled = false;
                setStatus(statusElement, '');
            }
        });
    });
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-ai-agents]').forEach((root) => initAiAgents(root));
}
