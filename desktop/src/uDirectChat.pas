unit uDirectChat;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  LCLType, LCLIntf, Types, uIcqTheme, uApiClient, uNotifyHint;

type
  TAttachmentRef = record
    MsgId: Integer;
    FileName: string;
  end;

  TChatEntry = record
    MsgId: Integer;
    HeaderText: string;
    BodyText: string;
    IsIncoming: Boolean;
    IsReceivedFile: Boolean;
    FileName: string;
    FileSize: Int64;
  end;

  TDirectCallRequested = procedure(const APeer: TUserContact; AVideoCall: Boolean) of object;

  { TFormDirectChat }
  TFormDirectChat = class(TForm)
    BtnAttach: TButton;
    BtnAudioCall: TButton;
    BtnCancelAttach: TButton;
    BtnClear: TButton;
    BtnSend: TButton;
    BtnVideoCall: TButton;
    EdtMessage: TMemo;
    LblAttachments: TLabel;
    LblPeerEmail: TLabel;
    LblPeerName: TLabel;
    LblPendingAttach: TLabel;
    LstAttachments: TListBox;
    LstChat: TListBox;
    OpenDialog1: TOpenDialog;
    PaintBoxLogo: TPaintBox;
    PanelAttachments: TPanel;
    PanelBottom: TPanel;
    PanelHeader: TPanel;
    PanelPendingAttach: TPanel;
    SaveDialog1: TSaveDialog;
    SelectDirectoryDialog1: TSelectDirectoryDialog;
    TimerPoll: TTimer;
    procedure BtnAttachClick(Sender: TObject);
    procedure BtnAudioCallClick(Sender: TObject);
    procedure BtnCancelAttachClick(Sender: TObject);
    procedure BtnClearClick(Sender: TObject);
    procedure BtnSendClick(Sender: TObject);
    procedure BtnVideoCallClick(Sender: TObject);
    procedure EdtMessageKeyDown(Sender: TObject; var Key: Word; Shift: TShiftState);
    procedure FormCreate(Sender: TObject);
    procedure FormShow(Sender: TObject);
    procedure LstAttachmentsDblClick(Sender: TObject);
    procedure LstChatDrawItem(Control: TWinControl; Index: Integer; ARect: TRect;
      State: TOwnerDrawState);
    procedure LstChatMeasureItem(Control: TWinControl; Index: Integer;
      var AHeight: Integer);
    procedure LstChatMouseDown(Sender: TObject; Button: TMouseButton;
      Shift: TShiftState; X, Y: Integer);
    procedure LstChatMouseMove(Sender: TObject; Shift: TShiftState; X, Y: Integer);
    procedure PaintBoxLogoPaint(Sender: TObject);
    procedure TimerPollTimer(Sender: TObject);
  private
    FPeer: TUserContact;
    FLastMsgId: Integer;
    FPendingAttachmentPath: string;
    FAttachments: array of TAttachmentRef;
    FChatItems: array of TChatEntry;
    FOnCallRequested: TDirectCallRequested;
    procedure AddChatEntry(const AEntry: TChatEntry);
    procedure AddSystemMessage(const AText: string);
    procedure ClearPendingAttachment;
    procedure DownloadReceivedFile(const AEntry: TChatEntry);
    procedure DrawFileIcon(ACanvas: TCanvas; AX, AY: Integer);
    procedure PollMessages;
  public
    procedure SetPeer(const APeer: TUserContact);
    property OnCallRequested: TDirectCallRequested read FOnCallRequested write FOnCallRequested;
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
  FPendingAttachmentPath := '';
  SetLength(FAttachments, 0);
  SetLength(FChatItems, 0);
  Color := ICQ_SILVER_BG;
  PanelHeader.Color := ICQ_HEADER_BLUE;
  PanelAttachments.Color := ICQ_SILVER_BG;
  PanelPendingAttach.Color := $00DDF0FF;
  PanelBottom.Color := ICQ_SILVER_BG;
end;

procedure TFormDirectChat.SetPeer(const APeer: TUserContact);
begin
  FPeer := APeer;
  Caption := 'Conversa com ' + APeer.Name + ' · Sala Reunião';
  LblPeerName.Caption := APeer.Name;
  LblPeerEmail.Caption := APeer.Email + ' (' + UpperCase(APeer.Role) + ')';
  BtnAudioCall.Visible := not APeer.IsAI;
  BtnVideoCall.Visible := not APeer.IsAI;
