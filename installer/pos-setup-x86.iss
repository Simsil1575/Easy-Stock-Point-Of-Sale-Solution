; Easy Stock POS — 32-bit Windows installer (requires installer\dist\win32 staging).
#include "includes\version.iss"
#include "includes\branding.iss"
#include "includes\pos-setup-common.iss"

[Setup]
AppId={{7E4A8C20-6A2B-4D1F-8C50-0032E5A70001}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
AppVerName={#MyAppName} {#MyAppVersion} (32-bit)
AppPublisher={#MyAppPublisher}
AppPublisherURL={#MyAppURL}
AppSupportURL={#MyAppSupportURL}
DefaultDirName={#DefaultDirName32}
DefaultGroupName={#MyAppName}
DisableProgramGroupPage=no
OutputDir=output
OutputBaseFilename=EasyStockPOS-Setup-x86-{#MyAppVersion}
Compression=lzma2/ultra64
SolidCompression=yes
WizardStyle=modern
PrivilegesRequired=admin
ArchitecturesAllowed=x86
MinVersion=6.1sp1
UninstallDisplayIcon={app}\xampp\htdocs\favicon.ico

[Files]
Source: "dist\win32\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Messages]
WelcomeLabel2=This will install [name/ver] on your computer.%n%n32-bit edition for older Windows PCs.%n%nProvide a 32-bit XAMPP runtime under installer\runtime\win32 before building.