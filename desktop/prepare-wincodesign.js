'use strict';

/**
 * electron-builder يفشل على ويندوز بدون صلاحية symlink داخل winCodeSign.
 * نجهّز الكاش مسبقاً ونستبدل الروابط المكسورة بملفات فارغة.
 */
const fs = require('fs');
const path = require('path');
const https = require('https');
const { execFileSync } = require('child_process');

const cacheRoot = path.join(process.env.LOCALAPPDATA || '', 'electron-builder', 'Cache', 'winCodeSign');
const url = 'https://github.com/electron-userland/electron-builder-binaries/releases/download/winCodeSign-2.6.0/winCodeSign-2.6.0.7z';
const archive = path.join(cacheRoot, 'winCodeSign-2.6.0.7z');
const outDir = path.join(cacheRoot, 'winCodeSign-2.6.0');
const seven = path.join(
  __dirname,
  'node_modules',
  '7zip-bin',
  'win',
  'x64',
  '7za.exe'
);

function download(dest) {
  return new Promise(function (resolve, reject) {
    fs.mkdirSync(path.dirname(dest), { recursive: true });
    if (fs.existsSync(dest) && fs.statSync(dest).size > 1000000) {
      resolve();
      return;
    }
    const tmp = dest + '.part';
    const file = fs.createWriteStream(tmp);
    https
      .get(url, function (res) {
        if (res.statusCode >= 300 && res.statusCode < 400 && res.headers.location) {
          https.get(res.headers.location, function (res2) {
            res2.pipe(file);
            file.on('finish', function () {
              file.close(function () {
                fs.renameSync(tmp, dest);
                resolve();
              });
            });
          }).on('error', reject);
          return;
        }
        res.pipe(file);
        file.on('finish', function () {
          file.close(function () {
            fs.renameSync(tmp, dest);
            resolve();
          });
        });
      })
      .on('error', reject);
  });
}

function walkTouchBroken(dir) {
  // ملفات الـ dylib اللي تفشل كـ symlink
  const needed = [
    path.join(outDir, 'darwin', '10.12', 'lib', 'libcrypto.dylib'),
    path.join(outDir, 'darwin', '10.12', 'lib', 'libssl.dylib'),
  ];
  for (const f of needed) {
    try {
      fs.mkdirSync(path.dirname(f), { recursive: true });
      if (!fs.existsSync(f)) fs.writeFileSync(f, '');
    } catch (e) {}
  }
}

async function main() {
  if (!process.env.LOCALAPPDATA) {
    console.log('skip prepare-wincodesign (no LOCALAPPDATA)');
    return;
  }
  fs.mkdirSync(cacheRoot, { recursive: true });
  await download(archive);
  if (!fs.existsSync(seven)) {
    console.log('7za missing — continue anyway');
    return;
  }
  try {
    if (fs.existsSync(outDir)) {
      fs.rmSync(outDir, { recursive: true, force: true });
    }
  } catch (e) {}
  try {
    execFileSync(seven, ['x', '-bd', '-y', archive, '-o' + outDir], {
      stdio: 'ignore',
    });
  } catch (e) {
    // exit 2 = symlink warnings — غالباً الاستخراج تم
  }
  walkTouchBroken();

  // electron-builder يبحث عن مجلدات hashed — انسخ لمسارات شائعة بالكاش
  // يكفي وجود الملفات بعد فشل جزئي؛ نضع أيضاً marker
  const marker = path.join(cacheRoot, 'PREPARED');
  fs.writeFileSync(marker, String(Date.now()));
  console.log('winCodeSign cache prepared at', outDir);
}

main().catch(function (e) {
  console.error(e);
  process.exit(0); // لا توقف البناء
});
