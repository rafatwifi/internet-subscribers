const express = require('express');
const qrcodeTerminal = require('qrcode-terminal');
const QRCode = require('qrcode');
const fs = require('fs');
const path = require('path');
const pino = require('pino');
const https = require('https');

let makeWASocket;
let useMultiFileAuthState;
let DisconnectReason;
let delay;
let Browsers;
let fetchLatestWaWebVersion;
let fetchLatestBaileysVersion;

async function loadBaileys() {
  const m = await import('@whiskeysockets/baileys');
  makeWASocket = m.default || m.makeWASocket;
  useMultiFileAuthState = m.useMultiFileAuthState;
  DisconnectReason = m.DisconnectReason;
  delay = m.delay;
  Browsers = m.Browsers;
  fetchLatestWaWebVersion = m.fetchLatestWaWebVersion;
  fetchLatestBaileysVersion = m.fetchLatestBaileysVersion;
}

const PORT = process.env.PORT || 3001;
const HOST = process.env.HOST || '0.0.0.0';
const API_KEY = process.env.API_KEY || 'local-secret-change-me';
const AUTH_DIR = process.env.AUTH_DIR ? path.resolve(process.env.AUTH_DIR) : path.join(__dirname, 'auth');
const SESSIONS_DIR = path.join(AUTH_DIR, 'sessions');
const SEND_DELAY_MS = Number(process.env.SEND_DELAY_MS || 4000);
const QR_TTL_MS = 20000;

let useInsecureTls = String(process.env.WA_TLS_INSECURE || '') === '1';

const FALLBACK_WA_VERSION = [2, 3000, 1043857760];
const STALE_WA_BUILDS = {
  '2.3000.1023223821': true
};

function sanitizeSessionId(raw) {
  let s = String(raw || 'default').trim();
  s = s.replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 40);
  return s || 'default';
}

function resolveSessionId(req) {
  const fromQuery = req.query && req.query.session;
  const fromBody = req.body && req.body.session;
  const fromHeader = req.headers['x-wa-session'];
  return sanitizeSessionId(fromQuery || fromBody || fromHeader || 'default');
}

function ensureDir(dir) {
  if (!fs.existsSync(dir)) fs.mkdirSync(dir, { recursive: true });
}

function listAuthFiles(dir) {
  if (!fs.existsSync(dir)) return [];
  try {
    return fs.readdirSync(dir).filter(function (name) {
      if (name === 'sessions') return false;
      try {
        return fs.statSync(path.join(dir, name)).isFile();
      } catch (e) {
        return false;
      }
    });
  } catch (e) {
    return [];
  }
}

function copyAuthFiles(fromDir, toDir) {
  ensureDir(toDir);
  listAuthFiles(fromDir).forEach(function (name) {
    const src = path.join(fromDir, name);
    const dst = path.join(toDir, name);
    if (!fs.existsSync(dst)) {
      try {
        fs.copyFileSync(src, dst);
      } catch (e) {}
    }
  });
}

function legacySessionName() {
  return String(process.env.WA_LEGACY_SESSION || '').trim().replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 40);
}

function resolveAuthDir(sessionId) {
  ensureDir(SESSIONS_DIR);
  const sessionDir = path.join(SESSIONS_DIR, sessionId);
  ensureDir(sessionDir);
  const legacyName = legacySessionName();
  const inheritLegacy = legacyName ? (sessionId === legacyName) : (sessionId === 'default');
  if (inheritLegacy) {
    const legacyFiles = listAuthFiles(AUTH_DIR);
    const sessionFiles = listAuthFiles(sessionDir);
    if (sessionFiles.length === 0 && legacyFiles.length > 0) {
      copyAuthFiles(AUTH_DIR, sessionDir);
    }
  }
  if (sessionId === 'default' && !legacyName && listAuthFiles(sessionDir).length === 0 && listAuthFiles(AUTH_DIR).length > 0) {
    return AUTH_DIR;
  }
  return sessionDir;
}

function versionKey(v) {
  return Array.isArray(v) ? v.join('.') : '';
}

function isUsableVersion(v) {
  if (!v || !Array.isArray(v) || v.length !== 3) return false;
  if (STALE_WA_BUILDS[versionKey(v)]) return false;
  return true;
}

function makeTlsAgent() {
  return new https.Agent({
    keepAlive: true,
    rejectUnauthorized: !useInsecureTls
  });
}

