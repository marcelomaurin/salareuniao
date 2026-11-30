unit uBroadcastRoom;

{ Reunião nativa do programa de mesa: fala o protocolo do bcastd direto pelo
  componente TAIBroadcastClient do CHATGPT (pacote openai_webrtc).

  A tela redesenha a partir do state.sync do servidor: a cada entrada, saída,
  mão levantada, troca de orador ou mudança da sala, pede um state.sync novo.

  Vídeo: o componente entrega os pedaços WebM do orador; a exibição e a
  transmissão de câmera no programa de mesa ainda não existem. Enquanto isso,
  o botão "Ver vídeo no navegador" abre a mesma sala no navegador padrão. }

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, StdCtrls, ExtCtrls, ComCtrls, Dialogs,
  LCLIntf, StrUtils, fpjson, jsonparser, aibroadcast_client;

type
  { TFormBroadcastRoom }
  TFormBroadcastRoom = class(TForm)
  private
    FClient: TAIBroadcastClient;
    FBrowserUrl: string;
    FSyncPending: Boolean;
    FMediaFrames: Integer;
    FMediaBytes: Int64;
    FHandUp: Boolean;
    FEnded: Boolean;

    FPanelTop: TPanel;
    FLblRoom: TLabel;
    FLblStatus: TLabel;
    FBtnLock: TButton;
    FBtnCloseRoom: TButton;
    FPanelStage: TPanel;
    FLblSpeaker: TLabel;
    FLblMedia: TLabel;
    FBtnBrowser: TButton;
    FPanelBottom: TPanel;
    FBtnHand: TButton;
    FBtnLeave: TButton;
    FPages: TPageControl;
    FLstPeople, FLstWaiting, FLstHands: TListBox;
    FKeysPeople, FKeysWaiting, FKeysHands: TStringList;
    FBtnSpeaker, FBtnKick, FBtnMute, FBtnClearSpeaker: TButton;
    FBtnAdmit, FBtnDeny, FBtnAdmitAll: TButton;
    FBtnHandAccept, FBtnHandReject: TButton;
    FMemoChat: TMemo;
    FEdtChat: TEdit;
    FBtnSend: TButton;
    FTimerSync: TTimer;
    FLocked: Boolean;
    FMutedKeys: TStringList;

    function AddButton(AParent: TWinControl; const ACaption: string; AAlign: TAlign; AClick: TNotifyEvent): TButton;
    function AddTab(const ACaption: string): TTabSheet;
    function SelectedKey(AList: TListBox; AKeys: TStringList): string;
    procedure ScheduleSync;
    procedure TimerSyncTimer(Sender: TObject);
    procedure RenderState(const AJSON: string);
    procedure UpdateAdminControls;
    procedure AppendChat(const AWho, AText: string; APrivate: Boolean);

    procedure ClientStatus(Sender: TObject; AStatus: TAIBroadcastStatus; const AText: string);
    procedure ClientMessage(Sender: TObject; const AType, AJSON: string);
    procedure ClientStateSync(Sender: TObject; const AType, AJSON: string);
    procedure ClientChat(Sender: TObject; const AFromKey, AFromName, AText: string; APrivate: Boolean);
    procedure ClientSpeakerYou(Sender: TObject; AGeneration, AWidth, AHeight, AFps, AKbps: Integer);
    procedure ClientFrame(Sender: TObject; const AHeader: TAIBroadcastFrameHeader; const AData: RawByteString);
    procedure ClientAck(Sender: TObject; const ARef, ACommand, AStatus, AError: string);
    procedure ClientError(Sender: TObject; const ACode, AMessage: string);
    procedure ClientGoodbye(Sender: TObject; const AState, AReason: string);

    procedure BtnHandClick(Sender: TObject);
    procedure BtnLeaveClick(Sender: TObject);
    procedure BtnBrowserClick(Sender: TObject);
    procedure BtnLockClick(Sender: TObject);
    procedure BtnCloseRoomClick(Sender: TObject);
    procedure BtnSpeakerClick(Sender: TObject);
    procedure BtnClearSpeakerClick(Sender: TObject);
    procedure BtnKickClick(Sender: TObject);
    procedure BtnMuteClick(Sender: TObject);
    procedure BtnAdmitClick(Sender: TObject);
    procedure BtnDenyClick(Sender: TObject);
    procedure BtnAdmitAllClick(Sender: TObject);
    procedure BtnHandAcceptClick(Sender: TObject);
    procedure BtnHandRejectClick(Sender: TObject);
    procedure BtnSendClick(Sender: TObject);
    procedure EdtChatKeyPress(Sender: TObject; var Key: Char);
    procedure FormCloseQuery(Sender: TObject; var CanClose: Boolean);
  public
    constructor CreateRoom(AOwner: TComponent; const AUrl, AOrigin, ARoomToken, AInviteToken,
      ADisplayName, ARoomName, ABrowserUrl: string);
    destructor Destroy; override;
    { Conecta ao servidor. False com a mensagem em AError. }
    function Start(out AError: string): Boolean;
    property Client: TAIBroadcastClient read FClient;
    // Para testes automáticos
    property LstPeople: TListBox read FLstPeople;
    property LstWaiting: TListBox read FLstWaiting;
    property LstHands: TListBox read FLstHands;
    property MemoChat: TMemo read FMemoChat;
    property EdtChat: TEdit read FEdtChat;
    property LblSpeaker: TLabel read FLblSpeaker;
    property LblStatus: TLabel read FLblStatus;
    property LblMedia: TLabel read FLblMedia;
    property MediaFrames: Integer read FMediaFrames;
    procedure ClickAdmit;
    procedure ClickHandAccept;
    procedure ClickSend;
    procedure ClickKick;
  end;

