/**
 * Número de teste (chamada simulada) da Sala Reunião.
 *
 * "Disca" o número de teste pela API (api/test_call.php) e cria um participante
 * remoto simulado que transmite um vídeo de teste com áudio e vídeo.
 *
 * A mídia é gerada localmente (arquivo de vídeo configurado no servidor ou, sem
 * arquivo, barras coloridas + bipe sintético) e passa por um par de
 * RTCPeerConnection em loopback. Assim o bloco do participante recebe as trilhas
 * pelo evento ontrack, exatamente como acontece com um participante real
 * (codificação, decodificação, jitter buffer). Se o loopback falhar, a mídia é
 * mostrada diretamente.
 *
 * Uso: MeetingTestCall.toggle()  |  MeetingTestCall.start()  |  MeetingTestCall.stop()
 */
(function(window) {
  'use strict';

  let active = null; // estado da chamada em andamento

  function toast(msg) {
    if (window.showToast) window.showToast(msg); else console.log('[test-call]', msg);
  }

  async function dial() {
    const cfg = window.MEETING_CONFIG || {};
    const body = new URLSearchParams();
    body.set('token', cfg.TOKEN || '');
    const resp = await fetch('api/test_call.php', { method: 'POST', body, cache: 'no-store' });
    const data = await resp.json().catch(() => ({}));
    if (!resp.ok || !data.ok) throw new Error(data.error || ('http_' + resp.status));
    return data.call;
  }

  // ---------- Fonte de mídia (o "lado remoto") ----------

  function createSource(call) {
    const AC = window.AudioContext || window.webkitAudioContext;
    const audioCtx = new AC();
    const audioDest = audioCtx.createMediaStreamDestination();
    const canvas = document.createElement('canvas');
    canvas.width = 640;
    canvas.height = 360;
    const g = canvas.getContext('2d');
    const started = Date.now();
    const cleanups = [];
    let videoEl = null;

    if (call.source === 'video' && call.video_url) {
      videoEl = document.createElement('video');
      videoEl.src = call.video_url;
      videoEl.loop = call.loop !== false;
      videoEl.playsInline = true;
      videoEl.crossOrigin = 'anonymous';
      // O áudio do arquivo vai só para a trilha enviada, não para os alto-falantes.
      const srcNode = audioCtx.createMediaElementSource(videoEl);
      srcNode.connect(audioDest);
      cleanups.push(() => { try { videoEl.pause(); videoEl.removeAttribute('src'); videoEl.load(); } catch (e) {} });
    } else {
      // Sinal sintético: bipe de 880 Hz por 200 ms a cada segundo.
      const osc = audioCtx.createOscillator();
      const gain = audioCtx.createGain();
      osc.frequency.value = 880;
      gain.gain.value = 0;
      osc.connect(gain).connect(audioDest);
      osc.start();
      const beep = setInterval(() => {
        const t = audioCtx.currentTime;
        gain.gain.setValueAtTime(0.25, t);
        gain.gain.setValueAtTime(0, t + 0.2);
      }, 1000);
      cleanups.push(() => { clearInterval(beep); try { osc.stop(); } catch (e) {} });
    }

    const bars = ['#c0c0c0', '#c0c000', '#00c0c0', '#00c000', '#c000c0', '#c00000', '#0000c0'];
    function draw() {
      const w = canvas.width, h = canvas.height;
      if (videoEl && videoEl.readyState >= 2) {
        g.drawImage(videoEl, 0, 0, w, h);
      } else {
        const bw = w / bars.length;
        bars.forEach((c, i) => { g.fillStyle = c; g.fillRect(i * bw, 0, bw + 1, h); });
        const x = ((Date.now() - started) / 8) % w; // barra móvel mostra que o vídeo está vivo
        g.fillStyle = '#ffffff';
        g.fillRect(x, h * 0.75, 24, h * 0.25);
      }
      const secs = Math.floor((Date.now() - started) / 1000);
      const clock = String(Math.floor(secs / 60)).padStart(2, '0') + ':' + String(secs % 60).padStart(2, '0');
      g.fillStyle = 'rgba(0,0,0,0.6)';
      g.fillRect(0, h - 34, w, 34);
      g.fillStyle = '#ffffff';
      g.font = 'bold 16px sans-serif';
      g.textBaseline = 'middle';
      g.fillText('CHAMADA DE TESTE (SIMULADA) · ' + (call.number || '') + ' · ' + clock, 12, h - 17);
    }
    draw();
    const drawTimer = setInterval(draw, 1000 / 25);
    cleanups.push(() => clearInterval(drawTimer));

    const stream = new MediaStream([
      ...canvas.captureStream(25).getVideoTracks(),
      ...audioDest.stream.getAudioTracks()
    ]);

    return {
      stream,
      async play() {
        if (audioCtx.state === 'suspended') await audioCtx.resume();
        if (videoEl) await videoEl.play();
      },
      stop() {
        cleanups.forEach(fn => { try { fn(); } catch (e) {} });
        stream.getTracks().forEach(t => t.stop());
        try { audioCtx.close(); } catch (e) {}
      }
    };
  }

  // ---------- Loopback WebRTC (simula o recebimento pela rede) ----------

  async function loopback(sourceStream, onTrack) {
    const sender = new RTCPeerConnection({ iceServers: [] });
    const receiver = new RTCPeerConnection({ iceServers: [] });
    sender.onicecandidate = e => { if (e.candidate) receiver.addIceCandidate(e.candidate).catch(() => {}); };
    receiver.onicecandidate = e => { if (e.candidate) sender.addIceCandidate(e.candidate).catch(() => {}); };
    receiver.ontrack = onTrack;
    sourceStream.getTracks().forEach(t => sender.addTrack(t, sourceStream));

    const offer = await sender.createOffer();
    await sender.setLocalDescription(offer);
    await receiver.setRemoteDescription(offer);
    const answer = await receiver.createAnswer();
    await receiver.setLocalDescription(answer);
    await sender.setRemoteDescription(answer);

    await new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error('loopback_timeout')), 6000);
      const check = () => {
        const s = receiver.connectionState || receiver.iceConnectionState;
        if (s === 'connected' || s === 'completed') { clearTimeout(timer); resolve(); }
        else if (s === 'failed') { clearTimeout(timer); reject(new Error('loopback_failed')); }
      };
      receiver.onconnectionstatechange = check;
      receiver.oniceconnectionstatechange = check;
      check();
    });

    return { close() { try { sender.close(); } catch (e) {} try { receiver.close(); } catch (e) {} } };
  }

  // ---------- Bloco do participante simulado ----------

  function prepareTile(call) {
    const key = call.participant_key || 'test-call';
    const P = window.MeetingParticipants;
    const tile = P && P.ensureTile ? P.ensureTile(key, call.display_name || 'Número de Teste') : null;
    if (!tile) throw new Error('tile_unavailable');
    tile.classList.add('test-call-tile');
    tile.onclick = null; // não vira apresentador: não é um participante do servidor
    const mute = document.getElementById('tile-mute-' + key);
    if (mute) mute.style.display = 'none';
    const state = document.getElementById('state-' + key);
    if (state) state.textContent = 'Chamando…';
    let hang = tile.querySelector('.test-call-hangup');
    if (!hang) {
      hang = document.createElement('button');
      hang.type = 'button';
      hang.className = 'test-call-hangup';
      hang.title = 'Encerrar chamada de teste';
      hang.textContent = '📞 Desligar';
      hang.style.cssText = 'position:absolute;right:12px;top:12px;z-index:7;background:#ef4444;color:#fff;border:none;border-radius:16px;padding:4px 10px;font-size:0.78rem;font-weight:700;cursor:pointer;';
      hang.onclick = (e) => { e.stopPropagation(); stop(); };
      tile.appendChild(hang);
    }
    return key;
  }

  function removeTestTile(key) {
    const v = document.getElementById('peer-' + key);
    if (v) {
      try { if (v.srcObject) v.srcObject.getTracks().forEach(t => t.stop()); } catch (e) {}
      v.srcObject = null;
    }
    const t = document.getElementById('tile-' + key);
    if (t) t.remove();
    const wrap = document.getElementById('videos');
    if (wrap) wrap.dataset.count = String(wrap.querySelectorAll('.tile').length);
    try { window.MeetingParticipants && window.MeetingParticipants.updateCounters(); } catch (e) {}
  }

  async function start() {
    if (active) return;
    active = { starting: true };
    let call;
    try {
      call = await dial();
    } catch (err) {
      active = null;
      toast('Não foi possível chamar o número de teste: ' + err.message);
      return;
    }

    let key, source, link = null, endTimer = null;
    try {
      key = prepareTile(call);
      source = createSource(call);
      await source.play();
    } catch (err) {
      if (source) source.stop();
      if (key) removeTestTile(key);
      active = null;
      toast('Falha ao iniciar o vídeo de teste: ' + err.message);
      return;
    }

    const video = document.getElementById('peer-' + key);
    const avatar = document.getElementById('avatar-' + key);
    const stateEl = document.getElementById('state-' + key);
    const received = new MediaStream();
    const show = (stream, label) => {
      if (video.srcObject !== stream) video.srcObject = stream;
      video.muted = false;
      video.style.display = 'block';
      if (avatar) avatar.style.display = 'none';
      if (stateEl) stateEl.textContent = label;
      video.play().catch(() => {});
    };

    try {
      link = await loopback(source.stream, (ev) => {
        if (!received.getTracks().some(t => t.id === ev.track.id)) received.addTrack(ev.track);
        show(received, 'Teste · recebendo');
      });
      show(received, 'Teste · recebendo');
    } catch (err) {
      console.warn('[test-call] loopback indisponível, exibindo mídia direta:', err);
      show(source.stream, 'Teste · local');
    }

    if (call.max_seconds) endTimer = setTimeout(stop, call.max_seconds * 1000);
    active = { key, source, link, endTimer, call };
    if (window.MeetingParticipants && window.MeetingParticipants.updateCounters) window.MeetingParticipants.updateCounters();
    toast('📞 Chamada de teste conectada (' + call.number + ').');
    refreshPresence();
  }

  function stop() {
    if (!active || active.starting) return;
    const { key, source, link, endTimer } = active;
    active = null;
    clearTimeout(endTimer);
    if (link) link.close();
    if (source) source.stop();
    removeTestTile(key);
    if (window.MeetingPresentation && typeof window.MeetingPresentation.updateStageUI === 'function') {
      window.MeetingPresentation.updateStageUI();
    }
    toast('Chamada de teste encerrada.');
    refreshPresence();
  }

  function toggle() { return active ? stop() : start(); }

  // ---------- Usuário de teste sempre online (lista de participantes + chat eco) ----------

  let info = { number: '*0000', display_name: 'Número de Teste', chat_echo: true, echo_prefixes: ['@teste'] };
  let infoLoaded = false;

  async function loadInfo() {
    if (infoLoaded) return info;
    infoLoaded = true;
    try {
      const cfg = window.MEETING_CONFIG || {};
      const resp = await fetch('api/test_call.php?token=' + encodeURIComponent(cfg.TOKEN || ''), { cache: 'no-store' });
      const d = await resp.json();
      if (d.ok && d.test_number) info = Object.assign(info, d.test_number);
      else info.disabled = true;
    } catch (e) {}
    const wrap = document.getElementById('participants');
    if (wrap) renderPresence(wrap);
    return info;
  }

  function startEchoChat() {
    const prefix = (info.echo_prefixes && info.echo_prefixes[0]) || '@teste';
    if (typeof window.openSidebarTab === 'function') window.openSidebarTab('chat');
    const input = document.getElementById('chatInput');
    if (input) {
      if (!input.value.trim().toLowerCase().startsWith(prefix.toLowerCase())) input.value = prefix + ' ' + input.value.trim();
      input.focus();
      try { input.setSelectionRange(input.value.length, input.value.length); } catch (e) {}
    }
  }

  function renderPresence(wrap) {
    if (!infoLoaded) { loadInfo(); }
    if (info.disabled) return;
    const old = document.getElementById('person-test-call');
    if (old) old.remove();
    const empty = wrap.querySelector('.empty');
    if (empty) empty.remove();

    const div = document.createElement('div');
    div.className = 'person test-call-person';
    div.id = 'person-test-call';
    div.innerHTML = `
      <div class="person-header">
        <div style="min-width: 0; flex: 1;">
          <div style="display: flex; align-items: center; gap: 6px;">
            <span class="dot" style="background: #10b981;"></span>
            <strong style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 0.88rem; color: #fff;"></strong>
          </div>
          <div class="badges" style="font-size: 0.73rem; color: var(--text-muted, #94a3b8); margin-top: 2px;"></div>
        </div>
      </div>
      <div class="person-actions"></div>`;
    div.querySelector('strong').textContent = '🤖 ' + info.display_name + ' (' + info.number + ')';
    div.querySelector('.badges').textContent = '🟢 Sempre online · 📞 vídeo de teste' + (info.chat_echo ? ' · 💬 chat eco' : '');

    const actions = div.querySelector('.person-actions');
    const callBtn = document.createElement('button');
    callBtn.type = 'button';
    callBtn.className = 'participant-action-btn ' + (active ? 'participant-action-warning' : 'participant-action-primary');
    callBtn.textContent = active ? '📞 Desligar' : '📞 Ligar';
    callBtn.onclick = (e) => { e.stopPropagation(); toggle(); };
    actions.appendChild(callBtn);
    if (info.chat_echo) {
      const chatBtn = document.createElement('button');
      chatBtn.type = 'button';
      chatBtn.className = 'participant-action-btn participant-action-secondary';
      chatBtn.textContent = '💬 Chat eco';
      chatBtn.onclick = (e) => { e.stopPropagation(); startEchoChat(); };
      actions.appendChild(chatBtn);
    }
    wrap.appendChild(div);
  }

  function refreshPresence() {
    const wrap = document.getElementById('participants');
    if (wrap) renderPresence(wrap);
  }

  window.MeetingTestCall = { start, stop, toggle, isActive: () => !!active, renderPresence, startEchoChat };
})(window);
