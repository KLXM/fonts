/*
 * Live preview of fonts (System › Fonts): every [data-font-preview] gets its font from the own server
 * (rex-api-call=fonts_preview, loaded when visible); [data-font-sample] changes the text of all samples.
 */
(() => {
  const loaded = new Map();
  const load = (el) => {
    const url = el.dataset.fontPreview;
    const family = 'fonts-preview-' + el.dataset.fontId;
    if (!loaded.has(url)) {
      const face = new FontFace(family, `url("${url}")`);
      loaded.set(url, face.load().then((f) => { document.fonts.add(f); return true; }).catch(() => false));
    }
    loaded.get(url).then((ok) => {
      if (ok) el.style.fontFamily = `"${family}", system-ui, sans-serif`;
      el.classList.toggle('fonts-preview--failed', !ok);
    });
  };
  const init = () => {
    const els = document.querySelectorAll('[data-font-preview]');
    if (!els.length) return;
    const io = 'IntersectionObserver' in window
      ? new IntersectionObserver((entries) => entries.forEach((e) => { if (e.isIntersecting) { io.unobserve(e.target); load(e.target); } }), { rootMargin: '200px' })
      : null;
    els.forEach((el) => (io ? io.observe(el) : load(el)));
    const sample = document.querySelector('[data-font-sample]');
    if (sample) {
      const apply = () => { const t = sample.value.trim() || sample.placeholder; els.forEach((el) => (el.textContent = t)); };
      sample.addEventListener('input', apply);
      apply();
    }
  };
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', init) : init();
})();
