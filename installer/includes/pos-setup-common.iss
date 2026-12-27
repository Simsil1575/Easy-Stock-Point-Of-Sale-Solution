[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"; Flags: unchecked
Name: "apacheservice"; Description: "Install Apache as a Windows service (auto-start)"; GroupDescription: "Server:"; Flags: unchecked
Name: "startapache"; Description: "Start Apache after installation"; GroupDescription: "Server:"

[Dirs]
Name: "{app}\browser-profile"; Permissions: users-modify
Name: "{app}\browser"; Permissions: users-modify

[Icons]
Name: "{group}\{#MyAppName}"; Filename: "{app}\pos-install\assets\launch-pos.bat"; WorkingDir: "{app}"; IconFilename: "{app}\xampp\htdocs\favicon.ico"
Name: "{group}\{#MyAppName} (windowed)"; Filename: "{app}\pos-install\assets\launch-pos-windowed.bat"; WorkingDir: "{app}"; IconFilename: "{app}\xampp\htdocs\favicon.ico"
Name: "{group}\Start Apache && Open Site"; Filename: "{app}\pos-install\assets\start-stack.bat"; WorkingDir: "{app}"; IconFilename: "{app}\xampp\htdocs\favicon.ico"
Name: "{group}\XAMPP Control Panel"; Filename: "{app}\xampp\xampp-control.exe"; WorkingDir: "{app}\xampp"
Name: "{group}\Uninstall {#MyAppName}"; Filename: "{uninstallexe}"
Name: "{autodesktop}\{#MyAppName}"; Filename: "{app}\pos-install\assets\launch-pos.bat"; WorkingDir: "{app}"; IconFilename: "{app}\xampp\htdocs\favicon.ico"; Tasks: desktopicon

[Run]
Filename: "{app}\pos-install\assets\launch-pos-windowed.bat"; Description: "Open {#MyAppName} now"; Flags: postinstall nowait skipifsilent unchecked

[UninstallRun]
Filename: "powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -Command ""& '{app}\xampp\apache\apache_uninstallservice.bat'"""; Flags: runhidden; RunOnceId: "RemoveApacheSvc"

[Code]
function BuildPostInstallParams(): String;
begin
  Result := '-NoProfile -ExecutionPolicy Bypass -File "' + ExpandConstant('{app}\pos-install\scripts\post-install.ps1') + '" -InstallRoot "' + ExpandConstant('{app}') + '"';
  if WizardIsTaskSelected('apacheservice') then
    Result := Result + ' -InstallApacheService';
  if WizardIsTaskSelected('startapache') then
    Result := Result + ' -StartApacheNow';
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  ResultCode: Integer;
begin
  if CurStep = ssPostInstall then
  begin
    WizardForm.StatusLabel.Caption := 'Configuring PHP extensions and Apache...';
    WizardForm.ProgressGauge.Style := npbstMarquee;
    if Exec('powershell.exe', BuildPostInstallParams(), '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    begin
      if ResultCode <> 0 then
        MsgBox('Post-install configuration returned code ' + IntToStr(ResultCode) + '. Check pos-install\scripts\verify-php.ps1 after setup.', mbInformation, MB_OK);
    end
    else
      MsgBox('Could not run post-install configuration. Configure manually with pos-install\scripts\configure-xampp.ps1', mbError, MB_OK);
  end;
end;