async function resolveWaVersion() {
  if (process.env.WA_VERSION) {
    const parts = String(process.env.WA_VERSION).split(',').map(function (x) { return parseInt(x.trim(), 10); });
    if (parts.length === 3 && parts.every(function (n) { return !isNaN(n); })) {
      console.log('WA version (env):', parts.join('.'));
      return parts;
    }
  }

  try {
    if (typeof fetchLatestWaWebVersion === 'function') {
      const r = await fetchLatestWaWebVersion();
      if (r && isUsableVersion(r.version)) {
        console.log('WA version (web):', r.version.join('.'));
        return r.version;
      }
    }
  } catch (e) {
    console.log('fetchLatestWaWebVersion failed:', e && e.message ? e.message : e);
  }

  try {
    if (typeof fetchLatestBaileysVersion === 'function') {
      const r = await fetchLatestBaileysVersion();
      if (r && isUsableVersion(r.version)) {
        console.log('WA version (baileys):', r.version.join('.'), r.isLatest === false ? '(local/cache)' : '');
        return r.version;
      }
      if (r && r.version && STALE_WA_BUILDS[versionKey(r.version)]) {
        console.log('WA version (baileys stale):', r.version.join('.'), '— skipping');
      }
    }
  } catch (e) {
    console.log('fetchLatestBaileysVersion failed:', e && e.message ? e.message : e);
  }

  console.log('WA version (fallback):', FALLBACK_WA_VERSION.join('.'));
  return FALLBACK_WA_VERSION;
}

function normalizePhone(phone) {
  let p = String(phone || '').replace(/\D+/g, '');
  if (p.startsWith('07') && p.length === 11) p = '964' + p.slice(1);
  if (p.startsWith('7') && p.length === 10) p = '964' + p;
  if (p.startsWith('9640')) p = '964' + p.slice(4);
  return p;
}

function slimSendResult(result) {
  const key = result && result.key ? result.key : {};
  return {
    id: key.id || null,
    remoteJid: key.remoteJid || null,
    fromMe: !!key.fromMe
  };
}

