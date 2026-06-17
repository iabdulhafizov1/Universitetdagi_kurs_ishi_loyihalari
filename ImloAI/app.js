// ── State ──────────────────────────────────────────────────────────────────
let matches = [];
let busy    = false;

const editor   = document.getElementById('editor');
const hlLayer  = document.getElementById('hl-layer');
const ph       = document.getElementById('placeholder');

const samples = {
  s1: "Mehn maktabda o'qiyman. Bugun dars qoldirdim chunke kasal bo'ldim. Ertaga albata kelaman.",
  s2: "U kitobni o'qigan va keyin berdim do'stiga. Men sizlar bilan kela olmayman. Ular maktabga bormaganlar edi.",
  s3: "Bilim – bu kelajakni kaliti. Har kuni mehnat qilsak, maqsadimizga yetha olamiz. Insonlar o'qib, rivojlanishi shart.",
};

// ── Tab switching ──────────────────────────────────────────────────────────
function switchTab(id) {
  document.querySelectorAll('.hdr-tab').forEach(t => t.classList.remove('active'));
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  document.getElementById('tab-' + id).classList.add('active');
  document.getElementById('panel-' + id).classList.add('active');
}

// ── Editor helpers ─────────────────────────────────────────────────────────
editor.addEventListener('input', () => {
  updateMeta();
  updatePh();
  syncScroll();
  if (matches.length) hlLayer.innerHTML = esc(editor.value);
  document.getElementById('results-wrap').style.opacity = matches.length ? '0.55' : '1';
});
editor.addEventListener('scroll', syncScroll);
editor.addEventListener('keydown', e => {
  if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); runCheck(); }
});

function syncScroll() { hlLayer.scrollTop = editor.scrollTop; }
function updatePh()   { ph.style.display = editor.value ? 'none' : 'block'; }
function updateMeta() {
  const t = editor.value;
  document.getElementById('char-ctr').textContent = t.length + ' belgi';
  document.getElementById('word-ctr').textContent = (t.trim() ? t.trim().split(/\s+/).length : 0) + " so'z";
}

// ── Samples ────────────────────────────────────────────────────────────────
function loadSample(k) {
  editor.value = samples[k] || '';
  matches = [];
  hlLayer.innerHTML = esc(editor.value);
  updateMeta(); updatePh();
  resetResults();
  editor.focus();
  toast('Namuna yuklandi');
}

function clearAll() {
  editor.value = '';
  matches = [];
  hlLayer.innerHTML = '';
  updateMeta(); updatePh();
  resetResults();
  document.getElementById('results-wrap').style.opacity = '1';
}

// ── Main check (Claude API via improve.php) ────────────────────────────────
async function runCheck() {
  const text = editor.value.trim();
  if (!text) { toast("Matn bo'sh!", 'err'); return; }
  if (busy)  return;

  setBusy(true);
  document.getElementById('results-wrap').style.opacity = '1';
  showLoading();

  try {
    const res  = await fetch('improve.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ text }),
    });
    const data = await res.json();
    if (!data.success) throw new Error(data.error || 'AI xizmati ishlamadi');

    matches = (data.suggestions || []).map(s => ({
      offset:       s.offset  ?? text.indexOf(s.original),
      length:       s.length  ?? s.original.length,
      original:     s.original,
      message:      s.message || `Taklif: «${s.suggestion}»`,
      replacements: [{ value: s.suggestion }],
      rule: { issueType: 'misspelling', category: { id: 'AI_BERT', name: "Claude AI" } },
    })).filter(m => m.offset >= 0);

    renderHighlight(text, matches);
    renderErrors(text, matches);
    if (matches.length === 0) toast('Xato topilmadi ✓', 'ok');
    else toast(`${matches.length} ta xato topildi`);

  } catch(e) {
    showErrorState(e.message);
    toast('❌ ' + e.message, 'err');
    console.error(e);
  } finally {
    setBusy(false);
  }
}

