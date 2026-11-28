unit uMeetingView;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, StrUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  LCLType, Types, uIcqTheme, uApiClient, setmain;

type
  { TFormMeetingView }
  TFormMeetingView = class(TForm)
    BtnCam: TButton;
    BtnCloseRoom: TButton;
    BtnHand: TButton;
    BtnLeave: TButton;
    BtnMic: TButton;
    BtnOpenRoom: TButton;
    BtnSendChat: TButton;
    EdtChat: TEdit;
    LblChatHeader: TLabel;
    LblParticipantsHeader: TLabel;
    LblRoomStatus: TLabel;
    LblRoomTitle: TLabel;
    LblTimer: TLabel;
    LstParticipants: TListBox;
    MemoChat: TMemo;
    PaintBoxHeaderFlower: TPaintBox;
    PaintBoxStage: TPaintBox;
    PanelChat: TPanel;
    PanelChatInput: TPanel;
    PanelLeft: TPanel;
    PanelStage: TPanel;
    PanelTop: TPanel;
    Splitter1: TSplitter;
    TimerClock: TTimer;
    TimerSync: TTimer;
    procedure BtnCamClick(Sender: TObject);
    procedure BtnCloseRoomClick(Sender: TObject);
    procedure BtnHandClick(Sender: TObject);
    procedure BtnLeaveClick(Sender: TObject);
    procedure BtnMicClick(Sender: TObject);
    procedure BtnOpenRoomClick(Sender: TObject);
    procedure BtnSendChatClick(Sender: TObject);
    procedure EdtChatKeyDown(Sender: TObject; var Key: Word; Shift: TShiftState);
    procedure FormCreate(Sender: TObject);
    procedure FormShow(Sender: TObject);
    procedure LstParticipantsDrawItem(Control: TWinControl; Index: Integer;
      ARect: TRect; State: TOwnerDrawState);
    procedure PaintBoxHeaderFlowerPaint(Sender: TObject);
    procedure PaintBoxStagePaint(Sender: TObject);
    procedure TimerClockTimer(Sender: TObject);
    procedure TimerSyncTimer(Sender: TObject);
  private
    FRoomId: Integer;
    FRoom: TRoomItem;
    FParticipants: TRoomParticipantArray;
    FHostToken: string;
    FElapsedSec: Integer;
    FMicOn: Boolean;
    FCamOn: Boolean;
    FHandUp: Boolean;
    FLastMsgId: Integer;
    procedure RefreshRoomData;
    procedure RefreshChat;
    procedure UpdateActionButtons;
  public
    procedure LoadRoom(ARoomId: Integer); overload;
    procedure LoadRoom(ARoomId: Integer; AForceCamOn, AForceMicOn: Boolean); overload;
  end;

var
  FormMeetingView: TFormMeetingView;

implementation

{$R *.lfm}

{ TFormMeetingView }

procedure TFormMeetingView.FormCreate(Sender: TObject);
begin
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);
  FRoomId := 0;
  FHostToken := '';
  FElapsedSec := 0;
  if FSetMain <> nil then
  begin
    FMicOn := FSetMain.StartMicOn;
    FCamOn := FSetMain.StartCamOn;
  end
  else
  begin
    FMicOn := True;
    FCamOn := True;
  end;
  FHandUp := False;
  FLastMsgId := 0;
  UpdateActionButtons;

  Color := ICQ_SILVER_BG;
  PanelTop.Color := ICQ_HEADER_BLUE;
  PanelLeft.Color := ICQ_SILVER_BG;
  PanelChat.Color := ICQ_SILVER_BG;
  PanelChatInput.Color := ICQ_SILVER_BG;
  LstParticipants.Color := ICQ_LIST_BG;
end;

procedure TFormMeetingView.LoadRoom(ARoomId: Integer);
begin
  FRoomId := ARoomId;
end;

procedure TFormMeetingView.LoadRoom(ARoomId: Integer; AForceCamOn, AForceMicOn: Boolean);
begin
  FRoomId := ARoomId;
  FCamOn := AForceCamOn;
  FMicOn := AForceMicOn;
  UpdateActionButtons;
end;

procedure TFormMeetingView.FormShow(Sender: TObject);
begin
  RefreshRoomData;
  RefreshChat;
  TimerClock.Enabled := True;
  TimerSync.Enabled := True;
end;

procedure TFormMeetingView.RefreshRoomData;
var
  ErrMsg: string;
  I: Integer;
