// Refresh session tokens immediately before protected actions, including stale tabs.
(function () {
    'use strict';
    const protectedForms = 'form[action="mark_delivered.php"], form[action="undo_delivered.php"], form[action="delete.php"]';

    function hidden(form, name, value) {
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = name; input.value = value;
        form.append(input);
    }

    function showNotice(message, undo, isError) {
        const zone = document.getElementById('notice-zone');
        if (!zone) return;
        const notice = document.createElement('div');
        notice.className = 'notice' + (isError ? ' error' : '');
        const text = document.createElement('div');
        const strong = document.createElement('strong');
        strong.textContent = message; text.append(strong); notice.append(text);
        if (undo) {
            const detail = document.createElement('span');
            detail.className = 'notice-detail';
            detail.textContent = 'Undo is available for 15 minutes after marking.';
            text.append(detail);
            const form = document.createElement('form');
            form.method = 'post'; form.action = 'undo_delivered.php';
            const params = new URLSearchParams(location.search);
            hidden(form, 'undo', undo);
            hidden(form, 'csrf', '');
            hidden(form, 'tab', params.get('tab') === 'delivered' ? 'delivered' : 'active');
            hidden(form, 'q', params.get('q') || '');
            const button = document.createElement('button');
            button.type = 'submit'; button.className = 'button secondary';
            button.textContent = 'Undo delivery'; form.append(button); notice.append(form);
        }
        zone.replaceChildren(notice);
        zone.setAttribute('tabindex', '-1');
        zone.focus({preventScroll: true});
        // The feedback and Undo stay visible even when the action was far down the list.
        zone.scrollIntoView({block: 'nearest'});
    }

    async function refreshList(signal) {
        const response = await fetch(location.href, {credentials:'same-origin', cache:'no-store', signal});
        if (!response.ok) throw new Error('List refresh failed');
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const replacement = page.getElementById('results-shell');
        const current = document.getElementById('results-shell');
        if (!replacement || !current) throw new Error('List unavailable');
        current.replaceWith(replacement);
    }

    document.addEventListener('submit', async function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches(protectedForms) || event.defaultPrevented) return;
        event.preventDefault();
        if (form.dataset.submitting === 'true') return;
        if (form.dataset.confirmDelete === 'true' && !confirm('Delete this package permanently? This cannot be undone.')) return;
        form.dataset.submitting = 'true';
        const button = form.querySelector('button[type="submit"]');
        const originalText = button ? button.textContent : '';
        if (button) { button.disabled = true; button.textContent = 'Saving...'; }
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 20000);
        let actionStarted = false;
        let actionConfirmed = false;
        let result;
        try {
            const response = await fetch('csrf.php', {
                credentials:'same-origin', cache:'no-store', signal:controller.signal
            });
            if (!response.ok) throw new Error('Token refresh failed');
            const token = await response.json();
            if (typeof token.csrf !== 'string' || !/^[a-f0-9]{64}$/.test(token.csrf)) throw new Error('Invalid token response');
            document.querySelectorAll('input[name="csrf"]').forEach(input => { input.value = token.csrf; });
            if (form.getAttribute('action') === 'delete.php') {
                HTMLFormElement.prototype.submit.call(form);
                return;
            }
            actionStarted = true;
            const action = await fetch(form.action, {
                method:'POST', body:new FormData(form), credentials:'same-origin', cache:'no-store',
                headers:{Accept:'application/json'}, signal:controller.signal
            });
            result = await action.json();
            if (!action.ok || !result.ok) {
                showNotice(result.message || 'The action could not be completed. Reload the list and try again.', null, true);
                return;
            }
            actionConfirmed = true;
            showNotice(result.message, result.undo, false);
            await refreshList(controller.signal);
        } catch (error) {
            if (actionConfirmed) {
                showNotice(result.message + ' The list could not refresh; reload the page to see the latest packages.', result.undo, false);
            } else {
                showNotice(actionStarted
                    ? 'Could not confirm the result. Reload the list to check the package before trying again.'
                    : 'Could not securely submit this action. Nothing was changed. Please try again or reload the page.', null, true);
            }
        } finally {
            clearTimeout(timeout);
            form.dataset.submitting = 'false';
            if (button) { button.disabled = false; button.textContent = originalText; }
        }
    });
})();
