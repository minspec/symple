(() => {
    const root = document.documentElement;
    const media = window.matchMedia('(prefers-color-scheme: dark)');
    let button;

    const stored = () => {
        try {
            return localStorage.getItem('theme');
        } catch {
            return null;
        }
    };

    const apply = (theme) => {
        const dark = theme === 'dark' || (theme !== 'light' && media.matches);
        root.dataset.theme = dark ? 'dark' : 'light';
        if (button) button.setAttribute('aria-pressed', String(dark));
    };

    apply(stored());

    const bind = () => {
        button = document.querySelector('.theme-toggle');
        if (button) {
            button.setAttribute('aria-pressed', String(root.dataset.theme === 'dark'));
            button.hidden = false;
            button.addEventListener('click', () => {
                const next = root.dataset.theme === 'dark' ? 'light' : 'dark';
                apply(next);
                try {
                    localStorage.setItem('theme', next);
                } catch {}
            });
        }
        media.addEventListener('change', () => apply(stored()));
        window.addEventListener('storage', (event) => {
            if (event.key === 'theme') apply(event.newValue);
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind, { once: true });
    } else {
        bind();
    }
})();
