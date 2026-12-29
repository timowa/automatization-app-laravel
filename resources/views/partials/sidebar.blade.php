<aside class="admin-sidebar">
    <div class="admin-brand">
        <svg width="34" height="34" viewBox="0 0 34 34" aria-hidden="true">
            <rect width="34" height="34" rx="10" fill="#2264e8"/>
            <path d="M7 17 17 8l10 9M10 16v10h5v-7h4v7h5V16" fill="none" stroke="white" stroke-width="2.2" stroke-linejoin="round"/>
        </svg>
        <span class="menu-label">Брокер плюс</span>
        <button id="sidebar-toggle" type="button" aria-controls="admin-menu" aria-expanded="true"
                aria-label="Свернуть меню" title="Свернуть меню">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="m14 6-6 6 6 6"/>
            </svg>
        </button>
        <button id="menu-switch" type="button" aria-controls="admin-menu" aria-expanded="false">☰ Меню</button>
    </div>
    <div id="admin-menu">
        <nav aria-label="Основное меню">
            @foreach ([
                ['agents', 'Агенты', 'M15 21v-2a6 6 0 0 0-12 0v2 M9 3a4 4 0 1 0 .01 8A4 4 0 0 0 9 3 M16 4a4 4 0 0 1 0 7 M18 14q4 1 4 7'],
                ['offers', 'Офферы', 'M3 10 12 3l9 7v11H3z M9 21v-8h6v8'],
            ] as [$path, $label, $icon])
                <a href="/{{ $path }}" aria-label="{{ $label }}" @if(request()->is($path, $path.'/*')) aria-current="page" @endif>
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="{{ $icon }}"/></svg>
                    <span class="menu-label">{{ $label }}</span>
                </a>
            @endforeach
            <details id="settings-menu" @if(request()->routeIs('settings.section')) open class="is-current" @endif>
                <summary aria-label="Настройки">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">
                        <path d="M3 6h4m4 0h10M3 18h10m4 0h4 M7 4h4v4H7z M13 16h4v4h-4z"/>
                    </svg>
                    <span class="menu-label">Настройки</span>
                    <svg class="settings-arrow" width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m4 6 4 4 4-4"/></svg>
                </summary>
                <div class="settings-links">
                    @foreach (config('admin-settings') as $slug => $name)
                        <a href="{{ route('settings.section', $slug) }}"@if(request()->route('section') === $slug) aria-current="page" @endif>{{ $name }}</a>
                    @endforeach
                </div>
            </details>
        </nav>
        <div class="admin-account">
            @include('partials.version-menu')
            <form action="/logout" method="POST">
                @csrf
                <button type="submit" aria-label="Выйти">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M10 4H4v16h6m-1-8h12m-5-5 5 5-5 5"/>
                    </svg>
                    <span class="menu-label">Выйти</span>
                </button>
            </form>
        </div>
    </div>
</aside>
<script>
    (() => {
        const toggle = document.getElementById('sidebar-toggle');
        const shell = toggle.closest('.admin-shell');
        const key = 'admin.sidebar.collapsed';
        const settings = document.getElementById('settings-menu');
        const desktop = matchMedia('(width > 960px) and (height > 440px)');
        const compact = () => desktop.matches && shell.classList.contains('sidebar-collapsed');

        function syncSettings() {
            settings.open = !compact() && settings.classList.contains('is-current');
        }

        desktop.addEventListener('change', syncSettings);
        document.addEventListener('click', event => {
            if (compact() && !settings.contains(event.target)) settings.open = false;
        });
        settings.addEventListener('keydown', event => {
            if (event.key === 'Escape' && settings.open) {
                event.stopPropagation();
                settings.open = false;
                settings.querySelector('summary').focus();
            }
        });

        function render(collapsed) {
            shell.classList.toggle('sidebar-collapsed', collapsed);
            syncSettings();
            toggle.setAttribute('aria-expanded', String(!collapsed));
            toggle.title = collapsed ? 'Развернуть меню' : 'Свернуть меню';
            toggle.setAttribute('aria-label', toggle.title);
        }

        function restore() {
            try {
                render(localStorage.getItem(key) === '1');
            } catch {
                // The default expanded layout also works without browser storage.
            }
        }

        restore();
        window.addEventListener('pageshow', restore);
        toggle.addEventListener('click', () => {
            const collapsed = !shell.classList.contains('sidebar-collapsed');
            render(collapsed);
            try {
                localStorage.setItem(key, collapsed ? '1' : '0');
            } catch {
                // Keep the current selection for this page.
            }
            window.dispatchEvent(new Event('resize'));
        });
    })();

    const menuSwitch = document.getElementById('menu-switch');
    menuSwitch.addEventListener('click', () => {
        const expanded = document.getElementById('admin-menu').classList.toggle('is-open');
        menuSwitch.setAttribute('aria-expanded', String(expanded));
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menuSwitch.getAttribute('aria-expanded') === 'true') {
            menuSwitch.click();
            menuSwitch.focus();
        }
    });
</script>
