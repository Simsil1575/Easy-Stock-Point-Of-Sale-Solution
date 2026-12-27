; Easy Stock POS — 64-bit Windows installer (requires installer\dist\win64 staging).
#include "includes\version.iss"
#include "includes\branding.iss"
#include "includes\pos-setup-common.iss"

[Setup]
AppId={{8F5A9D10-7B3C-4E2A-9D61-0064E5A70001}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
AppVerName={#MyAppName} {#MyAppVersion} (64-bit)
AppPublisher={#MyAppPublisher}
AppPublisherURL={#MyAppURL}
AppSupportURL={#MyAppSupportURL}
DefaultDirName={#DefaultDirName64}
DefaultGroupName={#MyAppName}
DisableProgramGroupPage=no
OutputDir=output
OutputBaseFilename=EasyStockPOS-Setup-x64-{#MyAppVersion}
Compression=lzma2/ultra64
SolidCompression=yes
WizardStyle=modern
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0
UninstallDisplayIcon={app}\xampp\htdocs\favicon.ico

[Files]
Source: "dist\win64\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Messages]
WelcomeLabel2=This will install [name/ver] on your computer.%n%nIncludes Apache, PHP (with POS extensions), and the Easy Stock POS application.%n%nIt is recommended that you close other applications before continuing.