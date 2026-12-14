/**
 * DeepSeek Harness AI 管家前端渲染块：
 * - 思考过程折叠块（reasoning）
 * - 工具调用执行卡片（tool_call / tool_result）
 * - 多步任务进度清单（todo）
 * - 内联 SVG 图表（bar / line / pie）与数据表（table）
 */

const SVG_NS = 'http://www.w3.org/2000/svg';
const CHART_COLORS = ['#2563eb', '#0ea5e9', '#10b981', '#f59e0b', '#8b5cf6', '#ef4444'];

function svgEl(documentRef, tag, attrs = {}) {
    const el = documentRef.createElementNS(SVG_NS, tag);
    Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, String(v)));
    return el;
}

export function createButlerBlocksState(documentRef, { onResolveInteraction = null, onExecuteProtectedAction = null } = {}) {
    const container = documentRef.createElement('div');
    container.className = 'gf-ai-butler__trace';
    container.hidden = true;

    let reasoningDetails = null;
    let reasoningBody = null;
    let reasoningText = '';
    let todoSection = null;
    let toolList = null;
    let chartSection = null;
    let interactionSection = null;
    let jobSection = null;
    let downloadSection = null;
    const toolCards = new Map();
    const interactionCards = new Map();

    const ensureVisible = () => {
        container.hidden = false;
    };

    const appendReasoning = (delta) => {
        const text = String(delta ?? '');
        if (!text) return;
        ensureVisible();
        if (!reasoningDetails) {
            reasoningDetails = documentRef.createElement('details');
            reasoningDetails.className = 'gf-ai-butler__reasoning';
            const summary = documentRef.createElement('summary');
            summary.textContent = '思考过程';
            reasoningBody = documentRef.createElement('pre');
            reasoningBody.className = 'gf-ai-butler__reasoning-body';
            reasoningDetails.append(summary, reasoningBody);
            container.prepend(reasoningDetails);
        }
        reasoningText += text;
        reasoningBody.textContent = reasoningText;
    };

    const renderTodos = (items) => {
        const list = Array.isArray(items) ? items : [];
        if (list.length === 0) return;
        ensureVisible();
        if (!todoSection) {
            todoSection = documentRef.createElement('div');
            todoSection.className = 'gf-ai-butler__todos';
            container.append(todoSection);
        }
        todoSection.replaceChildren();
        const heading = documentRef.createElement('div');
        heading.className = 'gf-ai-butler__todos-title';
        const doneCount = list.filter((i) => i.status === 'completed').length;
        heading.textContent = `执行进度（${doneCount}/${list.length}）`;
        const ul = documentRef.createElement('ul');
        ul.className = 'gf-ai-butler__todos-list';
        list.forEach((item) => {
            const li = documentRef.createElement('li');
            li.className = `is-${String(item.status ?? 'pending')}`;
            const badge = documentRef.createElement('span');
            badge.className = 'gf-ai-butler__todo-dot';
            badge.textContent = item.status === 'completed' ? '✓' : item.status === 'in_progress' ? '●' : item.status === 'cancelled' ? '×' : '○';
            const text = documentRef.createElement('span');
            text.textContent = String(item.content ?? '');
            li.append(badge, text);
            ul.append(li);
        });
        todoSection.append(heading, ul);
    };

    const upsertToolCall = ({ call_id: callId, tool, label, summary, status = 'running', ok = null }) => {
        ensureVisible();
        if (!toolList) {
            toolList = documentRef.createElement('div');
            toolList.className = 'gf-ai-butler__tools';
            container.append(toolList);
        }
        const key = String(callId || `${tool}-${toolCards.size}`);
        let card = toolCards.get(key);
        if (!card) {
            card = documentRef.createElement('div');
            card.className = 'gf-ai-butler__tool-card';
            const titleEl = documentRef.createElement('strong');
            const summaryEl = documentRef.createElement('span');
            const stateEl = documentRef.createElement('em');
            card.append(titleEl, summaryEl, stateEl);
            toolList.append(card);
            toolCards.set(key, card);
        }
        card.dataset.state = ok === null ? status : ok ? 'ok' : 'error';
        const [titleEl, summaryEl, stateEl] = card.children;
        titleEl.textContent = String(label || tool || '工具');
        summaryEl.textContent = String(summary || '');
        stateEl.textContent = ok === null ? '执行中…' : ok ? '已完成' : '失败';
    };

    const appendChart = (chart) => {
        if (!chart || typeof chart !== 'object') return;
        ensureVisible();
        if (!chartSection) {
            chartSection = documentRef.createElement('div');
            chartSection.className = 'gf-ai-butler__charts';
            container.append(chartSection);
        }
        const card = renderChartCard(documentRef, chart);
        if (card) chartSection.append(card);
    };

    const appendInteraction = (interaction) => {
        if (!interaction || typeof interaction !== 'object' || !interaction.id) return;
        ensureVisible();
        if (!interactionSection) {
            interactionSection = documentRef.createElement('div');
            interactionSection.className = 'gf-ai-butler__interactions';
            container.append(interactionSection);
        }
        const card = documentRef.createElement('section');
        card.className = `gf-ai-butler__interaction is-${String(interaction.kind ?? 'approval')}`;
        card.dataset.interactionId = String(interaction.id);
        card.dataset.state = 'pending';

        const header = documentRef.createElement('header');
        const title = documentRef.createElement('strong');
        title.textContent = String(interaction.title ?? '需要确认');
        const badge = documentRef.createElement('em');
        badge.textContent =
            interaction.kind === 'question'
                ? '待选择'
                : interaction.kind === 'plan_review'
                    ? '方案审阅'
                    : interaction.kind === 'protected_action'
                        ? 'T3 零入模安全验证'
                        : '安全确认';
        header.append(title, badge);
        card.append(header);

        if (interaction.summary) {
            const summary = documentRef.createElement('p');
            summary.className = 'gf-ai-butler__interaction-summary';
            summary.textContent = String(interaction.summary);
            card.append(summary);
        }

        const payload = interaction.payload && typeof interaction.payload === 'object' ? interaction.payload : {};
        if (interaction.kind === 'plan_review' && Array.isArray(payload.steps) && payload.steps.length > 0) {
            const ol = documentRef.createElement('ol');
            ol.className = 'gf-ai-butler__plan-steps';
            payload.steps.forEach((step) => {
                const li = documentRef.createElement('li');
                li.textContent = String(step);
                ol.append(li);
            });
            card.append(ol);
        }

        const actions = documentRef.createElement('div');
        actions.className = 'gf-ai-butler__interaction-actions';

        const submitDecision = async (decision, decisionPayload = {}) => {
            if (!onResolveInteraction || card.dataset.state !== 'pending') return;
            card.dataset.state = 'submitting';
            Array.from(actions.querySelectorAll('button')).forEach((b) => { b.disabled = true; });
            try {
                await onResolveInteraction(String(interaction.id), decision, decisionPayload);
                markInteractionResolved(String(interaction.id), decision);
            } catch {
                card.dataset.state = 'pending';
                Array.from(actions.querySelectorAll('button')).forEach((b) => { b.disabled = false; });
            }
        };

        if (interaction.kind === 'protected_action') {
            const form = documentRef.createElement('form');
            form.className = 'gf-ai-butler__t3-form';
            const pwInput = documentRef.createElement('input');
            pwInput.type = 'password';
            pwInput.autocomplete = 'current-password';
            pwInput.required = true;
            pwInput.placeholder = '输入当前管理员密码（直传服务端，不入模）';
            form.append(pwInput);

            let confirmInput = null;
            if (payload.requires_confirmation) {
                confirmInput = documentRef.createElement('input');
                confirmInput.type = 'text';
                confirmInput.required = true;
                confirmInput.placeholder = `输入确认短语：CONFIRM ${String(payload.arguments?.setting_key ?? '')}`;
                form.append(confirmInput);
            }

            let newPwInput = null;
            if (payload.requires_new_password) {
                newPwInput = documentRef.createElement('input');
                newPwInput.type = 'password';
                newPwInput.autocomplete = 'new-password';
                newPwInput.required = true;
                newPwInput.minLength = 8;
                newPwInput.placeholder = '输入新密码（至少 8 位）';
                form.append(newPwInput);
            }

            const errBox = documentRef.createElement('p');
            errBox.className = 'gf-ai-butler__t3-error';
            errBox.hidden = true;

            const submitBtn = documentRef.createElement('button');
            submitBtn.type = 'submit';
            submitBtn.className = 'gf-ai-butler__btn is-primary';
            submitBtn.textContent = '验证并安全执行';

            const cancelBtn = documentRef.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.className = 'gf-ai-butler__btn is-ghost';
            cancelBtn.textContent = '取消';
            cancelBtn.addEventListener('click', () => void submitDecision('rejected', {}));

            const btnRow = documentRef.createElement('div');
            btnRow.className = 'gf-ai-butler__interaction-actions';
            btnRow.append(submitBtn, cancelBtn);
            form.append(errBox, btnRow);

            form.addEventListener('submit', async (ev) => {
                ev.preventDefault();
                if (!onExecuteProtectedAction || card.dataset.state !== 'pending') return;
                errBox.hidden = true;
                submitBtn.disabled = true;
                cancelBtn.disabled = true;
                try {
                    const res = await onExecuteProtectedAction(String(interaction.id), {
                        current_password: pwInput.value,
                        ...(confirmInput ? { confirmation: confirmInput.value } : {}),
                        ...(newPwInput ? { new_password: newPwInput.value } : {}),
                    });
                    pwInput.value = '';
                    if (newPwInput) newPwInput.value = '';
                    markInteractionResolved(String(interaction.id), 'approved');
                    if (res?.data?.one_time_secret) {
                        const secretBox = documentRef.createElement('div');
                        secretBox.className = 'gf-ai-butler__t3-secret';
                        const code = documentRef.createElement('code');
                        code.textContent = String(res.data.one_time_secret);
                        const hint = documentRef.createElement('small');
                        hint.textContent = String(res.data.notice ?? '一次性密钥仅展示一次，不会写入对话历史。');
                        secretBox.append(code, hint);
                        card.append(secretBox);
                    }
                } catch (err) {
                    errBox.textContent = String(err?.message ?? '验证失败，请重试。');
                    errBox.hidden = false;
                    submitBtn.disabled = false;
                    cancelBtn.disabled = false;
                }
            });

            card.append(form);
            interactionSection.append(card);
            interactionCards.set(String(interaction.id), { card, badge, actions: btnRow });
            return;
        }

        if (interaction.kind === 'question' && Array.isArray(payload.options) && payload.options.length > 0) {
            if (payload.multi_select === true) {
                const selected = new Set();
                payload.options.forEach((opt) => {
                    const val = String(opt?.value ?? opt?.label ?? '');
                    const label = documentRef.createElement('label');
                    label.className = 'gf-ai-butler__btn is-secondary';
                    const checkbox = documentRef.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.value = val;
                    checkbox.addEventListener('change', () => {
                        if (checkbox.checked) selected.add(val);
                        else selected.delete(val);
                    });
                    label.append(checkbox, documentRef.createTextNode(` ${String(opt?.label ?? val)}`));
                    actions.append(label);
                });
                const submitBtn = documentRef.createElement('button');
                submitBtn.type = 'button';
                submitBtn.className = 'gf-ai-butler__btn is-primary';
                submitBtn.textContent = '提交选择';
                submitBtn.addEventListener('click', () => void submitDecision('answered', { selected: Array.from(selected) }));
                actions.append(submitBtn);
            } else {
                payload.options.forEach((opt) => {
                    const btn = documentRef.createElement('button');
                    btn.type = 'button';
                    btn.className = 'gf-ai-butler__btn is-secondary';
                    btn.textContent = String(opt?.label ?? opt?.value ?? '');
                    btn.addEventListener('click', () => void submitDecision('answered', { selected: opt?.value ?? opt?.label }));
                    actions.append(btn);
                });
            }
        } else {
            const approveBtn = documentRef.createElement('button');
            approveBtn.type = 'button';
            approveBtn.className = 'gf-ai-butler__btn is-primary';
            approveBtn.textContent = interaction.kind === 'plan_review' ? '批准执行方案' : '确认执行一次';
            approveBtn.addEventListener('click', () => void submitDecision('approved', {}));

            const rejectBtn = documentRef.createElement('button');
            rejectBtn.type = 'button';
            rejectBtn.className = 'gf-ai-butler__btn is-ghost';
            rejectBtn.textContent = '拒绝';
            rejectBtn.addEventListener('click', () => void submitDecision('rejected', {}));

            actions.append(approveBtn, rejectBtn);
        }

        card.append(actions);
        interactionSection.append(card);
        interactionCards.set(String(interaction.id), { card, badge, actions });
    };

    const markInteractionResolved = (interactionId, decision) => {
        const entry = interactionCards.get(String(interactionId));
        if (!entry) return;
        entry.card.dataset.state = String(decision);
        entry.badge.textContent = decision === 'approved' ? '已批准' : decision === 'answered' ? '已回复' : '已拒绝';
        Array.from(entry.actions.querySelectorAll('button')).forEach((b) => { b.disabled = true; });
    };

    const appendJobProgress = (job) => {
        if (!job || typeof job !== 'object') return;
        ensureVisible();
        if (!jobSection) {
            jobSection = documentRef.createElement('div');
            jobSection.className = 'gf-ai-butler__jobs';
            container.append(jobSection);
        }
        const card = documentRef.createElement('div');
        card.className = 'gf-ai-butler__job';
        const title = documentRef.createElement('strong');
        title.textContent = String(job.label ?? '后台异步任务运行中');
        const tag = documentRef.createElement('span');
        tag.textContent = '后台队列执行中';
        card.append(title, tag);
        jobSection.append(card);
    };

    const appendDownloadCard = (cardData) => {
        if (!cardData || typeof cardData !== 'object' || typeof cardData.download_url !== 'string') return;
        const safeUrl = cardData.download_url.trim();
        if (!safeUrl.startsWith('/')) return;
        ensureVisible();
        if (!downloadSection) {
            downloadSection = documentRef.createElement('div');
            downloadSection.className = 'gf-ai-butler__downloads';
            container.append(downloadSection);
        }
        const card = documentRef.createElement('div');
        card.className = 'gf-ai-butler__download';
        const info = documentRef.createElement('div');
        const name = documentRef.createElement('strong');
        name.textContent = String(cardData.filename ?? '导出文件');
        const sizeKb = Math.max(1, Math.round((Number(cardData.size_bytes ?? 0)) / 1024));
        const meta = documentRef.createElement('span');
        meta.textContent = `${sizeKb} KB · 安全签名下载`;
        info.append(name, meta);
        const link = documentRef.createElement('a');
        link.href = String(cardData.download_url);
        link.className = 'gf-ai-butler__btn is-primary';
        link.textContent = '立即下载';
        card.append(info, link);
        downloadSection.append(card);
    };

    return {
        container,
        appendReasoning,
        renderTodos,
        upsertToolCall,
        appendChart,
        appendInteraction,
        markInteractionResolved,
        appendJobProgress,
        appendDownloadCard,
    };
}

