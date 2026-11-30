unit uBroadcastRoom;

{ Reunião nativa do programa de mesa: fala o protocolo do bcastd direto pelo
  componente TAIBroadcastClient do CHATGPT (pacote openai_webrtc).

  A tela redesenha a partir do state.sync do servidor: a cada entrada, saída,
  mão levantada, troca de orador ou mudança da sala, pede um state.sync novo.

  Vídeo e áudio (componentes aiwebm_media do CHATGPT, ffmpeg por trás):
  TAIWebMPlayer mostra e toca o orador; quem recebe a palavra transmite pelo
  TAIWebMCapture (câmera+microfone ou a tela); TAIWebMRecorder grava a reunião
  em vídeo+áudio (.webm) ou só áudio (.ogg). Sem ffmpeg, o botão "Ver vídeo no
  navegador" abre a mesma sala no navegador padrão. }

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, StdCtrls, ExtCtrls, ComCtrls, Dialogs,
  LCLIntf, StrUtils, fpjson, jsonparser, aibroadcast_client, aiwebm_media;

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
    // mídia
    FVideoBox: TPaintBox;
    FPlayer: TAIWebMPlayer;
    FCapture: TAIWebMCapture;
    FRecorder: TAIWebMRecorder;
    FRoomName: string;
    FCamDevice, FMicDevice: string;
    FSpeaking: Boolean;
    FSendGen: Integer;
    FLastSpeakerKey: string;
    FLastGen: Integer;
    FPanelSpeak: TPanel;
    FBtnScreen, FBtnStopSpeak: TButton;
    FBtnRecVideo, FBtnRecAudio, FBtnRecStop: TButton;
    FLblRec: TLabel;
    procedure VideoPaint(Sender: TObject);
    procedure PlayerFrame(Sender: TObject);
    procedure CaptureChunk(Sender: TObject; const AData: RawByteString; AFirst: Boolean);
    procedure StartSending(AGen, AW, AH, AFps, AKbps: Integer);
    procedure StopSending(ANotify: Boolean);
    procedure NewIncomingStream;
    procedure UpdateMediaControls;
    procedure BtnScreenClick(Sender: TObject);
    procedure BtnStopSpeakClick(Sender: TObject);
    procedure BtnRecVideoClick(Sender: TObject);
    procedure BtnRecAudioClick(Sender: TObject);
    procedure BtnRecStopClick(Sender: TObject);
    procedure StartRecording(AMode: TAIRecordMode);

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
      ADisplayName, ARoomName, ABrowserUrl: string; const ACamDevice: string = '';
      const AMicDevice: string = '');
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
    property Player: TAIWebMPlayer read FPlayer;
    property Capture: TAIWebMCapture read FCapture;
    property Recorder: TAIWebMRecorder read FRecorder;
    property Speaking: Boolean read FSpeaking;
    { Pasta das gravações: Documentos/SalaReuniao/Gravacoes (ou a definida antes de gravar). }
    var RecordDir: string;
    procedure ClickRecord(AAudioOnly: Boolean);
    procedure ClickRecordStop;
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
  AInviteToken, ADisplayName, ARoomName, ABrowserUrl: string; const ACamDevice: string;
  const AMicDevice: string);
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
  FRoomName := ARoomName;
  FCamDevice := ACamDevice;
  FMicDevice := AMicDevice;
  FLastGen := -1;
  RecordDir := IncludeTrailingPathDelimiter(GetUserDir) + 'Documents' + PathDelim + 'SalaReuniao' +
    PathDelim + 'Gravacoes';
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
  FPanelSpeak := TPanel.Create(Self);
  FPanelSpeak.Parent := FPanelBottom;
  FPanelSpeak.Align := alLeft;
  FPanelSpeak.Width := 330;
  FPanelSpeak.BevelOuter := bvNone;
  FBtnScreen := AddButton(FPanelSpeak, 'Mostrar a tela', alLeft, @BtnScreenClick);
  FBtnScreen.Width := 150;
  FBtnStopSpeak := AddButton(FPanelSpeak, 'Encerrar minha fala', alLeft, @BtnStopSpeakClick);
  FBtnStopSpeak.Width := 165;
  FPanelSpeak.Visible := False;
  FBtnRecStop := AddButton(FPanelBottom, 'Parar gravação', alRight, @BtnRecStopClick);
  FBtnRecStop.Width := 130;
  FBtnRecAudio := AddButton(FPanelBottom, 'Gravar só áudio', alRight, @BtnRecAudioClick);
  FBtnRecAudio.Width := 130;
  FBtnRecVideo := AddButton(FPanelBottom, 'Gravar vídeo e áudio', alRight, @BtnRecVideoClick);
  FBtnRecVideo.Width := 160;
  FLblRec := TLabel.Create(Self);
  FLblRec.Parent := FPanelBottom;
  FLblRec.Align := alRight;
  FLblRec.Layout := tlCenter;
  FLblRec.BorderSpacing.Right := 8;
  FLblRec.Font.Color := clRed;
  FLblRec.Caption := '';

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
  FBtnBrowser.Visible := False;
  FVideoBox := TPaintBox.Create(Self);
  FVideoBox.Parent := FPanelStage;
  FVideoBox.Align := alClient;
  FVideoBox.OnPaint := @VideoPaint;

  FPlayer := TAIWebMPlayer.Create(Self);
  FPlayer.Width := 960;
  FPlayer.Height := 540;
  FPlayer.OnFrame := @PlayerFrame;
  FCapture := TAIWebMCapture.Create(Self);
  FCapture.OnChunk := @CaptureChunk;
  FRecorder := TAIWebMRecorder.Create(Self);
  if AIFindFFmpeg = '' then
  begin
    FLblMedia.Caption := 'ffmpeg não encontrado: o vídeo não pode ser mostrado nem transmitido por ' +
      'este programa (coloque o ffmpeg ao lado do executável). Use o navegador:';
    FBtnBrowser.Visible := FBrowserUrl <> '';
  end;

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
  if FRecorder <> nil then FRecorder.Stop;
  if FCapture <> nil then FCapture.Stop;
  if FPlayer <> nil then FPlayer.Stop;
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
  UpdateMediaControls;