implementation

function JS(O: TJSONObject; const N: string; const D: string = ''): string;
var
  X: TJSONData;
begin
  Result := D;
  if O = nil then Exit;
  X := O.Find(N);
  if (X <> nil) and not (X.JSONType in [jtNull, jtObject, jtArray]) then Result := X.AsString;
end;

function JB(O: TJSONObject; const N: string): Boolean;
var
  X: TJSONData;
begin
  Result := False;
  if O = nil then Exit;
  X := O.Find(N);
  if (X <> nil) and (X.JSONType = jtBoolean) then Result := X.AsBoolean;
end;

{ TFormBroadcastRoom }

constructor TFormBroadcastRoom.CreateRoom(AOwner: TComponent; const AUrl, AOrigin, ARoomToken,
  AInviteToken, ADisplayName, ARoomName, ABrowserUrl: string);
var
  Tab: TTabSheet;
  P: TPanel;
begin
  inherited CreateNew(AOwner);
  Caption := 'Reunião · ' + ARoomName;
  Width := 1100;
  Height := 700;
  Position := poScreenCenter;
  OnCloseQuery := @FormCloseQuery;
  FBrowserUrl := ABrowserUrl;
  FKeysPeople := TStringList.Create;
  FKeysWaiting := TStringList.Create;
  FKeysHands := TStringList.Create;
  FMutedKeys := TStringList.Create;

  // Topo
  FPanelTop := TPanel.Create(Self);
  FPanelTop.Parent := Self;
  FPanelTop.Align := alTop;
  FPanelTop.Height := 44;
  FPanelTop.BevelOuter := bvNone;
  FBtnCloseRoom := AddButton(FPanelTop, 'Encerrar para todos', alRight, @BtnCloseRoomClick);
  FBtnCloseRoom.Width := 170;
  FBtnLock := AddButton(FPanelTop, 'Trancar sala', alRight, @BtnLockClick);
  FLblRoom := TLabel.Create(Self);
  FLblRoom.Parent := FPanelTop;
  FLblRoom.Align := alLeft;
  FLblRoom.Layout := tlCenter;
  FLblRoom.BorderSpacing.Left := 12;
  FLblRoom.Font.Style := [fsBold];
  FLblRoom.Font.Size := 12;
  FLblRoom.Caption := ARoomName;
  FLblStatus := TLabel.Create(Self);
  FLblStatus.Parent := FPanelTop;
  FLblStatus.Align := alClient;
  FLblStatus.Layout := tlCenter;
  FLblStatus.BorderSpacing.Left := 16;
  FLblStatus.Caption := 'Conectando...';

  // Rodapé
  FPanelBottom := TPanel.Create(Self);
  FPanelBottom.Parent := Self;
  FPanelBottom.Align := alBottom;
  FPanelBottom.Height := 44;
  FPanelBottom.BevelOuter := bvNone;
  FBtnLeave := AddButton(FPanelBottom, 'Sair', alRight, @BtnLeaveClick);
  FBtnHand := AddButton(FPanelBottom, '✋ Pedir a palavra', alLeft, @BtnHandClick);
  FBtnHand.Width := 180;

  // Painel lateral
  FPages := TPageControl.Create(Self);
  FPages.Parent := Self;
  FPages.Align := alRight;
  FPages.Width := 380;

  Tab := AddTab('Pessoas');
  P := TPanel.Create(Self); P.Parent := Tab; P.Align := alBottom; P.Height := 72; P.BevelOuter := bvNone;
  FBtnSpeaker := AddButton(P, 'Dar a palavra', alLeft, @BtnSpeakerClick);
  FBtnMute := AddButton(P, 'Silenciar', alLeft, @BtnMuteClick);
  FBtnKick := AddButton(P, 'Retirar', alLeft, @BtnKickClick);
  FBtnClearSpeaker := AddButton(P, 'Tirar a palavra', alBottom, @BtnClearSpeakerClick);
  FLstPeople := TListBox.Create(Self); FLstPeople.Parent := Tab; FLstPeople.Align := alClient;

  Tab := AddTab('Espera');
  P := TPanel.Create(Self); P.Parent := Tab; P.Align := alBottom; P.Height := 36; P.BevelOuter := bvNone;
  FBtnAdmit := AddButton(P, 'Aceitar', alLeft, @BtnAdmitClick);
  FBtnDeny := AddButton(P, 'Recusar', alLeft, @BtnDenyClick);
  FBtnAdmitAll := AddButton(P, 'Aceitar todos', alLeft, @BtnAdmitAllClick);
  FLstWaiting := TListBox.Create(Self); FLstWaiting.Parent := Tab; FLstWaiting.Align := alClient;

  Tab := AddTab('Mãos');
  P := TPanel.Create(Self); P.Parent := Tab; P.Align := alBottom; P.Height := 36; P.BevelOuter := bvNone;
  FBtnHandAccept := AddButton(P, 'Dar a palavra', alLeft, @BtnHandAcceptClick);
  FBtnHandReject := AddButton(P, 'Recusar', alLeft, @BtnHandRejectClick);
  FLstHands := TListBox.Create(Self); FLstHands.Parent := Tab; FLstHands.Align := alClient;

  Tab := AddTab('Chat');
  P := TPanel.Create(Self); P.Parent := Tab; P.Align := alBottom; P.Height := 34; P.BevelOuter := bvNone;
  FBtnSend := AddButton(P, 'Enviar', alRight, @BtnSendClick);
  FEdtChat := TEdit.Create(Self); FEdtChat.Parent := P; FEdtChat.Align := alClient;
  FEdtChat.MaxLength := 2000; FEdtChat.OnKeyPress := @EdtChatKeyPress;
  FMemoChat := TMemo.Create(Self); FMemoChat.Parent := Tab; FMemoChat.Align := alClient;
  FMemoChat.ReadOnly := True; FMemoChat.ScrollBars := ssAutoVertical; FMemoChat.WordWrap := True;

  // Palco
  FPanelStage := TPanel.Create(Self);
  FPanelStage.Parent := Self;
  FPanelStage.Align := alClient;
  FPanelStage.BevelOuter := bvNone;
  FPanelStage.Color := clBlack;
  FLblSpeaker := TLabel.Create(Self);
  FLblSpeaker.Parent := FPanelStage;
  FLblSpeaker.Align := alTop;
  FLblSpeaker.Alignment := taCenter;
  FLblSpeaker.BorderSpacing.Top := 40;
  FLblSpeaker.Font.Size := 16;
  FLblSpeaker.Font.Color := clWhite;
  FLblSpeaker.Caption := 'Aguardando o organizador escolher quem vai falar.';
  FLblMedia := TLabel.Create(Self);
  FLblMedia.Parent := FPanelStage;
  FLblMedia.Align := alTop;
  FLblMedia.Alignment := taCenter;
  FLblMedia.BorderSpacing.Top := 16;
  FLblMedia.Font.Color := clSilver;
  FLblMedia.WordWrap := True;
  FLblMedia.Caption := '';
  // alTop empilha pela posição: orador em cima, situação do vídeo embaixo
  FLblSpeaker.Top := 0;
  FLblMedia.Top := 200;
  FBtnBrowser := TButton.Create(Self);
  FBtnBrowser.Parent := FPanelStage;
  FBtnBrowser.Caption := 'Ver vídeo no navegador';
  FBtnBrowser.Width := 220;
  FBtnBrowser.Height := 32;
  FBtnBrowser.AnchorSideTop.Control := FLblMedia;
  FBtnBrowser.AnchorSideTop.Side := asrBottom;
  FBtnBrowser.AnchorSideLeft.Control := FPanelStage;
  FBtnBrowser.AnchorSideLeft.Side := asrCenter;
  FBtnBrowser.BorderSpacing.Top := 20;
  FBtnBrowser.OnClick := @BtnBrowserClick;
  FBtnBrowser.Visible := FBrowserUrl <> '';

  FTimerSync := TTimer.Create(Self);
  FTimerSync.Interval := 150;
  FTimerSync.Enabled := False;
  FTimerSync.OnTimer := @TimerSyncTimer;

  FClient := TAIBroadcastClient.Create(Self);
  FClient.Url := AUrl;
  FClient.Origin := AOrigin;
  FClient.RoomToken := ARoomToken;
  FClient.InviteToken := AInviteToken;
  FClient.DisplayName := ADisplayName;
  FClient.ClientName := 'desktop';
  FClient.OnStatus := @ClientStatus;
  FClient.OnMessage := @ClientMessage;
  FClient.OnStateSync := @ClientStateSync;
  FClient.OnChat := @ClientChat;
  FClient.OnSpeakerYou := @ClientSpeakerYou;
  FClient.OnMediaFrame := @ClientFrame;
  FClient.OnAck := @ClientAck;
  FClient.OnServerError := @ClientError;
  FClient.OnGoodbye := @ClientGoodbye;
  UpdateAdminControls;