export function renderPersistedAgentMeta(documentRef, target, meta = {}) {
    if (!meta || typeof meta !== 'object') return;
    const hasReasoning = typeof meta.reasoning === 'string' && meta.reasoning.trim() !== '';
    const hasTools = Array.isArray(meta.tool_calls) && meta.tool_calls.length > 0;
    const hasTodos = Array.isArray(meta.todos) && meta.todos.length > 0;
    const hasCharts = Array.isArray(meta.charts) && meta.charts.length > 0;
    const hasJobs = Array.isArray(meta.jobs) && meta.jobs.length > 0;
    const hasDownloads = Array.isArray(meta.download_cards) && meta.download_cards.length > 0;
    if (!hasReasoning && !hasTools && !hasTodos && !hasCharts && !hasJobs && !hasDownloads) return;

    const blocks = createButlerBlocksState(documentRef);
    if (hasReasoning) blocks.appendReasoning(meta.reasoning);
    if (hasTodos) blocks.renderTodos(meta.todos);
    if (hasTools) {
        meta.tool_calls.forEach((tc) =>
            blocks.upsertToolCall({
                call_id: tc.call_id,
                tool: tc.tool,
                label: tc.label,
                summary: tc.summary,
                ok: tc.ok !== false,
            }),
        );
    }
    if (hasCharts) {
        meta.charts.forEach((chart) => blocks.appendChart(chart));
    }
    if (hasJobs) {
        meta.jobs.forEach((job) => blocks.appendJobProgress(job));
    }
    if (hasDownloads) {
        meta.download_cards.forEach((card) => blocks.appendDownloadCard(card));
    }
    target.prepend(blocks.container);
}