end;

procedure TFormBroadcastRoom.UpdateMediaControls;
var
  Rec: Boolean;
begin
  Rec := (FRecorder <> nil) and FRecorder.Recording;
  FPanelSpeak.Visible := FSpeaking and not FEnded;
  FBtnHand.Visible := not FSpeaking;
  if (FCapture <> nil) and FCapture.Screen then FBtnScreen.Caption := 'Mostrar a câmera'
  else FBtnScreen.Caption := 'Mostrar a tela';
  FBtnRecVideo.Enabled := not Rec and not FEnded and (AIFindFFmpeg <> '');
  FBtnRecAudio.Enabled := FBtnRecVideo.Enabled;
  FBtnRecStop.Enabled := Rec;
  if Rec then
  begin
    if FRecorder.Mode = armAudioOnly then FLblRec.Caption := '● Gravando só áudio'
    else FLblRec.Caption := '● Gravando vídeo e áudio';
  end
  else
    FLblRec.Caption := '';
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
    if (Sp = nil) or (JS(Sp, 'pkey') <> FLastSpeakerKey) then
    begin
      // orador mudou. Sem orador, limpa o palco; com orador novo, o recomeço vem
      // pela geração nova (stream.reset / ClientFrame) ou por StartSending.
      if Sp = nil then FLastSpeakerKey := '' else FLastSpeakerKey := JS(Sp, 'pkey');
      if Sp = nil then
      begin
        NewIncomingStream;
        FLastGen := -1;
        FVideoBox.Invalidate;
      end;
    end;
    if (Sp <> nil) and (JS(Sp, 'pkey') <> FClient.ParticipantKey) and FSpeaking then
      StopSending(False);                     // a palavra foi para outra pessoa
    if Sp = nil then
    begin
      FLblSpeaker.Caption := 'Aguardando o organizador escolher quem vai falar.';
      if FSpeaking then StopSending(False);
    end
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
var
  D: TJSONData;
  O: TJSONObject;