// ── Render ─────────────────────────────────────────────────────────────────
function renderHighlight(text, ms) {
  if (!ms.length) { hlLayer.innerHTML = esc(text); return; }
  const sorted = [...ms].sort((a,b) => a.offset - b.offset);
  let html = '', cur = 0;
  for (const m of sorted) {
    if (m.offset < cur) continue;
    html += esc(text.slice(cur, m.offset));
    const cat = m.rule?.category?.id || '';
    const cls = cat === 'AI_BERT' ? 'hl-ai'
              : m.rule?.issueType === 'misspelling' ? 'hl-err' : 'hl-warn';
    html += `<mark class="${cls}">${esc(text.slice(m.offset, m.offset + m.length))}</mark>`;
    cur = m.offset + m.length;
  }
  html += esc(text.slice(cur));
  hlLayer.innerHTML = html;
  syncScroll();
}

function renderErrors(text, ms) {
  const list   = document.getElementById('errors-list');
  const badge  = document.getElementById('err-badge');
  const fixBtn = document.getElementById('fix-all-btn');

  badge.textContent = ms.length;
  badge.className   = 'err-badge ' + (ms.length === 0 ? 'ok' : '');

  if (!ms.length) {
    fixBtn.style.display = 'none';
    list.innerHTML = `
      <div class="clear-banner" style="margin:14px;border-radius:10px">
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none">
          <circle cx="10" cy="10" r="9" stroke="#15803D" stroke-width="1.5"/>
          <path d="M6 10l3 3 5-5" stroke="#15803D" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <div class="clear-banner-text">Xatolar topilmadi — matn to'g'ri yozilgan!</div>
      </div>`;
    return;
  }

  fixBtn.style.display = 'flex';

  let html = '';
  ms.forEach((m, i) => {
    const word  = text.slice(m.offset, m.offset + m.length);
    const repls = (m.replacements || []).slice(0, 4);
    const cat   = m.rule?.category?.id || '';
    const tag   = cat === 'AI_BERT'                        ? { cls: 'tag-ai',      lbl: 'Claude AI'  }
                : m.rule?.issueType === 'misspelling'       ? { cls: 'tag-spelling', lbl: 'Imlo'       }
                : cat === 'GRAMMAR'                        ? { cls: 'tag-grammar',  lbl: 'Grammatika' }
                : { cls: 'tag-other', lbl: 'Boshqa' };

    html += `<div class="err-item" id="ei${i}">
      <div class="err-item-top">
        <div class="err-msg">
          <span class="err-word">${esc(word)}</span>
          &nbsp;—&nbsp;${esc(m.message)}
        </div>
        <span class="err-tag ${tag.cls}">${tag.lbl}</span>
      </div>
      <div class="sugg-row">
        ${repls.length
          ? repls.map(r => `<button class="sugg-btn" data-off="${m.offset}" data-len="${m.length}" data-val="${escAttr(r.value)}">${esc(r.value)}</button>`).join('')
          : "<span class=\"no-sugg\">Taklif yo'q</span>"}
      </div>
    </div>`;
  });

  list.innerHTML = html;
}

function resetResults() {
  matches = [];
  document.getElementById('err-badge').textContent = '0';
  document.getElementById('err-badge').className = 'err-badge zero';
  document.getElementById('fix-all-btn').style.display = 'none';
  document.getElementById('errors-list').innerHTML = `
    <div class="state-empty">
      <div class="state-icon">✍️</div>
      <div class="state-title">Matn kiritib, tekshiring</div>
      <div class="state-sub">Xatolar shu yerda ko'rsatiladi</div>
    </div>`;
}

function showLoading() {
  document.getElementById('errors-list').innerHTML = `
    <div class="state-loading">
      <div class="loader"></div>
      <p>Claude AI matnni tahlil qilmoqda…</p>
    </div>`;
  document.getElementById('err-badge').textContent = '…';
  document.getElementById('err-badge').className = 'err-badge zero';
  document.getElementById('fix-all-btn').style.display = 'none';
}

function showErrorState(msg) {
  document.getElementById('errors-list').innerHTML = `
    <div class="state-empty">
      <div class="state-icon">⚠️</div>
      <div class="state-title" style="color:var(--danger)">Xato yuz berdi</div>
      <div class="state-sub">${esc(msg)}</div>
    </div>`;
}

