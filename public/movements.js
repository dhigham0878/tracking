(() => {
    let result;
    const formatTime = value => {
        const date = new Date(value);
        return value && !Number.isNaN(date.getTime()) ? date.toLocaleString(undefined, {timeZoneName:'short'}) : '';
    };
    function render() {
        document.querySelectorAll('[data-movement-id]').forEach(box => {
            const scan = result?.packages?.[box.dataset.movementId];
            const lines = [];
            if (scan?.message) {
                lines.push(scan.message || 'Carrier scan received');
                if (scan.location) lines.push(scan.location);
                if (scan.scan_time) lines.push('Carrier time: ' + scan.scan_time);
            } else if (result) lines.push('No carrier scan available yet.');
            else return;
            if (scan?.estimated_delivery) lines.push('Estimated delivery: ' + scan.estimated_delivery);
            if (scan?.checked_at) lines.push('Last checked: ' + formatTime(scan.checked_at));
            else if (scan?.attempted_at) lines.push('Last attempted: ' + formatTime(scan.attempted_at));
            if (scan?.stale) lines.push('This saved update may be out of date.');
            const error = scan?.error || result.error;
            if (error) lines.push(error + (scan?.message ? ' Showing previously saved details.' : ''));
            const text = lines.join('\n');
            if (box.textContent !== text) box.textContent = text;
        });
    }
    async function load() {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 25000);
        try {
            const response = await fetch('movements.php', {credentials:'same-origin', cache:'no-store', signal:controller.signal});
            result = await response.json();
        } catch {
            result = {error:'Carrier updates could not be loaded. You can still use the tracking link.'};
        } finally { clearTimeout(timeout); }
        render();
    }
    // Observe list replacements too (Delivered/Undo replace results-shell itself).
    new MutationObserver(render).observe(document.body, {childList:true, subtree:true});
    const button = document.getElementById('update-tracking');
    const status = document.getElementById('refresh-status');
    // A carrier check can take minutes. Only disable while sending a request,
    // never for the lifetime of the background check (including page-open checks).
    let submitting = false;
    let monitorId = '';
    let monitorVersion = 0;
    async function fetchJSON(url, options = {}) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(url, {...options, credentials:'same-origin', cache:'no-store', signal:controller.signal});
            if (!response.ok) throw new Error('Request failed');
            return await response.json();
        } finally { clearTimeout(timeout); }
    }
    async function monitor(request) {
        if (monitorId === request.id) return;
        monitorId = request.id;
        const version = ++monitorVersion;
        try {
            const deadline = Date.now() + 20 * 60 * 1000;
            while (Date.now() < deadline && version === monitorVersion) {
                await new Promise(resolve => setTimeout(resolve, 3000));
                if (version !== monitorVersion) return;
                const state = await fetchJSON('refresh.php');
                if (version !== monitorVersion) return;
                if (state.id !== request.id) {
                    if (status) status.textContent = 'Another update request is active. Press Update to check its progress.';
                    return;
                }
                if (!['queued','running'].includes(state.phase)) {
                    await load();
                    if (status && version === monitorVersion) status.textContent = state.phase === 'failed'
                        ? state.error : 'Check finished. Each package shows its latest available details or a carrier notice.';
                    return;
                }
            }
            if (status && version === monitorVersion) status.textContent = 'The update has not finished. Saved details are shown; press Update to retry.';
        } catch {
            if (status && version === monitorVersion) status.textContent = 'Unable to confirm progress. Saved details are shown; press Update to retry.';
        } finally {
            if (version === monitorVersion) monitorId = '';
        }
    }
    async function refresh() {
        if (submitting) return;
        submitting = true;
        if (button) { button.disabled = true; button.textContent = 'Requesting…'; }
        try {
            const token = await fetchJSON('csrf.php');
            const request = await fetchJSON('refresh.php', {
                method:'POST',
                body:new URLSearchParams({csrf:token.csrf})
            });
            if (typeof request.id !== 'string' || !request.id) throw new Error('Invalid request');
            if (status) status.textContent = request.phase === 'running'
                ? 'An update is already running. You can press Update to check again; saved details remain visible.'
                : 'Update requested. Checking the carriers may take a few minutes; saved details remain visible.';
            void monitor(request); // Monitor independently; Update remains available.
        } catch {
            if (status) status.textContent = 'Unable to confirm the refresh. Saved details are shown; press Update to retry.';
        } finally {
            submitting = false;
            if (button) { button.disabled = false; button.textContent = 'Update'; }
        }
    }
    button?.addEventListener('click', refresh);
    load();
    refresh(); // One request per page opening. No recurring carrier refresh timer.
})();
