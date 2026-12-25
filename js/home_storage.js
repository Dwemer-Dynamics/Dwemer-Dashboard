// Homepage storage strip. Read-only: one bounded request for every database's size per page load.
(() => {
    'use strict';
    const root = document.getElementById('home-storage');
    if (!root || !window.fetch) return;
    const list = root.querySelector('[data-storage-list]');
    const totalValue = root.querySelector('[data-storage-total]');
    const totalNote = root.querySelector('[data-storage-note]');
    // Known mod databases keep their mod colour; any other database uses the neutral accent.
    const accents = {chim:'chim', dwemer:'chim', dialectic:'dialectic', stobe:'stobe'};

    function bytes(value) {
        const n = Math.max(0, Number(value) || 0);
        const unit = n ? Math.min(4, Math.floor(Math.log(n) / Math.log(1024))) : 0;
        return (n / 1024 ** unit).toLocaleString(undefined, {maximumFractionDigits:1}) + ' ' + ['B','KB','MB','GB','TB'][unit];
    }
    // Finite nonnegative number or numeric string; anything else is unavailable rather than 0.
    function byteCount(value) {
        if (typeof value === 'string' && /^\s*\d+(\.\d+)?\s*$/.test(value)) value = Number(value);
        return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : null;
    }
    async function request(url) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(url, {credentials:'same-origin', cache:'no-store', signal:controller.signal});
            let data = null;
            try { data = await response.json(); } catch (error) { data = null; }
            if (!response.ok || !data || data.ok !== true) throw new Error(data && typeof data.error === 'string' ? data.error : 'Storage could not be read. Try again shortly.');
            return data;
        } catch (error) {
            if (error.name === 'AbortError') throw new Error('Timed out while measuring storage.');
            throw error;
        } finally { clearTimeout(timer); }
    }
    function row(database, sum) {
        const size = byteCount(database.bytes);
        const item = document.createElement('li');
        item.className = 'home-storage-mod' + (accents[database.name] ? ' home-storage-mod-' + accents[database.name] : '') + (size === null ? ' is-absent' : '');
        const name = document.createElement('span');
        name.className = 'home-storage-mod-name';
        const dot = document.createElement('span');
        dot.className = 'home-storage-mod-dot'; dot.setAttribute('aria-hidden', 'true');
        // Long names are ellipsized by CSS; the tooltip keeps the full name readable.
        const text = document.createElement('span');
        text.className = 'home-storage-mod-label';
        text.textContent = String(database.name);
        name.title = String(database.name);
        name.append(dot, text);
        const meter = document.createElement('span');
        meter.className = 'home-storage-mod-meter'; meter.setAttribute('aria-hidden', 'true');
        const bar = document.createElement('span');
        bar.className = 'home-storage-mod-bar';
        // Each bar is that database's share of the measured total; a zero or missing total leaves it empty.
        const share = sum > 0 && size !== null ? size / sum * 100 : 0;
        bar.style.width = (size > 0 ? Math.min(100, Math.max(1, share)) : 0).toFixed(1) + '%';
        meter.append(bar);
        const label = document.createElement('span');
        label.className = 'home-storage-mod-size';
        label.textContent = size === null ? 'No access' : bytes(size);
        item.append(name, meter, label);
        return item;
    }

    async function load() {
        try {
            const data = await request('api/storage_tools.php?view=sizes');
            const databases = Array.isArray(data.databases) ? data.databases : [];
            const sum = byteCount(data.total) ?? 0;
            list.replaceChildren(...databases.map(database => row(database, sum)));
            totalValue.textContent = databases.length ? bytes(sum) : 'None';
            if (!databases.length) totalNote.textContent = 'No databases found';
        } catch (error) {
            totalValue.textContent = 'Unavailable';
            totalNote.textContent = error.message;
        }
    }

    // Start after the page has loaded so storage queries never delay the homepage.
    const start = () => { load().finally(() => root.setAttribute('aria-busy', 'false')); };
    if (document.readyState === 'complete') start();
    else window.addEventListener('load', start, {once:true});
})();