end;

destructor TFormBroadcastRoom.Destroy;
begin
  if FClient <> nil then
  begin
    FClient.Disconnect;
    FreeAndNil(FClient);
  end;
  FKeysPeople.Free;
  FKeysWaiting.Free;
  FKeysHands.Free;
  FMutedKeys.Free;
  inherited Destroy;
end;

function TFormBroadcastRoom.Start(out AError: string): Boolean;
begin
  Result := FClient.Connect;
  AError := FClient.LastError;
end;

function TFormBroadcastRoom.AddButton(AParent: TWinControl; const ACaption: string; AAlign: TAlign;
  AClick: TNotifyEvent): TButton;
begin
  Result := TButton.Create(Self);
  Result.Parent := AParent;
  Result.Caption := ACaption;
  Result.Align := AAlign;
  Result.Width := 120;
  Result.BorderSpacing.Around := 4;
  Result.OnClick := AClick;
end;

function TFormBroadcastRoom.AddTab(const ACaption: string): TTabSheet;
begin
  Result := FPages.AddTabSheet;
  Result.Caption := ACaption;
end;

function TFormBroadcastRoom.SelectedKey(AList: TListBox; AKeys: TStringList): string;
begin
  Result := '';
  if (AList.ItemIndex >= 0) and (AList.ItemIndex < AKeys.Count) then
    Result := AKeys[AList.ItemIndex];