begin
  if (AType = 'stream.reset') or (AType = 'media.restart') or (AType = 'media.stop.request') or
     (AType = 'media.mute') then
  begin
    D := nil;
    try D := GetJSON(AJSON); except D := nil; end;
    try
      if D is TJSONObject then
      begin
        O := TJSONObject(D);
        if AType = 'stream.reset' then
        begin
          // entrada no meio da fala: seguem o cabeçalho e os dados desde o último keyframe
          if not FSpeaking then NewIncomingStream;
          FLastGen := O.Get('gen', FLastGen);
        end
        else if (AType = 'media.restart') and FSpeaking then
          StartSending((O.Get('gen', FSendGen) + 1) and $FF, FCapture.Width, FCapture.Height, FCapture.Fps, FCapture.VideoKbps)
        else if AType = 'media.stop.request' then
          StopSending(True)
        else if (AType = 'media.mute') and FSpeaking then
        begin
          FCapture.Muted := O.Get('muted', False);
          StartSending((FSendGen + 1) and $FF, FCapture.Width, FCapture.Height, FCapture.Fps, FCapture.VideoKbps);
        end;
      end;
    finally
      D.Free;
    end;
  end;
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
  // speaker.you (recebeu a palavra) ou media.profile (nova resolução): (re)começa a transmitir
  if AIFindFFmpeg = '' then
  begin
    FLblMedia.Caption := 'Você recebeu a palavra, mas sem o ffmpeg este programa não transmite. Use o navegador.';
    Exit;
  end;
  if AWidth <= 0 then AWidth := 640;
  if AHeight <= 0 then AHeight := 360;
  if AFps <= 0 then AFps := 15;
  if AKbps <= 0 then AKbps := 600;
  StartSending(AGeneration, AWidth, AHeight, AFps, AKbps);
end;

procedure TFormBroadcastRoom.StartSending(AGen, AW, AH, AFps, AKbps: Integer);
begin
  FCapture.Stop;
  FSendGen := AGen;
  FCapture.Width := AW;
  FCapture.Height := AH;
  FCapture.Fps := AFps;
  FCapture.VideoKbps := AKbps;
  if not SameText(FCamDevice, 'Padrão do Sistema') then FCapture.VideoDevice := FCamDevice;
  if not SameText(FMicDevice, 'Padrão do Sistema') then FCapture.AudioDevice := FMicDevice;
  FClient.MediaInit('video/webm;codecs=vp8,opus', AGen, AW, AH);
  FSpeaking := True;
  NewIncomingStream;                      // a prévia local também recomeça
  if FCapture.Start then
    FLblMedia.Caption := ''
  else
    FLblMedia.Caption := 'Não foi possível abrir a câmera/microfone: ' + FCapture.LastError;
  UpdateMediaControls;
end;

procedure TFormBroadcastRoom.StopSending(ANotify: Boolean);
begin
  if not FSpeaking then Exit;
  FCapture.Stop;
  FSpeaking := False;
  if ANotify and (FClient.Status = absInRoom) then FClient.MediaStop;
  NewIncomingStream;
  FVideoBox.Invalidate;
  UpdateMediaControls;
end;

procedure TFormBroadcastRoom.CaptureChunk(Sender: TObject; const AData: RawByteString; AFirst: Boolean);
var
  Ok: Boolean;
begin
  if not FSpeaking then Exit;
  if AFirst then Ok := FClient.SendMediaFrame(BC_FRAME_INIT, FSendGen, AData)
  else Ok := FClient.SendMediaFrame(BC_FRAME_DATA, FSendGen, AData);
  // prévia local e gravação da própria fala (o servidor não devolve a mídia ao orador)
  FPlayer.Feed(AData);
  if FRecorder.Recording then FRecorder.Feed(AData);
  if not Ok then FLblMedia.Caption := 'Falha ao enviar a transmissão: ' + FClient.LastError;
