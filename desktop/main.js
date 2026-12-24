'use strict';

const {
  app,
  BrowserWindow,
  session,
  ipcMain,
  Menu,
  shell,
  dialog,
  safeStorage,
} = require('electron');
const path = require('path');
const fs = require('fs');
const { EncryptedCache } = require('./cache');

let mainWin = null;
let cache = null;
let cfg = null;
const SESSION_PARTITION = 'persist:albawaba';

function loadConfig() {
  const defPath = path.join(__dirname, 'config.default.json');
  const userPath = path.join(app.getPath('userData'), 'config.json');
  let base = {};
  try {
    base = JSON.parse(fs.readFileSync(defPath, 'utf8'));
  } catch (e) {
    base = { portalUrl: 'https://admin.isp-wifi.com:89/albawaba/' };
  }
  try {
    if (fs.existsSync(userPath)) {
      const user = JSON.parse(fs.readFileSync(userPath, 'utf8'));
      base = Object.assign({}, base, user);
    }
  } catch (e) {}
  if (!Array.isArray(base.allowedHosts)) base.allowedHosts = ['admin.isp-wifi.com'];
  if (!base.cacheTtlSeconds) {
    base.cacheTtlSeconds = { static: 86400, api: 120, html: 0 };
  }
  if (!Array.isArray(base.cacheApiPathHints)) {
    base.cacheApiPathHints = ['/tick.php', 'ajax=live_online', 'ajax=dash', 'ajax=profiles'];
  }
  return base;
}

function hostAllowed(hostname) {
  const h = String(hostname || '').toLowerCase();
  if (!h) return false;
  return (cfg.allowedHosts || []).some(function (a) {
    const x = String(a || '').toLowerCase();
    return h === x || h.endsWith('.' + x);
  });
}

function urlKind(url) {
  const low = String(url || '').toLowerCase();
  if (/\.(css|js|mjs|png|jpe?g|gif|webp|svg|woff2?|ttf|ico|map)(\?|$)/i.test(low)) {
    return 'static';
  }
  const hints = cfg.cacheApiPathHints || [];
  for (let i = 0; i < hints.length; i++) {
    if (low.indexOf(String(hints[i]).toLowerCase()) >= 0) return 'api';
  }
  if (/[?&]ajax=/i.test(low) || /\/tick\.php/i.test(low)) return 'api';
  return 'other';
}

function ttlFor(kind) {
  const t = cfg.cacheTtlSeconds || {};
  if (kind === 'static') return Number(t.static || 0);
  if (kind === 'api') return Number(t.api || 0);
  return 0;
}

function shouldCache(kind, method) {
  if (String(method || 'GET').toUpperCase() !== 'GET') return false;
  return ttlFor(kind) > 0 && (kind === 'static' || kind === 'api');
}

function createWindow() {
  const iconPath = path.join(__dirname, 'assets', 'icon.ico');
  mainWin = new BrowserWindow({
    title: 'AL BAWABA',
    width: (cfg.window && cfg.window.width) || 1360,
    height: (cfg.window && cfg.window.height) || 860,
    minWidth: (cfg.window && cfg.window.minWidth) || 980,
    minHeight: (cfg.window && cfg.window.minHeight) || 640,
    show: false,
    autoHideMenuBar: true,
    icon: fs.existsSync(iconPath) ? iconPath : undefined,
    webPreferences: {
      preload: path.join(__dirname, 'preload.js'),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      webviewTag: false,
      allowRunningInsecureContent: false,
      spellcheck: false,
      // جلسة ثابتة للكوكيز (تسجيل الدخول)
      partition: SESSION_PARTITION,
    },
  });

  mainWin.once('ready-to-show', function () {
    mainWin.show();
  });

  mainWin.webContents.setWindowOpenHandler(function (details) {
    try {
      const u = new URL(details.url);
      if (hostAllowed(u.hostname)) return { action: 'allow' };
    } catch (e) {}
    shell.openExternal(details.url).catch(function () {});
    return { action: 'deny' };
  });

  mainWin.webContents.on('will-navigate', function (e, url) {
    try {
      const u = new URL(url);
      if (!hostAllowed(u.hostname)) {
        e.preventDefault();
        shell.openExternal(url).catch(function () {});
      }
    } catch (err) {
      e.preventDefault();
    }
  });

  mainWin.loadURL(cfg.portalUrl);
}

function currentPortalUrl() {
  if (!mainWin) return cfg.portalUrl;
  try {
    const url = mainWin.webContents.getURL();
    const u = new URL(url);
    if (hostAllowed(u.hostname)) return url;
  } catch (e) {}
  return cfg.portalUrl;
}

