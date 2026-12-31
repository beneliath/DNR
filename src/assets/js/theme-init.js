(function () {
    const root = document.documentElement;
    root.classList.add('has-js');

    // Capture the screen before any list, editor or Inbox script rewrites the URL.
    // Records, searches, pagination and report dates all share their screen's choice.
    function screen() {
        const page = location.pathname.split('/').pop();
        if (page !== 'audience.php') return page;
        const params = new URLSearchParams(location.search);
        const part = (name, fallback) => {
            const value = params.get(name);
            return /^[a-z][a-z0-9-]{0,39}$/.test(value || '') ? value : fallback;
        };
        const view = part('view', 'contacts');
        if (view === 'analytics') return 'analytics:' + part('section', 'email');
        if (view === 'inbox') return 'inbox:' + part('panel', 'messages');
        if (view === 'assistant') return 'assistant:' + part('mode', 'content');
        return view;
    }

    const user = document.querySelector('meta[name="moed-theme-user"]')?.content;
    const defaultKey = user ? 'moed:theme:' + user : 'theme';
    const key = user ? defaultKey + ':' + screen() : defaultKey;
    const system = window.matchMedia?.('(prefers-color-scheme: dark)');
    let temporary;
    // Give the browser the right canvas color before the page styles arrive.
    function applyTheme(dark) {
        root.classList.toggle('dark-mode', dark);
        root.style.colorScheme = dark ? 'dark' : 'light';
    }
    function syncTheme() {
        let saved = temporary;
        try {
            saved ??= localStorage.getItem(key);
            // A screen choice takes precedence over the user's default, then the old browser preference.
            if (user && !saved) saved = localStorage.getItem(defaultKey) || localStorage.getItem('theme');
        } catch { /* Follow the system preference when storage is unavailable. */ }
        applyTheme(saved === 'dark' || (saved !== 'light' && !!system?.matches));
    }
    syncTheme();

    // Theme buttons and Control+Command+L change the account default in this browser.
    window.toggleTheme = function ({allScreens = true} = {}) {
        const dark = !root.classList.contains('dark-mode');
        applyTheme(dark);
        const value = dark ? 'dark' : 'light';
        try {
            localStorage.setItem(allScreens ? defaultKey : key, value);
            if (allScreens && user) {
                // Reset only this account user's screen choices, including screens in other tabs.
                for (const name of Object.keys(localStorage)) {
                    if (name.startsWith(defaultKey + ':')) localStorage.removeItem(name);
                }
            }
            temporary = undefined;
        } catch { temporary = value; }
    };
    window.addEventListener('storage', event => {
        if (event.key === key || event.key === defaultKey || event.key === 'theme' || event.key === null) syncTheme();
    });
    window.addEventListener('pageshow', syncTheme);
    system?.addEventListener('change', syncTheme);
})();
