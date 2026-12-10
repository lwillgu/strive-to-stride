// StriveToStride E-ink mode: splits each screen into pages (no scrolling) and adds the page-turn bar.
// Inactive unless Settings -> Theme color -> E-ink is selected (html[data-palette="eink"]).
(function () {
  'use strict';
  const root = document.documentElement;
  const content = document.getElementById('content');
  const main = document.querySelector('main');
  const nav = document.getElementById('nav');
  if (!content || !main || !nav) return;

  const isEink = () => root.dataset.palette === 'eink';
  const isActive = () => isEink() && document.body.classList.contains('app-active');
  let page = 0, pages = 1, ctxKey = '', raf = 0;

  // ----- page-turn bar -----
  const pager = document.createElement('div');
  pager.id = 'eink-pager';
  pager.setAttribute('aria-label', 'Page controls');
  const button = (text, onclick) => {
    const b = document.createElement('button');
    b.type = 'button'; b.textContent = text; b.addEventListener('click', onclick);
    return b;
  };
  const back = button('‹ Back', () => document.querySelector('.module-back')?.click());
  const prev = button('‹ Prev', () => show(page - 1));
  const count = document.createElement('div');
  count.className = 'eink-count'; count.setAttribute('aria-live', 'polite');
  const next = button('Next ›', () => show(page + 1));
  pager.append(back, prev, count, next);
  document.body.append(pager);

  // ----- paging -----
  const pageWidth = () => main.clientWidth;
  const padding = () => parseFloat(getComputedStyle(main).paddingLeft) || 0;
  const applied = () => parseFloat(content.style.getPropertyValue('--eink-page')) || 0;

  function show(p) {
    page = Math.max(0, Math.min(pages - 1, p));
    content.style.setProperty('--eink-page', String(page));
    count.textContent = `Page ${page + 1} of ${pages}`;
    prev.disabled = page <= 0;
    next.disabled = page >= pages - 1;
    back.hidden = !document.body.classList.contains('module-open');
  }

  function contextKey() {
    return [
      nav.querySelector('button.active')?.dataset.view || '',
      content.querySelector('.module-screen')?.className || '',
      content.querySelector('h1')?.textContent || '',
      content.querySelector('.datenav strong')?.textContent || '',
    ].join('|');
  }

  function layout() {
    raf = 0;
    if (!isActive()) { content.style.removeProperty('--eink-page'); return; }
    main.scrollLeft = 0; main.scrollTop = 0;
    const W = pageWidth();
    if (!W) return;
    const key = contextKey();
    if (key !== ctxKey) { ctxKey = key; page = 0; }          // new screen or day: start at page 1
    pages = Math.max(1, Math.round((content.scrollWidth + 2 * padding()) / W));
    const ae = document.activeElement;
    if (ae && content.contains(ae) && /^(INPUT|TEXTAREA|SELECT)$/.test(ae.tagName) && ae.type !== 'checkbox') {
      page = Math.floor((ae.getBoundingClientRect().left + applied() * W) / W);   // keep the field you're typing in visible
    }
    show(page);
  }
  const schedule = () => { if (!raf) raf = requestAnimationFrame(layout); };

  new MutationObserver(schedule).observe(content, {
    childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['class', 'hidden', 'open'],
  });
  new MutationObserver(schedule).observe(document.body, { attributes: true, attributeFilter: ['class'] });
  new MutationObserver(schedule).observe(root, { attributes: true, attributeFilter: ['data-palette'] });
  window.addEventListener('resize', schedule);
  window.addEventListener('orientationchange', schedule);
  document.addEventListener('focusin', e => { if (isActive() && content.contains(e.target)) schedule(); });
  main.addEventListener('scroll', () => { main.scrollLeft = 0; main.scrollTop = 0; });   // the browser may try to scroll to a focused field

  // ----- page keys (many e-readers map their side buttons to these) -----
  document.addEventListener('keydown', e => {
    if (!isActive() || e.altKey || e.ctrlKey || e.metaKey) return;
    const t = e.target;
    const typing = t && (t.isContentEditable || (/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) && !/^(checkbox|radio|button)$/.test(t.type || '')));
    if (typing) return;
    const onButton = t && t.tagName === 'BUTTON';   // up/down on a focused button stay free for task reordering
    if (e.key === 'PageDown' || e.key === 'ArrowRight' || (!onButton && e.key === 'ArrowDown')) { e.preventDefault(); show(page + 1); }
    else if (e.key === 'PageUp' || e.key === 'ArrowLeft' || (!onButton && e.key === 'ArrowUp')) { e.preventDefault(); show(page - 1); }
  });

  // ----- horizontal swipe turns the page -----
  let sx = 0, sy = 0, tracking = false;
  document.addEventListener('touchstart', e => {
    tracking = isActive() && e.touches.length === 1 && !e.target.closest('.task-drag-handle, input, textarea, select, #eink-pager, nav');
    if (tracking) { sx = e.touches[0].clientX; sy = e.touches[0].clientY; }
  }, { passive: true });
  document.addEventListener('touchend', e => {
    if (!tracking) return;
    tracking = false;
    const dx = e.changedTouches[0].clientX - sx, dy = e.changedTouches[0].clientY - sy;
    if (Math.abs(dx) > 80 && Math.abs(dx) > Math.abs(dy) * 2) show(page + (dx < 0 ? 1 : -1));
  }, { passive: true });

  schedule();
})();