function refreshFromServer() {
  if (cache) cache.clear();
  if (!mainWin) return;
  const ses = mainWin.webContents.session;
  const stay = currentPortalUrl();
  Promise.resolve()
    .then(function () {
      return ses.clearCache();
    })
    .catch(function () {})
    .then(function () {
      mainWin.loadURL(stay);
    });
}

function buildMenu() {
  const template = [
    {
      label: 'AL BAWABA',
      submenu: [
        {
          label: 'تحديث من السيرفر (مسح الكاش المحلي)',
          accelerator: 'CmdOrCtrl+R',
          click: function () {
            refreshFromServer();
          },
        },
        {
          label: 'إعادة تحميل سريعة',
          accelerator: 'F5',
          click: function () {
            if (mainWin) mainWin.webContents.reload();
          },
        },
        { type: 'separator' },
        {
          label: 'حالة الكاش',
          click: function () {
            const s = cache ? cache.stats() : { entries: 0, bytes: 0 };
            const mb = (s.bytes / (1024 * 1024)).toFixed(2);
            dialog.showMessageBox(mainWin, {
              type: 'info',
              title: 'AL BAWABA',
              message:
                'عناصر مخزّنة: ' +
                s.entries +
                '\nالحجم: ' +
                mb +
                ' MB\nالتشفير: ' +
                (safeStorage.isEncryptionAvailable() ? 'مفتاح نظام التشغيل + AES' : 'AES بمفتاح محلي') +
                '\nالمطور: Rafat Mohammed\nrafat.wifi@gmail.com',
            });
          },
        },
        { type: 'separator' },
        { role: 'quit', label: 'خروج' },
      ],
    },
    {
      label: 'عرض',
      submenu: [
        { role: 'togglefullscreen', label: 'ملء الشاشة' },
        { role: 'resetZoom', label: 'حجم افتراضي' },
        { role: 'zoomIn', label: 'تكبير' },
        { role: 'zoomOut', label: 'تصغير' },
      ],
    },
  ];
  Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}

function chromeLikeUserAgent(ses) {
  const base = (ses && ses.getUserAgent ? ses.getUserAgent() : '') || '';
  // إزالة علامة Electron حتى لا تُرفض الجلسة/الدخول من بعض السيرفرات
  return base
    .replace(/\s*Electron\/[\d.]+\s*/g, ' ')
    .replace(/\s*al-bawaba-desktop\/[\d.]+\s*/gi, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function setupNetworking() {
  const ses = session.fromPartition(SESSION_PARTITION);

  try {
    ses.setUserAgent(chromeLikeUserAgent(ses));
  } catch (e) {}

  ses.setPermissionRequestHandler(function (_wc, _perm, cb) {
    cb(false);
  });
  ses.setPermissionCheckHandler(function () {
    return false;
  });

  // السماح فقط لمضيف البوابة — بدون اعتراض جسم الاستجابة (كان يكسر تسجيل الدخول)
  ses.webRequest.onBeforeRequest({ urls: ['https://*/*', 'http://*/*'] }, function (details, callback) {
    try {
      const u = new URL(details.url);
      if (!hostAllowed(u.hostname)) {
        callback({ cancel: true });
        return;
      }
    } catch (e) {
      callback({ cancel: true });
      return;
    }
    callback({});
  });
}

app.disableHardwareAcceleration();

const gotLock = app.requestSingleInstanceLock();
if (!gotLock) {
  app.quit();
} else {
  app.on('second-instance', function () {
    if (mainWin) {
      if (mainWin.isMinimized()) mainWin.restore();
      mainWin.focus();
    }
  });

  app.whenReady().then(function () {
    cfg = loadConfig();
    cache = new EncryptedCache();
    buildMenu();
    setupNetworking();

    ipcMain.handle('cache:refresh', function () {
      refreshFromServer();
      return { ok: true };
    });
    ipcMain.handle('cache:stats', function () {
      return cache ? cache.stats() : { entries: 0, bytes: 0 };
    });
    ipcMain.handle('app:config', function () {
      return {
        portalUrl: cfg.portalUrl,
        encryption: safeStorage.isEncryptionAvailable(),
      };
    });
    ipcMain.handle('app:openExternal', function (_e, url) {
      try {
        const u = new URL(String(url || ''));
        if (u.protocol === 'https:' || u.protocol === 'http:') {
          shell.openExternal(u.toString());
          return true;
        }
      } catch (e) {}
      return false;
    });

    createWindow();
  });

  app.on('window-all-closed', function () {
    if (process.platform !== 'darwin') app.quit();
  });
}