end;

procedure TFormDirectChat.BtnAudioCallClick(Sender: TObject);
begin
  if Assigned(FOnCallRequested) and (not FPeer.IsAI) then
    FOnCallRequested(FPeer, False);
end;

procedure TFormDirectChat.BtnVideoCallClick(Sender: TObject);
begin
  if Assigned(FOnCallRequested) and (not FPeer.IsAI) then
    FOnCallRequested(FPeer, True);
end;

procedure TFormDirectChat.FormShow(Sender: TObject);
begin
  LstChat.Items.Clear;
  SetLength(FChatItems, 0);
  LstAttachments.Items.Clear;
  SetLength(FAttachments, 0);
  PanelAttachments.Visible := False;
  ClearPendingAttachment;
  FLastMsgId := 0;
  PollMessages;
  TimerPoll.Enabled := True;
  if EdtMessage.CanFocus then
    EdtMessage.SetFocus;
end;

procedure TFormDirectChat.AddChatEntry(const AEntry: TChatEntry);
var
  N: Integer;
begin
  N := Length(FChatItems);
  SetLength(FChatItems, N + 1);
  FChatItems[N] := AEntry;
  LstChat.Items.Add(AEntry.HeaderText);
  LstChat.TopIndex := LstChat.Items.Count - 1;
end;

procedure TFormDirectChat.AddSystemMessage(const AText: string);
var
  Entry: TChatEntry;
begin
  FillChar(Entry, SizeOf(Entry), 0);
  Entry.HeaderText := '';
  Entry.BodyText := AText;
  AddChatEntry(Entry);
end;

