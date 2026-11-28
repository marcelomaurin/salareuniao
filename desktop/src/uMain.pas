unit uMain;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  Menus, LCLType, Types, uIcqTheme, uApiClient, uAIAssistant, uMeetingView,
  uDirectChat, uNotifyHint;

type
  TListEntryKind = (lekGroupHeader, lekRoom, lekUser);

  TListEntry = record
    Kind: TListEntryKind;
    GroupTitle: string;
    Room: TRoomItem;
    User: TUserContact;
  end;

  { TFormMain }
  TFormMain = class(TForm)
    BtnAI: TButton;
    BtnLogout: TButton;
    BtnMenu: TButton;
    BtnNewRoom: TButton;
    BtnRefresh: TButton;
    CboStatus: TComboBox;
    EdtSearch: TEdit;
    LblFooterStatus: TLabel;
    LblUserName: TLabel;
    LblUserRole: TLabel;
    LstRooms: TListBox;
    MiAbrir: TMenuItem;
    MiBuscar: TMenuItem;
    MiBuscarRede: TMenuItem;
    MiRoomDelete: TMenuItem;
    MiRoomOpen: TMenuItem;
    MiRoomSep: TMenuItem;
    MiUserChat: TMenuItem;
    MiUserClear: TMenuItem;
    MiSair: TMenuItem;
    MiSep1: TMenuItem;
    MiSep2: TMenuItem;
    MiSobre: TMenuItem;
    PaintBoxHeaderFlower: TPaintBox;
    PaintBoxStatusFlower: TPaintBox;
    PanelActions: TPanel;
    PanelFooter: TPanel;
    PanelHeader: TPanel;
    PanelSearch: TPanel;
    PopupMenu1: TPopupMenu;
    PopupMenuRooms: TPopupMenu;
    TimerNotify: TTimer;
    TrayIcon1: TTrayIcon;
    procedure BtnAIClick(Sender: TObject);
    procedure BtnLogoutClick(Sender: TObject);
    procedure BtnMenuClick(Sender: TObject);
    procedure BtnNewRoomClick(Sender: TObject);
    procedure BtnRefreshClick(Sender: TObject);
    procedure CboStatusChange(Sender: TObject);
    procedure EdtSearchChange(Sender: TObject);
    procedure FormCloseQuery(Sender: TObject; var CanClose: Boolean);
    procedure FormCreate(Sender: TObject);
    procedure FormShow(Sender: TObject);
    procedure LstRoomsDblClick(Sender: TObject);
    procedure LstRoomsDrawItem(Control: TWinControl; Index: Integer; ARect: TRect;
      State: TOwnerDrawState);
    procedure LstRoomsMouseDown(Sender: TObject; Button: TMouseButton;
      Shift: TShiftState; X, Y: Integer);
    procedure MiAbrirClick(Sender: TObject);
    procedure MiBuscarRedeClick(Sender: TObject);
    procedure MiRoomDeleteClick(Sender: TObject);
    procedure MiRoomOpenClick(Sender: TObject);
    procedure MiUserChatClick(Sender: TObject);
    procedure MiUserClearClick(Sender: TObject);
    procedure MiSairClick(Sender: TObject);
    procedure MiSobreClick(Sender: TObject);
    procedure PaintBoxHeaderFlowerPaint(Sender: TObject);
    procedure PaintBoxStatusFlowerPaint(Sender: TObject);
    procedure TimerNotifyTimer(Sender: TObject);
    procedure TrayIcon1DblClick(Sender: TObject);
  private
    FEntries: array of TListEntry;
    FUserStatusColor: TColor;
    FForceExit: Boolean;
    FLastUnreadIds: array of Integer;
    FLastUnreadCounts: array of Integer;
    function GetPrevUnread(AUserId: Integer): Integer;
    procedure SyncUnreadSnapshot(ANotify: Boolean);
    procedure OpenSelectedRoom;
    procedure RestoreFromTray;
    procedure RebuildRoomList;
    procedure LoadRoomsFromServer;
  public
    LoggedOutByUser: Boolean;
  end;

var
  FormMain: TFormMain;

implementation

{$R *.lfm}

{ TFormMain }

