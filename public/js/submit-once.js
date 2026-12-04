document.addEventListener('submit', function (event) {
    const form = event.target;
    if (form.dataset.submitOnce === undefined) {
        return;
    }

    if (event.submitter !== null && event.submitter.name !== '') {
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = event.submitter.name;
        hidden.value = event.submitter.value;
        hidden.dataset.submitOnceCopy = '';
        form.appendChild(hidden);
    }

    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (button) {
        if (button.disabled) {
            return;
        }

        button.disabled = true;
        button.dataset.submitOnceDisabled = '';
        if (button === event.submitter) {
            button.setAttribute('aria-busy', 'true');
        }
    });
});

window.addEventListener('pageshow', function (event) {
    if (event.persisted === false) {
        return;
    }

    document.querySelectorAll('form[data-submit-once]').forEach(function (form) {
        form.querySelectorAll('input[type="hidden"][data-submit-once-copy]').forEach(function (hidden) {
            hidden.remove();
        });
        form.querySelectorAll('[data-submit-once-disabled]').forEach(function (button) {
            button.disabled = false;
            button.removeAttribute('aria-busy');
            delete button.dataset.submitOnceDisabled;
        });
    });
});
