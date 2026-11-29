unit uConferenceBrowser;

{ Videoconferência dentro do programa de mesa.

  Compilado com USE_CEF4DELPHI (projeto SalaReuniaoDesktopCEF.lpi), a sala
  abre numa janela própria com o Chromium embutido, pelo componente
  TAIChromiumBrowser do CHATGPT (pacote AI Input), com câmera e microfone
  liberados só para a origem do servidor da Sala Reunião.

  Sem USE_CEF4DELPHI (SalaReuniaoDesktop.lpi), ou se o runtime do Chromium
  não estiver ao lado do executável, a sala abre no navegador padrão.

  A página carregada é a mesma do site (room.php?token=..., que vai para
  broadcast.php quando o servidor usa o broadcast), então o protocolo do
  bcastd, a sala de espera, a palavra, o chat e as funções do organizador
  funcionam exatamente como no navegador. }

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, ExtCtrls, StdCtrls, LCLIntf
  {$IFDEF USE_CEF4DELPHI}
  , uCEFApplication, uCEFTypes, uCEFChromiumWindow, aichromiumbrowser
  {$ENDIF};

type
  TConferenceOpenMode = (comEmbedded, comExternalBrowser, comFailed);

{ Prepara o Chromium. Chame no .lpr antes de Application.Initialize.
  Devolve False quando este processo é um subprocesso do Chromium e deve
  terminar sem abrir a aplicação. }
function ConferenceStartCEF: Boolean;

{ Libera o Chromium ao fechar a aplicação. }
procedure ConferenceStopCEF;

{ True quando o Chromium embutido está pronto para uso. }
function ConferenceEmbeddedAvailable: Boolean;

{ Abre a videoconferência: na janela embutida (modal) quando possível, senão
  no navegador padrão. AServerUrl é o endereço do servidor (para liberar
  câmera e microfone só para ele). }
function OpenConference(AOwner: TComponent; const AJoinUrl, AServerUrl, ATitle: string;
  out AError: string): TConferenceOpenMode;

implementation

{$IFDEF USE_CEF4DELPHI}
var
  GCEFReady: Boolean = False;

type
  { TFormConference }
  TFormConference = class(TForm)
  private
    FPanelTop: TPanel;
    FLblStatus: TLabel;
    FBtnExternal: TButton;
    FChromiumWindow: TChromiumWindow;
    FBrowser: TAIChromiumBrowser;
    FTimerCreate: TTimer;
    FJoinUrl: string;
    FTries: Integer;
    FClosing: Boolean;
    procedure TimerCreateTimer(Sender: TObject);
    procedure BtnExternalClick(Sender: TObject);
    procedure ChromiumWindowClose(Sender: TObject);
    procedure FormCloseQuery(Sender: TObject; var CanClose: Boolean);
  public
    constructor CreateConference(AOwner: TComponent; const AJoinUrl, AServerUrl, ATitle: string);
  end;

constructor TFormConference.CreateConference(AOwner: TComponent; const AJoinUrl, AServerUrl, ATitle: string);
begin
  inherited CreateNew(AOwner);
  FJoinUrl := AJoinUrl;
  Caption := ATitle;
  Width := 1180;
  Height := 760;
  Position := poScreenCenter;
  OnCloseQuery := @FormCloseQuery;

  FPanelTop := TPanel.Create(Self);
  FPanelTop.Parent := Self;
  FPanelTop.Align := alTop;
  FPanelTop.Height := 34;
  FPanelTop.BevelOuter := bvNone;

  FBtnExternal := TButton.Create(Self);
  FBtnExternal.Parent := FPanelTop;
  FBtnExternal.Align := alRight;
  FBtnExternal.Width := 170;
  FBtnExternal.Caption := 'Abrir no navegador';
  FBtnExternal.OnClick := @BtnExternalClick;

  FLblStatus := TLabel.Create(Self);
  FLblStatus.Parent := FPanelTop;
  FLblStatus.Align := alClient;
  FLblStatus.Layout := tlCenter;
  FLblStatus.BorderSpacing.Left := 10;
  FLblStatus.Caption := 'Conectando à sala...';

  FChromiumWindow := TChromiumWindow.Create(Self);
  FChromiumWindow.Parent := Self;
  FChromiumWindow.Align := alClient;
  FChromiumWindow.OnClose := @ChromiumWindowClose;

  FBrowser := TAIChromiumBrowser.Create(Self);
  FBrowser.Parent := Self;
  FBrowser.Visible := False;        // só a ponte; o desenho é do TChromiumWindow
  FBrowser.ShowAddressBar := False;
  FBrowser.MonitorDOMEvents := False;
  FBrowser.AllowMediaDevices := True;
  FBrowser.MediaAllowedOrigins.Text := TAIChromiumBrowser.OriginOf(AServerUrl);
  FBrowser.ChromiumWindow := FChromiumWindow;

  // O Chromium só pode criar o navegador depois que a janela tem identificador.
  FTimerCreate := TTimer.Create(Self);
  FTimerCreate.Interval := 300;
  FTimerCreate.OnTimer := @TimerCreateTimer;
  FTimerCreate.Enabled := True;
