/* WordPress Overview for VitoDeploy — runs on Vito's own pages.
 *
 * It adds an entry "WordPress" to Vito's main navigation, with the number of sites that have updates waiting, and
 * opens the overview inside Vito's layout, in place of the page's content. Vito's header and navigation stay where
 * they are. The overview itself runs in a frame of its own page, so neither side's styles or scripts can disturb
 * the other.
 *
 * Vito renders its pages with React and offers plugins no place in its navigation. Everything here is therefore
 * put in place after each render and borrows the markup of Vito's own entries to look native. If Vito's markup
 * changes and the navigation is not found, nothing happens: the overview stays reachable at its own address and
 * from the Features of every server and site. */
(() => {
  'use strict';

  const me = document.currentScript;
  if (!me || window.__wordpressOverview) return;
  window.__wordpressOverview = true;

  const OVERVIEW = me.dataset.overview;
  const SUMMARY = me.dataset.summary;
  const PARAM = 'wordpress-overview';
  const ITEM = 'data-wordpress-overview-item';
  const HOST = 'wordpress-overview-host';
  const OPEN = 'wordpress-overview-open';
  let summary = null; // {wordpress, outdated} once known
  let summaryAt = 0;
  let scheduled = false;

  const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m6.5 9 2.7 8L12 9.5 14.8 17l2.7-8"/></svg>';

  const STYLE = `
html.${OPEN} main[data-slot="sidebar-inset"] > :not(header):not(#${HOST}) { display: none !important; }
#${HOST} { display: flex; flex: 1 1 auto; min-height: 0; }
#${HOST} > iframe { flex: 1 1 auto; width: 100%; height: calc(100svh - 3rem); border: 0; background: transparent; }
[${ITEM}] a { position: relative; }
[${ITEM}] [data-count] { position: absolute; top: 1px; right: 1px; min-width: 14px; height: 14px; padding: 0 3px; border-radius: 999px;
  background: #d97706; color: #fff; font: 600 9px/14px ui-sans-serif, system-ui, sans-serif; text-align: center; pointer-events: none; }
[${ITEM}] [data-count]:empty { display: none; }`;

  const isOpen = () => new URLSearchParams(location.search).has(PARAM);

  /** Vito's entry "Sites" in the main navigation; ours goes right after it. */
  function sitesEntry() {
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[data-slot="sidebar-menu-button"]')) {
      if (new URL(link.href, location.href).pathname.replace(/\/+$/, '').endsWith('/sites') && !link.closest(`[${ITEM}]`)) {
        return link.closest('li');
      }
    }
    return null;
  }

  function addEntry() {
    const sites = sitesEntry();
    if (!sites || !sites.parentElement) return;

    let item = sites.parentElement.querySelector(`[${ITEM}]`);

    if (!item) {
      item = sites.cloneNode(true);
      item.setAttribute(ITEM, '');
      const link = item.querySelector('a');
      if (!link) return;
      link.removeAttribute('data-state');
      link.title = 'WordPress';
      link.setAttribute('aria-label', 'WordPress overview');
      link.innerHTML = `${ICON}<span>WordPress</span><span data-count></span>`;
      link.addEventListener('click', (event) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
        event.preventDefault();
        event.stopPropagation();
        open();
      });
      sites.after(item);
    }

    // Only real changes are written: this runs after every change to the page, and writing would be one.
    const link = item.querySelector('a');
    const count = item.querySelector('[data-count]');
    const number = summary && summary.outdated > 0 ? String(summary.outdated) : '';
    if (!link || !count) return;
    if (link.getAttribute('href') !== withParam(true)) link.setAttribute('href', withParam(true));
    if (link.dataset.active !== String(isOpen())) link.dataset.active = String(isOpen());
    if (count.textContent !== number) count.textContent = number;

    // While the overview is open, the entry of the page underneath is not the active one.
    if (isOpen()) {
      for (const other of sites.parentElement.querySelectorAll('a[data-active="true"]')) {
        if (other !== link) {
          other.dataset.active = 'false';
          other.dataset.wordpressOverviewWasActive = '';
        }
      }
    } else {
      for (const other of sites.parentElement.querySelectorAll('a[data-wordpress-overview-was-active]')) {
        other.dataset.active = 'true';
        delete other.dataset.wordpressOverviewWasActive;
      }
    }
  }

  function withParam(on) {
    const url = new URL(location.href);
    on ? url.searchParams.set(PARAM, '1') : url.searchParams.delete(PARAM);
    return url.pathname + url.search + url.hash;
  }

  function open() {
    if (!isOpen()) history.pushState(history.state, '', withParam(true));
    render();
  }

  /** Show or remove the frame, depending on the address. */
  function render() {
    const main = document.querySelector('main[data-slot="sidebar-inset"]');
    let host = document.getElementById(HOST);

    if (isOpen() && main) {
      if (!host) {
        host = document.createElement('div');
        host.id = HOST;
        const frame = document.createElement('iframe');
        frame.title = 'WordPress overview';
        frame.src = OVERVIEW;
        host.append(frame);
        const header = main.querySelector(':scope > header');
        header ? header.after(host) : main.prepend(host);
      }
      document.documentElement.classList.add(OPEN);
    } else {
      if (host) host.remove();
      document.documentElement.classList.remove(OPEN);
    }

    addEntry();
  }

  async function loadSummary() {
    if (Date.now() - summaryAt < 60000) return;
    summaryAt = Date.now();
    try {
      const response = await fetch(SUMMARY, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!response.ok || !(response.headers.get('content-type') || '').includes('json')) return;
      summary = await response.json();
      addEntry();
    } catch {
      // Not signed in, or offline: the entry simply has no number.
    }
  }

  function schedule() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => {
      scheduled = false;
      try {
        render();
        if (sitesEntry()) loadSummary();
      } catch {
        // Vito's markup is not what this script expects. It stays out of the way.
      }
    });
  }

  const style = document.createElement('style');
  style.textContent = STYLE;
  document.head.append(style);

  // The frame reports when a check was started or finished, so the number in the navigation follows.
  window.addEventListener('message', (event) => {
    if (event.origin === location.origin && event.data === 'wordpress-overview:changed') {
      summaryAt = 0;
      loadSummary();
    }
  });
  window.addEventListener('popstate', schedule);
  new MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true });
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', schedule) : schedule();
})();