// ── Suggestion apply ───────────────────────────────────────────────────────
document.getElementById('errors-list').addEventListener('click', e => {
  const btn = e.target.closest('.sugg-btn');
  if (!btn) return;
  applySuggestion(+btn.dataset.off, +btn.dataset.len, btn.dataset.val);
});

async function applySuggestion(offset, length, replacement) {
  const text = editor.value;
  if (offset < 0 || offset + length > text.length) {
    toast("Matn o'zgargan, qayta tekshiring", 'err');
    return;
  }
  editor.value = text.slice(0, offset) + replacement + text.slice(offset + length);
  editor.setSelectionRange(offset + replacement.length, offset + replacement.length);
  editor.focus();
  updateMeta();
  toast(`«${replacement}» qo'llandi ✓`, 'ok');
  await runCheck();
}

async function fixAll() {
  if (!matches.length) return;
  const sorted = [...matches].filter(m => m.replacements?.length).sort((a,b) => b.offset - a.offset);
  let text = editor.value;
  for (const m of sorted) {
    if (m.offset >= 0 && m.offset + m.length <= text.length)
      text = text.slice(0, m.offset) + m.replacements[0].value + text.slice(m.offset + m.length);
  }
  editor.value = text;
  updateMeta();
  toast(`${sorted.length} ta xato tuzatildi ✓`, 'ok');
  await runCheck();
}

// ── Format tab ─────────────────────────────────────────────────────────────
async function runFormat() {
  const text = document.getElementById('fmt-editor').value;
  if (!text.trim()) { toast("Matn bo'sh", 'err'); return; }
  try {
    const res  = await fetch('format.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ text }),
    });
    const data = await res.json();
    if (data.error) throw new Error(data.error);
    setFmtOut(data.formatted || '', 'ok');
    toast('Matn shakllantirildi ✓', 'ok');
  } catch(e) { toast('❌ ' + e.message, 'err'); }
}

function setFmtOut(text, type) {
  const el = document.getElementById('fmt-out');
  el.textContent = text || "Natija shu yerda paydo bo'ladi.";
  el.className   = 'fmt-out' + (type === 'ok' && text ? ' has-content' : '');
}

// ── Dict tab ───────────────────────────────────────────────────────────────
async function runDict() {
  const w   = document.getElementById('dict-input').value.trim();
  const out = document.getElementById('dict-result');
  if (!w) { toast("So'z kiriting", 'err'); return; }
  out.innerHTML = '<span style="color:var(--ink-4);font-style:italic">Qidirilmoqda…</span>';
  out.className = 'dict-result';
  try {
    const res  = await fetch('dictionary.php?word=' + encodeURIComponent(w));
    const data = await res.json();
    if (!data.found) {
      out.innerHTML = `<span style="color:var(--danger)">${esc(data.hint || "Topilmadi")}</span>`;
      return;
    }
    let html = `<div style="font-family:var(--ff);font-size:18px;font-weight:600;margin-bottom:14px;padding-bottom:10px;border-bottom:2px solid var(--border-md)">${esc(data.title || w)}</div>`;
    const meanings = data.meanings || [];
    if (meanings.length) {
      meanings.forEach((m, i) => {
        html += `<div style="margin-bottom:18px">`;
        html += `<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">`;
        html += `<span style="background:var(--ink);color:#fff;border-radius:50%;width:20px;height:20px;display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;flex-shrink:0">${i+1}</span>`;
        if (m.pos) html += `<span style="background:var(--bg-alt);border:1px solid var(--border-md);border-radius:5px;padding:2px 10px;font-size:11.5px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:.4px">${esc(m.pos)}</span>`;
        html += '</div>';
        if (m.extract) html += `<div style="line-height:1.8;margin-bottom:10px;color:var(--ink)">${esc(m.extract).replace(/\n/g,'<br>')}</div>`;
        if (m.examples?.length) {
          html += `<div style="margin-bottom:8px"><div style="font-size:10.5px;font-weight:600;text-transform:uppercase;letter-spacing:.7px;color:var(--ink-4);margin-bottom:5px">Misollar</div>`;
          html += m.examples.map(e => `<div style="padding:4px 0 4px 12px;border-left:2px solid var(--accent-mid);color:var(--ink-2);font-style:italic;margin-bottom:3px">${esc(e)}</div>`).join('');
          html += '</div>';
        }
        if (m.synonyms?.length) {
          html += `<div style="margin-bottom:6px"><span style="font-size:10.5px;font-weight:600;text-transform:uppercase;letter-spacing:.7px;color:var(--ink-4)">Sinonimlar: </span>`;
          html += m.synonyms.map(s => `<span style="display:inline-block;background:var(--accent-bg);color:var(--accent);border-radius:5px;padding:2px 9px;font-size:12px;margin:2px">${esc(s)}</span>`).join('');
          html += '</div>';
        }
        if (m.antonyms?.length) {
          html += `<div><span style="font-size:10.5px;font-weight:600;text-transform:uppercase;letter-spacing:.7px;color:var(--ink-4)">Antonimlar: </span>`;
          html += m.antonyms.map(a => `<span style="display:inline-block;background:var(--danger-bg);color:var(--danger);border-radius:5px;padding:2px 9px;font-size:12px;margin:2px">${esc(a)}</span>`).join('');
          html += '</div>';
        }
        html += '</div>';
        if (i < meanings.length - 1) html += '<hr style="border:none;border-top:1px solid var(--border);margin:4px 0 18px">';
      });
    } else if (data.extract) {
      html += `<div style="line-height:1.8">${esc(data.extract).replace(/\n/g,'<br>')}</div>`;
    }
    out.innerHTML = html;
    out.classList.add('has-content');
    toast("So'z topildi ✓", 'ok');
  } catch(e) { out.textContent = 'Xato: ' + e.message; }
}

