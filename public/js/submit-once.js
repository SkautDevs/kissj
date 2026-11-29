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
        button.disabled = true;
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
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (button) {
            button.disabled = false;
        });
    });
});
