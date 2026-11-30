unit uMain;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  Menus, LCLType, LCLIntf, Types, StrUtils, uAppLog, uIcqTheme, uApiClient, uAIAssistant, uMeetingView,
  uDirectChat, uNotifyHint, uMediaSettings, uSipClient, uConferenceBrowser, uBroadcastRoom, uTaskView, uPortalDocsView, uPortalListsView;

type
  TListEntryKind = (lekGroupHeader, lekPortalHeader, lekPortalLink, lekRoom, lekUser, lekTask);

  TListEntry = record
    Kind: TListEntryKind;
    GroupKey: string;
    GroupTitle: string;
    PortalSlug: string;
    PortalPage: string;
    Indent: Integer;
    Room: TRoomItem;
    User: TUserContact;
    Task: TTaskItem;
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
    MiConfigMedia: TMenuItem;
    MiRoomDelete: TMenuItem;
    MiRoomOpen: TMenuItem;
    MiRoomSep: TMenuItem;
    MiUserAudioCall: TMenuItem;
    MiUserChat: TMenuItem;
    MiUserClear: TMenuItem;
    MiUserVideoCall: TMenuItem;
    MiLogout: TMenuItem;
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
    procedure MiConfigMediaClick(Sender: TObject);
    procedure MiRoomDeleteClick(Sender: TObject);
    procedure MiRoomOpenClick(Sender: TObject);
    procedure MiUserAudioCallClick(Sender: TObject);
    procedure MiUserChatClick(Sender: TObject);
    procedure MiUserClearClick(Sender: TObject);
    procedure MiUserVideoCallClick(Sender: TObject);
    procedure MiSairClick(Sender: TObject);
    procedure MiSobreClick(Sender: TObject);
    procedure PaintBoxHeaderFlowerPaint(Sender: TObject);
    procedure PaintBoxStatusFlowerPaint(Sender: TObject);
    procedure TimerNotifyTimer(Sender: TObject);
    procedure TrayIcon1DblClick(Sender: TObject);
  private
    FEntries: array of TListEntry;
    FCollapsedGroups: TStringList;
    FUserStatusColor: TColor;
    FForceExit: Boolean;
    FLastUnreadIds: array of Integer;
    FLastUnreadCounts: array of Integer;
    FSip: TSipClientManager;
    function IsGroupCollapsed(const AKey: string): Boolean;
    function GroupArrow(const AKey: string): string;
    procedure ToggleGroupCollapsed(const AKey: string);
    procedure OnSipStatus(const AStatusText: string);
    function GetPrevUnread(AUserId: Integer): Integer;
    procedure SyncUnreadSnapshot(ANotify: Boolean);
    procedure OpenSelectedRoom;
    procedure OpenChatWithPeer(const APeer: TUserContact);
    procedure OpenChatByUserId(APeerId: Integer);
    procedure StartCallWithPeer(const APeer: TUserContact; AVideoCall: Boolean);
    procedure StartUserCall(AVideoCall: Boolean);
    procedure RestoreFromTray;
    procedure RebuildRoomList;
    procedure LoadRoomsFromServer;
  public
    LoggedOutByUser: Boolean;
    destructor Destroy; override;
  end;

var
  FormMain: TFormMain;

implementation

uses setmain;

{$R *.lfm}

{ Entra na videoconferência da sala. Se o servidor usa o broadcast, abre a
  reunião nativa (uBroadcastRoom, protocolo do bcastd pelo TAIBroadcastClient do
  CHATGPT). Senão (modo P2P), abre a sala no navegador padrão e mostra a janela
  de controle da reunião (TFormMeetingView). }
procedure OpenMeetingWindow(AOwner: TComponent; ARoomId: Integer; const ATitle: string;
  AForceDevices, AVideoCall: Boolean);
var
  JoinUrl, ErrMsg: string;
  Mode: TConferenceOpenMode;
  MeetingForm: TFormMeetingView;
  BJoin: TBroadcastJoin;
  BForm: TFormBroadcastRoom;
  Cam, Mic: string;