document.getElementById('dict-input').addEventListener('keydown', e => {
  if (e.key === 'Enter') runDict();
});

// ── Screenshot capture (html2canvas) ───────────────────────────────────────
async function captureSection(panelId) {
  if (typeof html2canvas === 'undefined') {
    toast("html2canvas yuklanmadi", 'err');
    return;
  }
  const panel = document.getElementById('panel-' + panelId);
  if (!panel) { toast("Bo'lim topilmadi", 'err'); return; }

  toast('Rasm tayyorlanmoqda…');
  try {
    const canvas = await html2canvas(panel, {
      backgroundColor: '#F5F1EB',
      scale: 2,
      useCORS: true,
      logging: false,
    });
    canvas.toBlob(async (blob) => {
      if (!blob) { toast("Rasm yaratilmadi", 'err'); return; }
      try {
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
        toast("Rasm nusxalandi ✓ Fikr-mulohaza bo'limiga yopishtiring", 'ok');
      } catch (e) {
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'imloai-' + panelId + '-' + Date.now() + '.png';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        toast('Rasm yuklab olindi (clipboard ishlamadi)', 'ok');
      }
    }, 'image/png');
  } catch (e) {
    toast("Nusxa olib bo'lmadi: " + e.message, 'err');
    console.error(e);
  }
}

// ── Feedback tab ───────────────────────────────────────────────────────────
let pastedImageData = null;

function toggleFeedbackMode() {
  const type    = document.getElementById('fb-type').value;
  const msgRow  = document.getElementById('fb-msg-row');
  const pasteRow = document.getElementById('fb-paste-row');
  if (type === 'xato') {
    msgRow.style.display   = 'none';
    pasteRow.style.display = 'block';
  } else {
    msgRow.style.display   = 'block';
    pasteRow.style.display = 'none';
  }
}

function showPastedImage(dataUrl) {
  pastedImageData = dataUrl;
  const preview = document.getElementById('fb-paste-preview');
  preview.src = dataUrl;
  preview.style.display = 'block';
  document.getElementById('fb-paste-empty').style.display = 'none';
  document.getElementById('fb-paste-remove').style.display = 'flex';
  document.getElementById('fb-paste-area').classList.add('has-image');
}

function clearPaste(ev) {
  if (ev) ev.stopPropagation();
  pastedImageData = null;
  const preview = document.getElementById('fb-paste-preview');
  preview.src = '';
  preview.style.display = 'none';
  document.getElementById('fb-paste-empty').style.display = 'block';
  document.getElementById('fb-paste-remove').style.display = 'none';
  document.getElementById('fb-paste-area').classList.remove('has-image');
}