procedure TFormMain.FormCreate(Sender: TObject);
begin
  LoggedOutByUser := False;
  FForceExit := False;
  FUserStatusColor := ICQ_GREEN;
  Color := ICQ_SILVER_BG;
  PanelHeader.Color := ICQ_HEADER_BLUE;
  PanelSearch.Color := ICQ_SILVER_BG;
  PanelActions.Color := ICQ_SILVER_BG;
  PanelFooter.Color := ICQ_SILVER_BG;
  LstRooms.Color := ICQ_LIST_BG;

  if not Application.Icon.Empty then
  begin
    Icon.Assign(Application.Icon);
    TrayIcon1.Icon.Assign(Application.Icon);
  end;
  TrayIcon1.Hint := 'Sala Reunião';
  TrayIcon1.Visible := True;
end;

procedure TFormMain.FormCloseQuery(Sender: TObject; var CanClose: Boolean);
begin
  if FForceExit or LoggedOutByUser then
  begin
    TrayIcon1.Visible := False;
    CanClose := True;
  end
  else
  begin
    CanClose := False;
    Hide;
    TrayIcon1.BalloonTitle := 'Sala Reunião';
    TrayIcon1.BalloonHint := 'O aplicativo continua ativo ao lado do relógio.';
    TrayIcon1.ShowBalloonHint;
  end;
end;

procedure TFormMain.RestoreFromTray;
begin
  Show;
  if WindowState = wsMinimized then
    WindowState := wsNormal;
  BringToFront;
  SetFocus;
end;

procedure TFormMain.TrayIcon1DblClick(Sender: TObject);
begin
  RestoreFromTray;
end;

procedure TFormMain.BtnMenuClick(Sender: TObject);
var
  Pt: TPoint;
begin
  Pt := BtnMenu.ClientToScreen(Point(0, BtnMenu.Height));
  PopupMenu1.PopUp(Pt.X, Pt.Y);
end;

procedure TFormMain.MiAbrirClick(Sender: TObject);
begin
  RestoreFromTray;
end;

procedure TFormMain.MiBuscarRedeClick(Sender: TObject);
begin
  RestoreFromTray;
  LoadRoomsFromServer;
  if EdtSearch.CanFocus then
    EdtSearch.SetFocus;
end;

procedure TFormMain.MiSobreClick(Sender: TObject);
begin
  ShowMessage('Sala Reunião Desktop' + LineEnding +
    'Videoconferência e Mensageria Corporativa' + LineEnding +
    'Maurinsoft');
end;

procedure TFormMain.MiSairClick(Sender: TObject);
begin
  FForceExit := True;
  LoggedOutByUser := False;
  Close;
end;

procedure TFormMain.FormShow(Sender: TObject);
begin
  if ApiClient.IsAuthenticated then
  begin
    LblUserName.Caption := ApiClient.CurrentUser.Name;
    LblUserRole.Caption := UpperCase(ApiClient.CurrentUser.Role) + ' · ' + ApiClient.CurrentUser.Email;
    BtnNewRoom.Enabled := True;
    LoadRoomsFromServer;
    TimerNotify.Enabled := True;
  end;
end;

procedure TFormMain.PaintBoxHeaderFlowerPaint(Sender: TObject);
begin
  PaintBoxHeaderFlower.Canvas.Brush.Color := ICQ_HEADER_BLUE;
  PaintBoxHeaderFlower.Canvas.FillRect(0, 0, PaintBoxHeaderFlower.Width, PaintBoxHeaderFlower.Height);
  DrawIcqFlower(PaintBoxHeaderFlower.Canvas,
    PaintBoxHeaderFlower.Width div 2,
    PaintBoxHeaderFlower.Height div 2, 18, FUserStatusColor, True);
end;

procedure TFormMain.PaintBoxStatusFlowerPaint(Sender: TObject);
begin
  PaintBoxStatusFlower.Canvas.Brush.Color := ICQ_SILVER_BG;
  PaintBoxStatusFlower.Canvas.FillRect(0, 0, PaintBoxStatusFlower.Width, PaintBoxStatusFlower.Height);
  DrawIcqFlower(PaintBoxStatusFlower.Canvas,
    PaintBoxStatusFlower.Width div 2,
    PaintBoxStatusFlower.Height div 2, 9, FUserStatusColor, True);
end;

