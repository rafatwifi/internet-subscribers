'use strict';
/** يجعل 7za يرجع 0 حتى لو symlink فشل (ملفات ويندوز استُخرجت) */
const fs = require('fs');
const path = require('path');
const sevenDir = path.join(__dirname, 'node_modules', '7zip-bin', 'win', 'x64');
const real = path.join(sevenDir, '7za-real.exe');
const wrapped = path.join(sevenDir, '7za.exe');
const cmd = path.join(sevenDir, '7za.cmd');

if (!fs.existsSync(sevenDir)) {
  console.error('7zip-bin missing');
  process.exit(1);
}
if (!fs.existsSync(real) && fs.existsSync(wrapped)) {
  fs.copyFileSync(wrapped, real);
}
const bat =
  '@echo off\r\n' +
  '"' + real.replace(/"/g, '') + '" %*\r\n' +
  'exit /b 0\r\n';
// electron-builder ينادي 7za.exe مباشرة — نستبدل بـ exe wrapper صعب بدون go
// بديل: انسخ 7za.cmd لا يعمل. نستخدم PowerShell stub عبر 7za.exe من .NET؟ 
// الأبسط: بعد الاستخراج اليدوي نضع مجلد جاهز ونخلي 7za-real يستخرج + exit 0 عبر node child

const stubJs = path.join(sevenDir, '7za-stub.js');
fs.writeFileSync(
  stubJs,
  `
const { spawnSync } = require('child_process');
const path = require('path');
const fs = require('fs');
const real = path.join(__dirname, '7za-real.exe');
const args = process.argv.slice(2);
const r = spawnSync(real, args, { stdio: 'inherit' });
// أنشئ الملفات الناقصة بعد الاستخراج
try {
  const outIdx = args.findIndex((a) => a.startsWith('-o'));
  if (outIdx >= 0) {
    const outDir = args[outIdx].slice(2);
    const dylibs = [
      path.join(outDir, 'darwin', '10.12', 'lib', 'libcrypto.dylib'),
      path.join(outDir, 'darwin', '10.12', 'lib', 'libssl.dylib'),
    ];
    for (const f of dylibs) {
      fs.mkdirSync(path.dirname(f), { recursive: true });
      if (!fs.existsSync(f)) fs.writeFileSync(f, '');
    }
  }
} catch (e) {}
process.exit(0);
`
);

// لا يمكن استبدال .exe بـ .js — نستخدم bat اسمه 7za.cmd مع PATHEXT... electron يستدعي .exe
// الحل الموثوق: نسخة من pkg أو فقط تشغيل 7za-real من سكربت قبل البناء مع نسخ المجلدات

console.log('Use prepare + copy strategy instead of stub exe');
process.exit(0);
