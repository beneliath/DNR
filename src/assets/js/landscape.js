(() => {
    'use strict';

    const art = document.querySelector('.auth-scene');
    if (!art) return;
    const motion = document.createElement('button');
    motion.id = 'landscape-motion';
    motion.type = 'button';
    art.append(motion);
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    const key = 'sign-in-animation-paused';
    let paused = false;
    let twinkles = [];
    try { paused = window.DnrAccountContext.local.getItem(key) === 'true'; } catch (_) { /* Storage is optional. */ }

    // Give every star its own tempo, initial phase and sequence of uneven glints.
    // The browser interpolates opacity without a per-frame script or timer.
    function twinkle(star, index, stars) {
        const between = (low, high) => low + Math.random() * (high - low);
        const period = 1500 + 3200 * (index + Math.random()) / stars.length;
        const dim = between(.1, .38);
        const bright = between(.78, 1);
        const beats = 16;
        const frames = [];
        for (let i = 0; i < beats; i++) {
            frames.push({offset: i / beats, opacity: dim * between(.7, 1.3), easing: 'ease-in-out'});
            frames.push({offset: (i + between(.24, .76)) / beats, opacity: bright * between(.68, 1), easing: 'ease-in-out'});
        }
        frames.push({...frames[0], offset: 1});
        const duration = period * beats;
        return star.animate(frames, {duration, delay: -Math.random() * duration, iterations: Infinity});
    }

    function syncMotion() {
        const night = document.documentElement.classList.contains('dark-mode');
        art.classList.toggle('is-playing', !paused && !reduced.matches);
        motion.hidden = reduced.matches;
        motion.title = paused ? 'Play Animation' : 'Pause Animation';
        motion.setAttribute('aria-label', motion.title);
        if (!night || reduced.matches) {
            twinkles.forEach(animation => animation.cancel());
            twinkles = [];
        } else if (!paused && !twinkles.length && art.animate) {
            twinkles = Array.from(art.querySelectorAll('.ridge-stars use, .ridge-stars circle')).map(twinkle);
        } else {
            twinkles.forEach(animation => paused ? animation.pause() : animation.play());
        }
    }
    syncMotion();
    reduced.addEventListener('change', syncMotion);
    new MutationObserver(syncMotion).observe(document.documentElement, {attributes: true, attributeFilter: ['class']});
    motion.addEventListener('click', () => {
        paused = !paused;
        syncMotion();
        try { window.DnrAccountContext.local.setItem(key, String(paused)); } catch (_) { /* Keep this page usable. */ }
    });
})();