procedure TFormMain.CboStatusChange(Sender: TObject);
begin
  case CboStatus.ItemIndex of
    0: FUserStatusColor := ICQ_GREEN;   // Online
    1: FUserStatusColor := ICQ_RED;     // Ocupado
    2: FUserStatusColor := ICQ_YELLOW;  // Ausente
    3: FUserStatusColor := ICQ_GRAY;    // Invisível
  else
    FUserStatusColor := ICQ_GREEN;
  end;
  PaintBoxHeaderFlower.Invalidate;
  PaintBoxStatusFlower.Invalidate;
  LblFooterStatus.Caption := Format('%s · API v%s', [CboStatus.Text, ApiClient.DisplayApiVersion]);
end;

function TFormMain.GetPrevUnread(AUserId: Integer): Integer;
var
  I: Integer;
begin
  Result := 0;
  for I := 0 to High(FLastUnreadIds) do
    if FLastUnreadIds[I] = AUserId then
      Exit(FLastUnreadCounts[I]);
end;

procedure TFormMain.SyncUnreadSnapshot(ANotify: Boolean);
var
  I, Prev: Integer;
begin
  if ANotify then
  begin
    for I := 0 to High(ApiClient.Users) do
    begin
      Prev := GetPrevUnread(ApiClient.Users[I].Id);
      if ApiClient.Users[I].UnreadCount > Prev then
      begin
        ShowMessagePopup('Nova mensagem · ' + ApiClient.Users[I].Name,
          Format('%s enviou %d nova(s) mensagem(ns)!',
          [ApiClient.Users[I].Name, ApiClient.Users[I].UnreadCount]));
      end;
    end;
  end;

  SetLength(FLastUnreadIds, Length(ApiClient.Users));
  SetLength(FLastUnreadCounts, Length(ApiClient.Users));
  for I := 0 to High(ApiClient.Users) do
  begin
    FLastUnreadIds[I] := ApiClient.Users[I].Id;
    FLastUnreadCounts[I] := ApiClient.Users[I].UnreadCount;
  end;
end;

procedure TFormMain.TimerNotifyTimer(Sender: TObject);
var
  UserErr: string;
begin
  if not ApiClient.IsAuthenticated then
    Exit;
  if ApiClient.FetchUsers(UserErr) then
  begin
    SyncUnreadSnapshot(True);
    RebuildRoomList;
  end;
end;

procedure TFormMain.LoadRoomsFromServer;
var
  Scope, ErrMsg, UserErr: string;
begin
  if ApiClient.CurrentUser.Role = 'admin' then
    Scope := 'all'
  else
    Scope := 'mine';

  LblFooterStatus.Caption := 'Sincronizando salas e usuários...';
  Application.ProcessMessages;
  if ApiClient.FetchRooms(Scope, ErrMsg) then
  begin
    ApiClient.FetchUsers(UserErr);
    ApiClient.FetchSites(UserErr);
    SyncUnreadSnapshot(True);
    RebuildRoomList;
    LblFooterStatus.Caption := Format('%s · %d sala(s) · API v%s',
      [CboStatus.Text, Length(ApiClient.Rooms), ApiClient.DisplayApiVersion]);
  end
  else
  begin
    LblFooterStatus.Caption := 'Erro: ' + ErrMsg;
  end;
end;

