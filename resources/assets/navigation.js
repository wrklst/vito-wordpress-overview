/* WordPress Overview for VitoDeploy — runs on Vito's own pages.
 *
 * It adds an entry "WordPress" to Vito's main navigation, with the number of sites that have updates waiting, and
 * opens the overview inside Vito's layout, in place of the page's content. Vito's header and navigation stay where
 * they are. The overview itself runs in a frame of its own page, so neither side's styles or scripts can disturb
 * the other.
 *
 * From Vito 4.4 on, Vito shows the entry itself (data-native): it leads to the overview's own page, and this script
 * only adds the number and opens the overview inside the layout instead. If the script fails, the entry still works.
 *
 * Up to Vito 4.3 there is no place for plugins in the navigation. The entry is then put in place after each render
 * and borrows the markup of Vito's own entries to look native. If Vito's markup changes and the navigation is not
 * found, nothing happens: the overview stays reachable at its own address and from the Features of every server and
 * site. */
(() => {
  'use strict';

  const me = document.currentScript;
  if (!me || window.__wordpressOverview) return;
  window.__wordpressOverview = true;

  const OVERVIEW = me.dataset.overview;
  const SUMMARY = me.dataset.summary;
  const PAGE = me.dataset.page;
  const NATIVE = me.hasAttribute('data-native');
  const PARAM = 'wordpress-overview';
  const ITEM = 'data-wordpress-overview-item';
  const HOST = 'wordpress-overview-host';
  const OPEN = 'wordpress-overview-open';
  let summary = null; // {wordpress, outdated} once known
  let summaryAt = 0;
  let scheduled = false;

  // The WordPress mark, path from Simple Icons (CC0). Filled, unlike Vito's outlined icons: it is a logo.
  const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M21.469 6.825c.84 1.537 1.318 3.3 1.318 5.175 0 3.979-2.156 7.456-5.363 9.325l3.295-9.527c.615-1.54.82-2.771.82-3.864 0-.405-.026-.78-.07-1.11m-7.981.105c.647-.03 1.232-.105 1.232-.105.582-.075.514-.93-.067-.899 0 0-1.755.135-2.88.135-1.064 0-2.85-.15-2.85-.15-.585-.03-.661.855-.075.885 0 0 .54.061 1.125.09l1.68 4.605-2.37 7.08L5.354 6.9c.649-.03 1.234-.1 1.234-.1.585-.075.516-.93-.065-.896 0 0-1.746.138-2.874.138-.2 0-.438-.008-.69-.015C4.911 3.15 8.235 1.215 12 1.215c2.809 0 5.365 1.072 7.286 2.833-.046-.003-.091-.009-.141-.009-1.06 0-1.812.923-1.812 1.914 0 .89.513 1.643 1.06 2.531.411.72.89 1.643.89 2.977 0 .915-.354 1.994-.821 3.479l-1.075 3.585-3.9-11.61.001.014zM12 22.784c-1.059 0-2.081-.153-3.048-.437l3.237-9.406 3.315 9.087c.024.053.05.101.078.149-1.12.393-2.325.609-3.582.609M1.211 12c0-1.564.336-3.05.935-4.39L7.29 21.709C3.694 19.96 1.212 16.271 1.211 12M12 0C5.385 0 0 5.385 0 12s5.385 12 12 12 12-5.385 12-12S18.615 0 12 0"/></svg>';

  const STYLE = `
html.${OPEN} main[data-slot="sidebar-inset"] > :not(header):not(#${HOST}) { display: none !important; }
#${HOST} { display: flex; flex: 1 1 auto; min-height: 0; }
#${HOST} > iframe { flex: 1 1 auto; width: 100%; height: calc(100svh - 3rem); border: 0; background: transparent; }
[${ITEM}] a { position: relative; }
[${ITEM}] svg { width: 1rem !important; height: 1rem !important; flex: none; }
[${ITEM}] [data-label] { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
[${ITEM}] [data-count] { position: absolute; top: 1px; right: 1px; min-width: 14px; height: 14px; padding: 0 3px; border-radius: 999px;
  background: #d97706; color: #fff; font: 600 9px/14px ui-sans-serif, system-ui, sans-serif; text-align: center; pointer-events: none; }
[${ITEM}] [data-count]:empty { display: none; }`;

  const isOpen = () => new URLSearchParams(location.search).has(PARAM);

  const pathOf = (link) => new URL(link.href, location.href).pathname.replace(/\/+$/, '');

  /** The entry Vito shows for the plugin (from 4.4 on). */
  function nativeEntry() {
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[href]')) {
      if (pathOf(link) === PAGE) return link.closest('li');
    }
    return null;
  }

  /** Vito's entry "Sites" in the main navigation; ours goes right after it (up to 4.3). */
  function sitesEntry() {
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[data-slot="sidebar-menu-button"]')) {
      if (pathOf(link).endsWith('/sites') && !link.closest(`[${ITEM}]`)) {
        return link.closest('li');
      }
    }
    return null;
  }

  function onClick(event) {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
    event.preventDefault();
    event.stopPropagation();
    open();
  }

  /** Vito's own entry, with the number and the click that opens the overview in place. */
  function nativeItem() {
    const item = nativeEntry();
    const link = item && item.querySelector('a');
    if (!link) return null;
    item.setAttribute(ITEM, '');
    // Vito offers plugins only Lucide icons, which have no WordPress mark: the mark takes the place of the stand-in.
    if (!link.querySelector('svg[data-wordpress-mark]')) {
      const standIn = link.querySelector('svg');
      if (standIn) standIn.outerHTML = ICON.replace('<svg ', '<svg data-wordpress-mark ');
    }
    if (!link.querySelector('[data-count]')) link.insertAdjacentHTML('beforeend', '<span data-count></span>');
    // React may put a new element in its place; that one gets the click, too.
    if (!link.__wordpressOverview) {
      link.__wordpressOverview = true;
      link.addEventListener('click', onClick);
    }
    return item;
  }

  function addEntry() {
    let item;

    if (NATIVE) {
      item = nativeItem();
      if (!item || !item.parentElement) return;
    } else {
      const sites = sitesEntry();
      if (!sites || !sites.parentElement) return;
      item = sites.parentElement.querySelector(`[${ITEM}]`) || createItem(sites);
      if (!item) return;
    }

    // Only real changes are written: this runs after every change to the page, and writing would be one.
    const link = item.querySelector('a');
    const count = item.querySelector('[data-count]');
    const number = summary && summary.outdated > 0 ? String(summary.outdated) : '';
    if (!link || !count) return;
    // Vito's own entry keeps its address: it is where the link leads when this script is not there.
    if (!NATIVE && link.getAttribute('href') !== withParam(true)) link.setAttribute('href', withParam(true));
    if (link.dataset.active !== String(isOpen())) link.dataset.active = String(isOpen());
    if (count.textContent !== number) count.textContent = number;

    // While the overview is open, the entry of the page underneath is not the active one.
    const menu = item.parentElement;
    if (isOpen()) {
      for (const other of menu.querySelectorAll('a[data-active="true"]')) {
        if (other !== link) {
          other.dataset.active = 'false';
          other.dataset.wordpressOverviewWasActive = '';
        }
      }
    } else {
      for (const other of menu.querySelectorAll('a[data-wordpress-overview-was-active]')) {
        other.dataset.active = 'true';
        delete other.dataset.wordpressOverviewWasActive;
      }
    }
  }

  /** Up to Vito 4.3: a copy of "Sites", made into ours. */
  function createItem(sites) {
    const item = sites.cloneNode(true);
    item.setAttribute(ITEM, '');
    const link = item.querySelector('a');
    if (!link) return null;
    link.removeAttribute('data-state');
    link.title = 'WordPress';
    link.setAttribute('aria-label', 'WordPress overview');
    // Only the icon takes up room, as in Vito's own entries. A label would not fit and could be scrolled into view.
    link.innerHTML = `${ICON}<span data-label>WordPress</span><span data-count></span>`;
    link.addEventListener('click', onClick);
    sites.after(item);
    return item;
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
        if (NATIVE ? nativeEntry() : sitesEntry()) loadSummary();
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
