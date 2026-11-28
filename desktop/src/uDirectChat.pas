unit uDirectChat;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  LCLType, uIcqTheme, uApiClient, uNotifyHint;

type
  TAttachmentRef = record
    MsgId: Integer;
    FileName: string;
  end;

  { TFormDirectChat }
  TFormDirectChat = class(TForm)
    BtnAttach: TButton;
    BtnClear: TButton;
    BtnSend: TButton;
    EdtMessage: TMemo;
    LblAttachments: TLabel;
    LblPeerEmail: TLabel;
    LblPeerName: TLabel;
    LstAttachments: TListBox;
    MemoChat: TMemo;
    OpenDialog1: TOpenDialog;
    PaintBoxLogo: TPaintBox;
    PanelAttachments: TPanel;
    PanelBottom: TPanel;
    PanelHeader: TPanel;
    SaveDialog1: TSaveDialog;
    TimerPoll: TTimer;
    procedure BtnAttachClick(Sender: TObject);
    procedure BtnClearClick(Sender: TObject);
    procedure BtnSendClick(Sender: TObject);
    procedure EdtMessageKeyDown(Sender: TObject; var Key: Word; Shift: TShiftState);
    procedure FormCreate(Sender: TObject);
    procedure FormShow(Sender: TObject);
    procedure LstAttachmentsDblClick(Sender: TObject);
    procedure PaintBoxLogoPaint(Sender: TObject);
    procedure TimerPollTimer(Sender: TObject);
  private
    FPeer: TUserContact;
    FLastMsgId: Integer;
    FAttachments: array of TAttachmentRef;
    procedure PollMessages;
  public
    procedure SetPeer(const APeer: TUserContact);
  end;

var
  FormDirectChat: TFormDirectChat;

implementation

{$R *.lfm}

{ TFormDirectChat }

procedure TFormDirectChat.FormCreate(Sender: TObject);
begin
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);
  FLastMsgId := 0;
  SetLength(FAttachments, 0);
  Color := ICQ_SILVER_BG;
  PanelHeader.Color := ICQ_HEADER_BLUE;
  PanelAttachments.Color := ICQ_SILVER_BG;
  PanelBottom.Color := ICQ_SILVER_BG;
end;

procedure TFormDirectChat.SetPeer(const APeer: TUserContact);
begin
  FPeer := APeer;
  Caption := 'Conversa com ' + APeer.Name + ' · Sala Reunião';
  LblPeerName.Caption := APeer.Name;
  LblPeerEmail.Caption := APeer.Email + ' (' + UpperCase(APeer.Role) + ')';
end;

procedure TFormDirectChat.FormShow(Sender: TObject);
begin
  MemoChat.Clear;
  LstAttachments.Items.Clear;
  SetLength(FAttachments, 0);
  FLastMsgId := 0;
  PollMessages;
  TimerPoll.Enabled := True;
  if EdtMessage.CanFocus then
    EdtMessage.SetFocus;
end;

procedure TFormDirectChat.PaintBoxLogoPaint(Sender: TObject);
begin
  PaintBoxLogo.Canvas.Brush.Color := ICQ_HEADER_BLUE;
  PaintBoxLogo.Canvas.FillRect(0, 0, PaintBoxLogo.Width, PaintBoxLogo.Height);
  DrawIcqFlower(PaintBoxLogo.Canvas, PaintBoxLogo.Width div 2, PaintBoxLogo.Height div 2, 15, ICQ_GREEN, True);
end;

procedure TFormDirectChat.PollMessages;
var
  Msgs: TDirectMessageArray;
  ErrMsg, DatePart, FormattedMsg: string;
  I, N: Integer;
  InitialLoad, GotIncoming: Boolean;