document.getElementById('fb-paste-area').addEventListener('click', () => {
  document.getElementById('fb-paste-area').focus();
});

document.getElementById('fb-paste-area').addEventListener('paste', (e) => {
  e.preventDefault();
  const items = (e.clipboardData || window.clipboardData).items || [];
  for (const item of items) {
    if (item.type && item.type.startsWith('image/')) {
      const blob = item.getAsFile();
      const reader = new FileReader();
      reader.onload = (ev) => {
        showPastedImage(ev.target.result);
        toast('Rasm yopishtirildi ✓', 'ok');
      };
      reader.readAsDataURL(blob);
      return;
    }
  }
  toast("Clipboard'da rasm topilmadi", 'err');
});

async function sendFeedback() {
  const name  = document.getElementById('fb-name').value.trim();
  const email = document.getElementById('fb-email').value.trim();
  const type  = document.getElementById('fb-type').value;

  if (!name)  { toast("Ism kiritilishi shart", 'err'); return; }
  if (!email) { toast("Gmail manzili kiritilishi shart", 'err'); return; }
  if (!/^[a-zA-Z0-9._%+-]+@gmail\.com$/i.test(email)) {
    toast("Faqat @gmail.com manzili qabul qilinadi", 'err'); return;
  }

  const payload = { name, email, type };

  if (type === 'xato') {
    if (!pastedImageData) {
      toast("Ekran nusxasini yopishtiring (Ctrl + V)", 'err');
      return;
    }
    payload.image = pastedImageData;
  } else {
    const message = document.getElementById('fb-message').value.trim();
    if (!message) { toast("Xabar bo'sh bo'lmasligi kerak", 'err'); return; }
    payload.message = message;
  }

  const btn = document.getElementById('fb-btn');
  const sp  = document.getElementById('fb-spin');
  const lbl = document.getElementById('fb-btn-lbl');
  btn.disabled = true;
  sp.classList.add('on');
  lbl.textContent = 'Yuborilmoqda…';

  try {
    const res  = await fetch('feedback.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const data = await res.json();
    if (!data.success) throw new Error(data.error || "Yuborib bo'lmadi");
    toast("Fikr-mulohazangiz uchun rahmat!", 'ok');
    clearFeedback();
  } catch(e) {
    toast('❌ ' + e.message, 'err');
  } finally {
    btn.disabled = false;
    sp.classList.remove('on');
    lbl.textContent = 'Yuborish';
  }
}

function clearFeedback() {
  document.getElementById('fb-name').value    = '';
  document.getElementById('fb-email').value   = '';
  document.getElementById('fb-type').value    = 'taklif';
  document.getElementById('fb-message').value = '';
  document.getElementById('fb-char-ctr').textContent = '0';
  clearPaste();
  toggleFeedbackMode();
}

document.getElementById('fb-message').addEventListener('input', e => {
  document.getElementById('fb-char-ctr').textContent = e.target.value.length;
});

// ── Loading state ──────────────────────────────────────────────────────────
function setBusy(on) {
  busy = on;
  const btn = document.getElementById('check-btn');
  const sp  = document.getElementById('spin');
  const lbl = document.getElementById('btn-lbl');
  btn.disabled = on;
  sp.classList.toggle('on', on);
  lbl.textContent = on ? 'Tekshirilmoqda…' : 'Tekshirish';
}

// ── Toast ──────────────────────────────────────────────────────────────────
let _tt;
function toast(msg, type = '') {
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.className = 'toast show' + (type === 'ok' ? ' ok-toast' : type === 'err' ? ' err-toast' : '');
  clearTimeout(_tt);
  _tt = setTimeout(() => el.classList.remove('show'), type === 'err' ? 4000 : 2600);
}

// ── Utils ──────────────────────────────────────────────────────────────────
function esc(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
function escAttr(s) {
  return String(s).replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

// ── Init ───────────────────────────────────────────────────────────────────
updateMeta();
updatePh();