procedure TFormMain.RebuildRoomList;
var
  Filter: string;
  OpenArr, SchedArr, ClosedArr: array of TRoomItem;
  UsersArr: array of TUserContact;
  I: Integer;

  procedure AddGroup(const ATitle: string; const AItems: array of TRoomItem);
  var
    Idx, K: Integer;
  begin
    if Length(AItems) = 0 then
      Exit;
    Idx := Length(FEntries);
    SetLength(FEntries, Idx + 1);
    FEntries[Idx].Kind := lekGroupHeader;
    FEntries[Idx].GroupTitle := Format('%s (%d)', [ATitle, Length(AItems)]);
    LstRooms.Items.Add(FEntries[Idx].GroupTitle);

    for K := 0 to High(AItems) do
    begin
      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekRoom;
      FEntries[Idx].Room := AItems[K];
      LstRooms.Items.Add(AItems[K].Name);
    end;
  end;

  procedure AddUserGroup(const ATitle: string; const AUsers: array of TUserContact);
  var
    Idx, K: Integer;
  begin
    if Length(AUsers) = 0 then
      Exit;
    Idx := Length(FEntries);
    SetLength(FEntries, Idx + 1);
    FEntries[Idx].Kind := lekGroupHeader;
    FEntries[Idx].GroupTitle := Format('%s (%d)', [ATitle, Length(AUsers)]);
    LstRooms.Items.Add(FEntries[Idx].GroupTitle);

    for K := 0 to High(AUsers) do
    begin
      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekUser;
      FEntries[Idx].User := AUsers[K];
      LstRooms.Items.Add(AUsers[K].Name);
    end;
  end;

  procedure AddSiteGroups;
  var
    SIdx, PIdx, Idx, MatchCount: Integer;
    SiteParticipants: array of TUserContact;
    P: TUserContact;
  begin
    for SIdx := 0 to High(ApiClient.Sites) do
    begin
      SetLength(SiteParticipants, 0);
      for PIdx := 0 to High(ApiClient.Sites[SIdx].Participants) do
      begin
        P := ApiClient.Sites[SIdx].Participants[PIdx];
        if (Filter <> '') and (Pos(Filter, LowerCase(P.Name)) = 0) and
           (Pos(Filter, LowerCase(P.Email)) = 0) and
           (Pos(Filter, LowerCase(ApiClient.Sites[SIdx].Name)) = 0) then
          Continue;
        MatchCount := Length(SiteParticipants);
        SetLength(SiteParticipants, MatchCount + 1);
        SiteParticipants[MatchCount] := P;
      end;

      if (Filter <> '') and (Length(SiteParticipants) = 0) and
         (Pos(Filter, LowerCase(ApiClient.Sites[SIdx].Name)) = 0) then
        Continue;

      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekGroupHeader;
      FEntries[Idx].GroupTitle := Format('▼ Site: %s (%d)',
        [ApiClient.Sites[SIdx].Name, Length(SiteParticipants)]);
      LstRooms.Items.Add(FEntries[Idx].GroupTitle);

      for PIdx := 0 to High(SiteParticipants) do
      begin
        Idx := Length(FEntries);
        SetLength(FEntries, Idx + 1);
        FEntries[Idx].Kind := lekUser;
        FEntries[Idx].User := SiteParticipants[PIdx];
        LstRooms.Items.Add(SiteParticipants[PIdx].Name);
      end;
    end;
  end;

var
  R: TRoomItem;
  U: TUserContact;
  N: Integer;
begin
  Filter := LowerCase(Trim(EdtSearch.Text));
  SetLength(OpenArr, 0);
  SetLength(SchedArr, 0);
  SetLength(ClosedArr, 0);
  SetLength(UsersArr, 0);

  for I := 0 to High(ApiClient.Rooms) do
  begin
    R := ApiClient.Rooms[I];
    if (Filter <> '') and (Pos(Filter, LowerCase(R.Name)) = 0) and
       (Pos(Filter, LowerCase(R.OwnerName)) = 0) then
      Continue;

    if R.Status = 'open' then
    begin
      N := Length(OpenArr);
      SetLength(OpenArr, N + 1);
      OpenArr[N] := R;
    end
    else if R.Status = 'closed' then
    begin
      N := Length(ClosedArr);
      SetLength(ClosedArr, N + 1);
      ClosedArr[N] := R;
    end
    else
    begin
      N := Length(SchedArr);
      SetLength(SchedArr, N + 1);
      SchedArr[N] := R;
    end;
  end;

  for I := 0 to High(ApiClient.Users) do
  begin
    U := ApiClient.Users[I];
    if (Filter <> '') and (Pos(Filter, LowerCase(U.Name)) = 0) and
       (Pos(Filter, LowerCase(U.Email)) = 0) then
      Continue;
    N := Length(UsersArr);
    SetLength(UsersArr, N + 1);
    UsersArr[N] := U;
  end;

  LstRooms.Items.BeginUpdate;
  try
    LstRooms.Items.Clear;
    SetLength(FEntries, 0);
    AddGroup('▼ Salas Abertas', OpenArr);
    AddGroup('▼ Agendadas', SchedArr);
    AddGroup('▼ Encerradas', ClosedArr);
    AddSiteGroups;
    if Length(ApiClient.Sites) = 0 then
      AddUserGroup('▼ Usuários / Chat', UsersArr);
  finally
    LstRooms.Items.EndUpdate;
  end;
end;

procedure TFormMain.LstRoomsDrawItem(Control: TWinControl; Index: Integer;
  ARect: TRect; State: TOwnerDrawState);