begin
  Cam := '';
  Mic := '';
  if FSetMain <> nil then
  begin
    Cam := FSetMain.CamDevice;
    Mic := FSetMain.MicDevice;
  end;
  if ApiClient.GetBroadcastJoin(ARoomId, BJoin, ErrMsg) and BJoin.Enabled then
  begin
    if not ApiClient.GetRoomDetailJoinUrl(ARoomId, JoinUrl, ErrMsg) then
      JoinUrl := '';
    BForm := TFormBroadcastRoom.CreateRoom(AOwner, BJoin.Url, BJoin.Origin, BJoin.RoomToken,
      BJoin.InviteToken, ApiClient.CurrentUser.Name, IfThen(BJoin.RoomName <> '', BJoin.RoomName, ATitle), JoinUrl,
      Cam, Mic);
    try
      if BForm.Start(ErrMsg) then
      begin
        BForm.ShowModal;
        Exit;
      end;
      LogError('Videoconferencia (broadcast)', ErrMsg);
      ShowMessage('Não foi possível conectar ao servidor de transmissão: ' + ErrMsg + LineEnding +
        'A sala será aberta no navegador.');
    finally
      BForm.Free;
    end;
  end;

  Mode := comFailed;
  if ApiClient.GetRoomDetailJoinUrl(ARoomId, JoinUrl, ErrMsg) then
    Mode := OpenConference(AOwner, JoinUrl, ApiClient.BaseUrl, ATitle, ErrMsg);
  if Mode = comEmbedded then
    Exit;
  if Mode = comFailed then
    LogError('Videoconferencia', ErrMsg);

  MeetingForm := TFormMeetingView.Create(AOwner);
  try
    if AForceDevices then
      MeetingForm.LoadRoom(ARoomId, AVideoCall, True)
    else
      MeetingForm.LoadRoom(ARoomId);
    if Mode = comFailed then
      ShowMessage('Não foi possível abrir a videoconferência: ' + ErrMsg);
    MeetingForm.ShowModal;
  finally
    MeetingForm.Free;
  end;
end;

{ TFormMain }

procedure TFormMain.FormCreate(Sender: TObject);
begin
  FCollapsedGroups := TStringList.Create;
  FCollapsedGroups.Sorted := True;
  FCollapsedGroups.Duplicates := dupIgnore;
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

destructor TFormMain.Destroy;
begin
  FreeAndNil(FCollapsedGroups);
  FreeAndNil(FSip);
  inherited Destroy;
end;

function TFormMain.IsGroupCollapsed(const AKey: string): Boolean;
begin
  Result := (FCollapsedGroups <> nil) and (AKey <> '') and (FCollapsedGroups.IndexOf(AKey) >= 0);
end;

function TFormMain.GroupArrow(const AKey: string): string;
begin
  if IsGroupCollapsed(AKey) then
    Result := '▶ '
  else
    Result := '▼ ';
end;

procedure TFormMain.ToggleGroupCollapsed(const AKey: string);
var
  Idx: Integer;
begin
  if (FCollapsedGroups = nil) or (AKey = '') then
    Exit;
  Idx := FCollapsedGroups.IndexOf(AKey);
  if Idx >= 0 then
    FCollapsedGroups.Delete(Idx)
  else
    FCollapsedGroups.Add(AKey);
  RebuildRoomList;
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

procedure TFormMain.MiConfigMediaClick(Sender: TObject);
var
  Dlg: TFormMediaSettings;