end;

procedure TFormBroadcastRoom.NewIncomingStream;
begin
  FPlayer.Reset;
  if FRecorder.Recording then FRecorder.NewStream;
end;

procedure TFormBroadcastRoom.ClientFrame(Sender: TObject; const AHeader: TAIBroadcastFrameHeader;
  const AData: RawByteString);
begin
  Inc(FMediaFrames);
  Inc(FMediaBytes, Length(AData));
  if AHeader.Generation <> FLastGen then
  begin
    if FLastGen >= 0 then NewIncomingStream;
    FLastGen := AHeader.Generation;
  end;
  FPlayer.Feed(AData);
  if FRecorder.Recording then FRecorder.Feed(AData);
  if (FPlayer.LastError <> '') and (FPlayer.FramesShown = 0) then
    FLblMedia.Caption := FPlayer.LastError;
end;

procedure TFormBroadcastRoom.VideoPaint(Sender: TObject);
begin
  FPlayer.Draw(FVideoBox.Canvas, Rect(0, 0, FVideoBox.Width, FVideoBox.Height));
end;

procedure TFormBroadcastRoom.PlayerFrame(Sender: TObject);
begin
  FVideoBox.Invalidate;
end;

procedure TFormBroadcastRoom.BtnScreenClick(Sender: TObject);
begin
  FCapture.Screen := not FCapture.Screen;
  if FSpeaking then
    StartSending((FSendGen + 1) and $FF, FCapture.Width, FCapture.Height, FCapture.Fps, FCapture.VideoKbps);
end;

procedure TFormBroadcastRoom.BtnStopSpeakClick(Sender: TObject);
begin
  StopSending(True);
end;

procedure TFormBroadcastRoom.StartRecording(AMode: TAIRecordMode);
var
  Base, Safe: string;
  I: Integer;
begin
  Safe := FRoomName;
  for I := 1 to Length(Safe) do
    if Safe[I] in ['\', '/', ':', '*', '?', '"', '<', '>', '|'] then Safe[I] := '_';
  Base := IncludeTrailingPathDelimiter(RecordDir) + Safe + '_' + FormatDateTime('yyyy-mm-dd_hh-nn-ss', Now);
  if not FRecorder.Start(Base, AMode) then
    MessageDlg('Não foi possível gravar: ' + FRecorder.LastError, mtError, [mbOK], 0)
  else
    NewIncomingStream;                      // começa limpo: decodificador e gravação alinhados
  UpdateMediaControls;
end;

procedure TFormBroadcastRoom.ClickRecord(AAudioOnly: Boolean);
begin
  if AAudioOnly then StartRecording(armAudioOnly) else StartRecording(armVideoAudio);
end;

procedure TFormBroadcastRoom.ClickRecordStop;
var
  Msg: string;
begin
  FRecorder.Stop;
  UpdateMediaControls;
  if FRecorder.Files.Count = 0 then
    Msg := 'Nada foi gravado (ninguém transmitiu durante a gravação).'
  else
    Msg := 'Gravação salva em:' + LineEnding + Trim(FRecorder.Files.Text);
  FLblStatus.Caption := StringReplace(Msg, LineEnding, ' ', [rfReplaceAll]);
end;

procedure TFormBroadcastRoom.BtnRecVideoClick(Sender: TObject);
begin
  ClickRecord(False);
end;

procedure TFormBroadcastRoom.BtnRecAudioClick(Sender: TObject);
begin
  ClickRecord(True);
end;

procedure TFormBroadcastRoom.BtnRecStopClick(Sender: TObject);
begin
  ClickRecordStop;
  if FRecorder.Files.Count > 0 then
    MessageDlg(FLblStatus.Caption, mtInformation, [mbOK], 0);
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
  if FRecorder.Recording then ClickRecordStop;
  StopSending(True);
  FPlayer.Stop;
  FClient.Disconnect;
end;

end.
