# Easy Stock POS — Windows installer (32-bit & 64-bit)

This folder builds **two Setup.exe files**:

| Output | Inno script | Staging folder |
|--------|-------------|----------------|
| `output\EasyStockPOS-Setup-x64-*.exe` | `pos-setup-x64.iss` | `dist\win64\` |
| `output\EasyStockPOS-Setup-x86-*.exe` | `pos-setup-x86.iss` | `dist\win32\` |

Each installer ships **Apache + PHP + your POS app** under `{app}\xampp\htdocs` and applies **POS PHP extensions** automatically.

## Prerequisites (build machine)

1. **Inno Setup 6 or 7** — https://jrsoftware.org/isinfo.php (you have **Inno Setup 7** at `C:\Program Files\Inno Setup 7\`)  
2. **XAMPP runtime** per architecture — see `runtime\README.md`  
3. **Composer** vendor — `composer install --no-dev` (staging runs this when `php\composer.phar` exists in runtime)  
4. Optional: **Node.js** on PATH to bundle `receipt-interceptor` `node_modules`

## PHP extensions configured

Enabled and verified for POS:

`bz2`, `curl`, `ftp`, `fileinfo`, `gd`, `gettext`, `intl`, `mbstring`, `exif`, `mysqli`, `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `zip`, `openssl`

Also sets: `memory_limit=512M`, uploads 40M, `date.timezone=Africa/Harare`, error logging, paths relative to install dir.

Logic: `lib\PhpPosConfig.ps1`

## Build commands

### Both installers (recommended release)

```powershell
cd c:\xampp\htdocs\installer\scripts

# 1) Download or place runtimes (see runtime\README.md)
.\download-xampp-runtime.ps1 -Arch x64

# 2) Stage + compile (x86 needs win32 runtime)
.\build-installers.ps1 -Arch both
```

### Single architecture

```powershell
.\build-staging.ps1 -Arch x64 -XamppSource C:\xampp
& "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe" ..\pos-setup-x64.iss
```

### Developer shortcut (64-bit from local `C:\xampp`)

```powershell
.\build-installers.ps1 -Arch x64 -UseLocalXampp
```

## Install layout (target PC)

```
C:\EasyStockPOS\
  xampp\              Apache, PHP, htdocs = POS
  pos-install\        configure scripts, shortcuts, verify-php.ps1
  browser\            Optional Chromium portable (not bundled)
  browser-profile\    Created on first kiosk launch
```

Shortcuts:

- **Easy Stock POS** — kiosk browser or default browser + starts Apache  
- **XAMPP Control Panel** — manual Apache/MySQL

Post-install runs `pos-install\scripts\post-install.ps1` (paths + PHP.ini).

## After install (shop setup)

1. Activate license on first browser open (`index.php`).  
2. Admin → enable **QZ Tray** if using thermal printing (install QZ separately).  
3. Run `pos-install\scripts\verify-php.ps1` if anything fails.  
4. Optional: copy Chromium portable to `{app}\browser\chrome.exe` for kiosk mode.

## Version bump

Edit `installer\version.json`, then:

```powershell
.\sync-inno-version.ps1
```

## Branding

Setup uses **`installer\assets\easystock.ico`** (copied from `htdocs\favicon.ico` when you run `build-staging.ps1`). Shortcuts and uninstall use the installed `favicon.ico`.

## Why `htdocs - Copy` appeared in an older build

If `C:\xampp\htdocs - Copy` exists next to `C:\xampp\htdocs`, an old staging run copied that entire backup folder into the package. Staging now skips any `htdocs*` folder and `* - Copy` at the XAMPP root. **Re-run `build-staging.ps1` then compile** after deleting or renaming that backup on the build PC.

## Not included (add later)

- QZ Tray / Chromium binaries (licensing & size)  
- Code signing certificate  
- VC++ redistributable bootstrap (XAMPP PHP may require [VC++ 2019+](https://learn.microsoft.com/en-us/cpp/windows/latest-supported-vc-redist))

## Troubleshooting

| Issue | Action |
|-------|--------|
| Staging: runtime not found | Populate `runtime\win64\xampp` or pass `-XamppSource` |
| ISCC not found | Install Inno Setup 6 |
| Apache won’t start | Port 80 in use; check `xampp\apache\logs\error.log` |
| SQLite errors | Ensure `pdo_sqlite` / `sqlite3` — run `verify-php.ps1` |
| x86 build on 64-bit XAMPP | Use a true 32-bit PHP in `runtime\win32` |