begin
  Dlg := TFormMediaSettings.CreateNew(Self);
  try
    Dlg.ShowModal;
  finally
    Dlg.Free;
  end;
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
          [ApiClient.Users[I].Name, ApiClient.Users[I].UnreadCount]),
          ApiClient.Users[I].Id, @OpenChatByUserId);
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
  try
    if ApiClient.FetchRooms(Scope, ErrMsg) then
    begin
      if not ApiClient.FetchUsers(UserErr) and (UserErr <> '') then
        LogError('FetchUsers', UserErr);
      if not ApiClient.FetchSites(UserErr) and (UserErr <> '') then
        LogError('FetchSites', UserErr);
      if not ApiClient.FetchTasks(UserErr) and (UserErr <> '') then
        LogError('FetchTasks', UserErr);

      try
        if ApiClient.FetchSipConfig(UserErr) and ApiClient.SipConfig.Enabled then
        begin
          if FSip = nil then
          begin
            FSip := TSipClientManager.Create;
            FSip.OnStatus := @OnSipStatus;
          end;
          if FSip.Available and (not FSip.Registered) then
            FSip.ConnectAndRegister(ApiClient.SipConfig.ServerUri,
              ApiClient.SipConfig.Realm, ApiClient.SipConfig.UserName,
              ApiClient.SipConfig.UserName);
        end
        else if UserErr <> '' then
          LogError('FetchSipConfig', UserErr);
      except
        on E: Exception do
          LogException('Inicializacao SIP', E, False);
      end;

      SyncUnreadSnapshot(True);
      RebuildRoomList;
      LblFooterStatus.Caption := Format('%s · %d sala(s) · API v%s',
        [CboStatus.Text, Length(ApiClient.Rooms), ApiClient.DisplayApiVersion]);
    end
    else
    begin
      if ErrMsg <> '' then
        LogError('FetchRooms', ErrMsg);
      LblFooterStatus.Caption := 'Erro: ' + ErrMsg;
    end;
  except
    on E: Exception do
    begin
      LogException('LoadRoomsFromServer', E, False);
      LblFooterStatus.Caption := 'Erro ao sincronizar: ' + E.Message;
    end;
  end;
end;