end;

procedure TFormBroadcastRoom.UpdateAdminControls;
var
  Adm: Boolean;
begin
  Adm := FClient.IsAdmin and not FEnded;
  FBtnLock.Visible := Adm;
  FBtnCloseRoom.Visible := Adm;
  FBtnSpeaker.Enabled := Adm;
  FBtnKick.Enabled := Adm;
  FBtnMute.Enabled := Adm;
  FBtnClearSpeaker.Enabled := Adm;
  FBtnAdmit.Enabled := Adm;
  FBtnDeny.Enabled := Adm;
  FBtnAdmitAll.Enabled := Adm;
  FBtnHandAccept.Enabled := Adm;
  FBtnHandReject.Enabled := Adm;
  FPages.Pages[1].TabVisible := Adm;      // Espera só para o organizador
  FBtnHand.Enabled := (FClient.Status = absInRoom) and not FEnded;
  FBtnSend.Enabled := (FClient.Status = absInRoom) and not FEnded;
  if FLocked then FBtnLock.Caption := 'Destrancar sala' else FBtnLock.Caption := 'Trancar sala';
end;

procedure TFormBroadcastRoom.ScheduleSync;
begin
  // Junta vários eventos seguidos num único pedido de state.sync.
  if (FClient.Status = absInRoom) and not FSyncPending then
  begin
    FSyncPending := True;
    FTimerSync.Enabled := True;
  end;