function createWaSession(sessionId) {
  const authDir = resolveAuthDir(sessionId);
  const knownWaFile = path.join(authDir, 'known-wa.json');
  const knownWa = Object.create(null);

  try {
    if (fs.existsSync(knownWaFile)) {
      const saved = JSON.parse(fs.readFileSync(knownWaFile, 'utf8'));
      if (saved && typeof saved === 'object') {
        Object.keys(saved).forEach(function (k) { knownWa[k] = saved[k]; });
      }
    }
  } catch (e) {}

  function rememberWa(phone, jid) {
    knownWa[phone] = { jid: jid, at: Date.now() };
    try {
      fs.writeFileSync(knownWaFile, JSON.stringify(knownWa));
    } catch (e) {}
  }

  let sock = null;
  const recentMsgs = new Map();
  function cacheSentMessage(result) {
    if (!result || !result.key || !result.key.id || !result.message) return;
    recentMsgs.set(String(result.key.id), result.message);
    if (recentMsgs.size > 400) {
      const first = recentMsgs.keys().next().value;
      recentMsgs.delete(first);
    }
  }
  let ready = false;
  let lastQr = null;
  let lastQrDataUrl = null;
  let connectedPhone = null;
  let starting = false;
  let ignoreReconnect = false;
  let failCount = 0;
  let reconnectTimer = null;
  let lastStatusMsg = 'starting';
  let lastQrAt = 0;
  let qrHoldUntil = 0;
  let pairingQuietUntil = 0;
  let lastWipeAt = 0;
  let savedLogin = false;
  let qrWhileSaved = 0;
  let sendChain = Promise.resolve();

  function log(msg) {
    console.log('[' + sessionId + ']', msg);
  }

  function ensureAuthDir() {
    ensureDir(authDir);
  }

  function wipeAuthDir() {
    try {
      ensureAuthDir();
      const files = fs.readdirSync(authDir);
      for (let i = 0; i < files.length; i++) {
        try { fs.unlinkSync(path.join(authDir, files[i])); } catch (e) {}
      }
    } catch (e) {
      console.error('[' + sessionId + '] wipeAuthDir', e);
    }
  }

  function clearReconnectTimer() {
    if (reconnectTimer) {
      clearTimeout(reconnectTimer);
      reconnectTimer = null;
    }
  }

  function scheduleReconnect(ms, wipeFirst) {
    clearReconnectTimer();
    reconnectTimer = setTimeout(function () {
      reconnectTimer = null;
      if (wipeFirst) {
        log('Wiping session and starting fresh...');
        wipeAuthDir();
        failCount = 0;
      }
      startSocket().catch(console.error);
    }, ms);
  }

  async function startSocket() {
    if (starting) return;
    starting = true;
    ready = false;
    connectedPhone = null;
    lastStatusMsg = 'connecting';

    try {
      if (sock) {
        try { sock.ev.removeAllListeners('connection.update'); } catch (e) {}
        try { sock.ev.removeAllListeners('creds.update'); } catch (e) {}
        try { sock.end(undefined); } catch (e) {}
        sock = null;
      }

      ensureAuthDir();
      const { state, saveCreds } = await useMultiFileAuthState(authDir);
      savedLogin = !!(state.creds && state.creds.registered);
      const version = await resolveWaVersion();

      const sockOpts = {
        auth: state,
        logger: pino({ level: 'silent' }),
        printQRInTerminal: false,
        syncFullHistory: false,
        markOnlineOnConnect: false,
        generateHighQualityLinkPreview: false,
        getMessage: async function (key) {
          if (!key || !key.id) return undefined;
          return recentMsgs.get(String(key.id));
        },
        connectTimeoutMs: 60000,
        keepAliveIntervalMs: 20000,
        // اسم الجهاز الظاهر بالموبايل — Desktop أوضح من Chrome عشوائي
        browser: Browsers && Browsers.ubuntu
          ? Browsers.ubuntu('Desktop')
          : ['Ubuntu', 'Desktop', '22.04.4'],
        agent: makeTlsAgent(),
        fetchAgent: makeTlsAgent()
      };
      if (version) {
        sockOpts.version = version;
      }

      sock = makeWASocket(sockOpts);

      sock.ev.on('groups.upsert', function (groups) { mergeGroups(groups); });
      sock.ev.on('groups.update', function (groups) { mergeGroups(groups); });

      sock.ev.on('creds.update', function () {
        saveCreds();
        savedLogin = !!(state.creds && state.creds.registered);
      });

      sock.ev.on('connection.update', async (update) => {
        const { connection, lastDisconnect, qr } = update;

        if (qr) {
          const now = Date.now();
          // جلسة مسجّلة فعلاً: لا تعرض QR أثناء إعادة الاتصال
          if (savedLogin) {
            qrWhileSaved += 1;
            lastQr = null;
            lastQrDataUrl = null;
            lastQrAt = 0;
            lastStatusMsg = 'reconnecting';
            log('QR ignored — saved login stays (try ' + qrWhileSaved + ')');
            if (!reconnectTimer) {
              scheduleReconnect(Math.min(30000, 2500 + qrWhileSaved * 1500), false);
            }
            return;
          }
          ready = false;
          lastQr = qr;
          lastQrAt = now;
          qrHoldUntil = now + QR_TTL_MS;
          pairingQuietUntil = now + QR_TTL_MS;
          lastStatusMsg = 'qr_ready';
          lastQrDataUrl = null;
          try {
            lastQrDataUrl = await QRCode.toDataURL(qr, { width: 360, margin: 2 });
          } catch (e) {
            lastQrDataUrl = null;
          }
          log('QR ready — scan in WhatsApp');
          qrcodeTerminal.generate(qr, { small: true });
        }

        if (connection === 'open') {
          ready = true;
          savedLogin = true;
          qrWhileSaved = 0;
          lastQr = null;
          lastQrDataUrl = null;
          lastQrAt = 0;
          qrHoldUntil = 0;
          pairingQuietUntil = 0;
          ignoreReconnect = false;
          failCount = 0;
          lastStatusMsg = 'connected';
          try {
            connectedPhone = sock.user && sock.user.id ? String(sock.user.id).split(':')[0] : null;
          } catch (e) {
            connectedPhone = null;
          }
          log('WhatsApp connected. ' + (connectedPhone || ''));
        }

        if (connection === 'close') {
          ready = false;
          connectedPhone = null;
          const err = lastDisconnect && lastDisconnect.error ? lastDisconnect.error : null;
          const code = (err && err.output && err.output.statusCode) || 0;
          const errMsg = err && err.message ? String(err.message) : '';
          const loggedOut = code === DisconnectReason.loggedOut;
          const badSession = code === DisconnectReason.badSession || code === 500;
          const certExpired = /certificate has expired/i.test(errMsg);
          lastStatusMsg = certExpired ? 'cert_expired' : ('closed_' + code);
          log('Connection closed. code=' + code + ' ' + (errMsg || ''));

          if (ignoreReconnect || loggedOut) {
            if (loggedOut) {
              savedLogin = false;
              qrWhileSaved = 0;
              wipeAuthDir();
              log('Logged out from the phone. Waiting for a new QR.');
            }
            return;
          }
          if (savedLogin) {
            lastQr = null;
            lastQrDataUrl = null;
            lastQrAt = 0;
            lastStatusMsg = 'reconnecting';
            failCount += 1;
            scheduleReconnect(Math.min(45000, 4000 * failCount), false);
            return;
          }

          if (code === 515 || code === DisconnectReason.restartRequired) {
            failCount = 0;
            scheduleReconnect(3000, false);
            return;
          }

          if (code === 405) {
            failCount = 0;
            scheduleReconnect(5000, false);
            return;
          }

          if (certExpired || badSession) {
            if (!useInsecureTls) {
              useInsecureTls = true;
              log('Cert/TLS error — enabling insecure TLS agent.');
              failCount = 0;
              lastStatusMsg = 'tls_retry';
              scheduleReconnect(4000, false);
              return;
            }
            // لا تمسح الجلسة بسرعة — أعد الاتصال عدة مرات أولاً
            failCount += 1;
            if (failCount < 10 && listAuthFiles(authDir).length > 0) {
              lastStatusMsg = badSession ? 'reconnecting' : 'cert_expired';
              log('Session error — keep auth, reconnect try ' + failCount);
              scheduleReconnect(Math.min(120000, 8000 * failCount), false);
              return;
            }
            const nowWipe = Date.now();
            const canWipe = (nowWipe - lastWipeAt) > 30 * 60 * 1000;
            if (canWipe && failCount >= 10) {
              lastWipeAt = nowWipe;
              wipeAuthDir();
              savedLogin = false;
              lastQr = null;
              lastQrDataUrl = null;
              lastQrAt = 0;
              qrHoldUntil = 0;
              pairingQuietUntil = 0;
              failCount = 0;
              lastStatusMsg = 'cert_expired';
              scheduleReconnect(20000, false);
              return;
            }
            lastStatusMsg = 'cert_expired';
            scheduleReconnect(Math.min(300000, 45000 * Math.max(1, failCount)), false);
            return;
          }

          const nowClose = Date.now();
          if (pairingQuietUntil > nowClose || qrHoldUntil > nowClose) {
            const waitHold = Math.max(pairingQuietUntil, qrHoldUntil) - nowClose + 3000;
            scheduleReconnect(waitHold, false);
            return;
          }

          failCount += 1;
          let waitMs = Math.min(60000, 8000 * failCount);
          if (code === 408 || code === 428 || code === 440) {
            waitMs = Math.min(90000, 12000 * failCount);
          }
          scheduleReconnect(waitMs, false);
        }
      });
    } catch (e) {
      console.error('[' + sessionId + '] startSocket error', e);
      lastStatusMsg = 'error';
      scheduleReconnect(20000, false);
    } finally {
      starting = false;
    }
  }

  async function hardLogout() {
    ignoreReconnect = true;
    clearReconnectTimer();
    ready = false;
    lastQr = null;
    lastQrDataUrl = null;
    lastQrAt = 0;
    qrHoldUntil = 0;
    pairingQuietUntil = Date.now() + 20000;
    connectedPhone = null;
    failCount = 0;
    savedLogin = false;
    qrWhileSaved = 0;
    lastStatusMsg = 'logout_cooldown';

    if (sock) {
      try { await sock.logout(); } catch (e) {}
      try { sock.end(undefined); } catch (e) {}
      sock = null;
    }
    wipeAuthDir();
    ensureAuthDir();

    setTimeout(function () {
      ignoreReconnect = false;
      startSocket().catch(console.error);
    }, 12000);

    return { success: true, message: 'Logged out. Wait ~12s for new QR...' };
  }

  async function resolveRecipientJid(normalized) {
    const pnJid = normalized + '@s.whatsapp.net';
    let info;
    try {
      info = await Promise.race([
        sock.onWhatsApp(normalized),
        new Promise(function (_, reject) {
          setTimeout(function () { reject(new Error('onWhatsApp timeout')); }, 8000);
        })
      ]);
    } catch (e) {
      const err = new Error('Could not verify the number on WhatsApp');
      err.code = 'no_ack';
      throw err;
    }
    if (!Array.isArray(info) || !info[0] || info[0].exists !== true) {
      const err = new Error('Number not on WhatsApp: ' + normalized);
      err.code = 'no_whatsapp';
      throw err;
    }
    let jid = info[0].jid ? String(info[0].jid) : pnJid;
    if (info[0].lid) {
      let lid = String(info[0].lid);
      if (lid.indexOf('@') === -1) lid = lid + '@lid';
      jid = lid;
    } else if (sock.signalRepository && sock.signalRepository.lidMapping && typeof sock.signalRepository.lidMapping.getLIDForPN === 'function') {
      try {
        const lid = await sock.signalRepository.lidMapping.getLIDForPN(jid);
        if (lid) jid = String(lid);
      } catch (e2) {}
    }
    return { jid: jid, pnJid: pnJid };
  }

  async function deliverConfirmed(jid, message) {
    const seen = Object.create(null);
    function note(id, status) {
      if (!id || typeof status !== 'number') return;
      if (seen[id] === undefined || status > seen[id] || status === 0) seen[id] = status;
    }
    function onUpdate(updates) {
      if (!Array.isArray(updates)) return;
      for (let i = 0; i < updates.length; i++) {
        const u = updates[i];
        if (!u || !u.key || !u.key.id || !u.update) continue;
        if (typeof u.update.status === 'number') note(u.key.id, u.update.status);
      }
    }
    function onReceipt(updates) {
      if (!Array.isArray(updates)) return;
      for (let i = 0; i < updates.length; i++) {
        const u = updates[i];
        if (u && u.key && u.key.id) note(u.key.id, 3);
      }
    }
    sock.ev.on('messages.update', onUpdate);
    sock.ev.on('message-receipt.update', onReceipt);
    const detach = function () {
      try { sock.ev.removeListener('messages.update', onUpdate); } catch (e) {}
      try { sock.ev.removeListener('message-receipt.update', onReceipt); } catch (e) {}
    };
    async function confirmSend(result) {
      const id = result && result.key && result.key.id ? String(result.key.id) : '';
      if (!id) {
        const err = new Error('WhatsApp did not confirm the message');
        err.code = 'no_ack';
        throw err;
      }
      const immediate = typeof result.status === 'number' ? result.status : -1;
      if (immediate === 0 || seen[id] === 0) {
        const err = new Error('WhatsApp rejected the message');
        err.code = 'send_rejected';
        throw err;
      }
      if (immediate >= 2 || (typeof seen[id] === 'number' && seen[id] >= 2)) {
        result.ackStatus = immediate >= 2 ? immediate : seen[id];
        return result;
      }
      const status = await new Promise(function (resolve, reject) {
        let finished = false;
        function done(fn, value) {
          if (finished) return;
          finished = true;
          clearTimeout(timer);
          try { sock.ev.removeListener('messages.update', watch); } catch (e) {}
          try { sock.ev.removeListener('message-receipt.update', watch); } catch (e) {}
          fn(value);
        }
        function watch() {
          if (seen[id] === 0) {
            const err = new Error('WhatsApp rejected the message');
            err.code = 'send_rejected';
            done(reject, err);
          } else if (typeof seen[id] === 'number' && seen[id] >= 2) {
            done(resolve, seen[id]);
          }
        }
        const timer = setTimeout(function () {
          if (seen[id] === 0) {
            const err = new Error('WhatsApp rejected the message');
            err.code = 'send_rejected';
            done(reject, err);
            return;
          }
          done(resolve, typeof seen[id] === 'number' ? seen[id] : 1);
        }, 3000);
        sock.ev.on('messages.update', watch);
        sock.ev.on('message-receipt.update', watch);
        watch();
      });
      result.ackStatus = status;
      return result;
    }
    try {
      let payload = message;
      if (payload == null) payload = { text: '' };
      if (typeof payload === 'string' || typeof payload === 'number') {
        payload = { text: String(payload) };
      } else if (typeof payload !== 'object' || Array.isArray(payload)) {
        payload = { text: String(payload) };
      }
      const waitMs = payload.image ? 45000 : 20000;
      try {
        if (typeof sock.presenceSubscribe === 'function') {
          await sock.presenceSubscribe(jid);
        }
      } catch (eSub) {}
      const result = await sock.sendMessage(jid, payload, { timeoutMs: waitMs });
      cacheSentMessage(result);
      return await confirmSend(result);
    } finally {
      detach();
    }
  }

  function groupsCachePath() {
    return '/tmp/isp_wa_groups_' + sessionId + '.json';
  }

  function readGroupsCache() {
    try {
      const data = JSON.parse(fs.readFileSync(groupsCachePath(), 'utf8'));
      if (data && Array.isArray(data.groups) && data.groups.length) return data.groups;
    } catch (e) {}
    return null;
  }

  function writeGroupsCache(groups) {
    try {
      fs.writeFileSync(groupsCachePath(), JSON.stringify({ at: Date.now(), groups: groups }));
      fs.chmodSync(groupsCachePath(), 438);
    } catch (e) {}
  }

  function mergeGroups(incoming) {
    if (!incoming || !incoming.length) return;
    const map = Object.create(null);
    const current = readGroupsCache() || [];
    current.forEach(function (g) {
      if (g && g.id) map[g.id] = g;
    });
    incoming.forEach(function (g) {
      if (!g) return;
      const id = g.id || g.jid;
      if (!id) return;
      const prev = map[id];
      const name = g.subject || g.name || (prev && prev.name) || id;
      map[id] = { id: id, name: name };
    });
    const out = Object.keys(map).map(function (id) { return map[id]; });
    out.sort(function (a, b) { return String(a.name).localeCompare(String(b.name)); });
    writeGroupsCache(out);
  }

  async function listGroups() {
    if (!sock || !ready) {
      const cached = readGroupsCache();
      if (cached) return { groups: cached, cached: true };
      const err = new Error('WhatsApp not ready. Scan QR first.');
      err.code = 'not_ready';
      throw err;
    }
    try {
      const all = await sock.groupFetchAllParticipating();
      const out = [];
      Object.keys(all || {}).forEach(function (id) {
        const g = all[id] || {};
        out.push({ id: id, name: g.subject || id });
      });
      out.sort(function (a, b) {
        return String(a.name).localeCompare(String(b.name));
      });
      if (out.length) writeGroupsCache(out);
      return { groups: out, cached: false };
    } catch (e) {
      const cached = readGroupsCache();
      const msg = (e && e.message) ? e.message : String(e);
      if (cached && /rate-overlimit|not ready|timed out/i.test(msg)) {
        return { groups: cached, cached: true };
      }
      throw e;
    }
  }

  async function sendText(phone, message) {
    const rawJid = String(phone || '').trim();
    if (/@g\.us$/i.test(rawJid)) {
      if (!sock || !ready) throw new Error('WhatsApp not ready. Scan QR first.');
      await delay(SEND_DELAY_MS);
      return deliverConfirmed(rawJid, message);
    }
    if (!sock || !ready) throw new Error('WhatsApp not ready. Scan QR first.');
    const normalized = normalizePhone(phone);
    if (!normalized || normalized.length < 10) {
      const err = new Error('Invalid phone number');
      err.code = 'bad_phone';
      throw err;
    }
    const target = await resolveRecipientJid(normalized);
    await delay(SEND_DELAY_MS);
    try {
      const result = await deliverConfirmed(target.jid, message);
      rememberWa(normalized, target.jid);
      return result;
    } catch (e) {
      const msg = (e && e.message) ? e.message : String(e);
      if (/not on WhatsApp/i.test(msg) || (e && e.code === 'no_whatsapp')) {
        const err = new Error('Number not on WhatsApp: ' + normalized);
        err.code = 'no_whatsapp';
        throw err;
      }
      if (target.jid !== target.pnJid && (!e || e.code !== 'no_ack')) {
        const result2 = await deliverConfirmed(target.pnJid, message);
        rememberWa(normalized, target.pnJid);
        return result2;
      }
      console.error('[' + sessionId + '] send fail', normalized, target.jid, msg);
      throw e;
    }
  }

  function sendTextQueued(phone, message) {
    const run = sendChain.then(
      function () { return sendText(phone, message); },
      function () { return sendText(phone, message); }
    );
    sendChain = run.then(function () {}, function () {});
    return run;
  }

  function sendImageQueued(phone, imageBuf, caption) {
    const content = {
      image: imageBuf,
      caption: caption != null ? String(caption) : ''
    };
    return sendTextQueued(phone, content);
  }

  async function checkNumber(phone) {
    if (!sock || !ready) {
      const err = new Error('WhatsApp not ready. Scan QR first.');
      err.code = 'not_ready';
      throw err;
    }
    const normalized = normalizePhone(phone);
    if (!normalized || normalized.length < 10) {
      const err = new Error('Invalid phone number');
      err.code = 'bad_phone';
      throw err;
    }
    try {
      const target = await resolveRecipientJid(normalized);
      rememberWa(normalized, target.jid);
      return {
        success: true,
        exists: true,
        phone: normalized,
        jid: target.jid,
        session: sessionId
      };
    } catch (e) {
      if (e && e.code === 'no_whatsapp') {
        return {
          success: true,
          exists: false,
          phone: normalized,
          code: 'no_whatsapp',
          session: sessionId
        };
      }
      throw e;
    }
  }

  function qrAgeMs() {
    return lastQrAt > 0 ? (Date.now() - lastQrAt) : 0;
  }

  function qrLeftMs() {
    if (!lastQr) return 0;
    return Math.max(0, QR_TTL_MS - qrAgeMs());
  }

  function getStatus() {
    const age = qrAgeMs();
    const left = qrLeftMs();
    const fresh = !savedLogin && left > 0;
    return {
      success: true,
      session: sessionId,
      ready: ready,
      has_qr: fresh,
      phone: connectedPhone,
      status: (savedLogin && !ready) ? 'reconnecting' : (fresh ? 'qr_ready' : lastStatusMsg),
      registered: !!savedLogin,
      qr_age_ms: age,
      qr_left_ms: left,
      qr_ttl_ms: QR_TTL_MS,
      tls_insecure: !!useInsecureTls
    };
  }

  async function getQr() {
    if (ready) {
      return { success: true, session: sessionId, ready: true, phone: connectedPhone, qr_data_url: null, registered: true, qr_age_ms: 0 };
    }
    if (savedLogin) {
      return {
        success: true,
        session: sessionId,
        ready: false,
        qr_data_url: null,
        registered: true,
        status: 'reconnecting',
        qr_age_ms: 0
      };
    }
    const age = qrAgeMs();
    const left = qrLeftMs();
    if (!lastQr || left <= 0) {
      if (lastQr) {
        lastQr = null;
        lastQrDataUrl = null;
        lastStatusMsg = 'qr_wait';
        log('QR expired after ' + QR_TTL_MS + 'ms — waiting for the next picture');
      }
      if (!starting && !reconnectTimer && lastQrAt > 0 && (Date.now() - lastQrAt) > (QR_TTL_MS + 8000)) {
        log('No fresh QR — requesting a new picture');
        scheduleReconnect(400, false);
      }
      return {
        success: true,
        session: sessionId,
        ready: false,
        qr_data_url: null,
        registered: false,
        status: 'qr_wait',
        qr_age_ms: age,
        qr_left_ms: 0,
        qr_ttl_ms: QR_TTL_MS
      };
    }
    let dataUrl = lastQrDataUrl;
    if (!dataUrl) {
      dataUrl = await QRCode.toDataURL(lastQr, { width: 360, margin: 2 });
      lastQrDataUrl = dataUrl;
    }
    return {
      success: true,
      session: sessionId,
      ready: false,
      qr_data_url: dataUrl,
      registered: false,
      status: 'qr_ready',
      qr_age_ms: age,
      qr_left_ms: left,
      qr_ttl_ms: QR_TTL_MS
    };
  }

  function renderLinkPage() {
    const img = lastQrDataUrl
      ? '<img src="' + lastQrDataUrl + '" style="width:320px;height:320px;background:#fff;padding:12px;border-radius:12px">'
      : '<div style="padding:40px;border:2px dashed #999;border-radius:12px">بانتظار QR... حدّث الصفحة بعد ثواني<br><small>' + lastStatusMsg + '</small></div>';
    const phone = connectedPhone ? ('<p style="color:green">متصل: ' + connectedPhone + '</p>') : '';
    return (
      '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">' +
      '<meta http-equiv="refresh" content="20">' +
      '<title>WhatsApp QR — ' + sessionId + '</title>' +
      '<style>body{font-family:Tahoma,Arial;display:grid;place-items:center;min-height:100vh;background:#eef2f6;margin:0}' +
      '.box{background:#fff;padding:24px;border-radius:16px;box-shadow:0 8px 24px rgba(0,0,0,.08);text-align:center}</style></head><body>' +
      '<div class="box"><h2>امسح QR من واتساب</h2><p><small>session: ' + sessionId + '</small></p>' + phone + img +
      '<p>الأجهزة المرتبطة ← ربط جهاز</p></div></body></html>'
    );
  }

  return {
    sessionId: sessionId,
    authDir: authDir,
    startSocket: startSocket,
    hardLogout: hardLogout,
    sendTextQueued: sendTextQueued,
    sendImageQueued: sendImageQueued,
    listGroups: listGroups,
    checkNumber: checkNumber,
    getStatus: getStatus,
    getQr: getQr,
    renderLinkPage: renderLinkPage
  };
}

