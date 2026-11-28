unit uSipClient;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, ExtCtrls, Dialogs, Controls,
  aisip_types, aisip_base, aisip_client;

type
  TSipStatusCallback = procedure(const AStatusText: string) of object;

  { TSipClientManager }
  TSipClientManager = class
  private
    FClient: TAISIPClient;
    FTimer: TTimer;
    FAvailable: Boolean;
    FRegistered: Boolean;
    FActiveCallId: TAISIPCallID;
    FOnStatus: TSipStatusCallback;
    function FindBridgeLibrary: string;
    procedure PollTimer(Sender: TObject);
    procedure HandleRegState(Sender: TObject; StatusCode, Expires: Integer; const Reason: string);
    procedure HandleIncomingCall(Sender: TObject; CallID: TAISIPCallID; const Caller, Target: string);
    procedure HandleCallState(Sender: TObject; CallID: TAISIPCallID; State: TAISIPCallState; StatusCode: Integer; const Reason: string);
    procedure HandleError(Sender: TObject; StatusCode: Integer; const Message: string);
  public
    constructor Create;
    destructor Destroy; override;
    function ConnectAndRegister(const AServerUri, ARealm, AUserName, APassword: string): Boolean;
    function CallExtension(const ATargetExtension: string; out AError: string): Boolean;
    procedure Hangup;
    property Available: Boolean read FAvailable;
    property Registered: Boolean read FRegistered;
    property ActiveCallId: TAISIPCallID read FActiveCallId;
    property OnStatus: TSipStatusCallback read FOnStatus write FOnStatus;
  end;

implementation

{ TSipClientManager }

constructor TSipClientManager.Create;
var
  LibPath: string;
begin
  inherited Create;
  FRegistered := False;
  FActiveCallId := 0;
  LibPath := FindBridgeLibrary;
  FAvailable := (LibPath <> '') and FileExists(LibPath);

  FClient := TAISIPClient.Create(nil);
  FClient.RuntimeLibrary := LibPath;
  FClient.UseSoundDevice := True;
  FClient.OnRegistrationState := @HandleRegState;
  FClient.OnIncomingCall := @HandleIncomingCall;
  FClient.OnCallStateChanged := @HandleCallState;
  FClient.OnError := @HandleError;

  FTimer := TTimer.Create(nil);
  FTimer.Enabled := False;
  FTimer.Interval := 15;
  FTimer.OnTimer := @PollTimer;
end;

destructor TSipClientManager.Destroy;
begin
  FTimer.Enabled := False;
  FTimer.Free;
  if FClient <> nil then
  begin
    try
      FClient.Stop;
    except
    end;
    FClient.Free;
  end;
  inherited Destroy;
end;

function TSipClientManager.FindBridgeLibrary: string;
var
  AppDir: string;
begin
  AppDir := ExtractFilePath(ParamStr(0));
  if FileExists(AppDir + 'chatgpt_sip_bridge.dll') then
    Exit(AppDir + 'chatgpt_sip_bridge.dll');
  if FileExists(AppDir + 'libchatgpt_sip_bridge.so') then
    Exit(AppDir + 'libchatgpt_sip_bridge.so');
  Result := '';
end;

function TSipClientManager.ConnectAndRegister(const AServerUri, ARealm, AUserName, APassword: string): Boolean;
begin
  Result := False;
  if not FAvailable then
  begin
    if Assigned(FOnStatus) then
      FOnStatus('SIP: ponte nativa não encontrada');
    Exit;
  end;
  if (Trim(AServerUri) = '') or (Trim(AUserName) = '') then
    Exit;

  try
    FClient.Stop;
    FClient.ServerURI := Trim(AServerUri);
    FClient.Realm := Trim(ARealm);
    FClient.UserName := Trim(AUserName);
    if Trim(APassword) <> '' then
      FClient.Password := APassword
    else
      FClient.Password := Trim(AUserName);
    if FClient.Start then
    begin
      FTimer.Enabled := True;
      Result := FClient.RegisterAccount;
    end;
  except
    on E: Exception do
    begin
      if Assigned(FOnStatus) then
        FOnStatus('SIP erro: ' + E.Message);
    end;
  end;
end;

function TSipClientManager.CallExtension(const ATargetExtension: string; out AError: string): Boolean;
var
  CID: TAISIPCallID;
begin
  Result := False;
  AError := '';
  if not FAvailable then
  begin
    AError := 'Biblioteca SIP nativa (chatgpt_sip_bridge.dll) não encontrada.';
    Exit;
  end;
  if not FRegistered then
  begin
    AError := 'Cliente SIP ainda não registrado no servidor.';
    Exit;
  end;
  CID := 0;
  if FClient.Call(Trim(ATargetExtension), CID) then
  begin
    FActiveCallId := CID;
    Result := True;
  end
  else
    AError := 'Não foi possível discar para o ramal ' + ATargetExtension;
end;

procedure TSipClientManager.Hangup;
begin
  if (FClient <> nil) and (FActiveCallId <> 0) then
  begin
    FClient.Hangup(FActiveCallId);
    FActiveCallId := 0;
  end;
end;

procedure TSipClientManager.PollTimer(Sender: TObject);
begin
  if FClient <> nil then
    FClient.Poll(0);
end;

procedure TSipClientManager.HandleRegState(Sender: TObject; StatusCode, Expires: Integer; const Reason: string);
begin
  FRegistered := (StatusCode >= 200) and (StatusCode < 300) and (Expires > 0);
  if Assigned(FOnStatus) then
  begin
    if FRegistered then
      FOnStatus('SIP registrado')
    else
      FOnStatus(Format('SIP offline (%d %s)', [StatusCode, Reason]));
  end;
end;

procedure TSipClientManager.HandleIncomingCall(Sender: TObject; CallID: TAISIPCallID; const Caller, Target: string);
begin
  FClient.Ring(CallID);
  if MessageDlg('Chamada SIP Recebida',
    Format('Ligação de %s para %s. Deseja atender?', [Caller, Target]),
    mtConfirmation, [mbYes, mbNo], 0) = mrYes then
  begin
    FActiveCallId := CallID;
    FClient.Answer(CallID);
  end
  else
    FClient.Reject(CallID, 486);
end;

procedure TSipClientManager.HandleCallState(Sender: TObject; CallID: TAISIPCallID;
  State: TAISIPCallState; StatusCode: Integer; const Reason: string);
begin
  if State = scDisconnected then
  begin
    if FActiveCallId = CallID then
      FActiveCallId := 0;
    if Assigned(FOnStatus) then
      FOnStatus('SIP chamada encerrada');
  end
  else if State = scConnected then
  begin
    if Assigned(FOnStatus) then
      FOnStatus('SIP em chamada');
  end;
end;

procedure TSipClientManager.HandleError(Sender: TObject; StatusCode: Integer; const Message: string);
begin
  if Assigned(FOnStatus) then
    FOnStatus(Format('SIP erro %d: %s', [StatusCode, Message]));
end;

end.
