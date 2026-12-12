/**
 * Gravação da reunião (somente administrador da sala).
 *
 * Compõe todos os vídeos visíveis da sala num canvas 1280x720, mistura todos
 * os áudios (microfone local + participantes) e grava com MediaRecorder.
 * Os pedaços são enviados em sequência para api/recording.php; ao parar, o
 * servidor gera o MP4 final que aparece no Histórico da sala.
 *
 * Antes de gravar, cada participante presente precisa autorizar (pedido mostrado
 * na tela de todos). Quem entra durante a gravação também recebe o pedido.
 */
(function (window) {
  'use strict';

  const cfg = window.MEETING_CONFIG || {};
  const W = 1280;
  const H = 720;
  const FPS = 25;
  const API = 'api/recording.php';

  let state = 'idle'; // idle | starting | recording | stopping
  let recId = 0;
  let recorder = null;
  let canvas = null;
  let ctx = null;
  let audioCtx = null;
  let audioDest = null;
  const audioSources = new Map(); // track.id -> source node
  let ticker = null;
  let audioTimer = null;
  let clockTimer = null;
  let startedAt = 0;
  let seq = 0;
  const queue = [];
  let pumping = false;
  let failed = false;
  let badge = null;
  let menuBtn = null;

  function supported() {
    return !!(window.MediaRecorder && HTMLCanvasElement.prototype.captureStream &&
      (window.AudioContext || window.webkitAudioContext));
  }

  function pickMime() {
    const list = [
      'video/mp4;codecs=avc1.42E01F,mp4a.40.2',
      'video/mp4;codecs=avc1,mp4a',
      'video/mp4',
      'video/webm;codecs=vp8,opus',
      'video/webm;codecs=vp9,opus',
      'video/webm'
    ];
    for (const m of list) {
      try { if (MediaRecorder.isTypeSupported(m)) return m; } catch (e) {}
    }
    return '';
  }

  function url(action, extra) {
    let u = API + '?action=' + action + '&token=' + encodeURIComponent(cfg.TOKEN || '');
    if (recId) u += '&id=' + recId;
    if (extra) u += '&' + extra;
    return u;
  }

  /* ---------- Captura de vídeo (canvas) ---------- */

  function liveVideo(v) {
    const s = v.srcObject;
    if (!(s instanceof MediaStream)) return false;
    if (!s.getVideoTracks().some(t => t.readyState === 'live')) return false;
    return v.videoWidth > 0 && v.videoHeight > 0;
  }

  function labelFor(v) {
    const tile = v.closest('.tile');
    const n = tile ? tile.querySelector('.name') : null;
    if (n && n.textContent.trim()) return n.textContent.trim();
    if (v.id === 'localVideo') return cfg.displayName || 'Você';
    return '';
  }

  function collectVideos() {
    const seen = new Set();
    const out = [];
    document.querySelectorAll('video').forEach(v => {
      if (!liveVideo(v)) return;
      const sid = v.srcObject.id;
      if (seen.has(sid)) return;
      seen.add(sid);
      const stage = !!v.closest('#stageArea') && v.offsetParent !== null;
      out.push({ el: v, label: labelFor(v), stage });
    });
    // O palco (apresentação / tela compartilhada) vem primeiro.
    out.sort((a, b) => (b.stage ? 1 : 0) - (a.stage ? 1 : 0));
    return out;
  }

  function drawFit(v, x, y, w, h) {
    const vw = v.videoWidth, vh = v.videoHeight;
    const scale = Math.min(w / vw, h / vh);
    const dw = vw * scale, dh = vh * scale;
    try { ctx.drawImage(v, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh); } catch (e) {}
  }

  function drawLabel(text, x, y, h) {
    if (!text) return;
    ctx.font = '600 18px sans-serif';
    const tw = ctx.measureText(text).width;
    ctx.fillStyle = 'rgba(0,0,0,0.55)';
    ctx.fillRect(x + 8, y + h - 34, tw + 16, 26);
    ctx.fillStyle = '#fff';
    ctx.fillText(text, x + 16, y + h - 15);
  }

  function drawFrame() {
    if (!ctx) return;
    ctx.fillStyle = '#0b1120';
    ctx.fillRect(0, 0, W, H);
    const vids = collectVideos();

    if (vids.length === 0) {
      ctx.fillStyle = '#94a3b8';
      ctx.font = '600 30px sans-serif';
      ctx.textAlign = 'center';
      ctx.fillText(cfg.roomName || 'Reunião', W / 2, H / 2);
      ctx.textAlign = 'left';
    } else if (vids[0].stage && vids.length > 1) {
      // Palco grande à esquerda + faixa de participantes à direita.
      const sideW = 300;
      drawFit(vids[0].el, 0, 0, W - sideW, H);
      drawLabel(vids[0].label, 0, 0, H);
      const rest = vids.slice(1, 6);
      const th = H / Math.max(rest.length, 3);
      rest.forEach((it, i) => {
        drawFit(it.el, W - sideW, i * th, sideW, th);
        drawLabel(it.label, W - sideW, i * th, th);
      });
    } else {
      const n = vids.length;
      const cols = Math.ceil(Math.sqrt(n));
      const rows = Math.ceil(n / cols);
      const cw = W / cols, ch = H / rows;
      vids.forEach((it, i) => {
        const x = (i % cols) * cw, y = Math.floor(i / cols) * ch;
        drawFit(it.el, x, y, cw, ch);
        drawLabel(it.label, x, y, ch);
      });
    }

    // Marca de gravação com data/hora.
    ctx.font = '600 16px sans-serif';
    const stamp = '● REC  ' + new Date().toLocaleString('pt-BR');
    ctx.fillStyle = 'rgba(0,0,0,0.5)';
    ctx.fillRect(W - 300, 10, 290, 28);
    ctx.fillStyle = '#ef4444';
    ctx.fillText(stamp, W - 292, 30);
  }

  // Timer num Worker: continua desenhando mesmo com a aba em segundo plano.
  function startTicker() {
    try {
      const code = 'let t=null;onmessage=e=>{if(e.data==="start"){t=setInterval(()=>postMessage(0),' +
        Math.round(1000 / FPS) + ')}else{clearInterval(t)}}';
      const w = new Worker(URL.createObjectURL(new Blob([code], { type: 'application/javascript' })));
      w.onmessage = drawFrame;
      w.postMessage('start');
      ticker = { stop: () => { w.postMessage('stop'); w.terminate(); } };
    } catch (e) {
      const t = setInterval(drawFrame, Math.round(1000 / FPS));
      ticker = { stop: () => clearInterval(t) };
    }
  }

  /* ---------- Mistura de áudio ---------- */

  function refreshAudio() {
    if (!audioCtx) return;
    const live = new Set();
    const streams = [];
    document.querySelectorAll('video, audio').forEach(el => {
      if (el.srcObject instanceof MediaStream) streams.push(el.srcObject);
    });
    if (window.MeetingMedia && window.MeetingMedia.getLocalStream) {
      const ls = window.MeetingMedia.getLocalStream();
      if (ls) streams.push(ls);
    }
    streams.forEach(s => s.getAudioTracks().forEach(t => {
      if (t.readyState !== 'live') return;
      live.add(t.id);
      if (audioSources.has(t.id)) return;
      try {
        const src = audioCtx.createMediaStreamSource(new MediaStream([t]));
        src.connect(audioDest);
        audioSources.set(t.id, src);
      } catch (e) {}
    }));
    audioSources.forEach((src, id) => {
      if (!live.has(id)) {
        try { src.disconnect(); } catch (e) {}
        audioSources.delete(id);
      }
    });
  }

  /* ---------- Envio dos pedaços ---------- */

  async function pump() {
    if (pumping) return;
    pumping = true;
    while (queue.length > 0 && !failed) {
      const blob = queue[0];
      let ok = false;
      for (let attempt = 0; attempt < 5 && !ok; attempt++) {
        try {
          const r = await fetch(url('chunk', 'seq=' + seq), {
            method: 'POST',
            headers: { 'Content-Type': 'application/octet-stream' },
            body: blob
          });
          const j = await r.json().catch(() => ({}));
          if (j.ok) {
            ok = true;
          } else if (j.error === 'out_of_order' && typeof j.next === 'number' && j.next > seq) {
            seq = j.next - 1; ok = true;
          } else if (r.status === 413 || j.error === 'recording_not_active') {
            failed = true;
            notify(j.error === 'recording_too_large' ? 'Gravação atingiu o tamanho máximo e foi encerrada.' : 'A gravação foi encerrada no servidor.');
            break;
          }
        } catch (e) {}
        if (!ok && !failed) await new Promise(res => setTimeout(res, 1000 * (attempt + 1)));
      }
      if (!ok) {
        if (!failed) { failed = true; notify('Falha de rede ao enviar a gravação.'); }
        break;
      }
      queue.shift();
      seq++;
    }
    pumping = false;
    if (failed && state === 'recording') stop();
  }

  async function drain() {
    for (let i = 0; i < 600 && (pumping || queue.length > 0) && !failed; i++) {
      if (!pumping) pump();
      await new Promise(res => setTimeout(res, 250));
    }
  }

  /* ---------- Interface ---------- */

  function notify(text) {
    if (window.MeetingLogger && window.MeetingLogger.log) {
      try { window.MeetingLogger.log('[REC] ' + text); } catch (e) {}
    }
    let t = document.getElementById('recToast');
    if (!t) {
      t = document.createElement('div');
      t.id = 'recToast';
      t.style.cssText = 'position:fixed;left:50%;bottom:90px;transform:translateX(-50%);z-index:10050;' +
        'background:#111827;color:#f1f5f9;border:1px solid rgba(255,255,255,.15);border-radius:10px;' +
        'padding:10px 16px;font:500 14px sans-serif;box-shadow:0 8px 30px rgba(0,0,0,.5);max-width:90vw;';
      document.body.appendChild(t);
    }
    t.textContent = text;
    t.style.display = 'block';
    clearTimeout(t._h);
    t._h = setTimeout(() => { t.style.display = 'none'; }, 6000);
  }

  function chat(text) {
    if (window.MeetingChat && window.MeetingChat.sendChatMessage) {
      window.MeetingChat.sendChatMessage(text).catch(() => {});
    }
  }

  function fmt(sec) {
    const h = Math.floor(sec / 3600), m = Math.floor(sec % 3600 / 60), s = sec % 60;
    return (h ? h + ':' : '') + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
  }

  function updateUi() {
    if (menuBtn) {
      menuBtn.querySelector('span').textContent =
        state === 'recording' ? '⏹ Parar gravação' :
        state === 'idle' ? '⏺ Gravar reunião (MP4)' : '⏳ Gravação…';
    }
    if (!badge) {
      badge = document.createElement('button');
      badge.type = 'button';
      badge.id = 'recBadge';
      badge.title = 'Clique para parar a gravação';
      badge.style.cssText = 'position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:10040;' +
        'display:none;align-items:center;gap:8px;background:rgba(127,29,29,.92);color:#fff;border:1px solid #ef4444;' +
        'border-radius:20px;padding:6px 14px;font:700 13px sans-serif;cursor:pointer;';
      badge.addEventListener('click', () => { if (state === 'recording' && confirm('Parar a gravação da reunião?')) stop(); });
      document.body.appendChild(badge);
    }
    badge.style.display = state === 'idle' ? 'none' : 'flex';
    const sec = startedAt ? Math.floor((Date.now() - startedAt) / 1000) : 0;
    badge.textContent = state === 'stopping' ? '⏳ Salvando gravação…' : '● REC ' + fmt(sec);
  }

  function injectMenu() {
    const menu = document.getElementById('roomActionsMenu');
    if (!menu || document.getElementById('menuRecordBtn')) return;
    menuBtn = document.createElement('button');
    menuBtn.type = 'button';
    menuBtn.id = 'menuRecordBtn';
    menuBtn.className = 'actions-menu-item';
    menuBtn.appendChild(document.createElement('span'));
    menuBtn.addEventListener('click', () => {
      if (typeof window.closeRoomActionsMenu === 'function') window.closeRoomActionsMenu();
      else menu.style.display = 'none';
      toggle();
    });
    menu.appendChild(menuBtn);
    updateUi();
  }

  /* ---------- Consentimento ---------- */

  const sleep = ms => new Promise(r => setTimeout(r, ms));

  /**
   * Pede autorização a todos os presentes e espera as respostas (até 2 minutos).
   * Devolve true quando todos aceitaram; recId fica com o id do pedido.
   */
  async function askConsent() {
    const r = await fetch(url('consent_request'), { method: 'POST' });
    const j = await r.json();
    if (!j.ok) throw new Error(j.error || 'consent_request_failed');
    recId = j.id;
    let sum = j.summary || { pending: 0, declined: 0 };
    const limit = Date.now() + 120000;
    while (sum.pending > 0 && sum.declined === 0 && Date.now() < limit) {
      notify('Aguardando autorização para gravar: ' + sum.pending + ' participante(s) ainda não respondeu(ram).');
      await sleep(2000);
      const s = await (await fetch(url('consent_status'))).json();
      if (!s.ok) throw new Error(s.error || 'consent_status_failed');
      sum = s.summary;
      if (sum.declined > 0) {
        const quem = (s.consents || []).filter(c => c.decision === 'declined').map(c => c.display_name).join(', ');
        await fetch(url('consent_cancel'), { method: 'POST' }).catch(() => {});
        notify('Gravação cancelada: ' + (quem || 'um participante') + ' não autorizou.');
        recId = 0;
        return false;
      }
    }
    if (sum.pending > 0 || sum.declined > 0) {
      await fetch(url('consent_cancel'), { method: 'POST' }).catch(() => {});
      notify(sum.declined > 0 ? 'Gravação cancelada: um participante não autorizou.'
        : 'Gravação cancelada: nem todos responderam ao pedido de autorização.');
      recId = 0;
      return false;
    }
    return true;
  }

  /** Lado do participante: mostra o pedido de autorização e envia a resposta. */
  let consentBox = null;
  let consentShownFor = 0;
  function showConsent(info) {
    if (consentShownFor === info.id && consentBox && consentBox.style.display !== 'none') return;
    consentShownFor = info.id;
    if (!consentBox) {
      consentBox = document.createElement('div');
      consentBox.id = 'recConsent';
      consentBox.setAttribute('role', 'dialog');
      consentBox.setAttribute('aria-modal', 'true');
      consentBox.style.cssText = 'position:fixed;inset:0;z-index:10060;display:flex;align-items:center;justify-content:center;' +
        'background:rgba(0,0,0,.6);font:500 15px sans-serif;';
      document.body.appendChild(consentBox);
    }
    const quem = info.requested_by ? ' (' + info.requested_by + ')' : '';
    consentBox.innerHTML = '';
    const card = document.createElement('div');
    card.style.cssText = 'background:#111827;color:#f1f5f9;border:1px solid rgba(255,255,255,.15);border-radius:12px;' +
      'padding:20px 22px;max-width:440px;width:calc(100vw - 32px);box-shadow:0 12px 40px rgba(0,0,0,.6);';
    const p = document.createElement('p');
    p.style.margin = '0 0 16px';
    p.textContent = info.recording
      ? 'Esta reunião está sendo gravada' + quem + '. Você autoriza que sua imagem e sua voz façam parte da gravação?'
      : 'O responsável pela sala' + quem + ' quer gravar esta reunião. Você autoriza que sua imagem e sua voz sejam gravadas?';
    const row = document.createElement('div');
    row.style.cssText = 'display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;';
    const mk = (txt, decision, bg) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.textContent = txt;
      b.style.cssText = 'border:0;border-radius:8px;padding:9px 16px;font:600 14px sans-serif;cursor:pointer;color:#fff;background:' + bg;
      b.addEventListener('click', () => answerConsent(info, decision));
      return b;
    };
    row.appendChild(mk('Não autorizo', 'declined', '#7f1d1d'));
    row.appendChild(mk('Autorizo', 'accepted', '#166534'));
    card.appendChild(p);
    card.appendChild(row);
    consentBox.appendChild(card);
    consentBox.style.display = 'flex';
  }

  function hideConsent() {
    if (consentBox) consentBox.style.display = 'none';
  }

  async function answerConsent(info, decision) {
    hideConsent();
    try {
      const body = new URLSearchParams({ decision });
      const r = await fetch(API + '?action=consent_answer&token=' + encodeURIComponent(cfg.TOKEN || '') + '&id=' + info.id,
        { method: 'POST', body });
      const j = await r.json();
      if (!j.ok) throw new Error(j.error || 'erro');
      if (decision === 'declined' && info.recording) {
        notify('Você não autorizou, mas a reunião já está sendo gravada. Se não quiser aparecer, saia da sala ou peça ao responsável para parar a gravação.');
      } else {
        notify(decision === 'accepted' ? 'Você autorizou a gravação.' : 'Você não autorizou a gravação.');
      }
    } catch (e) {
      consentShownFor = 0; // tenta mostrar de novo na próxima consulta
      notify('Não foi possível enviar sua resposta sobre a gravação.');
    }
  }

  async function pollConsent() {
    if (state !== 'idle' || document.hidden) return;
    try {
      const r = await fetch(API + '?action=consent_pending&token=' + encodeURIComponent(cfg.TOKEN || ''));
      const j = await r.json();
      if (j.ok && j.pending) showConsent(j);
      else if (j.ok) hideConsent();
    } catch (e) {}
  }
  if (cfg.TOKEN) {
    setInterval(pollConsent, 4000);
    setTimeout(pollConsent, 1500);
  }

  /* ---------- Início / fim ---------- */

  async function start() {
    if (state !== 'idle') return;
    if (!supported()) { notify('Este navegador não permite gravar a reunião. Use Chrome, Edge ou Firefox atualizados.'); return; }
    const mime = pickMime();
    if (!mime) { notify('Nenhum formato de gravação suportado neste navegador.'); return; }
    state = 'starting';
    updateUi();

    try {
      if (cfg.RECORDING_CONSENT !== false) {
        const autorizado = await askConsent();
        if (!autorizado) { state = 'idle'; updateUi(); return; }
      }
      const body = new URLSearchParams({ mime });
      const r = await fetch(url('start'), { method: 'POST', body });
      const j = await r.json();
      if (!j.ok) throw new Error(j.error || 'start_failed');
      recId = j.id;

      canvas = document.createElement('canvas');
      canvas.width = W; canvas.height = H;
      ctx = canvas.getContext('2d');
      drawFrame();
      startTicker();

      const AC = window.AudioContext || window.webkitAudioContext;
      audioCtx = new AC();
      if (audioCtx.state === 'suspended') { try { await audioCtx.resume(); } catch (e) {} }
      audioDest = audioCtx.createMediaStreamDestination();
      // Mantém a trilha de áudio ativa mesmo em silêncio.
      const silent = audioCtx.createConstantSource ? audioCtx.createConstantSource() : null;
      if (silent) { const g = audioCtx.createGain(); g.gain.value = 0; silent.connect(g).connect(audioDest); silent.start(); }
      refreshAudio();
      audioTimer = setInterval(refreshAudio, 1500);

      const stream = new MediaStream([
        ...canvas.captureStream(FPS).getVideoTracks(),
        ...audioDest.stream.getAudioTracks()
      ]);
      recorder = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: 1500000, audioBitsPerSecond: 128000 });
      recorder.ondataavailable = ev => {
        if (ev.data && ev.data.size > 0) { queue.push(ev.data); pump(); }
      };
      recorder.onstop = finish;
      recorder.onerror = () => { notify('Erro no gravador do navegador.'); stop(); };

      seq = 0; failed = false; queue.length = 0;
      recorder.start(j.chunk_ms || 4000);
      startedAt = Date.now();
      state = 'recording';
      clockTimer = setInterval(updateUi, 1000);
      updateUi();
      notify('Gravação iniciada.');
      chat('🔴 Esta reunião está sendo gravada.');
    } catch (e) {
      if (recId && state === 'starting') {
        fetch(url('consent_cancel'), { method: 'POST' }).catch(() => {});
      }
      recId = 0;
      cleanup();
      state = 'idle';
      updateUi();
      notify('Não foi possível iniciar a gravação (' + (e.message || e) + ').');
    }
  }

  function stop() {
    if (state !== 'recording') return;
    state = 'stopping';
    updateUi();
    try { recorder.stop(); } catch (e) { finish(); }
  }

  async function finish() {
    await drain();
    const duration = Math.round((Date.now() - startedAt) / 1000);
    try {
      await fetch(url('stop', 'duration=' + duration), { method: 'POST' });
      notify('Gravação salva. O MP4 estará no Histórico da sala em instantes.');
    } catch (e) {
      notify('Gravação enviada, mas não foi possível finalizar. Finalize pelo Histórico da sala.');
    }
    chat('⏹ A gravação da reunião foi encerrada.');
    cleanup();
    state = 'idle';
    recId = 0;
    updateUi();
  }

  function cleanup() {
    if (ticker) { ticker.stop(); ticker = null; }
    clearInterval(audioTimer); audioTimer = null;
    clearInterval(clockTimer); clockTimer = null;
    audioSources.forEach(s => { try { s.disconnect(); } catch (e) {} });
    audioSources.clear();
    if (audioCtx) { try { audioCtx.close(); } catch (e) {} audioCtx = null; }
    if (recorder && recorder.stream) recorder.stream.getTracks().forEach(t => { try { t.stop(); } catch (e) {} });
    recorder = null; canvas = null; ctx = null; audioDest = null; startedAt = 0;
  }

  function toggle() {
    if (state === 'idle') start();
    else if (state === 'recording') stop();
  }

  // Saiu da sala / fechou a aba: encerra no servidor com o que já chegou.
  window.addEventListener('pagehide', () => {
    if (state === 'recording' || state === 'stopping') {
      try { recorder && recorder.state !== 'inactive' && recorder.requestData(); } catch (e) {}
      const duration = Math.round((Date.now() - startedAt) / 1000);
      try { navigator.sendBeacon(url('stop', 'duration=' + duration)); } catch (e) {}
    }
  });
  window.addEventListener('beforeunload', e => {
    if (state === 'recording') { e.preventDefault(); e.returnValue = 'A reunião está sendo gravada.'; }
  });

  window.MeetingRecording = { start, stop, toggle, isRecording: () => state === 'recording' };

  if (cfg.CAN_ADMIT) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', injectMenu);
    else injectMenu();
  }
})(window);