procedure TFormDirectChat.ClearPendingAttachment;
begin
  FPendingAttachmentPath := '';
  LblPendingAttach.Caption := '';
  PanelPendingAttach.Visible := False;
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
  InitialLoad, GotIncoming, IsFromPeer: Boolean;
  Entry: TChatEntry;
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
        IsFromPeer := (Msgs[I].SenderId = FPeer.Id);
        FormattedMsg := StringReplace(Msgs[I].MessageText, #13#10, #10, [rfReplaceAll]);
        FormattedMsg := StringReplace(FormattedMsg, #10, LineEnding, [rfReplaceAll]);

        FillChar(Entry, SizeOf(Entry), 0);
        Entry.MsgId := Msgs[I].Id;
        Entry.HeaderText := Format('[%s] %s:', [DatePart, Msgs[I].SenderName]);
        Entry.BodyText := FormattedMsg;
        Entry.IsIncoming := IsFromPeer;
        Entry.IsReceivedFile := IsFromPeer and (Msgs[I].AttachmentName <> '');
        Entry.FileName := Msgs[I].AttachmentName;
        Entry.FileSize := Msgs[I].AttachmentSize;
        AddChatEntry(Entry);

        if (not InitialLoad) and IsFromPeer then
          GotIncoming := True;

        // Documentos enviados pelo usuário atual continuam fixados no painel inferior
        if (Msgs[I].AttachmentName <> '') and (not IsFromPeer) then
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
  SentSomething: Boolean;
begin
  Msg := Trim(EdtMessage.Text);
  if (Msg = '') and (FPendingAttachmentPath = '') then
    Exit;

  SentSomething := False;
  Screen.Cursor := crHourGlass;
  BtnSend.Enabled := False;
  BtnAttach.Enabled := False;
  Application.ProcessMessages;
  try
    if FPendingAttachmentPath <> '' then
    begin
      if ApiClient.SendDirectFile(FPeer.Id, FPendingAttachmentPath, ErrMsg) then
      begin
        ClearPendingAttachment;
        SentSomething := True;
      end
      else
      begin
        AddSystemMessage('[Erro ao enviar anexo] ' + ErrMsg);
        ShowMessage(ErrMsg);
      end;
    end;

    if Msg <> '' then
    begin
      if ApiClient.SendDirectMessage(FPeer.Id, Msg, ErrMsg) then
      begin
        EdtMessage.Clear;
        SentSomething := True;
      end
      else
        AddSystemMessage('[Erro] ' + ErrMsg);
    end;

    if SentSomething then
      PollMessages;
  finally
    BtnSend.Enabled := True;
    BtnAttach.Enabled := True;
    Screen.Cursor := crDefault;
  end;

  if EdtMessage.CanFocus then
    EdtMessage.SetFocus;
end;

procedure TFormDirectChat.BtnAttachClick(Sender: TObject);
begin
  if OpenDialog1.Execute then
  begin
    FPendingAttachmentPath := OpenDialog1.FileName;
    LblPendingAttach.Caption := 'Anexo pronto para envio: ' + ExtractFileName(FPendingAttachmentPath);
    PanelPendingAttach.Visible := True;
    if EdtMessage.CanFocus then
      EdtMessage.SetFocus;
  end;
end;

procedure TFormDirectChat.BtnCancelAttachClick(Sender: TObject);
begin
  ClearPendingAttachment;
  if EdtMessage.CanFocus then
    EdtMessage.SetFocus;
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
    LstChat.Items.Clear;
    SetLength(FChatItems, 0);
    LstAttachments.Items.Clear;
    SetLength(FAttachments, 0);
    PanelAttachments.Visible := False;
    ClearPendingAttachment;
    FLastMsgId := 0;
  end
  else
    ShowMessage(ErrMsg);
end;

procedure TFormDirectChat.DrawFileIcon(ACanvas: TCanvas; AX, AY: Integer);
begin
  // Desenha ícone de documento com dobra no canto e seta de download
  ACanvas.Pen.Color := ICQ_TEXT_BLUE;
  ACanvas.Pen.Width := 1;
  ACanvas.Brush.Color := clWhite;
  ACanvas.Polygon([
    Point(AX, AY),
    Point(AX + 20, AY),
    Point(AX + 28, AY + 8),
    Point(AX + 28, AY + 34),
    Point(AX, AY + 34)
  ]);

  // Dobra do canto superior direito
  ACanvas.Brush.Color := $00DCE8F5;
  ACanvas.Polygon([
    Point(AX + 20, AY),
    Point(AX + 20, AY + 8),
    Point(AX + 28, AY + 8)
  ]);

  // Seta de download no centro do documento
  ACanvas.Pen.Color := ICQ_GREEN;
  ACanvas.Pen.Width := 2;
  ACanvas.MoveTo(AX + 14, AY + 13);
  ACanvas.LineTo(AX + 14, AY + 25);
  ACanvas.MoveTo(AX + 9, AY + 20);
  ACanvas.LineTo(AX + 14, AY + 26);
  ACanvas.LineTo(AX + 19, AY + 20);
  ACanvas.Pen.Width := 1;
end;

procedure TFormDirectChat.DownloadReceivedFile(const AEntry: TChatEntry);
var
  DestDir, DestPath, ErrMsg: string;
begin
  if not AEntry.IsReceivedFile then
    Exit;

  SelectDirectoryDialog1.Title := 'Escolha a pasta para salvar "' + AEntry.FileName + '"';
  if not SelectDirectoryDialog1.Execute then
    Exit;

  DestDir := IncludeTrailingPathDelimiter(SelectDirectoryDialog1.FileName);
  DestPath := DestDir + AEntry.FileName;

  if FileExists(DestPath) then
  begin
    if MessageDlg('Arquivo existente',
      'O arquivo "' + AEntry.FileName + '" já existe nessa pasta. Deseja substituir?',
      mtConfirmation, [mbYes, mbNo], 0) <> mrYes then
      Exit;
  end;

  Screen.Cursor := crHourGlass;
  try
    if ApiClient.DownloadDirectFile(AEntry.MsgId, DestPath, ErrMsg) then
      ShowMessage('Arquivo transferido para: ' + DestPath)
    else
      ShowMessage(ErrMsg);
  finally
    Screen.Cursor := crDefault;
  end;
end;

procedure TFormDirectChat.LstChatMeasureItem(Control: TWinControl; Index: Integer;
  var AHeight: Integer);
var
  E: TChatEntry;
  R: TRect;
  AvailW, BodyH: Integer;
begin
  AHeight := 44;
  if (Index < 0) or (Index >= Length(FChatItems)) then
    Exit;

  E := FChatItems[Index];
  if E.IsReceivedFile then
  begin
    AHeight := 68;
    Exit;
  end;

  AvailW := LstChat.ClientWidth - 20;
  if AvailW < 120 then
    AvailW := 120;

  LstChat.Canvas.Font.Size := 9;
  LstChat.Canvas.Font.Style := [];
  R := Rect(0, 0, AvailW, 0);
  if E.BodyText <> '' then
    BodyH := DrawText(LstChat.Canvas.Handle, PChar(E.BodyText), Length(E.BodyText), R,
      DT_CALCRECT or DT_WORDBREAK or DT_NOPREFIX)
  else
    BodyH := 16;

  if E.HeaderText <> '' then
    AHeight := 24 + BodyH + 10
  else
    AHeight := BodyH + 12;

  if AHeight < 34 then
    AHeight := 34;
end;

procedure TFormDirectChat.LstChatDrawItem(Control: TWinControl; Index: Integer;
  ARect: TRect; State: TOwnerDrawState);
var
  C: TCanvas;
  E: TChatEntry;
  CardRect, TextRect: TRect;
  SizeKb: Int64;
begin
  if (Index < 0) or (Index >= Length(FChatItems)) then
    Exit;

  C := LstChat.Canvas;
  E := FChatItems[Index];

  C.Brush.Color := clWhite;
  C.FillRect(ARect);

  if E.HeaderText <> '' then
  begin
    C.Font.Size := 9;
    C.Font.Style := [fsBold];
    if E.IsIncoming then
      C.Font.Color := ICQ_TEXT_BLUE
    else
      C.Font.Color := $00206020;
    C.Brush.Style := bsClear;
    C.TextOut(ARect.Left + 8, ARect.Top + 4, E.HeaderText);
  end;

  if E.IsReceivedFile then
  begin
    CardRect := Rect(ARect.Left + 10, ARect.Top + 22, ARect.Left + 340, ARect.Bottom - 4);
    if CardRect.Right > ARect.Right - 10 then
      CardRect.Right := ARect.Right - 10;

    C.Brush.Style := bsSolid;
    if odSelected in State then
      C.Brush.Color := ICQ_LIST_SEL_BG
    else
      C.Brush.Color := $00F5F8FC;
    C.Pen.Color := $00C5D5E8;
    C.RoundRect(CardRect.Left, CardRect.Top, CardRect.Right, CardRect.Bottom, 6, 6);

    DrawFileIcon(C, CardRect.Left + 8, CardRect.Top + 4);

    C.Brush.Style := bsClear;
    C.Font.Size := 9;
    C.Font.Style := [fsBold];
    C.Font.Color := ICQ_TEXT_DARK;
    SizeKb := (E.FileSize + 1023) div 1024;
    C.TextOut(CardRect.Left + 44, CardRect.Top + 4,
      Format('%s (%d KB)', [E.FileName, SizeKb]));

    C.Font.Size := 8;
    C.Font.Style := [];
    C.Font.Color := ICQ_TEXT_BLUE;
    C.TextOut(CardRect.Left + 44, CardRect.Top + 21, 'Clique para transferir para uma pasta...');
    C.Font.Size := 9;
    C.Brush.Style := bsSolid;
    Exit;
  end;

  C.Brush.Style := bsClear;
  C.Font.Size := 9;
  C.Font.Style := [];
  C.Font.Color := ICQ_TEXT_DARK;
  if E.HeaderText <> '' then
    TextRect := Rect(ARect.Left + 8, ARect.Top + 22, ARect.Right - 10, ARect.Bottom - 4)
  else
    TextRect := Rect(ARect.Left + 8, ARect.Top + 6, ARect.Right - 10, ARect.Bottom - 4);
  DrawText(C.Handle, PChar(E.BodyText), Length(E.BodyText), TextRect,
    DT_WORDBREAK or DT_NOPREFIX);
  C.Brush.Style := bsSolid;
end;

procedure TFormDirectChat.LstChatMouseDown(Sender: TObject; Button: TMouseButton;
  Shift: TShiftState; X, Y: Integer);
var
  Idx: Integer;
begin
  if Button <> mbLeft then
    Exit;
  Idx := LstChat.ItemAtPos(Point(X, Y), True);
  if (Idx >= 0) and (Idx < Length(FChatItems)) and FChatItems[Idx].IsReceivedFile then
  begin
    LstChat.ItemIndex := Idx;
    DownloadReceivedFile(FChatItems[Idx]);
  end;
end;

procedure TFormDirectChat.LstChatMouseMove(Sender: TObject; Shift: TShiftState;
  X, Y: Integer);
var
  Idx: Integer;
begin
  Idx := LstChat.ItemAtPos(Point(X, Y), True);
  if (Idx >= 0) and (Idx < Length(FChatItems)) and FChatItems[Idx].IsReceivedFile then
    LstChat.Cursor := crHandPoint
  else
    LstChat.Cursor := crDefault;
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