var
  C: TCanvas;
  E: TListEntry;
  FlowerCol: TColor;
  Badge: string;
begin
  if (Index < 0) or (Index >= Length(FEntries)) then
    Exit;

  C := LstRooms.Canvas;
  E := FEntries[Index];

  if E.Kind = lekGroupHeader then
  begin
    C.Brush.Color := ICQ_LIST_GROUP_BG;
    C.FillRect(ARect);
    C.Font.Color := ICQ_TEXT_BLUE;
    C.Font.Style := [fsBold];
    C.TextOut(ARect.Left + 8, ARect.Top + 6, E.GroupTitle);
    Exit;
  end;

  if odSelected in State then
    C.Brush.Color := ICQ_LIST_SEL_BG
  else
    C.Brush.Color := ICQ_LIST_BG;
  C.FillRect(ARect);

  if E.Kind = lekUser then
  begin
    if E.User.IsAI then
      DrawIcqFlower(C, ARect.Left + 16, (ARect.Top + ARect.Bottom) div 2, 8, $00C84898, True)
    else
      DrawIcqFlower(C, ARect.Left + 16, (ARect.Top + ARect.Bottom) div 2, 8, ICQ_GREEN, False);
    C.Brush.Style := bsClear;
    if E.User.IsAI then
    begin
      C.Font.Color := $00902070;
      C.Font.Style := [fsBold];
      C.TextOut(ARect.Left + 30, ARect.Top + 6, E.User.Name + ' [IA]');
    end
    else
    begin
      C.Font.Color := ICQ_TEXT_DARK;
      C.Font.Style := [];
      C.TextOut(ARect.Left + 30, ARect.Top + 6, E.User.Name);
    end;

    if E.User.UnreadCount > 0 then
    begin
      Badge := Format('%d nova(s)', [E.User.UnreadCount]);
      C.Font.Color := ICQ_RED;
      C.Font.Style := [fsBold];
    end
    else if E.User.IsAI then
    begin
      Badge := 'IA';
      C.Font.Color := $00902070;
    end
    else
    begin
      Badge := 'chat';
      C.Font.Color := ICQ_TEXT_MUTED;
    end;
    C.Font.Size := 8;
    C.TextOut(ARect.Right - C.TextWidth(Badge) - 8, ARect.Top + 7, Badge);
    C.Font.Size := 9;
    C.Font.Style := [];
    C.Brush.Style := bsSolid;
    Exit;
  end;

  if E.Room.Status = 'open' then
    FlowerCol := ICQ_GREEN
  else if E.Room.Status = 'closed' then
    FlowerCol := ICQ_RED
  else
    FlowerCol := ICQ_YELLOW;

  DrawIcqFlower(C, ARect.Left + 16, (ARect.Top + ARect.Bottom) div 2, 8, FlowerCol, False);

  C.Brush.Style := bsClear;
  C.Font.Color := ICQ_TEXT_BLUE;
  C.Font.Style := [];
  C.TextOut(ARect.Left + 30, ARect.Top + 6, E.Room.Name);

  Badge := Format('%d online', [E.Room.OnlineCount]);
  C.Font.Color := ICQ_TEXT_MUTED;
  C.Font.Size := 8;
  C.TextOut(ARect.Right - C.TextWidth(Badge) - 8, ARect.Top + 7, Badge);
  C.Font.Size := 9;
  C.Brush.Style := bsSolid;
end;

procedure TFormMain.OpenSelectedRoom;
var
  Idx: Integer;
  RoomId: Integer;
  ErrMsg: string;
  MeetingForm: TFormMeetingView;
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind <> lekRoom then
    Exit;

  RoomId := FEntries[Idx].Room.Id;
  if FEntries[Idx].Room.Status <> 'open' then
    ApiClient.RoomAction(RoomId, 'open', ErrMsg);

  MeetingForm := TFormMeetingView.Create(Self);
  try
    MeetingForm.LoadRoom(RoomId);
    MeetingForm.ShowModal;
  finally
    MeetingForm.Free;
  end;
  LoadRoomsFromServer;
end;

procedure TFormMain.LstRoomsDblClick(Sender: TObject);
var
  Idx: Integer;
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind = lekUser then
    MiUserChatClick(Sender)
  else if FEntries[Idx].Kind = lekRoom then
    OpenSelectedRoom;
