const root = document.querySelector('.taskqueue-dashboard');
const toggle = document.getElementById('tqd-auto-refresh');
const storageKey = 'taskqueue.dashboard.autoRefresh';

if (root && toggle) {
    const interval = parseInt(root.dataset.refreshInterval, 10) || 0;
    let timer = null;

    const apply = () => {
        window.clearTimeout(timer);
        if (toggle.checked && interval > 0) {
            timer = window.setTimeout(() => window.location.reload(), interval * 1000);
        }
    };

    toggle.checked = window.localStorage.getItem(storageKey) === '1';
    toggle.addEventListener('change', () => {
        window.localStorage.setItem(storageKey, toggle.checked ? '1' : '0');
        apply();
    });
    apply();
}