begin
  if FRoomId <= 0 then
    Exit;

  if ApiClient.GetRoomDetails(FRoomId, FRoom, FParticipants, FHostToken, ErrMsg) then
  begin
    Caption := 'Sala: ' + FRoom.Name + ' · Sala Reunião Desktop';
    LblRoomTitle.Caption := FRoom.Name;
    LblRoomStatus.Caption := 'Status: ' + UpperCase(FRoom.Status) + ' · Anfitrião: ' + FRoom.OwnerName;
    UpdateActionButtons;

    LstParticipants.Items.BeginUpdate;
    try
      LstParticipants.Items.Clear;
      for I := 0 to High(FParticipants) do
        LstParticipants.Items.Add(FParticipants[I].DisplayName);
    finally
      LstParticipants.Items.EndUpdate;
    end;
    LblParticipantsHeader.Caption := Format('Participantes (%d)', [Length(FParticipants)]);
    PaintBoxHeaderFlower.Invalidate;
    PaintBoxStage.Invalidate;
  end
  else
  begin
    LblRoomStatus.Caption := 'Erro ao carregar sala: ' + ErrMsg;
  end;
end;

procedure TFormMeetingView.RefreshChat;
var
  Msgs: TChatMessageArray;
  ErrMsg: string;
  I: Integer;
begin
  if FHostToken = '' then
    Exit;
  if ApiClient.FetchChatHistory(FHostToken, Msgs, ErrMsg) then
  begin
    for I := 0 to High(Msgs) do
    begin
      if Msgs[I].Id > FLastMsgId then
      begin
        FLastMsgId := Msgs[I].Id;
        MemoChat.Lines.Add(Format('[%s] %s: %s',
          [Copy(Msgs[I].CreatedAt, 12, 5), Msgs[I].DisplayName, Msgs[I].MessageText]));
      end;
    end;
  end;
end;

procedure TFormMeetingView.UpdateActionButtons;
begin
  BtnOpenRoom.Enabled := (FRoom.Status <> 'open') and (FRoom.Status <> 'cancelled');
  BtnCloseRoom.Enabled := (FRoom.Status = 'open');
  BtnMic.Caption := IfThen(FMicOn, 'Mic: ON', 'Mic: OFF');
  BtnCam.Caption := IfThen(FCamOn, 'Câm: ON', 'Câm: OFF');
  BtnHand.Caption := IfThen(FHandUp, 'Mão: ↑', 'Levantar Mão');
end;

procedure TFormMeetingView.PaintBoxHeaderFlowerPaint(Sender: TObject);
var
  Col: TColor;
begin
  PaintBoxHeaderFlower.Canvas.Brush.Color := ICQ_HEADER_BLUE;
  PaintBoxHeaderFlower.Canvas.FillRect(0, 0, PaintBoxHeaderFlower.Width, PaintBoxHeaderFlower.Height);

  if FRoom.Status = 'open' then
    Col := ICQ_GREEN
  else if FRoom.Status = 'closed' then
    Col := ICQ_RED
  else
    Col := ICQ_YELLOW;

  DrawIcqFlower(PaintBoxHeaderFlower.Canvas,
    PaintBoxHeaderFlower.Width div 2,
    PaintBoxHeaderFlower.Height div 2, 16, Col, True);
end;

procedure TFormMeetingView.PaintBoxStagePaint(Sender: TObject);
var
  C: TCanvas;
  W, H: Integer;
  StageMsg, SubMsg: string;
begin
  C := PaintBoxStage.Canvas;
  W := PaintBoxStage.Width;
  H := PaintBoxStage.Height;

  C.Brush.Color := $00201810; // Palco escuro estilo Teams
  C.FillRect(0, 0, W, H);

  if FRoom.Status = 'open' then
    DrawIcqFlower(C, W div 2, (H div 2) - 24, 34, ICQ_GREEN, True)
  else
    DrawIcqFlower(C, W div 2, (H div 2) - 24, 34, ICQ_YELLOW, True);

  C.Brush.Style := bsClear;
  C.Font.Color := clWhite;
  C.Font.Size := 13;
  C.Font.Style := [fsBold];
  StageMsg := FRoom.Name;
  if StageMsg = '' then
    StageMsg := 'Sala de Reunião';
  C.TextOut((W - C.TextWidth(StageMsg)) div 2, (H div 2) + 18, StageMsg);

  C.Font.Size := 9;
  C.Font.Style := [];
  C.Font.Color := $00D0D0D0;
  if FRoom.Status = 'open' then
    SubMsg := 'Sala aberta no cliente desktop · ' + IfThen(FCamOn, 'Câmera ativa', 'Câmera desligada')
  else
    SubMsg := 'Sala ' + UpperCase(FRoom.Status) + ' · Clique em "Abrir Sala" para iniciar';
  C.TextOut((W - C.TextWidth(SubMsg)) div 2, (H div 2) + 44, SubMsg);
  C.Brush.Style := bsSolid;
