// Draws the login QR code inside the card.
// Without this script, or on any failure, the form opens the page with the QR code.
(() => {
    const form = document.querySelector('form.js-app-login-qr');
    if (form === null) {
        return;
    }

    const button = form.querySelector('input[type="submit"]');
    const panel = document.querySelector('.js-app-login-qr-panel');
    const holder = document.querySelector('.js-app-login-qr-code');
    const expiredLine = document.querySelector('.js-app-login-qr-expired');

    let deadline = null;
    let timer = null;

    const parseDrawing = (svg) => {
        const parsed = new DOMParser().parseFromString(svg, 'image/svg+xml');
        if (parsed.documentElement.localName !== 'svg' || parsed.querySelector('parsererror') !== null) {
            throw new Error('The QR code is not an SVG');
        }

        return document.importNode(parsed.documentElement, true);
    };

    const requestQr = async () => {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: 'application/json' },
            redirect: 'manual',
            signal: AbortSignal.timeout(10000),
        });
        if (!response.ok) {
            throw new Error('No QR code in the answer');
        }

        const { qrSvg, validForSeconds } = await response.json();
        if (typeof qrSvg !== 'string' || !(validForSeconds > 0)) {
            throw new Error('No QR code in the answer');
        }

        return { drawing: parseDrawing(qrSvg), validForSeconds };
    };

    const hideExpired = () => {
        if (deadline === null || Date.now() < deadline) {
            return;
        }

        clearInterval(timer);
        deadline = null;
        holder.replaceChildren();
        panel.hidden = true;
        button.disabled = false;
        form.hidden = false;
        expiredLine.hidden = false;
    };

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (button.disabled) {
            return;
        }

        button.disabled = true;
        try {
            const { drawing, validForSeconds } = await requestQr();
            holder.replaceChildren(drawing);
            panel.hidden = false;
            form.hidden = true;
            expiredLine.hidden = true;
            deadline = Date.now() + validForSeconds * 1000;
            // a single long timeout stands still while the computer sleeps, the clock does not
            timer = setInterval(hideExpired, 1000);
        } catch {
            // enabled again, so the button works for a person who comes back from the page with the QR code
            button.disabled = false;
            form.submit();
        }
    });

    // timers of a tab in the background are slow
    document.addEventListener('visibilitychange', hideExpired);
})();
