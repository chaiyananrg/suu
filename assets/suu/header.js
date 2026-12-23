(() => {
  'use strict';

  const header = document.getElementById('site-header');
  if (!header) return;

  const dock = document.getElementById('dock');
  const progress = document.getElementById('scroll-bar');
  const context = document.getElementById('header-ctx');
  const contextText = document.getElementById('header-ctx-text');
  const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
  const links = [...header.querySelectorAll('nav a[data-section]'), ...dock.querySelectorAll('a[data-section]')];
  const isIndex = header.dataset.page === 'index';
  let scheduled = false;

  function updateScroll() {
    scheduled = false;
    const scrolled = Math.max(0, window.scrollY);
    const available = document.documentElement.scrollHeight - window.innerHeight;
    header.classList.toggle('scrolled', scrolled > 12);
    progress.style.width = (available > 0 ? Math.min(100, scrolled / available * 100) : 0) + '%';
  }

  function scheduleUpdate() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(updateScroll);
  }
  window.addEventListener('scroll', scheduleUpdate, { passive:true });
  window.addEventListener('resize', scheduleUpdate);
  window.addEventListener('pageshow', scheduleUpdate);
  if ('ResizeObserver' in window) new ResizeObserver(scheduleUpdate).observe(document.body);
  updateScroll();

  if (isIndex && 'IntersectionObserver' in window) {
    const observer = new IntersectionObserver(items => {
      for (const item of items) {
        if (!item.isIntersecting) continue;
        const id = item.target.id;
        for (const link of links) {
          const active = link.dataset.section === id;
          link.classList.toggle('is-active', active);
          if (active) link.setAttribute('aria-current', 'true');
          else link.removeAttribute('aria-current');
        }
        const label = header.querySelector('nav a[aria-current="true"]')?.textContent.trim();
        if (label && contextText.textContent !== label) {
          contextText.textContent = label;
          context.classList.remove('swap');
          void context.offsetWidth;
          context.classList.add('swap');
        }
      }
    }, { rootMargin:'-42% 0px -42% 0px' });
    for (const id of new Set(links.map(link => link.dataset.section))) {
      const section = document.getElementById(id);
      if (section) observer.observe(section);
    }
  }

  for (const link of [...links, header.querySelector('.brand')]) {
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      const href = link.getAttribute('href');
      if (!href.startsWith('#')) return;
      const section = document.getElementById(href.slice(1));
      if (!section) return;
      event.preventDefault();
      const behavior = reducedMotion.matches ? 'instant' : 'smooth';
      if (href === '#featured' || href === '#top') window.scrollTo({ top:0, behavior });
      else section.scrollIntoView({ block:'start', behavior });
    });
  }

  // Index supplies the existing dialog; other pages keep their fixed /user/ai link.
  const dialog = document.getElementById('assistant-window');
  const frame = document.getElementById('assistant-frame');
  if (dialog?.showModal && frame) {
    for (const link of document.querySelectorAll('[data-mali-launch]')) {
      link.addEventListener('click', event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (!frame.hasAttribute('src')) frame.src = '/user/ai';
        if (!dialog.open) dialog.showModal();
      });
    }
  }
})();
