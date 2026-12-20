(function () {
    'use strict';

    const MISSING_CODE_TEXT = 'Bez osobního kódu to nepůjde! Vlož šestipísmenný kód.';
    const MISSING_CODE_ANIMATION_URL = new URL('hrozeni_prstem.webp', document.currentScript.src).href;
    const MISSING_CODE_ANIMATION_MS = 6000;

    function el(tag, attributes, text) {
        const element = document.createElement(tag);
        Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
        if (text !== undefined) {
            element.textContent = text;
        }

        return element;
    }

    function showMissingCodeOverlay() {
        if (document.getElementById('obrokMissingCode') !== null) {
            return;
        }

        const overlay = el('div', {
            id: 'obrokMissingCode',
            style: 'position: fixed; inset: 0; z-index: 1000; display: flex; align-items: center; justify-content: center;'
                + ' background: rgba(0, 0, 0, 0.6); cursor: pointer;',
        });
        const panel = el('div', {
            style: 'background: var(--color-card-background); border-radius: 8px; padding: 1rem; max-width: 90vw; text-align: center;',
        });
        const animation = el('img', {
            src: MISSING_CODE_ANIMATION_URL,
            alt: '',
            style: 'width: 410px; max-width: 100%; display: block; margin: 0 auto;',
        });

        panel.append(animation, el('p', {style: 'margin: 0.5rem 0 0; font-weight: bold;'}, MISSING_CODE_TEXT));
        overlay.append(panel);
        overlay.addEventListener('click', () => overlay.remove());
        setTimeout(() => overlay.remove(), MISSING_CODE_ANIMATION_MS);
        document.body.append(overlay);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll(
            'form[action$="/tieParticipantToTroopByLeader"] input[name="tieCode"],'
            + ' form[action$="/tieParticipantToTroopByParticipant"] input[name="tieCode"]'
        ).forEach((input) => {
            input.addEventListener('invalid', (invalidEvent) => {
                if (input.value.trim() === '') {
                    invalidEvent.preventDefault();
                    showMissingCodeOverlay();
                }
            });
        });
    });
})();

(function () {
    'use strict';

    const TAGS = [
        'tag_motiv_cihla_o.svg',
        'tag_motiv_hvezda_o.svg',
        'tag_motiv_hvezda-man_o.svg',
        'tag_motiv_lilie_o.svg',
        'tag_motiv_obrok_o.svg',
        'tag_motiv_slib_o.svg',
        'tag_motiv_stan_o.svg',
        'tag_motiv_uzel_o.svg',
    ];
    const TAGS_URL = new URL('tags/', document.currentScript.src);
    const REEL_LENGTH = 24;
    const SPIN_MS = 4000;
    const MIN_OVERSHOOT = 0.05;
    const MAX_OVERSHOOT = 0.4;

    function randomTagOtherThan(tag) {
        const others = TAGS.filter((candidate) => candidate !== tag);

        return others[Math.floor(Math.random() * others.length)];
    }

    function tagImage(tag) {
        const image = document.createElement('img');
        image.src = new URL(tag, TAGS_URL).href;
        image.alt = '';

        return image;
    }

    document.addEventListener('DOMContentLoaded', function () {
        const slot = document.createElement('div');
        slot.className = 'tag-slot';
        slot.setAttribute('aria-hidden', 'true');
        const reel = document.createElement('div');
        reel.className = 'tag-slot-reel';
        let current = TAGS[Math.floor(Math.random() * TAGS.length)];
        reel.append(tagImage(current));
        slot.append(reel);
        document.querySelector('footer').append(slot);
        window.addEventListener('load', () => TAGS.forEach(tagImage));

        let spinning = false;
        document.addEventListener('click', function (event) {
            const box = slot.getBoundingClientRect();
            const isInsideSlot = event.clientX >= box.left && event.clientX < box.right
                && event.clientY >= box.top && event.clientY < box.bottom;
            if (spinning || isInsideSlot === false || event.target.closest('a, button, input, select, textarea, label') !== null) {
                return;
            }
            const target = randomTagOtherThan(current);
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                reel.replaceChildren(tagImage(target));
                current = target;

                return;
            }
            spinning = true;

            const strip = [randomTagOtherThan(target), target];
            while (strip.length < REEL_LENGTH - 1) {
                strip.push(randomTagOtherThan(strip[strip.length - 1]));
            }
            const images = [...strip.map(tagImage), reel.firstElementChild];
            reel.replaceChildren(...images);

            const height = slot.clientHeight;
            const start = -(images.length - 1) * height;
            const distance = (images.length - 2) * height;
            const overshoot = (MIN_OVERSHOOT + Math.random() * (MAX_OVERSHOOT - MIN_OVERSHOOT)) * height;
            const at = (progress, extra = 0) => ({transform: `translateY(${start + progress * distance + extra}px)`});
            const animation = reel.animate([
                {...at(0), easing: 'cubic-bezier(.5, 0, 1, 1)'},
                {...at(0.07), offset: 0.08, easing: 'linear'},
                {...at(0.46), offset: 0.3, easing: 'cubic-bezier(.3, .6, .5, 1)'},
                {...at(1, overshoot), offset: 0.9, easing: 'ease-in-out'},
                at(1),
            ], {duration: SPIN_MS, fill: 'forwards'});

            animation.finished.finally(function () {
                reel.replaceChildren(images[1]);
                animation.cancel();
                current = target;
                spinning = false;
            });
        });
    });
})();

(function () {
    'use strict';

    const HIGHLIGHTS = ['event-name-green', 'event-name-orange', 'event-name-white'];

    const eventName = document.querySelector('h1 .event-name');
    if (eventName !== null) {
        eventName.classList.add(HIGHLIGHTS[Math.floor(Math.random() * HIGHLIGHTS.length)]);
    }
})();