procedure TFormMain.RebuildRoomList;
var
  Filter: string;
  OpenArr, SchedArr, ClosedArr: array of TRoomItem;
  UsersArr: array of TUserContact;
  I: Integer;

  procedure AddGroup(const AKey, ATitle: string; const AItems: array of TRoomItem);
  var
    Idx, K: Integer;
  begin
    if Length(AItems) = 0 then
      Exit;
    Idx := Length(FEntries);
    SetLength(FEntries, Idx + 1);
    FEntries[Idx].Kind := lekGroupHeader;
    FEntries[Idx].GroupKey := AKey;
    FEntries[Idx].Indent := 0;
    FEntries[Idx].GroupTitle := Format('%s%s (%d)', [GroupArrow(AKey), ATitle, Length(AItems)]);
    LstRooms.Items.Add(FEntries[Idx].GroupTitle);

    if IsGroupCollapsed(AKey) then
      Exit;

    for K := 0 to High(AItems) do
    begin
      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekRoom;
      FEntries[Idx].Indent := 0;
      FEntries[Idx].Room := AItems[K];
      LstRooms.Items.Add(AItems[K].Name);
    end;
  end;

  procedure AddUserGroup(const AKey, ATitle: string; const AUsers: array of TUserContact);
  var
    Idx, K: Integer;
  begin
    if Length(AUsers) = 0 then
      Exit;
    Idx := Length(FEntries);
    SetLength(FEntries, Idx + 1);
    FEntries[Idx].Kind := lekGroupHeader;
    FEntries[Idx].GroupKey := AKey;
    FEntries[Idx].Indent := 0;
    FEntries[Idx].GroupTitle := Format('%s%s (%d)', [GroupArrow(AKey), ATitle, Length(AUsers)]);
    LstRooms.Items.Add(FEntries[Idx].GroupTitle);

    if IsGroupCollapsed(AKey) then
      Exit;

    for K := 0 to High(AUsers) do
    begin
      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekUser;
      FEntries[Idx].Indent := 0;
      FEntries[Idx].User := AUsers[K];
      LstRooms.Items.Add(AUsers[K].Name);
    end;
  end;

  procedure AddPortalsGroup;
  const
    PORTAL_SUB_PAGES: array[0..7] of string = (
      'docs', 'lists', 'tasks', 'workflows', 'news', 'chat', 'rooms', 'members'
    );
    PORTAL_SUB_TITLES: array[0..7] of string = (
      'Documentos', 'Listas', 'Tarefas', 'Workflows', 'Notícias', 'Conversas', 'Conferências', 'Membros'
    );
  var
    SIdx, PIdx, SubIdx, Idx, MatchCount, PortalHeaderIdx, VisiblePortals: Integer;
    SiteParticipants: array of TUserContact;
    P: TUserContact;
    PortalMatched: Boolean;
    PSlug: string;
  begin
    PortalHeaderIdx := Length(FEntries);
    VisiblePortals := 0;

    for SIdx := 0 to High(ApiClient.Sites) do
    begin
      if ApiClient.Sites[SIdx].Id <= 0 then
        Continue;

      PSlug := ApiClient.Sites[SIdx].Slug;
      SetLength(SiteParticipants, 0);
      PortalMatched := (Filter = '') or (Pos(Filter, LowerCase(ApiClient.Sites[SIdx].Name)) > 0);
      for PIdx := 0 to High(ApiClient.Sites[SIdx].Participants) do
      begin
        P := ApiClient.Sites[SIdx].Participants[PIdx];
        if (Filter <> '') and (not PortalMatched) and
           (Pos(Filter, LowerCase(P.Name)) = 0) and
           (Pos(Filter, LowerCase(P.Email)) = 0) then
          Continue;
        MatchCount := Length(SiteParticipants);
        SetLength(SiteParticipants, MatchCount + 1);
        SiteParticipants[MatchCount] := P;
      end;

      if (Filter <> '') and (not PortalMatched) and (Length(SiteParticipants) = 0) then
        Continue;

      if VisiblePortals = 0 then
      begin
        Idx := Length(FEntries);
        SetLength(FEntries, Idx + 1);
        FEntries[Idx].Kind := lekGroupHeader;
        FEntries[Idx].GroupKey := 'portals';
        FEntries[Idx].Indent := 0;
        FEntries[Idx].GroupTitle := GroupArrow('portals') + 'Portais (0)';
        LstRooms.Items.Add(FEntries[Idx].GroupTitle);
      end;

      Inc(VisiblePortals);
      if IsGroupCollapsed('portals') then
        Continue;

      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekPortalHeader;
      FEntries[Idx].GroupKey := 'portal:' + PSlug;
      FEntries[Idx].Indent := 1;
      FEntries[Idx].PortalSlug := PSlug;
      FEntries[Idx].GroupTitle := Format('%s%s (%d)',
        [GroupArrow('portal:' + PSlug), ApiClient.Sites[SIdx].Name, Length(SiteParticipants)]);
      LstRooms.Items.Add(FEntries[Idx].GroupTitle);

      if IsGroupCollapsed('portal:' + PSlug) then
        Continue;

      if PortalMatched then
      begin
        for SubIdx := 0 to High(PORTAL_SUB_PAGES) do
        begin
          Idx := Length(FEntries);
          SetLength(FEntries, Idx + 1);
          FEntries[Idx].Kind := lekPortalLink;
          FEntries[Idx].Indent := 1;
          FEntries[Idx].PortalSlug := PSlug;
          FEntries[Idx].PortalPage := PORTAL_SUB_PAGES[SubIdx];
          if PORTAL_SUB_PAGES[SubIdx] = 'members' then
            FEntries[Idx].GroupTitle := Format('%s (%d)', [PORTAL_SUB_TITLES[SubIdx], Length(SiteParticipants)])
          else
            FEntries[Idx].GroupTitle := PORTAL_SUB_TITLES[SubIdx];
          LstRooms.Items.Add(FEntries[Idx].GroupTitle);
        end;
      end;

      for PIdx := 0 to High(SiteParticipants) do
      begin
        Idx := Length(FEntries);
        SetLength(FEntries, Idx + 1);
        FEntries[Idx].Kind := lekUser;
        FEntries[Idx].Indent := 2;
        FEntries[Idx].User := SiteParticipants[PIdx];
        LstRooms.Items.Add(SiteParticipants[PIdx].Name);
      end;
    end;

    if (VisiblePortals = 0) and (Filter = '') then
    begin
      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekGroupHeader;
      FEntries[Idx].GroupKey := 'portals';
      FEntries[Idx].Indent := 0;
      FEntries[Idx].GroupTitle := GroupArrow('portals') + 'Portais (0)';
      LstRooms.Items.Add(FEntries[Idx].GroupTitle);
    end
    else if VisiblePortals > 0 then
    begin
      FEntries[PortalHeaderIdx].GroupTitle := Format('%sPortais (%d)', [GroupArrow('portals'), VisiblePortals]);
      LstRooms.Items[PortalHeaderIdx] := FEntries[PortalHeaderIdx].GroupTitle;
    end;
  end;

  procedure AddTasksGroup;
  var
    TIdx, Idx, HeaderIdx, MatchCount: Integer;
    T: TTaskItem;
  begin
    HeaderIdx := Length(FEntries);
    MatchCount := 0;

    for TIdx := 0 to High(ApiClient.Tasks) do
    begin
      T := ApiClient.Tasks[TIdx];
      if (Filter <> '') and (Pos(Filter, LowerCase(T.Title)) = 0) and
         (Pos(Filter, LowerCase(T.PortalName)) = 0) and
         (Pos(Filter, LowerCase(T.AssigneeName)) = 0) then
        Continue;

      if MatchCount = 0 then
      begin
        Idx := Length(FEntries);
        SetLength(FEntries, Idx + 1);
        FEntries[Idx].Kind := lekGroupHeader;
        FEntries[Idx].GroupKey := 'tasks';
        FEntries[Idx].Indent := 0;
        FEntries[Idx].GroupTitle := GroupArrow('tasks') + 'Tarefas (0)';
        LstRooms.Items.Add(FEntries[Idx].GroupTitle);
      end;

      Inc(MatchCount);
      if IsGroupCollapsed('tasks') then
        Continue;

      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekTask;
      FEntries[Idx].Indent := 0;
      FEntries[Idx].Task := T;
      LstRooms.Items.Add(T.Title);
    end;

    if (MatchCount = 0) and (Filter = '') then
    begin
      Idx := Length(FEntries);
      SetLength(FEntries, Idx + 1);
      FEntries[Idx].Kind := lekGroupHeader;
      FEntries[Idx].GroupKey := 'tasks';
      FEntries[Idx].Indent := 0;
      FEntries[Idx].GroupTitle := GroupArrow('tasks') + 'Tarefas (0)';
      LstRooms.Items.Add(FEntries[Idx].GroupTitle);
    end
    else if MatchCount > 0 then
    begin
      FEntries[HeaderIdx].GroupTitle := Format('%sTarefas (%d)', [GroupArrow('tasks'), MatchCount]);
      LstRooms.Items[HeaderIdx] := FEntries[HeaderIdx].GroupTitle;
    end;
  end;

