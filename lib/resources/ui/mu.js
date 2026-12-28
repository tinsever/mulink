/* Kleine Hilfen für Formulare. Ohne JavaScript bleibt alles bedienbar. */
(() => {
  'use strict';

  // Rückfrage vor folgenreichen Aktionen
  document.addEventListener('submit', (event) => {
    const form = event.target;
    const text = form.dataset.muConfirm;
    if (text && event.submitter?.formNoValidate !== true && !window.confirm(text)) {
      event.preventDefault();
      return;
    }
    // Doppeltes Absenden verhindern. Der Server erkennt es zusätzlich an der Schrittkennung.
    if (form.method === 'post') {
      if (form.dataset.muSent) {
        event.preventDefault();
        return;
      }
      form.dataset.muSent = '1';
    }
  });
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-mu-sent]').forEach((form) => delete form.dataset.muSent);
  });

  const enhance = () => {
    // Kopieren
    document.querySelectorAll('[data-mu-copy]').forEach((button) => {
      const source = document.getElementById(button.dataset.muCopy);
      if (!source || !navigator.clipboard) return;
      button.hidden = false;
      button.addEventListener('click', async () => {
        const label = button.textContent;
        try {
          await navigator.clipboard.writeText(source.value);
          button.textContent = 'Kopiert';
        } catch {
          source.select();
          button.textContent = 'Markiert. Bitte kopiere selbst.';
        }
        setTimeout(() => { button.textContent = label; }, 2500);
      });
    });

    // Ohne die Zeile, zu der sie gehören, sind untergeordnete Zeilen gesperrt.
    document.querySelectorAll('form:has([data-mu-follows])').forEach((form) => {
      const update = () => form.querySelectorAll('[data-mu-follows]').forEach((input) => {
        const lead = form.querySelector(`input[type=checkbox][value="${CSS.escape(input.dataset.muFollows)}"]`);
        input.disabled = lead !== null && !lead.checked;
      });
      form.addEventListener('change', update);
      update();
    });

    // Alle Kästchen einer Tabelle ankreuzen oder leeren
    document.querySelectorAll('[data-mu-pick-all]').forEach((button) => {
      const boxes = [...(button.closest('form')?.querySelectorAll('.mu-pick-cell input[type=checkbox]') ?? [])];
      if (boxes.length < 2) return;
      const update = () => { button.textContent = boxes.every((box) => box.checked) ? 'Auswahl aufheben' : 'Alle ankreuzen'; };
      button.hidden = false;
      button.addEventListener('click', () => {
        const all = boxes.every((box) => box.checked);
        boxes.forEach((box) => { box.checked = !all; });
        update();
      });
      button.form?.addEventListener('change', update);
      update();
    });

    // Weitere Zeilen in Listenfeldern
    document.querySelectorAll('[data-mu-add-row]').forEach((button) => {
      const table = document.getElementById(button.dataset.muAddRow);
      const body = table?.tBodies[0];
      if (!body || !body.rows.length) return;
      button.hidden = false;
      button.addEventListener('click', () => {
        const index = body.rows.length;
        const row = body.rows[index - 1].cloneNode(true);
        row.querySelectorAll('input, select, textarea').forEach((input) => {
          input.name = input.name.replace(/\[\d+\]/, `[${index}]`);
          input.removeAttribute('id');
          input.setAttribute('aria-label', (input.getAttribute('aria-label') || '').replace(/Zeile \d+/, `Zeile ${index + 1}`));
          if (input.tagName !== 'SELECT') input.value = '';
        });
        body.append(row);
        row.querySelector('input, select')?.focus();
      });
    });
  };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', enhance);
  else enhance();
})();