export function renderChartCard(documentRef, chart) {
    const type = String(chart?.type ?? '');
    const title = String(chart?.title ?? '').trim();
    if (!title) return null;

    const card = documentRef.createElement('section');
    card.className = 'gf-ai-butler__chart-card';
    const header = documentRef.createElement('header');
    header.className = 'gf-ai-butler__chart-head';
    const h4 = documentRef.createElement('h4');
    h4.textContent = title;
    header.append(h4);
    if (chart.subtitle) {
        const sub = documentRef.createElement('span');
        sub.textContent = String(chart.subtitle);
        header.append(sub);
    }
    card.append(header);

    if (type === 'table') {
        const columns = Array.isArray(chart.columns) ? chart.columns : [];
        const rows = Array.isArray(chart.rows) ? chart.rows : [];
        const wrap = documentRef.createElement('div');
        wrap.className = 'gf-ai-butler__table-wrap';
        const table = documentRef.createElement('table');
        table.className = 'gf-ai-butler__table';
        if (columns.length > 0) {
            const thead = documentRef.createElement('thead');
            const tr = documentRef.createElement('tr');
            columns.forEach((col) => {
                const th = documentRef.createElement('th');
                th.textContent = String(col);
                tr.append(th);
            });
            thead.append(tr);
            table.append(thead);
        }
        const tbody = documentRef.createElement('tbody');
        rows.slice(0, 50).forEach((row) => {
            const tr = documentRef.createElement('tr');
            (Array.isArray(row) ? row : []).forEach((cell) => {
                const td = documentRef.createElement('td');
                td.textContent = cell === null || cell === undefined ? '-' : String(cell);
                tr.append(td);
            });
            tbody.append(tr);
        });
        table.append(tbody);
        wrap.append(table);
        card.append(wrap);
        return card;
    }

    const labels = Array.isArray(chart.labels) ? chart.labels.map(String) : [];
    const series = Array.isArray(chart.series) ? chart.series : [];
    if (labels.length === 0 || series.length === 0) return null;

    const width = 560;
    const height = 220;
    const pad = { top: 18, right: 20, bottom: 38, left: 46 };
    const plotW = width - pad.left - pad.right;
    const plotH = height - pad.top - pad.bottom;

    const allValues = series.flatMap((s) => (Array.isArray(s.values) ? s.values.map((v) => Number(v) || 0) : []));
    const maxVal = Math.max(1, ...allValues);

    const svg = svgEl(documentRef, 'svg', {
        viewBox: `0 0 ${width} ${height}`,
        class: 'gf-ai-butler__chart-svg',
        role: 'img',
        'aria-label': title,
    });

    if (type === 'bar' || type === 'line') {
        // Grid lines
        for (let i = 0; i <= 4; i += 1) {
            const y = pad.top + (plotH * i) / 4;
            svg.append(svgEl(documentRef, 'line', { x1: pad.left, y1: y, x2: width - pad.right, y2: y, stroke: '#e5e7eb', 'stroke-width': 1 }));
            const valLabel = Math.round(maxVal * (1 - i / 4));
            const txt = svgEl(documentRef, 'text', { x: pad.left - 6, y: y + 4, 'text-anchor': 'end', fill: '#6b7280', 'font-size': 10 });
            txt.textContent = String(valLabel);
            svg.append(txt);
        }

        const stepX = plotW / Math.max(1, labels.length);
        labels.forEach((lbl, idx) => {
            const x = pad.left + stepX * idx + stepX / 2;
            const txt = svgEl(documentRef, 'text', { x, y: height - 14, 'text-anchor': 'middle', fill: '#6b7280', 'font-size': 10 });
            txt.textContent = lbl.length > 8 ? `${lbl.slice(0, 8)}…` : lbl;
            svg.append(txt);
        });

        if (type === 'bar') {
            const groupW = Math.min(44, stepX * 0.72);
            const barW = Math.max(6, groupW / Math.max(1, series.length));
            series.forEach((s, sIdx) => {
                const color = CHART_COLORS[sIdx % CHART_COLORS.length];
                const values = Array.isArray(s.values) ? s.values : [];
                values.forEach((raw, idx) => {
                    const val = Math.max(0, Number(raw) || 0);
                    const h = (val / maxVal) * plotH;
                    const x = pad.left + stepX * idx + (stepX - groupW) / 2 + sIdx * barW;
                    const y = pad.top + plotH - h;
                    svg.append(svgEl(documentRef, 'rect', { x, y, width: Math.max(4, barW - 2), height: h, rx: 3, fill: color }));
                });
            });
        } else {
            series.forEach((s, sIdx) => {
                const color = CHART_COLORS[sIdx % CHART_COLORS.length];
                const values = Array.isArray(s.values) ? s.values : [];
                const points = values
                    .map((raw, idx) => {
                        const val = Math.max(0, Number(raw) || 0);
                        const x = pad.left + stepX * idx + stepX / 2;
                        const y = pad.top + plotH - (val / maxVal) * plotH;
                        return `${x},${y}`;
                    })
                    .join(' ');
                svg.append(svgEl(documentRef, 'polyline', { fill: 'none', stroke: color, 'stroke-width': 2.2, points }));
                values.forEach((raw, idx) => {
                    const val = Math.max(0, Number(raw) || 0);
                    const x = pad.left + stepX * idx + stepX / 2;
                    const y = pad.top + plotH - (val / maxVal) * plotH;
                    svg.append(svgEl(documentRef, 'circle', { cx: x, cy: y, r: 3.2, fill: color }));
                });
            });
        }
    } else if (type === 'pie') {
        const values = Array.isArray(series[0]?.values) ? series[0].values.map((v) => Math.max(0, Number(v) || 0)) : [];
        const total = values.reduce((a, b) => a + b, 0) || 1;
        const cx = 140;
        const cy = 110;
        const r = 78;
        let angle = -Math.PI / 2;
        values.forEach((val, idx) => {
            if (val <= 0) return;
            const color = CHART_COLORS[idx % CHART_COLORS.length];
            if (val >= total * 0.9999) {
                svg.append(svgEl(documentRef, 'circle', { cx, cy, r, fill: color }));
                return;
            }
            const slice = (val / total) * Math.PI * 2;
            const end = angle + slice;
            const x1 = cx + r * Math.cos(angle);
            const y1 = cy + r * Math.sin(angle);
            const x2 = cx + r * Math.cos(end);
            const y2 = cy + r * Math.sin(end);
            const largeArc = slice > Math.PI ? 1 : 0;
            const d = `M ${cx} ${cy} L ${x1} ${y1} A ${r} ${r} 0 ${largeArc} 1 ${x2} ${y2} Z`;
            svg.append(svgEl(documentRef, 'path', { d, fill: color }));
            angle = end;
        });
    }

    card.append(svg);

    if (series.length > 0) {
        const legend = documentRef.createElement('div');
        legend.className = 'gf-ai-butler__chart-legend';
        const items = type === 'pie' ? labels : series.map((s) => String(s.name ?? '指标'));
        items.forEach((name, idx) => {
            const item = documentRef.createElement('span');
            const swatch = documentRef.createElement('i');
            swatch.style.background = CHART_COLORS[idx % CHART_COLORS.length];
            item.append(swatch, documentRef.createTextNode(name));
            legend.append(item);
        });
        card.append(legend);
    }

    return card;
}