var
  R: TRoomItem;
  U: TUserContact;
  N, SavedTop, SavedSel, SavedId, NewSel: Integer;
  SavedKind: TListEntryKind;
  SavedKey, SavedSub: string;
  HasSavedSel, Matched: Boolean;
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

  SavedTop := LstRooms.TopIndex;
  SavedSel := LstRooms.ItemIndex;
  HasSavedSel := (SavedSel >= 0) and (SavedSel < Length(FEntries));
  SavedKind := lekGroupHeader;
  SavedId := 0;
  SavedKey := '';
  SavedSub := '';
  if HasSavedSel then
  begin
    SavedKind := FEntries[SavedSel].Kind;
    SavedKey := FEntries[SavedSel].GroupKey;
    case SavedKind of
      lekRoom: SavedId := FEntries[SavedSel].Room.Id;
      lekUser: SavedId := FEntries[SavedSel].User.Id;
      lekTask: SavedId := FEntries[SavedSel].Task.Id;
      lekPortalLink:
      begin
        SavedKey := FEntries[SavedSel].PortalSlug;
        SavedSub := FEntries[SavedSel].PortalPage;
      end;
      lekPortalHeader: SavedKey := FEntries[SavedSel].PortalSlug;
    end;
  end;

  LstRooms.Items.BeginUpdate;
  try
    LstRooms.Items.Clear;
    SetLength(FEntries, 0);
    AddGroup('rooms_open', 'Salas Abertas', OpenArr);
    AddGroup('rooms_sched', 'Salas de Reunião', SchedArr);
    AddGroup('rooms_closed', 'Encerradas', ClosedArr);
    AddPortalsGroup;
    AddTasksGroup;
    AddUserGroup('users', 'Usuários / Chat', UsersArr);

    NewSel := -1;
    if HasSavedSel then
    begin
      for I := 0 to High(FEntries) do
      begin
        if FEntries[I].Kind <> SavedKind then
          Continue;
        Matched := False;
        case SavedKind of
          lekGroupHeader: Matched := FEntries[I].GroupKey = SavedKey;
          lekPortalHeader: Matched := FEntries[I].PortalSlug = SavedKey;
          lekPortalLink: Matched := (FEntries[I].PortalSlug = SavedKey) and (FEntries[I].PortalPage = SavedSub);
          lekRoom: Matched := FEntries[I].Room.Id = SavedId;
          lekUser: Matched := FEntries[I].User.Id = SavedId;
          lekTask: Matched := FEntries[I].Task.Id = SavedId;
        end;
        if Matched then
        begin
          NewSel := I;
          Break;
        end;
      end;
    end;

    if (NewSel >= 0) and (NewSel < LstRooms.Items.Count) then
      LstRooms.ItemIndex := NewSel;
    if LstRooms.Items.Count > 0 then
    begin
      if SavedTop < 0 then SavedTop := 0;
      if SavedTop >= LstRooms.Items.Count then SavedTop := LstRooms.Items.Count - 1;
      LstRooms.TopIndex := SavedTop;
    end;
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
  IndentPx: Integer;