end;

procedure TFormBroadcastRoom.TimerSyncTimer(Sender: TObject);
begin
  FTimerSync.Enabled := False;
  FSyncPending := False;
  if FClient.Status = absInRoom then
    FClient.RequestStateSync;
end;

procedure TFormBroadcastRoom.RenderState(const AJSON: string);
var
  D: TJSONData;
  O, Room, Sp, P: TJSONObject;
  A: TJSONArray;
  I: Integer;
  Line: string;

  procedure FillList(AList: TListBox; AKeys: TStringList; const AName: string; AWithHand: Boolean);
  var
    J, Keep: Integer;
    KeepKey: string;
  begin
    KeepKey := SelectedKey(AList, AKeys);
    AList.Items.BeginUpdate;
    try
      AList.Items.Clear;
      AKeys.Clear;
      if O.Find(AName) is TJSONArray then
      begin
        A := TJSONArray(O.Find(AName));
        for J := 0 to A.Count - 1 do
          if A.Items[J] is TJSONObject then
          begin
            P := TJSONObject(A.Items[J]);
            Line := JS(P, 'name');
            if JS(P, 'role') = 'admin' then Line := Line + ' (organizador)';
            if JS(P, 'pkey') = FClient.ParticipantKey then Line := Line + ' · você';
            if AWithHand and JB(P, 'hand') then Line := Line + ' ✋';
            if JB(P, 'muted') then Line := Line + ' · silenciado';
            if JS(P, 'ip') <> '' then Line := Line + ' · ' + JS(P, 'ip');
            AList.Items.Add(Line);
            AKeys.Add(JS(P, 'pkey'));
          end;
      end;
      Keep := AKeys.IndexOf(KeepKey);
      if Keep >= 0 then AList.ItemIndex := Keep;
    finally
      AList.Items.EndUpdate;
    end;
  end;

begin
  D := nil;
  try
    D := GetJSON(AJSON);
  except
    D := nil;
  end;
  if not (D is TJSONObject) then
  begin
    D.Free;
    Exit;
  end;
  O := TJSONObject(D);
  try
    Room := nil;
    if O.Find('room') is TJSONObject then Room := TJSONObject(O.Find('room'));
    FLocked := JB(Room, 'locked');
    Sp := nil;
    if (Room <> nil) and (Room.Find('speaker') is TJSONObject) then Sp := TJSONObject(Room.Find('speaker'));
    if Sp = nil then
      FLblSpeaker.Caption := 'Aguardando o organizador escolher quem vai falar.'
    else if JS(Sp, 'pkey') = FClient.ParticipantKey then
      FLblSpeaker.Caption := 'Você está com a palavra'
    else if JB(Sp, 'live') then
      FLblSpeaker.Caption := '● AO VIVO · ' + JS(Sp, 'name')
    else
      FLblSpeaker.Caption := JS(Sp, 'name') + ' vai falar (preparando a câmera)';
    FillList(FLstPeople, FKeysPeople, 'participants', True);
    FillList(FLstWaiting, FKeysWaiting, 'waiting', False);
    FillList(FLstHands, FKeysHands, 'hand_queue', False);
    if FClient.IsAdmin then
      FPages.Pages[1].Caption := 'Espera (' + IntToStr(FLstWaiting.Count) + ')';
    FPages.Pages[2].Caption := 'Mãos (' + IntToStr(FLstHands.Count) + ')';
    FHandUp := FKeysHands.IndexOf(FClient.ParticipantKey) >= 0;
    if FHandUp then FBtnHand.Caption := 'Baixar a mão' else FBtnHand.Caption := '✋ Pedir a palavra';
    // Chat inicial (histórico) só na primeira vez
    if (FMemoChat.Lines.Count = 0) and (O.Find('chat') is TJSONArray) then
    begin
      A := TJSONArray(O.Find('chat'));
      for I := 0 to A.Count - 1 do
        if A.Items[I] is TJSONObject then
          AppendChat(JS(TJSONObject(A.Items[I]), 'name'), JS(TJSONObject(A.Items[I]), 'text'), False);
    end;
  finally
    O.Free;
  end;
  UpdateAdminControls;
end;