const sessions = Object.create(null);

function getOrCreateSession(sessionId) {
  const id = sanitizeSessionId(sessionId);
  if (!sessions[id]) {
    sessions[id] = createWaSession(id);
    sessions[id].startSocket().catch(console.error);
  }
  return sessions[id];
}

const app = express();
app.use(express.json({ limit: '4mb' }));
app.use(function (req, res, next) {
  res.header('Access-Control-Allow-Origin', '*');
  res.header('Access-Control-Allow-Headers', 'Content-Type, X-Api-Key, X-Wa-Session');
  res.header('Access-Control-Allow-Methods', 'GET,POST,OPTIONS');
  if (req.method === 'OPTIONS') return res.sendStatus(204);
  next();
});

function checkKey(req, res, next) {
  const key = req.headers['x-api-key'] || (req.query && req.query.key);
  if (key !== API_KEY) return res.status(403).json({ success: false, error: 'Forbidden' });
  next();
}

function attachSession(req, res, next) {
  req.waSessionId = resolveSessionId(req);
  req.waSession = getOrCreateSession(req.waSessionId);
  next();
}

app.get('/status', checkKey, attachSession, (req, res) => {
  res.json(req.waSession.getStatus());
});

app.get('/qr', checkKey, attachSession, async (req, res) => {
  try {
    res.json(await req.waSession.getQr());
  } catch (err) {
    res.status(500).json({ success: false, error: err.message || String(err) });
  }
});