begin
  if (Index < 0) or (Index >= Length(FEntries)) then
    Exit;

  C := LstRooms.Canvas;
  E := FEntries[Index];
  IndentPx := E.Indent * 14;

  if E.Kind = lekGroupHeader then
  begin
    C.Brush.Color := ICQ_LIST_GROUP_BG;
    C.FillRect(ARect);
    C.Font.Color := ICQ_TEXT_BLUE;
    C.Font.Style := [fsBold];
    C.TextOut(ARect.Left + 8, ARect.Top + 6, E.GroupTitle);
    Exit;
  end;

  if E.Kind = lekPortalHeader then
  begin
    C.Brush.Color := ICQ_PANEL_LIGHT;
    C.FillRect(ARect);
    C.Font.Color := ICQ_TEXT_BLUE;
    C.Font.Style := [fsBold];
    C.TextOut(ARect.Left + 20, ARect.Top + 6, E.GroupTitle);
    Exit;
  end;

  if odSelected in State then
    C.Brush.Color := ICQ_LIST_SEL_BG
  else
    C.Brush.Color := ICQ_LIST_BG;
  C.FillRect(ARect);

  if E.Kind = lekPortalLink then
  begin
    C.Brush.Style := bsClear;
    C.Font.Color := ICQ_TEXT_BLUE;
    C.Font.Style := [];
    C.TextOut(ARect.Left + 28, ARect.Top + 6, '• ' + E.GroupTitle);
    Badge := 'abrir';
    C.Font.Color := ICQ_TEXT_MUTED;
    C.Font.Size := 8;
    C.TextOut(ARect.Right - C.TextWidth(Badge) - 8, ARect.Top + 7, Badge);
    C.Font.Size := 9;
    C.Brush.Style := bsSolid;
    Exit;
  end;

  if E.Kind = lekTask then
  begin
    if E.Task.Status = 'concluida' then
      FlowerCol := ICQ_GREEN
    else if E.Task.Status = 'em_andamento' then
      FlowerCol := ICQ_YELLOW
    else
      FlowerCol := ICQ_RED;
    DrawIcqFlower(C, ARect.Left + 16, (ARect.Top + ARect.Bottom) div 2, 8, FlowerCol, False);

    C.Brush.Style := bsClear;
    C.Font.Color := ICQ_TEXT_DARK;
    C.Font.Style := [];
    C.TextOut(ARect.Left + 30, ARect.Top + 6, E.Task.Title);

    if E.Task.Status = 'concluida' then
      Badge := 'concluída'
    else if E.Task.Status = 'em_andamento' then
      Badge := 'em andamento'
    else
      Badge := 'pendente';
    C.Font.Color := ICQ_TEXT_MUTED;
    C.Font.Size := 8;
    C.TextOut(ARect.Right - C.TextWidth(Badge) - 8, ARect.Top + 7, Badge);
    C.Font.Size := 9;
    C.Brush.Style := bsSolid;
    Exit;
  end;

  if E.Kind = lekUser then
  begin
    if E.User.IsAI then
      DrawIcqFlower(C, ARect.Left + 16 + IndentPx, (ARect.Top + ARect.Bottom) div 2, 8, $00C84898, True)
    else
      DrawIcqFlower(C, ARect.Left + 16 + IndentPx, (ARect.Top + ARect.Bottom) div 2, 8, ICQ_GREEN, False);
    C.Brush.Style := bsClear;
    if E.User.IsAI then
    begin
      C.Font.Color := $00902070;
      C.Font.Style := [fsBold];
      C.TextOut(ARect.Left + 30 + IndentPx, ARect.Top + 6, E.User.Name + ' [IA]');
    end
    else
    begin
      C.Font.Color := ICQ_TEXT_DARK;
      C.Font.Style := [];
      C.TextOut(ARect.Left + 30 + IndentPx, ARect.Top + 6, E.User.Name);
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
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind <> lekRoom then
    Exit;

  RoomId := FEntries[Idx].Room.Id;
  if FEntries[Idx].Room.Status <> 'open' then
    ApiClient.RoomAction(RoomId, 'open', ErrMsg);

  OpenMeetingWindow(Self, RoomId, FEntries[Idx].Room.Name, False, False);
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
    OpenSelectedRoom
  else if FEntries[Idx].Kind = lekPortalLink then
  begin
    if FEntries[Idx].PortalSlug <> '' then
    begin
      if FEntries[Idx].PortalPage = 'docs' then
      begin
        with TFormPortalDocsView.CreateNew(Self) do
        try
          LoadPortal(FEntries[Idx].PortalSlug, FEntries[Idx].PortalSlug);
          ShowModal;
        finally
          Free;
        end;
      end
      else if FEntries[Idx].PortalPage = 'lists' then
      begin
        with TFormPortalListsView.CreateNew(Self) do
        try
          LoadPortal(FEntries[Idx].PortalSlug, FEntries[Idx].PortalSlug);
          ShowModal;
        finally
          Free;
        end;
      end
      else
        OpenURL(ApiClient.BaseUrl + '/portal_view.php?site=' + FEntries[Idx].PortalSlug + '&p=' + FEntries[Idx].PortalPage);
    end;
  end
  else if FEntries[Idx].Kind = lekTask then
  begin
    with TFormTaskView.CreateNew(Self) do
    try
      LoadTask(FEntries[Idx].Task);
      if ShowModal = mrOk then
        LoadRoomsFromServer;
    finally
      Free;
    end;
  end;
