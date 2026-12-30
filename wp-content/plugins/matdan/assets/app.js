(() => {
  'use strict';
  const { api, nonce, t } = window.MATDAN;
  const $ = (sel, el = document) => el.querySelector(sel);
  const $$ = (sel, el = document) => [...el.querySelectorAll(sel)];

  async function call(path, body, type) {
    const headers = { 'X-Matdan': '1' };
    if (nonce) headers['X-WP-Nonce'] = nonce;
    if (type) headers['Content-Type'] = type;
    let res;
    try {
      res = await fetch(api + path, { method: 'POST', headers, body, credentials: 'same-origin' });
    } catch {
      throw Object.assign(new Error(t.offline), { code: 'offline' });
    }
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) throw Object.assign(new Error(data.message || t.offline), { code: data.code });
    return data;
  }
  const post = (path, data = {}) => call(path, JSON.stringify(data), 'application/json');

  function showError(root, message) {
    const el = $('.md-error', root);
    if (el) { el.textContent = message || ''; el.hidden = !message; }
  }

  async function busy(button, work) {
    if (button?.disabled) return;
    if (button) { button.disabled = true; button.classList.add('is-busy'); }
    try { return await work(); } finally {
      if (button) { button.disabled = false; button.classList.remove('is-busy'); }
    }
  }

  function go(flow, step) {
    const target = $(`[data-step="${step}"]`, flow);
    if (!target) return;
    $$('[data-step]', flow).forEach((s) => { s.hidden = s !== target; });
    let past = true;
    $$('.md-steps li', flow).forEach((li) => {
      const now = li.dataset.for === step;
      if (now) past = false;
      li.classList.toggle('is-now', now);
      li.classList.toggle('is-past', past);
      if (now) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
    });
    $('input:not([type=file]):not([type=radio])', target)?.focus();
    flow.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }

  function advance(flow, data) {
    if (data.next) go(flow, data.next);
    if (data.redirect) location.assign(data.redirect);
  }

  // Step forms ---------------------------------------------------------------
  $$('form[data-api]').forEach((form) => {
    form.addEventListener('submit', (ev) => {
      ev.preventDefault();
      showError(form);
      busy($('button:not([type=button])', form), async () => {
        try {
          const fields = new FormData(form);
          const data = 'multipart' in form.dataset
            ? await call(form.dataset.api, fields)
            : await post(form.dataset.api, Object.fromEntries(fields));
          advance(form.closest('[data-flow]'), data);
        } catch (e) { showError(form, e.message); }
      });
    });
  });

  $$('[data-resend]').forEach((b) => b.addEventListener('click', () => busy(b, async () => {
    const form = b.closest('form');
    try { await post('code/resend'); showError(form, t.sent); } catch (e) { showError(form, e.message); }
  })));

  $$('[data-logout]').forEach((b) => b.addEventListener('click', () => busy(b, async () => {
    try { location.assign((await post('logout')).redirect); } catch { location.reload(); }
  })));

  // Document picker ------------------------------------------------------------
  $$('.md-drop input').forEach((input) => input.addEventListener('change', () => {
    const img = $('img', input.parentElement);
    if (img.src) URL.revokeObjectURL(img.src);
    const file = input.files[0];
    img.hidden = !file;
    if (file) img.src = URL.createObjectURL(file);
  }));
  $$('[name=doc_type]').forEach((r) => r.addEventListener('change', () => {
    $('[data-side=back]', r.form).hidden = r.value === 'passport' && r.checked;
  }));

  // Face check -------------------------------------------------------------------
  const wait = (ms) => new Promise((r) => setTimeout(r, ms));

  $$('[data-face]').forEach((root) => {
    const video = $('video', root);
    const prompt = $('.md-face__prompt', root);
    const hint = $('.md-face__hint', root);
    const bar = $('progress', root);
    const button = $('[data-face-start]', root);
    const canvas = document.createElement('canvas');

    const grab = () => {
      const scale = Math.min(1, 640 / video.videoWidth);
      canvas.width = video.videoWidth * scale;
      canvas.height = video.videoHeight * scale;
      canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
      return new Promise((r) => canvas.toBlob(r, 'image/jpeg', 0.88));
    };

    button.addEventListener('click', () => busy(button, async () => {
      showError(root);
      hint.textContent = '';
      let stream;
      try {
        try {
          stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 960 } }, audio: false });
        } catch { throw new Error(t.noCamera); }
        video.srcObject = stream;
        await video.play();
        root.classList.add('is-live');
        button.hidden = true;

        let s = await post('face/start', { purpose: root.dataset.purpose });
        bar.hidden = false;
        while (!s.done) {
          bar.max = s.total;
          bar.value = s.index;
          prompt.textContent = `${t.step} ${s.index + 1}/${s.total}: ${t[s.step]}`;
          hint.textContent = s.hint || '';
          await wait(200);
          if (!root.isConnected) return;
          s = await call('face/frame', await grab(), 'image/jpeg');
        }
        bar.value = bar.max;
        prompt.textContent = t.verified;
        hint.textContent = t.checking;
        const data = await post(root.dataset.after);
        hint.textContent = '';
        const flow = root.closest('[data-flow]');
        if (root.dataset.purpose === 'vote') go(flow, 'ballot'); else advance(flow, data);
      } catch (e) {
        prompt.textContent = '';
        hint.textContent = '';
        bar.hidden = true;
        showError(root, e.message);
        button.textContent = t.again;
        button.hidden = false;
      } finally {
        stream?.getTracks().forEach((track) => track.stop());
        root.classList.remove('is-live');
      }
    }));
  });

  // Ballot --------------------------------------------------------------------------
  $$('form[data-ballot]').forEach((form) => {
    const flow = form.closest('[data-flow]');
    const dialog = $('dialog', flow);
    let choices = null;

    form.addEventListener('submit', (ev) => {
      ev.preventDefault();
      showError(form);
      choices = {};
      const summary = $('[data-summary]', dialog);
      summary.textContent = '';
      for (const contest of $$('[data-contest]', form)) {
        const pick = $('input:checked', contest);
        if (!pick) {
          showError(form, t.chooseAll);
          contest.scrollIntoView({ block: 'center', behavior: 'smooth' });
          return;
        }
        choices[contest.dataset.contest] = pick.value ? Number(pick.value) : null;
        const dt = document.createElement('dt');
        const dd = document.createElement('dd');
        dt.textContent = $('legend', contest).textContent;
        dd.textContent = $('strong', pick.parentElement).textContent;
        summary.append(dt, dd);
      }
      showError(dialog);
      dialog.showModal();
    });
    $('[data-cancel]', dialog).addEventListener('click', () => dialog.close());
    const cast = $('[data-cast]', dialog);
    cast.addEventListener('click', () => busy(cast, async () => {
      try {
        const { receipt } = await post(`vote/${form.dataset.ballot}`, { choices });
        $('[data-receipt]', flow).textContent = receipt;
        dialog.close();
        form.reset();
        go(flow, 'done');
      } catch (e) {
        if (e.code === 'face_needed') { dialog.close(); go(flow, 'face'); showError($('[data-face]', flow), e.message); } else showError(dialog, e.message);
      }
    }));
    const copy = $('[data-copy]', flow);
    copy.addEventListener('click', async () => {
      await navigator.clipboard.writeText($('[data-receipt]', flow).textContent);
      copy.textContent = t.copied;
    });
  });

  // Receipt check -----------------------------------------------------------------------
  $$('form[data-receipt-check]').forEach((form) => form.addEventListener('submit', (ev) => {
    ev.preventDefault();
    showError(form);
    const ok = $('.md-ok', form);
    ok.hidden = true;
    busy($('button', form), async () => {
      try {
        const r = await post('receipt', { receipt: form.receipt.value });
        ok.textContent = `${r.message} ${r.election}. ${r.counted ? t.counted : ''}`;
        ok.hidden = false;
      } catch (e) { showError(form, e.message); }
    });
  }));

  $$('.md-steps li:first-child').forEach((li) => li.classList.add('is-now'));
})();