app.get('/link', checkKey, attachSession, (req, res) => {
  res.setHeader('Content-Type', 'text/html; charset=utf-8');
  res.end(req.waSession.renderLinkPage());
});

async function logoutHandler(req, res) {
  res.json({ success: true, session: req.waSessionId, message: 'Logged out. Waiting for new QR...' });
  setImmediate(function () {
    req.waSession.hardLogout().catch(console.error);
  });
}
app.post('/logout', checkKey, attachSession, logoutHandler);
app.get('/logout', checkKey, attachSession, logoutHandler);

app.get('/groups', checkKey, attachSession, async (req, res) => {
  try {
    const result = await req.waSession.listGroups();
    const groups = Array.isArray(result) ? result : (result && result.groups ? result.groups : []);
    const cached = !!(result && result.cached);
    res.json({ success: true, session: req.waSessionId, groups: groups, cached: cached });
  } catch (err) {
    const msg = (err && err.message) ? err.message : String(err);
    res.status(500).json({ success: false, error: msg, session: req.waSessionId });
  }
});

app.post('/send', checkKey, attachSession, async (req, res) => {
  try {
    const body = req.body || {};
    if (!body.phone) {
      return res.status(400).json({ success: false, error: 'phone required' });
    }
    let result;
    if (body.image_b64) {
      const raw = String(body.image_b64).replace(/^data:image\/\w+;base64,/, '');
      const buf = Buffer.from(raw, 'base64');
      if (!buf.length) {
        return res.status(400).json({ success: false, error: 'invalid image_b64' });
      }
      const caption = body.caption != null ? body.caption : (body.message != null ? body.message : '');
      result = await req.waSession.sendImageQueued(body.phone, buf, caption);
    } else {
      if (body.message == null || body.message === '') {
        return res.status(400).json({ success: false, error: 'phone and message required' });
      }
      result = await req.waSession.sendTextQueued(body.phone, body.message);
    }
    res.json({ success: true, acked: true, session: req.waSessionId, result: slimSendResult(result) });
  } catch (err) {
    const msg = (err && err.message) ? err.message : String(err);
    console.error('POST /send [' + req.waSessionId + ']', msg);
    const payload = { success: false, error: msg, session: req.waSessionId };
    if ((err && err.code === 'no_whatsapp') || /not on WhatsApp/i.test(msg)) {
      payload.code = 'no_whatsapp';
    }
    res.status(500).json(payload);
  }
});

async function checkHandler(req, res) {
  try {
    const body = req.body || {};
    const phone = (req.query && req.query.phone) || body.phone || '';
    if (!phone) {
      return res.status(400).json({ success: false, error: 'phone required', session: req.waSessionId });
    }
    const result = await req.waSession.checkNumber(phone);
    res.json(result);
  } catch (err) {
    const msg = (err && err.message) ? err.message : String(err);
    const code = (err && err.code) ? String(err.code) : '';
    console.error('CHECK [' + req.waSessionId + ']', msg);
    const payload = { success: false, error: msg, session: req.waSessionId };
    if (code) payload.code = code;
    const http = (code === 'not_ready' || code === 'bad_phone') ? 400 : 500;
    res.status(http).json(payload);
  }
}
app.get('/check', checkKey, attachSession, checkHandler);
app.post('/check', checkKey, attachSession, checkHandler);

loadBaileys().then(function () {
  app.listen(PORT, HOST, () => {
    console.log('WhatsApp gateway on http://' + HOST + ':' + PORT);
    console.log('Multi-session: pass ?session=id (default: default)');
    getOrCreateSession('default');
  });
}).catch(function (err) {
  console.error(err);
  process.exit(1);
});
