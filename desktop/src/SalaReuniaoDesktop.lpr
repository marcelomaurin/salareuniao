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
  uAppLog, setmain, uIcqTheme, uApiClient, uSplash, uLogin, uMain, uAIAssistant,
  uConferenceBrowser;

{$R *.res}

var
  Splash: TFormSplash;
  LoginForm: TFormLogin;
  MainForm: TFormMain;
  KeepRunning: Boolean;
  AutoLoginAllowed: Boolean;
  AutoLoginErr: string;
  {$IFDEF WINDOWS}
  MutexHandle: THandle;
  ExistingWnd: HWND;
  {$ENDIF}

begin
  // Chromium embutido (SalaReuniaoDesktopCEF.lpi): os subprocessos do Chromium
  // usam este mesmo executável e precisam sair aqui, antes do mutex e da LCL.
  if not ConferenceStartCEF then
  begin
    ConferenceStopCEF;
    Halt(0);
  end;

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
    ConferenceStopCEF;
    Halt(0);
  end;
  {$ENDIF}

  RequireDerivedFormResource := True;
  Application.Title := 'Sala Reunião';
  Application.Scaled := True;
  Application.Initialize;
  InstallExceptionHandler;
  if FileExists(ExtractFilePath(ParamStr(0)) + 'salareuniao.ico') then
  begin
    try
      Application.Icon.LoadFromFile(ExtractFilePath(ParamStr(0)) + 'salareuniao.ico');
    except
      on E: Exception do
        LogException('Carregar icone', E, False);
    end;
  end;

  try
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
      AutoLoginAllowed := True;
      while KeepRunning do
      begin
        AutoLoginErr := '';
        if AutoLoginAllowed and
           (FSetMain <> nil) and
           FSetMain.RememberLogin and
           (Trim(FSetMain.ServerUrl) <> '') and
           (Trim(FSetMain.Email) <> '') and
           (FSetMain.Password <> '') then
        begin
          if not ApiClient.Login(FSetMain.ServerUrl, FSetMain.Email, FSetMain.Password, AutoLoginErr) then
          begin
            if AutoLoginErr <> '' then
              LogError('AutoLogin', AutoLoginErr);
          end;
        end;

        if not ApiClient.IsAuthenticated then
        begin
          LoginForm := TFormLogin.Create(nil);
          try
            if AutoLoginErr <> '' then
              LoginForm.SetInitialError(AutoLoginErr);
            if LoginForm.ShowModal <> mrOk then
              Break;
          finally
            LoginForm.Free;
          end;
        end;

        if not ApiClient.IsAuthenticated then
          Break;

        MainForm := TFormMain.Create(nil);
        try
          MainForm.ShowModal;
          KeepRunning := MainForm.LoggedOutByUser;
          AutoLoginAllowed := False;
        finally
          MainForm.Free;
        end;
      end;
    finally
      FreeAndNil(ApiClient);
      FreeAndNil(FSetMain);
    end;
  except
    on E: Exception do
      LogException('Inicializacao', E, True);
  end;
  {$IFDEF WINDOWS}
  if MutexHandle <> 0 then
  begin
    ReleaseMutex(MutexHandle);
    CloseHandle(MutexHandle);
  end;
  {$ENDIF}
  ConferenceStopCEF;
end.