procedure TFormBroadcastRoom.AppendChat(const AWho, AText: string; APrivate: Boolean);
var
  Prefix: string;
begin
  Prefix := FormatDateTime('hh:nn', Now) + ' ' + AWho;
  if APrivate then Prefix := Prefix + ' (privado)';
  FMemoChat.Lines.Add(Prefix + ': ' + AText);
  FMemoChat.SelStart := Length(FMemoChat.Text);
end;

{ ---- eventos do cliente ---- }

procedure TFormBroadcastRoom.ClientStatus(Sender: TObject; AStatus: TAIBroadcastStatus; const AText: string);
begin
  case AStatus of
    absConnecting: FLblStatus.Caption := 'Conectando...';
    absWaiting: FLblStatus.Caption := 'Na sala de espera: aguardando o organizador aceitar';
    absInRoom: FLblStatus.Caption := 'Na sala como ' + FClient.AssignedName;
    absClosed: FLblStatus.Caption := 'Reunião encerrada: ' + AText;
    absDisconnected: FLblStatus.Caption := 'Desconectado: ' + AText;
  end;
  if AStatus in [absClosed, absDisconnected] then FEnded := True;
  UpdateAdminControls;
end;

procedure TFormBroadcastRoom.ClientMessage(Sender: TObject; const AType, AJSON: string);
begin
  if (AType = 'lobby.join') or (AType = 'lobby.leave') or (AType = 'participant.joined') or
     (AType = 'participant.left') or (AType = 'participant.state') or (AType = 'hand.queue') or
     (AType = 'speaker.changed') or (AType = 'room.state') or (AType = 'admitted') then
    ScheduleSync;
end;

procedure TFormBroadcastRoom.ClientStateSync(Sender: TObject; const AType, AJSON: string);
begin
  RenderState(AJSON);
end;

procedure TFormBroadcastRoom.ClientChat(Sender: TObject; const AFromKey, AFromName, AText: string;
  APrivate: Boolean);
begin
  AppendChat(AFromName, AText, APrivate);
end;

procedure TFormBroadcastRoom.ClientSpeakerYou(Sender: TObject; AGeneration, AWidth, AHeight, AFps, AKbps: Integer);
begin
  FLblMedia.Caption := 'Você recebeu a palavra. A transmissão de câmera e microfone pelo programa de mesa ' +
    'ainda não está disponível: use "Ver vídeo no navegador" para transmitir.';
end;

procedure TFormBroadcastRoom.ClientFrame(Sender: TObject; const AHeader: TAIBroadcastFrameHeader;
  const AData: RawByteString);
begin
  Inc(FMediaFrames);
  Inc(FMediaBytes, Length(AData));
  FLblMedia.Caption := Format('Recebendo a transmissão: %d pedaços, %.1f MB. A exibição do vídeo no ' +
    'programa de mesa ainda não está disponível.', [FMediaFrames, FMediaBytes / 1048576]);
end;

procedure TFormBroadcastRoom.ClientAck(Sender: TObject; const ARef, ACommand, AStatus, AError: string);
begin
  if AStatus = 'failed' then
    FLblStatus.Caption := 'Comando ' + ACommand + ' recusado: ' + AError;
end;

procedure TFormBroadcastRoom.ClientError(Sender: TObject; const ACode, AMessage: string);
begin
  FLblStatus.Caption := 'Erro do servidor: ' + ACode + IfThen(AMessage <> '', ' (' + AMessage + ')', '');
end;

procedure TFormBroadcastRoom.ClientGoodbye(Sender: TObject; const AState, AReason: string);
var
  Msg: string;
begin
  FEnded := True;
  if AReason = 'kicked' then Msg := 'Você foi retirado da reunião.'
  else if AReason = 'banned' then Msg := 'Você foi bloqueado nesta reunião.'
  else if AReason = 'room_closed' then Msg := 'O organizador encerrou a reunião.'
  else if AReason = 'denied' then Msg := 'O organizador recusou a sua entrada.'
  else if AReason = 'replaced' then Msg := 'Você entrou nesta reunião por outra janela.'
  else Msg := 'Reunião encerrada (' + AReason + ').';
  FLblSpeaker.Caption := Msg;
  FLblStatus.Caption := Msg;
  UpdateAdminControls;
end;

{ ---- botões ---- }

procedure TFormBroadcastRoom.BtnHandClick(Sender: TObject);
begin
  if FHandUp then FClient.HandLower else FClient.HandRaise;
