# XAMPP runtime folders (not committed — too large)

Place extracted XAMPP **before** running `scripts\build-staging.ps1` or `scripts\build-installers.ps1`.

## 64-bit

```
installer/runtime/win64/xampp/
  apache/
  php/
  mysql/
  ...
```

Download (example — match your PHP version):

```powershell
cd c:\xampp\htdocs\installer\scripts
.\download-xampp-runtime.ps1 -Arch x64
```

Or extract [official XAMPP portable](https://www.apachefriends.org/) so `php\php.exe` lives under `runtime\win64\xampp\`.

## 32-bit

Official XAMPP 8.2+ is often **64-bit only**. For x86 installers, use a **32-bit** stack (e.g. XAMPP-Lite x86) extracted to:

```
installer/runtime/win32/xampp/
```

Confirm:

```powershell
.\runtime\win32\xampp\php\php.exe -r "echo PHP_INT_SIZE===4 ? '32-bit' : '64-bit';"
```

## Quick build on this dev machine (64-bit only)

If `C:\xampp` is your working 64-bit install:

```powershell
cd c:\xampp\htdocs\installer\scripts
.\build-installers.ps1 -Arch x64 -UseLocalXampp
```