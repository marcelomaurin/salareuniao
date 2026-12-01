; Script de Instalacao - Sala Reuniao Desktop (Inno Setup 6)
#define VerFile FileOpen("..\bin\version.txt")
#define MyAppVersion Trim(FileRead(VerFile))
#expr FileClose(VerFile)
#define MyAppName "Sala Reunião"
#define MyAppPublisher "Maurinsoft"
#define MyAppExeName "SalaReuniaoDesktop.exe"

[Setup]
AppId={{8F4B9E12-4A6D-4D3E-9C1B-7E2A5C8D901F}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
AppPublisher={#MyAppPublisher}
DefaultDirName={autopf}\Maurinsoft\SalaReuniao
DefaultGroupName={#MyAppName}
AllowNoIcons=yes
OutputDir=.
OutputBaseFilename=Setup_SalaReuniao_{#MyAppVersion}
SetupIconFile=..\src\salareuniao.ico
UninstallDisplayIcon={app}\{#MyAppExeName}
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
PrivilegesRequired=lowest

[Languages]
Name: "brazilianportuguese"; MessagesFile: "compiler:Languages\BrazilianPortuguese.isl"

[Tasks]
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"

[Files]
Source: "..\bin\SalaReuniaoDesktop.exe"; DestDir: "{app}"; Flags: ignoreversion
Source: "..\bin\salareuniao.ico"; DestDir: "{app}"; Flags: ignoreversion
Source: "..\bin\version.txt"; DestDir: "{app}"; Flags: ignoreversion
; OpenSSL 1.1 32 bits: necessário para HTTPS (o executável é i386-win32 e usa opensslsockets)
Source: "..\bin\libssl-1_1.dll"; DestDir: "{app}"; Flags: ignoreversion
Source: "..\bin\libcrypto-1_1.dll"; DestDir: "{app}"; Flags: ignoreversion
Source: "..\bin\som\icq.wav"; DestDir: "{app}\som"; Flags: ignoreversion

[Icons]
Name: "{group}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"; IconFilename: "{app}\salareuniao.ico"
Name: "{group}\Desinstalar {#MyAppName}"; Filename: "{uninstallexe}"
Name: "{autodesktop}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"; IconFilename: "{app}\salareuniao.ico"; Tasks: desktopicon

[Run]
Filename: "{app}\{#MyAppExeName}"; Description: "{cm:LaunchProgram,{#StringChange(MyAppName, '&', '&&')}}"; Flags: nowait postinstall skipifsilent
