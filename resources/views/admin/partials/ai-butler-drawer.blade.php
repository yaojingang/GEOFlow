@php
    $drawerAdmin = auth('admin')->user();
    $canOpenButlerDrawer = $drawerAdmin instanceof \App\Models\Admin
        && app(\App\Services\Admin\AdminAuthorizationService::class)->allows($drawerAdmin, 'ai_workspace.access')
        && (bool) config('geoflow.admin_ui_v3_enabled', false)
        && ! request()->routeIs('admin.ai-workspace*');
@endphp
@if ($canOpenButlerDrawer)
    <aside id="gf-butler-drawer" class="gf-butler-drawer" hidden aria-label="AI 管家快捷抽屉">
        <div class="gf-butler-drawer__backdrop" data-butler-drawer-close></div>
        <div class="gf-butler-drawer__panel">
            <header class="gf-butler-drawer__head">
                <strong>AI 管家快捷指令</strong>
                <button type="button" class="gf-butler-drawer__close" data-butler-drawer-close aria-label="关闭">×</button>
            </header>
            <p class="gf-butler-drawer__ctx">
                当前页面：<span>{{ $pageTitle ?? (request()->route()?->getName() ?: '后台') }}</span>
            </p>
            <form class="gf-butler-drawer__form" method="GET" action="{{ \App\Support\AdminWeb::routePath('admin.ai-workspace') }}">
                <input type="hidden" name="context_route" value="{{ request()->route()?->getName() ?? '' }}">
                <textarea name="prefill" rows="4" placeholder="输入你想让 AI 管家查询、分析或执行的指令…（快捷键 Cmd/Ctrl + K）" required></textarea>
                <div class="gf-butler-drawer__actions">
                    <button type="submit" class="gf-ai-butler__btn is-primary">在 AI 管家中执行</button>
                    <a href="{{ \App\Support\AdminWeb::routePath('admin.ai-workspace') }}" class="gf-ai-butler__btn is-secondary">打开完整工作台</a>
                </div>
            </form>
        </div>
    </aside>
    <script>
        (() => {
            const drawer = document.getElementById('gf-butler-drawer');
            if (!drawer) return;
            const textarea = drawer.querySelector('textarea');
            const toggle = (open) => {
                drawer.hidden = !open;
                if (open && textarea) setTimeout(() => textarea.focus(), 20);
            };
            document.addEventListener('keydown', (event) => {
                if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
                    event.preventDefault();
                    toggle(drawer.hidden);
                } else if (event.key === 'Escape' && !drawer.hidden) {
                    toggle(false);
                }
            });
            drawer.querySelectorAll('[data-butler-drawer-close]').forEach((el) => {
                el.addEventListener('click', () => toggle(false));
            });
        })();
    </script>
@endif
