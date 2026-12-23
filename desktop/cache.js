'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { safeStorage, app } = require('electron');

const ALGO = 'aes-256-gcm';
const MAX_ENTRY_BYTES = 1.5 * 1024 * 1024;
const MAX_CACHE_BYTES = 80 * 1024 * 1024;

function ensureDir(dir) {
  if (!fs.existsSync(dir)) {
    fs.mkdirSync(dir, { recursive: true });
  }
}

function sha256(s) {
  return crypto.createHash('sha256').update(String(s)).digest('hex');
}

class EncryptedCache {
  constructor() {
    this.root = path.join(app.getPath('userData'), 'secure-cache');
    this.metaPath = path.join(this.root, 'index.json');
    this.keyPath = path.join(this.root, 'key.bin');
    ensureDir(this.root);
    this.key = this.loadOrCreateKey();
    this.index = this.loadIndex();
  }

  loadOrCreateKey() {
    try {
      if (fs.existsSync(this.keyPath)) {
        const raw = fs.readFileSync(this.keyPath);
        if (safeStorage.isEncryptionAvailable()) {
          return safeStorage.decryptString(raw);
        }
        return raw.toString('utf8');
      }
    } catch (e) {}
    const key = crypto.randomBytes(32).toString('hex');
    try {
      const packed = safeStorage.isEncryptionAvailable()
        ? safeStorage.encryptString(key)
        : Buffer.from(key, 'utf8');
      fs.writeFileSync(this.keyPath, packed);
    } catch (e) {}
    return key;
  }

  keyBuf() {
    return Buffer.from(this.key.slice(0, 64), 'hex');
  }

  loadIndex() {
    try {
      if (fs.existsSync(this.metaPath)) {
        return JSON.parse(fs.readFileSync(this.metaPath, 'utf8'));
      }
    } catch (e) {}
    return { entries: {}, bytes: 0 };
  }

  saveIndex() {
    try {
      fs.writeFileSync(this.metaPath, JSON.stringify(this.index));
    } catch (e) {}
  }

  fileFor(url) {
    return path.join(this.root, sha256(url) + '.bin');
  }

  encrypt(buf) {
    const iv = crypto.randomBytes(12);
    const cipher = crypto.createCipheriv(ALGO, this.keyBuf(), iv);
    const enc = Buffer.concat([cipher.update(buf), cipher.final()]);
    const tag = cipher.getAuthTag();
    return Buffer.concat([iv, tag, enc]);
  }

  decrypt(blob) {
    const iv = blob.subarray(0, 12);
    const tag = blob.subarray(12, 28);
    const data = blob.subarray(28);
    const decipher = crypto.createDecipheriv(ALGO, this.keyBuf(), iv);
    decipher.setAuthTag(tag);
    return Buffer.concat([decipher.update(data), decipher.final()]);
  }

  pruneIfNeeded() {
    if ((this.index.bytes || 0) <= MAX_CACHE_BYTES) return;
    const rows = Object.keys(this.index.entries || {}).map((k) => ({
      k,
      at: this.index.entries[k].at || 0,
      size: this.index.entries[k].size || 0,
    }));
    rows.sort((a, b) => a.at - b.at);
    while ((this.index.bytes || 0) > MAX_CACHE_BYTES * 0.75 && rows.length) {
      const row = rows.shift();
      this.remove(row.k);
    }
  }

  remove(url) {
    const meta = this.index.entries[url];
    if (!meta) return;
    try {
      fs.unlinkSync(this.fileFor(url));
    } catch (e) {}
    this.index.bytes = Math.max(0, (this.index.bytes || 0) - (meta.size || 0));
    delete this.index.entries[url];
    this.saveIndex();
  }

  clear() {
    try {
      const files = fs.readdirSync(this.root);
      for (const f of files) {
        if (f === 'key.bin') continue;
        try {
          fs.unlinkSync(path.join(this.root, f));
        } catch (e) {}
      }
    } catch (e) {}
    this.index = { entries: {}, bytes: 0 };
    this.saveIndex();
  }

  get(url, ttlSec) {
    const meta = this.index.entries[url];
    if (!meta) return null;
    const age = (Date.now() - (meta.at || 0)) / 1000;
    if (ttlSec >= 0 && age > ttlSec) {
      this.remove(url);
      return null;
    }
    try {
      const blob = fs.readFileSync(this.fileFor(url));
      const raw = this.decrypt(blob);
      return {
        body: raw,
        mime: meta.mime || 'application/octet-stream',
        statusCode: meta.status || 200,
      };
    } catch (e) {
      this.remove(url);
      return null;
    }
  }

  put(url, body, mime, statusCode) {
    if (!Buffer.isBuffer(body)) body = Buffer.from(body || '');
    if (body.length > MAX_ENTRY_BYTES) return false;
    try {
      const enc = this.encrypt(body);
      fs.writeFileSync(this.fileFor(url), enc);
      const prev = this.index.entries[url];
      if (prev) this.index.bytes = Math.max(0, (this.index.bytes || 0) - (prev.size || 0));
      this.index.entries[url] = {
        at: Date.now(),
        size: enc.length,
        mime: mime || 'application/octet-stream',
        status: statusCode || 200,
      };
      this.index.bytes = (this.index.bytes || 0) + enc.length;
      this.pruneIfNeeded();
      this.saveIndex();
      return true;
    } catch (e) {
      return false;
    }
  }

  stats() {
    return {
      entries: Object.keys(this.index.entries || {}).length,
      bytes: this.index.bytes || 0,
    };
  }
}

module.exports = { EncryptedCache };