begin
  if FPeer.Id <= 0 then
    Exit;

  InitialLoad := (FLastMsgId = 0);
  GotIncoming := False;

  if ApiClient.FetchDirectMessages(FPeer.Id, FLastMsgId, Msgs, ErrMsg) then
  begin
    for I := 0 to High(Msgs) do
    begin
      if Msgs[I].Id > FLastMsgId then
      begin
        FLastMsgId := Msgs[I].Id;
        DatePart := Copy(Msgs[I].CreatedAt, 6, 11);
        FormattedMsg := StringReplace(Msgs[I].MessageText, #13#10, #10, [rfReplaceAll]);
        FormattedMsg := StringReplace(FormattedMsg, #10, LineEnding, [rfReplaceAll]);
        MemoChat.Lines.Add(Format('[%s] %s:', [DatePart, Msgs[I].SenderName]));
        MemoChat.Lines.Add(FormattedMsg);
        MemoChat.Lines.Add('');

        if (not InitialLoad) and (Msgs[I].SenderId = FPeer.Id) then
          GotIncoming := True;

        if Msgs[I].AttachmentName <> '' then
        begin
          N := Length(FAttachments);
          SetLength(FAttachments, N + 1);
          FAttachments[N].MsgId := Msgs[I].Id;
          FAttachments[N].FileName := Msgs[I].AttachmentName;
          LstAttachments.Items.Add(Format('%s · %s (%d KB)',
            [Msgs[I].SenderName, Msgs[I].AttachmentName, (Msgs[I].AttachmentSize + 1023) div 1024]));
          PanelAttachments.Visible := True;
        end;
      end;
    end;
    if GotIncoming then
    begin
      if not Active then
        ShowMessagePopup('Nova mensagem · ' + FPeer.Name, Msgs[High(Msgs)].MessageText)
      else
        PlayChatSound;
    end;
  end;
end;

procedure TFormDirectChat.BtnSendClick(Sender: TObject);
var
  Msg, ErrMsg: string;
begin
  Msg := Trim(EdtMessage.Text);
  if Msg = '' then
    Exit;

  if ApiClient.SendDirectMessage(FPeer.Id, Msg, ErrMsg) then
  begin
    EdtMessage.Clear;
    PollMessages;
  end
  else
  begin
    MemoChat.Lines.Add('[Erro] ' + ErrMsg);
  end;

  if EdtMessage.CanFocus then
    EdtMessage.SetFocus;
end;

procedure TFormDirectChat.BtnAttachClick(Sender: TObject);
var
  ErrMsg: string;
begin
  if OpenDialog1.Execute then
  begin
    Screen.Cursor := crHourGlass;
    Application.ProcessMessages;
    try
      if ApiClient.SendDirectFile(FPeer.Id, OpenDialog1.FileName, ErrMsg) then
        PollMessages
      else
        ShowMessage(ErrMsg);
    finally
      Screen.Cursor := crDefault;
    end;
  end;
end;

procedure TFormDirectChat.BtnClearClick(Sender: TObject);
var
  ErrMsg: string;
begin
  if MessageDlg('Limpar Histórico',
    'Limpar sua visualização desta conversa?' + LineEnding +
    '(O histórico administrativo no servidor será preservado.)',
    mtConfirmation, [mbYes, mbNo], 0) <> mrYes then
    Exit;

  if ApiClient.ClearDirectHistory(FPeer.Id, ErrMsg) then
  begin
    MemoChat.Clear;
    LstAttachments.Items.Clear;
    SetLength(FAttachments, 0);
    PanelAttachments.Visible := False;
    FLastMsgId := 0;
  end
  else
    ShowMessage(ErrMsg);
end;

procedure TFormDirectChat.LstAttachmentsDblClick(Sender: TObject);
var
  Idx: Integer;
  ErrMsg: string;
begin
  Idx := LstAttachments.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FAttachments)) then
    Exit;

  SaveDialog1.FileName := FAttachments[Idx].FileName;
  if SaveDialog1.Execute then
  begin
    Screen.Cursor := crHourGlass;
    try
      if ApiClient.DownloadDirectFile(FAttachments[Idx].MsgId, SaveDialog1.FileName, ErrMsg) then
        ShowMessage('Arquivo salvo em: ' + SaveDialog1.FileName)
      else
        ShowMessage(ErrMsg);
    finally
      Screen.Cursor := crDefault;
    end;
  end;
end;

procedure TFormDirectChat.EdtMessageKeyDown(Sender: TObject; var Key: Word; Shift: TShiftState);
begin
  if (Key = VK_RETURN) and not (ssShift in Shift) and not (ssCtrl in Shift) then
  begin
    Key := 0;
    BtnSendClick(Sender);
  end;
end;

procedure TFormDirectChat.TimerPollTimer(Sender: TObject);
begin
  PollMessages;
end;

end.