end;

procedure TFormMain.LstRoomsMouseDown(Sender: TObject; Button: TMouseButton;
  Shift: TShiftState; X, Y: Integer);
var
  Idx: Integer;
  IsRoom, IsUser: Boolean;
begin
  if Button = mbRight then
  begin
    Idx := LstRooms.ItemAtPos(Point(X, Y), True);
    if (Idx >= 0) and (Idx < Length(FEntries)) and (FEntries[Idx].Kind <> lekGroupHeader) then
    begin
      LstRooms.ItemIndex := Idx;
      IsRoom := FEntries[Idx].Kind = lekRoom;
      IsUser := FEntries[Idx].Kind = lekUser;
      MiRoomOpen.Visible := IsRoom;
      MiRoomSep.Visible := IsRoom;
      MiRoomDelete.Visible := IsRoom;
      MiUserChat.Visible := IsUser;
      MiUserClear.Visible := IsUser;
    end;
  end;
end;

procedure TFormMain.MiUserClearClick(Sender: TObject);
var
  Idx: Integer;
  ErrMsg: string;
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind <> lekUser then
    Exit;

  if MessageDlg('Limpar Histórico',
    'Limpar sua visualização de conversa com "' + FEntries[Idx].User.Name + '"?' + LineEnding +
    '(O histórico administrativo no servidor será preservado.)',
    mtConfirmation, [mbYes, mbNo], 0) <> mrYes then
    Exit;

  if ApiClient.ClearDirectHistory(FEntries[Idx].User.Id, ErrMsg) then
    LoadRoomsFromServer
  else
    ShowMessage(ErrMsg);
end;

procedure TFormMain.MiUserChatClick(Sender: TObject);
var
  Idx: Integer;
  ChatForm: TFormDirectChat;
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind <> lekUser then
    Exit;

  ChatForm := TFormDirectChat.Create(Self);
  try
    ChatForm.SetPeer(FEntries[Idx].User);
    ChatForm.ShowModal;
  finally
    ChatForm.Free;
  end;
  LoadRoomsFromServer;
end;

procedure TFormMain.MiRoomOpenClick(Sender: TObject);
begin
  OpenSelectedRoom;
end;

procedure TFormMain.MiRoomDeleteClick(Sender: TObject);
var
  Idx: Integer;
  ErrMsg: string;
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind <> lekRoom then
    Exit;

  if MessageDlg('Excluir Sala',
    'Deseja excluir a sala "' + FEntries[Idx].Room.Name + '"?',
    mtConfirmation, [mbYes, mbNo], 0) <> mrYes then
    Exit;

  if ApiClient.RoomAction(FEntries[Idx].Room.Id, 'delete', ErrMsg) then
    LoadRoomsFromServer
  else
  begin
    // Fallback para cancelamento se o servidor ainda não tiver a ação delete
    if ApiClient.RoomAction(FEntries[Idx].Room.Id, 'cancel', ErrMsg) then
      LoadRoomsFromServer
    else
      ShowMessage('Erro ao excluir sala: ' + ErrMsg);
  end;
end;

procedure TFormMain.EdtSearchChange(Sender: TObject);
begin
  RebuildRoomList;
end;

procedure TFormMain.BtnRefreshClick(Sender: TObject);
begin
  LoadRoomsFromServer;
end;

procedure TFormMain.BtnNewRoomClick(Sender: TObject);
var
  RoomName, ErrMsg: string;
begin
  RoomName := '';
  if InputQuery('Nova Sala', 'Nome da sala de reunião:', RoomName) then
  begin
    if Trim(RoomName) = '' then
      Exit;
    if ApiClient.CreateRoom(RoomName, 'Criada via Sala Reunião Desktop', '', ErrMsg) then
      LoadRoomsFromServer
    else
      ShowMessage('Erro ao criar sala: ' + ErrMsg);
  end;
end;

procedure TFormMain.BtnAIClick(Sender: TObject);
var
  F: TFormAIAssistant;
begin
  F := TFormAIAssistant.Create(Self);
  try
    F.ShowModal;
  finally
    F.Free;
  end;
end;

procedure TFormMain.BtnLogoutClick(Sender: TObject);
begin
  ApiClient.Logout;
  LoggedOutByUser := True;
  Close;
end;

end.
