/* Kleine Hilfen für den Rahmen. Ohne JavaScript bleibt alles bedienbar. */
(() => {
  'use strict';

  // Aufklappmenüs schließen, wenn man daneben klickt oder Escape drückt
  // Im Menü auf schmalen Bildschirmen bleiben die Bereiche offen, dort liegen sie untereinander.
  const drops = () => [...document.querySelectorAll('details[data-app-drop][open]')].filter((drop) => !drop.closest('#menue:popover-open'));
  document.addEventListener('click', (event) => {
    drops().forEach((drop) => { if (!drop.contains(event.target)) drop.open = false; });
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    drops().forEach((drop) => {
      const inside = drop.contains(document.activeElement);
      drop.open = false;
      if (inside) drop.querySelector('summary').focus();
    });
  });
  document.addEventListener('focusin', (event) => {
    drops().forEach((drop) => { if (!drop.contains(event.target)) drop.open = false; });
  });

  // Wird das Fenster breit, steht das Menü wieder fest an seinem Platz
  const wide = { side: window.matchMedia('(min-width: 64rem)'), top: window.matchMedia('(min-width: 72rem)') };
  Object.entries(wide).forEach(([kind, query]) => query.addEventListener('change', () => {
    const menu = document.getElementById('menue');
    if (query.matches && document.body.dataset.appMenu === kind && menu?.matches(':popover-open')) menu.hidePopover();
  }));

  // Solange das Menü offen über der Seite liegt, wandert die Tastatur nur darin
  document.addEventListener('keydown', (event) => {
    const menu = document.getElementById('menue');
    if (event.key !== 'Tab' || !menu || !CSS.supports('selector(:popover-open)') || !menu.matches(':popover-open')) return;
    // Punkte in zugeklappten Bereichen zählen nicht.
    const stops = [...menu.querySelectorAll('a[href], button, summary')].filter((stop) => stop.getClientRects().length > 0 && (stop.matches('summary') || !stop.closest('details:not([open])')));
    const edge = event.shiftKey ? stops[0] : stops.at(-1);
    if (document.activeElement !== edge && menu.contains(document.activeElement)) return;
    event.preventDefault();
    (event.shiftKey ? stops.at(-1) : stops[0])?.focus();
  });

  const start = () => {
    const menu = document.getElementById('menue');
    // Das Menü auf schmalen Bildschirmen zeigt gleich den Bereich, in dem man ist
    menu?.addEventListener('beforetoggle', (event) => {
      const current = menu.querySelector('.app-nav-current');
      if (current) current.open = event.newState === 'open' || document.body.dataset.appMenu === 'side';
    });
    // In der Spalte merkt sich das Menü, welche Bereiche offen sind
    if (menu && document.body.dataset.appMenu === 'side') {
      menu.addEventListener('toggle', (event) => {
        if (!event.target.matches('details[data-app-area]')) return;
        const open = [...menu.querySelectorAll('details[data-app-area][open]')].map((area) => area.dataset.appArea).join(',');
        const secure = location.protocol === 'https:' ? ';secure' : '';
        document.cookie = `mulink_menue=${open};path=${menu.dataset.appCookiePath};max-age=${open === '' ? 0 : 31536000};samesite=lax${secure}`;
      }, true);
    }

    // Darstellung sofort wechseln, ohne die Seite neu zu laden
    document.querySelectorAll('[data-app-themes]').forEach((group) => {
      group.addEventListener('click', (event) => {
        const button = event.target.closest('button[name=ansicht]');
        if (!button) return;
        event.preventDefault();
        const secure = location.protocol === 'https:' ? ';secure' : '';
        document.cookie = `mulink_ansicht=${button.value === 'auto' ? '' : button.value};path=${group.dataset.appCookiePath};max-age=${button.value === 'auto' ? 0 : 31536000};samesite=lax${secure}`;
        document.documentElement.dataset.theme = button.value;
        document.querySelector('meta[name=color-scheme]')?.setAttribute('content', button.value === 'auto' ? 'light dark' : button.value);
        group.querySelectorAll('button').forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
      });
    });

    document.querySelectorAll('[data-app-print]').forEach((button) => {
      button.hidden = false;
      button.addEventListener('click', () => window.print());
    });

    // Auf schmalen Bildschirmen den aktiven Reiter ins Bild holen
    document.querySelectorAll('.mu-tabs [aria-current]').forEach((tab) => {
      const list = tab.closest('ul');
      list.scrollLeft = tab.parentElement.offsetLeft - list.offsetLeft - 32;
    });

    // Nach einem Fehler gleich zum ersten beanstandeten Feld
    document.querySelector('[aria-invalid=true]')?.focus();

    // Kürzel aus dem Namen vorschlagen, bis jemand es selbst ändert
    const handle = document.querySelector('.app-setup input[name=handle]');
    const name = document.querySelector('.app-setup input[name=name]');
    if (handle && name && handle.value === '') {
      const words = /^(das|der|die|freie[rs]?|gro(ss|ß)?herzogtum|herzogtum|f(ue|ü)rstentum|k(oe|ö)nigreich|kaiserreich|republik|bundesrepublik|staat|stadtstaat|union|von|und)$/i;
      const suggest = () => {
        const parts = name.value.trim().split(/\s+/);
        const rest = parts.filter((word) => !words.test(word));
        handle.value = (rest.length ? rest : parts).join('-').toLowerCase().replaceAll('ä', 'ae').replaceAll('ö', 'oe').replaceAll('ü', 'ue').replaceAll('ß', 'ss')
          .normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40).replace(/-+$/, '');
      };
      name.addEventListener('input', suggest);
      handle.addEventListener('input', () => name.removeEventListener('input', suggest), { once: true });
    }

    // Was der Server über sich selbst nicht prüfen kann, prüft der Browser
    document.querySelectorAll('[data-app-probes]').forEach(async (section) => {
      section.hidden = false;
      const list = section.querySelector('ul');
      for (const probe of JSON.parse(section.dataset.appProbes)) {
        let found = null;
        try {
          const response = await fetch(probe.url, { cache: 'no-store', credentials: 'omit' });
          found = (await response.text()).includes(probe.expect);
        } catch { /* nicht erreichbar */ }
        const ok = probe.absent ? found !== true : found === true;
        const item = document.createElement('li');
        const badge = document.createElement('span');
        badge.className = `mu-badge mu-${ok ? 'success' : 'danger'}`;
        badge.textContent = ok ? 'In Ordnung' : 'Handeln';
        const text = document.createElement('span');
        text.textContent = ok ? probe.label : `${probe.label}: ${probe.absent ? 'nein, die Dateien sind von außen abrufbar' : 'nein'} (${probe.url})`;
        item.append(badge, text);
        list.append(item);
      }
    });
  };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