end;

procedure TFormMeetingView.LstParticipantsDrawItem(Control: TWinControl;
  Index: Integer; ARect: TRect; State: TOwnerDrawState);
var
  C: TCanvas;
  P: TRoomParticipant;
  Col: TColor;
begin
  if (Index < 0) or (Index >= Length(FParticipants)) then
    Exit;
  P := FParticipants[Index];
  C := LstParticipants.Canvas;

  if odSelected in State then
    C.Brush.Color := ICQ_LIST_SEL_BG
  else
    C.Brush.Color := ICQ_LIST_BG;
  C.FillRect(ARect);

  if P.Status = 'approved' then
    Col := ICQ_GREEN
  else if P.Status = 'waiting' then
    Col := ICQ_YELLOW
  else if P.Status = 'rejected' then
    Col := ICQ_RED
  else
    Col := ICQ_GRAY;

  DrawIcqFlower(C, ARect.Left + 14, (ARect.Top + ARect.Bottom) div 2, 7, Col, False);

  C.Brush.Style := bsClear;
  C.Font.Color := ICQ_TEXT_DARK;
  C.TextOut(ARect.Left + 28, ARect.Top + 5, P.DisplayName);

  C.Font.Color := ICQ_TEXT_MUTED;
  C.Font.Size := 8;
  C.TextOut(ARect.Right - C.TextWidth(P.Status) - 8, ARect.Top + 6, P.Status);
  C.Font.Size := 9;
  C.Brush.Style := bsSolid;
end;

procedure TFormMeetingView.BtnOpenRoomClick(Sender: TObject);
var
  ErrMsg: string;
begin
  if ApiClient.RoomAction(FRoomId, 'open', ErrMsg) then
    RefreshRoomData
  else
    ShowMessage('Erro ao abrir sala: ' + ErrMsg);
end;

procedure TFormMeetingView.BtnCloseRoomClick(Sender: TObject);
var
  ErrMsg: string;
begin
  if ApiClient.RoomAction(FRoomId, 'close', ErrMsg) then
    RefreshRoomData
  else
    ShowMessage('Erro ao encerrar sala: ' + ErrMsg);
end;

procedure TFormMeetingView.BtnMicClick(Sender: TObject);
begin
  FMicOn := not FMicOn;
  UpdateActionButtons;
end;

procedure TFormMeetingView.BtnCamClick(Sender: TObject);
begin
  FCamOn := not FCamOn;
  UpdateActionButtons;
  PaintBoxStage.Invalidate;
end;

procedure TFormMeetingView.BtnHandClick(Sender: TObject);
begin
  FHandUp := not FHandUp;
  UpdateActionButtons;
end;

procedure TFormMeetingView.BtnSendChatClick(Sender: TObject);
var
  Msg, ErrMsg: string;
begin
  Msg := Trim(EdtChat.Text);
  if Msg = '' then
    Exit;

  if ApiClient.SendChatMessage(FHostToken, Msg, ErrMsg) then
  begin
    EdtChat.Clear;
    RefreshChat;
  end
  else
    MemoChat.Lines.Add('[Sistema] ' + ErrMsg);
end;

procedure TFormMeetingView.EdtChatKeyDown(Sender: TObject; var Key: Word; Shift: TShiftState);
begin
  if Key = VK_RETURN then
  begin
    Key := 0;
    BtnSendChatClick(Sender);
  end;
end;

procedure TFormMeetingView.TimerClockTimer(Sender: TObject);
begin
  Inc(FElapsedSec);
  LblTimer.Caption := Format('%.2d:%.2d', [FElapsedSec div 60, FElapsedSec mod 60]);
end;

procedure TFormMeetingView.TimerSyncTimer(Sender: TObject);
begin
  RefreshRoomData;
  RefreshChat;
end;

procedure TFormMeetingView.BtnLeaveClick(Sender: TObject);
begin
  TimerClock.Enabled := False;
  TimerSync.Enabled := False;
  Close;
end;

end.