end;

procedure TFormBroadcastRoom.BtnLeaveClick(Sender: TObject);
begin
  Close;
end;

procedure TFormBroadcastRoom.BtnBrowserClick(Sender: TObject);
begin
  if FBrowserUrl <> '' then OpenURL(FBrowserUrl);
end;

procedure TFormBroadcastRoom.BtnLockClick(Sender: TObject);
begin
  FClient.AdminLock(not FLocked);
end;

procedure TFormBroadcastRoom.BtnCloseRoomClick(Sender: TObject);
begin
  if MessageDlg('Encerrar a reunião para todos?', mtConfirmation, [mbYes, mbNo], 0) = mrYes then
    FClient.AdminClose;
end;

procedure TFormBroadcastRoom.BtnSpeakerClick(Sender: TObject);
var
  K: string;
begin
  K := SelectedKey(FLstPeople, FKeysPeople);
  if K <> '' then FClient.AdminSpeakerSet(K);
end;

procedure TFormBroadcastRoom.BtnClearSpeakerClick(Sender: TObject);
begin
  FClient.AdminSpeakerClear;
end;

procedure TFormBroadcastRoom.BtnKickClick(Sender: TObject);
begin
  ClickKick;
end;

procedure TFormBroadcastRoom.ClickKick;
var
  K: string;
begin
  K := SelectedKey(FLstPeople, FKeysPeople);
  if (K <> '') and (K <> FClient.ParticipantKey) then FClient.AdminKick(K);
end;

procedure TFormBroadcastRoom.BtnMuteClick(Sender: TObject);
var
  K: string;
  Muted: Boolean;
begin
  K := SelectedKey(FLstPeople, FKeysPeople);
  if K = '' then Exit;
  Muted := Pos('silenciado', FLstPeople.Items[FLstPeople.ItemIndex]) > 0;
  FClient.AdminMute(K, not Muted);
end;

procedure TFormBroadcastRoom.BtnAdmitClick(Sender: TObject);
begin
  ClickAdmit;
end;

procedure TFormBroadcastRoom.ClickAdmit;
var
  K: string;
begin
  if (FLstWaiting.ItemIndex < 0) and (FLstWaiting.Count > 0) then FLstWaiting.ItemIndex := 0;
  K := SelectedKey(FLstWaiting, FKeysWaiting);
  if K <> '' then FClient.AdminAdmit(K);
end;

procedure TFormBroadcastRoom.BtnDenyClick(Sender: TObject);
var
  K: string;
begin
  K := SelectedKey(FLstWaiting, FKeysWaiting);
  if K <> '' then FClient.AdminDeny(K);
end;

procedure TFormBroadcastRoom.BtnAdmitAllClick(Sender: TObject);
begin
  FClient.AdminAdmitAll;
end;

procedure TFormBroadcastRoom.BtnHandAcceptClick(Sender: TObject);
begin
  ClickHandAccept;
end;

procedure TFormBroadcastRoom.ClickHandAccept;
var
  K: string;
begin
  if (FLstHands.ItemIndex < 0) and (FLstHands.Count > 0) then FLstHands.ItemIndex := 0;
  K := SelectedKey(FLstHands, FKeysHands);
  if K <> '' then FClient.AdminHandAccept(K);
end;

procedure TFormBroadcastRoom.BtnHandRejectClick(Sender: TObject);
var
  K: string;
begin
  K := SelectedKey(FLstHands, FKeysHands);
  if K <> '' then FClient.AdminHandReject(K);
end;

procedure TFormBroadcastRoom.BtnSendClick(Sender: TObject);
begin
  ClickSend;
end;

procedure TFormBroadcastRoom.ClickSend;
begin
  if Trim(FEdtChat.Text) = '' then Exit;
  if FClient.ChatSend(FEdtChat.Text) <> '' then
    FEdtChat.Text := '';
end;

procedure TFormBroadcastRoom.EdtChatKeyPress(Sender: TObject; var Key: Char);
begin
  if Key = #13 then
  begin
    Key := #0;
    ClickSend;
  end;
end;

procedure TFormBroadcastRoom.FormCloseQuery(Sender: TObject; var CanClose: Boolean);
begin
  CanClose := True;
  FTimerSync.Enabled := False;
  FClient.Disconnect;
end;

end.