end;

procedure TFormMain.LstRoomsMouseDown(Sender: TObject; Button: TMouseButton;
  Shift: TShiftState; X, Y: Integer);
var
  Idx: Integer;
  IsRoom, IsUser: Boolean;
begin
  if Button = mbLeft then
  begin
    Idx := LstRooms.ItemAtPos(Point(X, Y), True);
    if (Idx >= 0) and (Idx < Length(FEntries)) and
       (FEntries[Idx].Kind in [lekGroupHeader, lekPortalHeader]) and
       (FEntries[Idx].GroupKey <> '') then
    begin
      ToggleGroupCollapsed(FEntries[Idx].GroupKey);
      Exit;
    end;
  end;

  if Button = mbRight then
  begin
    Idx := LstRooms.ItemAtPos(Point(X, Y), True);
    if (Idx >= 0) and (Idx < Length(FEntries)) and
       (FEntries[Idx].Kind in [lekRoom, lekUser]) then
    begin
      LstRooms.ItemIndex := Idx;
      IsRoom := FEntries[Idx].Kind = lekRoom;
      IsUser := FEntries[Idx].Kind = lekUser;
      MiRoomOpen.Visible := IsRoom;
      MiRoomSep.Visible := IsRoom;
      MiRoomDelete.Visible := IsRoom;
      MiUserVideoCall.Visible := IsUser and (not FEntries[Idx].User.IsAI);
      MiUserAudioCall.Visible := IsUser and (not FEntries[Idx].User.IsAI);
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