end;

procedure TFormConference.TimerCreateTimer(Sender: TObject);
begin
  FTimerCreate.Enabled := False;
  if FClosing then
    Exit;
  if not FChromiumWindow.Initialized then
  begin
    Inc(FTries);
    if not FBrowser.InitializeBrowser and (FTries >= 20) then
    begin
      FLblStatus.Caption := 'Não foi possível iniciar o Chromium: ' + FBrowser.LastError;
      Exit;
    end;
    FTimerCreate.Enabled := True;   // tenta de novo até o navegador existir
    Exit;
  end;
  FBrowser.InitializeBrowser;       // liga os eventos (inclusive câmera/microfone)
  FBrowser.Navigate(FJoinUrl);
  FLblStatus.Caption := 'Videoconferência · câmera e microfone liberados para '
    + TAIChromiumBrowser.OriginOf(FJoinUrl);
end;

procedure TFormConference.BtnExternalClick(Sender: TObject);
begin
  OpenURL(FJoinUrl);
end;

procedure TFormConference.FormCloseQuery(Sender: TObject; var CanClose: Boolean);
begin
  // O Chromium precisa fechar o navegador antes da janela (padrão do CEF4Delphi).
  if FChromiumWindow.Initialized and not FClosing then
  begin
    FClosing := True;
    CanClose := False;
    Visible := False;
    FChromiumWindow.CloseBrowser(True);
  end
  else
    CanClose := True;
end;

procedure TFormConference.ChromiumWindowClose(Sender: TObject);
begin
  Close;
end;
{$ENDIF}

function ConferenceStartCEF: Boolean;
begin
  Result := True;
  {$IFDEF USE_CEF4DELPHI}
  GlobalCEFApp := TCefApplication.Create;
  GlobalCEFApp.ShowMessageDlg := False;    // sem runtime: segue com o navegador padrão
  GlobalCEFApp.FrameworkDirPath := UTF8Decode(ExtractFilePath(ParamStr(0)));
  GlobalCEFApp.ResourcesDirPath := UTF8Decode(ExtractFilePath(ParamStr(0)));
  GlobalCEFApp.LocalesDirPath := UTF8Decode(ExtractFilePath(ParamStr(0)) + 'locales');
  GlobalCEFApp.Cache := UTF8Decode(GetAppConfigDir(False) + 'cef_cache');
  TAIChromiumBrowser.ConfigureMediaSupport;
  GCEFReady := GlobalCEFApp.StartMainProcess;
  if not GCEFReady and (GlobalCEFApp.ProcessType <> ptBrowser) then
    Result := False;               // subprocesso do Chromium: não abre a aplicação
  {$ENDIF}
end;

procedure ConferenceStopCEF;
begin
  {$IFDEF USE_CEF4DELPHI}
  DestroyGlobalCEFApp;
  {$ENDIF}
end;

function ConferenceEmbeddedAvailable: Boolean;
begin
  {$IFDEF USE_CEF4DELPHI}
  Result := GCEFReady;
  {$ELSE}
  Result := False;
  {$ENDIF}
end;

function OpenConference(AOwner: TComponent; const AJoinUrl, AServerUrl, ATitle: string;
  out AError: string): TConferenceOpenMode;
{$IFDEF USE_CEF4DELPHI}
var
  F: TFormConference;
{$ENDIF}
begin
  AError := '';
  if Trim(AJoinUrl) = '' then
  begin
    AError := 'Endereço da sala vazio.';
    Exit(comFailed);
  end;
  {$IFDEF USE_CEF4DELPHI}
  if GCEFReady then
  begin
    F := TFormConference.CreateConference(AOwner, AJoinUrl, AServerUrl, ATitle);
    try
      F.ShowModal;
    finally
      F.Free;
    end;
    Exit(comEmbedded);
  end;
  {$ENDIF}
  if OpenURL(AJoinUrl) then
    Result := comExternalBrowser
  else
  begin
    AError := 'Não foi possível abrir o navegador padrão.';
    Result := comFailed;
  end;
end;

end.
