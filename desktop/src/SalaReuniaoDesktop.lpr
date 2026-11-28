program SalaReuniaoDesktop;

{$mode objfpc}{$H+}

uses
  {$IFDEF WINDOWS}
  Windows,
  {$ENDIF}
  {$IFDEF UNIX}
  cthreads,
  {$ENDIF}
  {$IFDEF HASAMIGA}
  athreads,
  {$ENDIF}
  Interfaces, // this includes the LCL widgetset
  Forms, Controls, SysUtils,
  setmain, uIcqTheme, uApiClient, uSplash, uLogin, uMain, uAIAssistant;

{$R *.res}

var
  Splash: TFormSplash;
  LoginForm: TFormLogin;
  MainForm: TFormMain;
  KeepRunning: Boolean;
  {$IFDEF WINDOWS}
  MutexHandle: THandle;
  ExistingWnd: HWND;
  {$ENDIF}

begin
  {$IFDEF WINDOWS}
  MutexHandle := CreateMutex(nil, True, 'Maurinsoft_SalaReuniaoDesktop_SingleInstance');
  if (MutexHandle <> 0) and (GetLastError = ERROR_ALREADY_EXISTS) then
  begin
    ExistingWnd := FindWindow(nil, 'Sala Reunião');
    if ExistingWnd = 0 then
      ExistingWnd := FindWindow(nil, 'Sala Reunião · Login');
    if ExistingWnd <> 0 then
    begin
      ShowWindow(ExistingWnd, SW_SHOW);
      ShowWindow(ExistingWnd, SW_RESTORE);
      SetForegroundWindow(ExistingWnd);
    end;
    CloseHandle(MutexHandle);
    Halt(0);
  end;
  {$ENDIF}

  RequireDerivedFormResource := True;
  Application.Title := 'Sala Reunião';
  Application.Scaled := True;
  Application.Initialize;
  if FileExists(ExtractFilePath(ParamStr(0)) + 'salareuniao.ico') then
    Application.Icon.LoadFromFile(ExtractFilePath(ParamStr(0)) + 'salareuniao.ico');

  FSetMain := TSetMain.Create;
  ApiClient := TApiClient.Create;
  try
    // 1. Tela de Splash
    Splash := TFormSplash.Create(nil);
    try
      Splash.ShowModal;
    finally
      Splash.Free;
    end;

    // 2. Autenticação no servidor -> Tela Principal
    KeepRunning := True;
    while KeepRunning do
    begin
      LoginForm := TFormLogin.Create(nil);
      try
        if LoginForm.ShowModal <> mrOk then
          Break;
      finally
        LoginForm.Free;
      end;

      if not ApiClient.IsAuthenticated then
        Break;

      MainForm := TFormMain.Create(nil);
      try
        MainForm.ShowModal;
        KeepRunning := MainForm.LoggedOutByUser;
      finally
        MainForm.Free;
      end;
    end;
  finally
    FreeAndNil(ApiClient);
    FreeAndNil(FSetMain);
    {$IFDEF WINDOWS}
    if MutexHandle <> 0 then
    begin
      ReleaseMutex(MutexHandle);
      CloseHandle(MutexHandle);
    end;
    {$ENDIF}
  end;
end.