procedure TFormMain.StartUserCall(AVideoCall: Boolean);
var
  Idx: Integer;
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind <> lekUser then
    Exit;

  StartCallWithPeer(FEntries[Idx].User, AVideoCall);
end;

procedure TFormMain.StartCallWithPeer(const APeer: TUserContact; AVideoCall: Boolean);
var
  I, RoomId: Integer;
  CallTitle, ErrMsg, TargetExt: string;
begin
  if APeer.IsAI then
    Exit;

  if (not AVideoCall) and (FSip <> nil) and FSip.Registered then
  begin
    TargetExt := Trim(APeer.Ramal);
    if TargetExt = '' then
      TargetExt := IntToStr(APeer.Id);
    if FSip.CallExtension(TargetExt, ErrMsg) then
    begin
      LblFooterStatus.Caption := 'SIP: chamando ' + APeer.Name + ' (' + TargetExt + ')...';
      Exit;
    end;
  end;
  if AVideoCall then
    CallTitle := 'Videochamada · ' + APeer.Name
  else
    CallTitle := 'Chamada de Áudio · ' + APeer.Name;

  if not ApiClient.CreateRoom(CallTitle, 'Chamada iniciada pelo Desktop', '', ErrMsg) then
  begin
    ShowMessage('Erro ao iniciar chamada: ' + ErrMsg);
    Exit;
  end;

  RoomId := 0;
  if ApiClient.FetchRooms('mine', ErrMsg) then
  begin
    for I := 0 to High(ApiClient.Rooms) do
    begin
      if ApiClient.Rooms[I].Name = CallTitle then
      begin
        RoomId := ApiClient.Rooms[I].Id;
        Break;
      end;
    end;
    if (RoomId = 0) and (Length(ApiClient.Rooms) > 0) then
      RoomId := ApiClient.Rooms[0].Id;
  end;

  if RoomId <= 0 then
  begin
    ShowMessage('Não foi possível localizar a sala criada para a chamada.');
    Exit;
  end;

  ApiClient.RoomAction(RoomId, 'open', ErrMsg);
  if AVideoCall then
    ApiClient.SendDirectMessage(APeer.Id, '📹 Videochamada iniciada na sala "' + CallTitle + '".', ErrMsg)
  else
    ApiClient.SendDirectMessage(APeer.Id, '📞 Chamada de áudio iniciada na sala "' + CallTitle + '".', ErrMsg);

  OpenMeetingWindow(Self, RoomId, CallTitle, True, AVideoCall);
  LoadRoomsFromServer;
end;

procedure TFormMain.OnSipStatus(const AStatusText: string);
begin
  LblFooterStatus.Caption := AStatusText;
end;

procedure TFormMain.MiUserVideoCallClick(Sender: TObject);
begin
  StartUserCall(True);
end;

procedure TFormMain.MiUserAudioCallClick(Sender: TObject);
begin
  StartUserCall(False);
end;

procedure TFormMain.OpenChatWithPeer(const APeer: TUserContact);
var
  ChatForm: TFormDirectChat;
begin
  RestoreFromTray;
  ChatForm := TFormDirectChat.Create(Self);
  try
    ChatForm.SetPeer(APeer);
    ChatForm.OnCallRequested := @StartCallWithPeer;
    ChatForm.ShowModal;
  finally
    ChatForm.Free;
  end;
  LoadRoomsFromServer;
end;

procedure TFormMain.OpenChatByUserId(APeerId: Integer);
var
  I: Integer;
begin
  for I := 0 to High(ApiClient.Users) do
  begin
    if ApiClient.Users[I].Id = APeerId then
    begin
      OpenChatWithPeer(ApiClient.Users[I]);
      Exit;
    end;
  end;
end;

procedure TFormMain.MiUserChatClick(Sender: TObject);
var
  Idx: Integer;
begin
  Idx := LstRooms.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FEntries)) then
    Exit;
  if FEntries[Idx].Kind <> lekUser then
    Exit;

  OpenChatWithPeer(FEntries[Idx].User);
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
