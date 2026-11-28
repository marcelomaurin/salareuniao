program salareuniao_sipd;

{$mode objfpc}{$H+}

uses
  {$IFDEF UNIX}cthreads, BaseUnix,{$ENDIF}
  Classes, SysUtils, aisip_types, aisip_base, aisip_server;

type
  TSalaSipServerApp = class
  private
    FServer: TAISIPServer;
    FDefaultSecret: string;
    FRegistered: TStringList;
    procedure OnAuthenticate(Sender: TObject; const UserName, Realm,
      RemoteAddress: string; var Secret: string; var Kind: TAISIPCredentialKind;
      var Found: Boolean);
    procedure OnAuthorizeRegistration(Sender: TObject; const UserName, Target,
      RemoteAddress: string; var Allow: Boolean);
    procedure OnAuthorizeCall(Sender: TObject; const UserName, Target,
      RemoteAddress: string; var Allow: Boolean);
    procedure OnRouteCall(Sender: TObject; CallID: TAISIPCallID; const Caller,
      Target: string; var Destination: string; var Action: TAISIPRouteAction);
    procedure OnRegistration(Sender: TObject; const UserName, Contact: string;
      Expires, StatusCode: Integer);
    procedure OnLog(Sender: TObject; const Msg: string);
    procedure OnError(Sender: TObject; StatusCode: Integer; const Message: string);
  public
    constructor Create;
    destructor Destroy; override;
    procedure Run;
  end;

var
  Running: Boolean = True;

{$IFDEF UNIX}
procedure HandleSig(Sig: cint); cdecl;
begin
  Running := False;
end;
{$ENDIF}

constructor TSalaSipServerApp.Create;
var
  LibPath, RealmVal, BindAddr: string;
  SipPortVal, RtpPortVal: Integer;
begin
  inherited Create;
  FRegistered := TStringList.Create;
  FRegistered.Sorted := True;
  FRegistered.Duplicates := dupIgnore;

  LibPath := GetEnvironmentVariable('SIP_BRIDGE_LIB');
  if LibPath = '' then
    LibPath := ExtractFilePath(ParamStr(0)) + {$IFDEF WINDOWS}'chatgpt_sip_bridge.dll'{$ELSE}'libchatgpt_sip_bridge.so'{$ENDIF};

  RealmVal := GetEnvironmentVariable('SIP_REALM');
  if RealmVal = '' then RealmVal := 'salareuniao';

  BindAddr := GetEnvironmentVariable('SIP_BIND');
  if BindAddr = '' then BindAddr := '0.0.0.0';

  SipPortVal := StrToIntDef(GetEnvironmentVariable('SIP_PORT'), 5060);
  RtpPortVal := StrToIntDef(GetEnvironmentVariable('RTP_PORT'), 42000);
  FDefaultSecret := GetEnvironmentVariable('SIP_SECRET');

  FServer := TAISIPServer.Create(nil);
  FServer.RuntimeLibrary := LibPath;
  FServer.Realm := RealmVal;
  FServer.BindAddress := BindAddr;
  FServer.SIPPort := SipPortVal;
  FServer.RTPPort := RtpPortVal;
  FServer.DigestAlgorithm := sdSHA256;
  FServer.OnAuthenticate := @OnAuthenticate;
  FServer.OnAuthorizeRegistration := @OnAuthorizeRegistration;
  FServer.OnAuthorizeCall := @OnAuthorizeCall;
  FServer.OnRouteCall := @OnRouteCall;
  FServer.OnRegistration := @OnRegistration;
  FServer.OnLog := @OnLog;
  FServer.OnError := @OnError;
end;

destructor TSalaSipServerApp.Destroy;
begin
  if FServer <> nil then
  begin
    FServer.Stop;
    FServer.Free;
  end;
  FRegistered.Free;
  inherited Destroy;
end;

procedure TSalaSipServerApp.OnAuthenticate(Sender: TObject; const UserName,
  Realm, RemoteAddress: string; var Secret: string;
  var Kind: TAISIPCredentialKind; var Found: Boolean);
begin
  if Trim(UserName) = '' then
  begin
    Found := False;
    Exit;
  end;
  Kind := skPassword;
  if FDefaultSecret <> '' then
    Secret := FDefaultSecret
  else
    Secret := UserName;
  Found := True;
end;

procedure TSalaSipServerApp.OnAuthorizeRegistration(Sender: TObject;
  const UserName, Target, RemoteAddress: string; var Allow: Boolean);
begin
  Allow := Trim(UserName) <> '';
end;

procedure TSalaSipServerApp.OnAuthorizeCall(Sender: TObject; const UserName,
  Target, RemoteAddress: string; var Allow: Boolean);
begin
  Allow := (Trim(UserName) <> '') and (Trim(Target) <> '');
end;

procedure TSalaSipServerApp.OnRouteCall(Sender: TObject; CallID: TAISIPCallID;
  const Caller, Target: string; var Destination: string;
  var Action: TAISIPRouteAction);
begin
  if FRegistered.IndexOf(Target) >= 0 then
  begin
    Destination := Target;
    Action := srRoute;
  end
  else
    Action := srDeny;
end;

procedure TSalaSipServerApp.OnRegistration(Sender: TObject; const UserName,
  Contact: string; Expires, StatusCode: Integer);
var
  Idx: Integer;
begin
  if Expires > 0 then
    FRegistered.Add(UserName)
  else
  begin
    Idx := FRegistered.IndexOf(UserName);
    if Idx >= 0 then
      FRegistered.Delete(Idx);
  end;
  WriteLn(Format('[REG] user=%s expires=%d status=%d', [UserName, Expires, StatusCode]));
end;

procedure TSalaSipServerApp.OnLog(Sender: TObject; const Msg: string);
begin
  WriteLn('[SIP] ', Msg);
end;

procedure TSalaSipServerApp.OnError(Sender: TObject; StatusCode: Integer;
  const Message: string);
begin
  WriteLn(StdErr, Format('[ERR %d] %s', [StatusCode, Message]));
end;

procedure TSalaSipServerApp.Run;
begin
  WriteLn(Format('Iniciando Sala Reunião SIP Server (%s:%d, realm=%s)...',
    [FServer.BindAddress, FServer.SIPPort, FServer.Realm]));
  if not FServer.Start then
  begin
    WriteLn(StdErr, 'Falha ao iniciar servidor SIP. Verifique RuntimeLibrary.');
    ExitCode := 1;
    Exit;
  end;
  WriteLn('Servidor SIP ativo.');
  while Running do
  begin
    FServer.Poll(10);
    Sleep(10);
  end;
  WriteLn('Encerrando servidor SIP...');
end;

var
  App: TSalaSipServerApp;
begin
  {$IFDEF UNIX}
  FpSignal(SIGINT, @HandleSig);
  FpSignal(SIGTERM, @HandleSig);
  {$ENDIF}
  App := TSalaSipServerApp.Create;
  try
    App.Run;
  finally
    App.Free;
  end;
end.
