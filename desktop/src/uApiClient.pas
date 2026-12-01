unit uApiClient;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Base64, fphttpclient, opensslsockets, fpjson, jsonparser;

const
  APP_API_VERSION = '1.0.0';

type
  TAuthUser = record
    Id: Integer;
    Name: string;
    Email: string;
    Role: string;
    MustChangePassword: Boolean;
  end;

  TRoomItem = record
    Id: Integer;
    Name: string;
    Description: string;
    Status: string;
    StartsAt: string;
    InviteCount: Integer;
    OnlineCount: Integer;
    OwnerName: string;
  end;
  TRoomArray = array of TRoomItem;

  TRoomParticipant = record
    Id: Integer;
    Email: string;
    DisplayName: string;
    Status: string;
  end;
  TRoomParticipantArray = array of TRoomParticipant;

  TChatMessage = record
    Id: Integer;
    DisplayName: string;
    MessageText: string;
    CreatedAt: string;
  end;
  TChatMessageArray = array of TChatMessage;

  TUserContact = record
    Id: Integer;
    Name: string;
    Email: string;
    Role: string;
    Cargo: string;
    Sessao: string;
    Ramal: string;
    IsAI: Boolean;
    UnreadCount: Integer;
  end;
  TUserContactArray = array of TUserContact;

  TSiteItem = record
    Id: Integer;
    Name: string;
    Slug: string;
    Url: string;
    Participants: TUserContactArray;
  end;
  TSiteArray = array of TSiteItem;

  TTaskItem = record
    Id: Integer;
    PortalId: Integer;
    PortalName: string;
    PortalSlug: string;
    Title: string;
    Description: string;
    Status: string;
    Priority: string;
    Progress: Integer;
    StartDate: string;
    DueDate: string;
    AssigneeName: string;
  end;
  TTaskArray = array of TTaskItem;

  TPortalLibrary = record
    Id: Integer;
    Name: string;
    Description: string;
  end;
  TPortalLibraryArray = array of TPortalLibrary;

  TPortalFolder = record
    Id: Integer;
    LibraryId: Integer;
    ParentId: Integer;
    Name: string;
  end;
  TPortalFolderArray = array of TPortalFolder;

  TPortalDoc = record
    Id: Integer;
    LibraryId: Integer;
    FolderId: Integer;
    OriginalName: string;
    MimeType: string;
    CreatedAt: string;
    FileSize: Int64;
  end;
  TPortalDocArray = array of TPortalDoc;

  TPortalListItemRow = record
    Id: Integer;
    Cells: array of string;
    CreatedAt: string;
  end;

  TPortalList = record
    Id: Integer;
    Name: string;
    Description: string;
    Columns: array of string;
    Items: array of TPortalListItemRow;
  end;
  TPortalListArray = array of TPortalList;

  TSipConfig = record
    Enabled: Boolean;
    ServerUri: string;
    Realm: string;
    SipPort: Integer;
    RtpPort: Integer;
    Ramal: string;
    UserName: string;
  end;

  TDirectMessage = record
    Id: Integer;
    SenderId: Integer;
    RecipientId: Integer;
    SenderName: string;
    MessageText: string;
    AttachmentName: string;
    AttachmentSize: Int64;
    CreatedAt: string;
  end;
  TDirectMessageArray = array of TDirectMessage;

  { TApiClient }
  { Dados para entrar na sala pelo protocolo do bcastd (TAIBroadcastClient). }
  TBroadcastJoin = record
    Enabled: Boolean;      // servidor usa o broadcast (media.transport = broadcast)
    Url: string;           // wss://.../salareuniao/broadcast
    Origin: string;        // https://servidor (allowed_origin do bcastd)
    RoomToken: string;     // rooms.join_token
    InviteToken: string;   // convite do próprio usuário
    RoomName: string;
  end;

  TApiClient = class
  private
    FBaseUrl: string;
    FToken: string;
    FServerApiVersion: string;
    FUpdateUrl: string;
    FApiVersionMismatch: Boolean;
    FCurrentUser: TAuthUser;
    FRooms: TRoomArray;
    FUsers: TUserContactArray;
    FSites: TSiteArray;
    FTasks: TTaskArray;
    FSipConfig: TSipConfig;
    function NormalizeBaseUrl(const AUrl: string): string;
    function CreateHttpClient: TFPHTTPClient;
    function ParseJsonSafe(const ABody: string): TJSONData;
  public
    constructor Create;
    function Login(const ABaseUrl, AEmail, APassword: string; out AError: string): Boolean;
    function ChangePassword(const ANewPassword: string; out AError: string): Boolean;
    function Logout: Boolean;
    function FetchRooms(const AScope: string; out AError: string): Boolean;
    function CreateRoom(const AName, ADescription, AStartsAt: string; out AError: string): Boolean;
    function GetRoomDetailJoinUrl(ARoomId: Integer; out AJoinUrl, AError: string): Boolean;
    function GetBroadcastJoin(ARoomId: Integer; out AJoin: TBroadcastJoin; out AError: string): Boolean;
    function GetRoomDetails(ARoomId: Integer; out ARoom: TRoomItem;
      out AParticipants: TRoomParticipantArray; out AHostToken, AError: string): Boolean;
    function RoomAction(ARoomId: Integer; const AAction: string; out AError: string): Boolean;
    function FetchChatHistory(const AJoinToken: string; out AMessages: TChatMessageArray; out AError: string): Boolean;
    function SendChatMessage(const AJoinToken, AMessage: string; out AError: string): Boolean;
    function FetchUsers(out AError: string): Boolean;
    function FetchSites(out AError: string): Boolean;
    function FetchTasks(out AError: string): Boolean;
    function UpdateTaskStatus(ATaskId: Integer; const AStatus: string; out AError: string): Boolean;
    function FetchPortalDocs(const APortalSlug: string; out ALibs: TPortalLibraryArray; out AFolders: TPortalFolderArray; out ADocs: TPortalDocArray; out AError: string): Boolean;
    function DownloadPortalDoc(const APortalSlug: string; ADocId: Integer; const ADestPath: string; out AError: string): Boolean;
    function FetchPortalLists(const APortalSlug: string; out ALists: TPortalListArray; out AError: string): Boolean;
    function FetchSipConfig(out AError: string): Boolean;
    function FetchDirectMessages(APeerId, AAfterId: Integer; out AMessages: TDirectMessageArray; out AError: string): Boolean;
    function SendDirectMessage(APeerId: Integer; const AMessage: string; out AError: string): Boolean;
    function SendDirectFile(APeerId: Integer; const AFilePath: string; out AError: string): Boolean;
    function DownloadDirectFile(AMsgId: Integer; const ADestPath: string; out AError: string): Boolean;
    function ClearDirectHistory(APeerId: Integer; out AError: string): Boolean;
    function IsAuthenticated: Boolean;
    function DisplayApiVersion: string;

    property BaseUrl: string read FBaseUrl write FBaseUrl;
    property Token: string read FToken;
    property ServerApiVersion: string read FServerApiVersion;
    property UpdateUrl: string read FUpdateUrl;
    property ApiVersionMismatch: Boolean read FApiVersionMismatch;
    property CurrentUser: TAuthUser read FCurrentUser;
    property Rooms: TRoomArray read FRooms;
    property Users: TUserContactArray read FUsers;
    property Sites: TSiteArray read FSites;
    property Tasks: TTaskArray read FTasks;
    property SipConfig: TSipConfig read FSipConfig;
  end;

var
  ApiClient: TApiClient = nil;

implementation

uses
  uAppLog;

{ Grava no log local (salareuniao_error.log, ao lado do .exe) a resposta do servidor
  quando ela não é um JSON válido, para diagnosticar erros como HTTP 500. }
procedure LogHttpFailure(const ARequest: string; AHttp: TFPHTTPClient; const ABody: string);
var
  B: string;
begin
  try
    B := StringReplace(StringReplace(ABody, #13, ' ', [rfReplaceAll]), #10, ' ', [rfReplaceAll]);
    if Length(B) > 4000 then
      B := Copy(B, 1, 4000) + '...';
    if Trim(B) = '' then
      B := '(corpo vazio)';
    LogError('API', Format('%s | HTTP %d %s | resposta: %s',
      [ARequest, AHttp.ResponseStatusCode, AHttp.ResponseStatusText, B]));
  except
  end;
end;

{ TApiClient }

constructor TApiClient.Create;
begin
  inherited Create;
  FBaseUrl := '';
  FToken := '';
  FServerApiVersion := '';
  FUpdateUrl := '';
  FApiVersionMismatch := False;
  FillChar(FCurrentUser, SizeOf(FCurrentUser), 0);
  SetLength(FRooms, 0);
end;

function TApiClient.DisplayApiVersion: string;
begin
  if FServerApiVersion <> '' then
    Result := FServerApiVersion
  else
    Result := APP_API_VERSION;
end;

function TApiClient.NormalizeBaseUrl(const AUrl: string): string;
begin
  Result := Trim(AUrl);
  while (Length(Result) > 0) and (Result[Length(Result)] = '/') do
    Delete(Result, Length(Result), 1);
end;

function TApiClient.CreateHttpClient: TFPHTTPClient;
begin
  Result := TFPHTTPClient.Create(nil);
  Result.AllowRedirect := True;
  Result.ConnectTimeout := 8000;
  Result.IOTimeout := 15000;
  Result.AddHeader('Accept', 'application/json');
  Result.AddHeader('User-Agent', 'SalaReuniaoDesktop-ICQ/1.0');
  if FToken <> '' then
    Result.AddHeader('Authorization', 'Bearer ' + FToken);
end;

function TApiClient.ParseJsonSafe(const ABody: string): TJSONData;
begin
  Result := nil;
  if Trim(ABody) = '' then
    Exit;
  try
    Result := GetJSON(ABody);
  except
    Result := nil;
  end;
end;

function TApiClient.IsAuthenticated: Boolean;
begin
  Result := (FToken <> '') and (FCurrentUser.Id > 0);
end;

function TApiClient.Login(const ABaseUrl, AEmail, APassword: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  ReqObj, RespObj, UserObj: TJSONObject;
  JsonData: TJSONData;
  ReqStream: TStringStream;
  RespBody, Url: string;
begin
  Result := False;
  AError := '';
  FApiVersionMismatch := False;
  FServerApiVersion := '';
  FUpdateUrl := '';
  FBaseUrl := NormalizeBaseUrl(ABaseUrl);

  if FBaseUrl = '' then
  begin
    AError := 'Informe a URL do servidor.';
    Exit;
  end;

  if (Trim(AEmail) = '') or (APassword = '') then
  begin
    AError := 'Informe e-mail e senha.';
    Exit;
  end;

  Url := FBaseUrl + '/api/v1/auth/login.php';
  Http := CreateHttpClient;
  Http.IOTimeout := 300000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('email', Trim(AEmail));
    ReqObj.Add('password', APassword);
    ReqObj.Add('client_name', 'Sala Reunião Desktop');
    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);

    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(Url);
    except
      on E: Exception do
      begin
        AError := 'Falha de conexão com o servidor: ' + E.Message;
        LogError('API', 'POST ' + Url + ' | falha de conexão: ' + E.ClassName + ': ' + E.Message);
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + Url, Http, RespBody);
      AError := Format('Resposta inválida do servidor (HTTP %d).', [Http.ResponseStatusCode]);
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'invalid_credentials');
      if AError = 'invalid_credentials' then
        AError := 'Usuário ou senha inválidos.';
      Exit;
    end;

    FServerApiVersion := Trim(RespObj.Get('api_version', ''));
    FUpdateUrl := Trim(RespObj.Get('update_url', ''));
    if (FServerApiVersion <> '') and (FServerApiVersion <> APP_API_VERSION) then
    begin
      FApiVersionMismatch := True;
      FToken := '';
      FillChar(FCurrentUser, SizeOf(FCurrentUser), 0);
      AError := Format('Versão incompatível! API do servidor: v%s | Aplicativo: v%s. Atualização obrigatória.',
        [FServerApiVersion, APP_API_VERSION]);
      Exit;
    end;

    FToken := RespObj.Get('token', '');
    UserObj := RespObj.Find('user', jtObject) as TJSONObject;
    if (FToken = '') or (UserObj = nil) then
    begin
      AError := 'Token ou dados do usuário ausentes na resposta.';
      Exit;
    end;

    FCurrentUser.Id := UserObj.Get('id', 0);
    FCurrentUser.Name := UserObj.Get('name', '');
    FCurrentUser.Email := UserObj.Get('email', '');
    FCurrentUser.Role := UserObj.Get('role', 'user');
    FCurrentUser.MustChangePassword := UserObj.Get('must_change_password', False);
    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.ChangePassword(const ANewPassword: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  ReqObj, RespObj: TJSONObject;
  JsonData: TJSONData;
  ReqStream: TStringStream;
  RespBody: string;
begin
  Result := False;
  AError := '';
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;
  if Length(ANewPassword) < 8 then
  begin
    AError := 'A nova senha deve ter no mínimo 8 caracteres.';
    Exit;
  end;

  Http := CreateHttpClient;
  Http.IOTimeout := 300000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('new_password', ANewPassword);
    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);
    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(FBaseUrl + '/api/v1/auth/change_password.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao alterar senha: ' + E.Message;
        Exit;
      end;
    end;
    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + FBaseUrl + '/api/v1/auth/change_password.php', Http, RespBody);
      AError := 'Resposta inválida ao alterar senha.';
      Exit;
    end;
    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'change_password_failed');
      Exit;
    end;
    FCurrentUser.MustChangePassword := False;
    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.Logout: Boolean;
var
  Http: TFPHTTPClient;
  ReqStream: TStringStream;
begin
  Result := False;
  if FToken = '' then
  begin
    FillChar(FCurrentUser, SizeOf(FCurrentUser), 0);
    SetLength(FRooms, 0);
    Exit(True);
  end;

  Http := CreateHttpClient;
  ReqStream := TStringStream.Create('{}', TEncoding.UTF8);
  try
    Http.AddHeader('Content-Type', 'application/json');
    Http.RequestBody := ReqStream;
    try
      Http.Post(FBaseUrl + '/api/v1/auth/logout.php');
      Result := True;
    except
      Result := False;
    end;
  finally
    FToken := '';
    FillChar(FCurrentUser, SizeOf(FCurrentUser), 0);
    SetLength(FRooms, 0);
    ReqStream.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchRooms(const AScope: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody, Url: string;
  JsonData: TJSONData;
  RespObj, ItemObj: TJSONObject;
  Arr: TJSONArray;
  I: Integer;
begin
  Result := False;
  AError := '';
  SetLength(FRooms, 0);

  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Url := FBaseUrl + '/api/v1/rooms.php?scope=' + AScope;
  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(Url);
    except
      on E: Exception do
      begin
        AError := 'Erro ao buscar salas: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + Url, Http, RespBody);
      AError := 'Resposta inválida ao listar salas.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'fetch_rooms_failed');
      Exit;
    end;

    Arr := RespObj.Find('rooms', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(FRooms, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        ItemObj := Arr.Objects[I];
        FRooms[I].Id := ItemObj.Get('id', 0);
        FRooms[I].Name := ItemObj.Get('name', '');
        FRooms[I].Description := ItemObj.Get('description', '');
        FRooms[I].Status := ItemObj.Get('status', 'scheduled');
        FRooms[I].StartsAt := ItemObj.Get('starts_at', '');
        FRooms[I].InviteCount := ItemObj.Get('invite_count', 0);
        FRooms[I].OnlineCount := ItemObj.Get('online_count', 0);
        FRooms[I].OwnerName := ItemObj.Get('owner_name', FCurrentUser.Name);
      end;
    end;

    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchSites(out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, SObj, PObj: TJSONObject;
  Arr, PArr: TJSONArray;
  I, J: Integer;
begin
  Result := False;
  AError := '';
  SetLength(FSites, 0);
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(FBaseUrl + '/api/v1/sites.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao buscar sites: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + FBaseUrl + '/api/v1/sites.php', Http, RespBody);
      AError := 'Resposta inválida ao listar sites.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'fetch_sites_failed');
      Exit;
    end;

    Arr := RespObj.Find('sites', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(FSites, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        SObj := Arr.Objects[I];
        FSites[I].Id := SObj.Get('id', 0);
        FSites[I].Name := SObj.Get('name', '');
        FSites[I].Slug := SObj.Get('slug', '');
        FSites[I].Url := SObj.Get('url', '');
        PArr := SObj.Find('participants', jtArray) as TJSONArray;
        if PArr <> nil then
        begin
          SetLength(FSites[I].Participants, PArr.Count);
          for J := 0 to PArr.Count - 1 do
          begin
            PObj := PArr.Objects[J];
            FSites[I].Participants[J].Id := PObj.Get('id', 0);
            FSites[I].Participants[J].Name := PObj.Get('name', '');
            FSites[I].Participants[J].Email := PObj.Get('email', '');
            FSites[I].Participants[J].Role := PObj.Get('role', 'user');
            FSites[I].Participants[J].Cargo := PObj.Get('cargo', '');
            FSites[I].Participants[J].Sessao := PObj.Get('sessao', '');
            FSites[I].Participants[J].Ramal := PObj.Get('ramal', '');
            FSites[I].Participants[J].IsAI := PObj.Get('is_ai', False);
            FSites[I].Participants[J].UnreadCount := PObj.Get('unread_count', 0);
          end;
        end
        else
          SetLength(FSites[I].Participants, 0);
      end;
    end;
    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchTasks(out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, TObj: TJSONObject;
  Arr: TJSONArray;
  I: Integer;
begin
  Result := False;
  AError := '';
  SetLength(FTasks, 0);
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(FBaseUrl + '/api/v1/tasks.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao buscar tarefas: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + FBaseUrl + '/api/v1/tasks.php', Http, RespBody);
      AError := 'Resposta inválida ao listar tarefas.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'fetch_tasks_failed');
      Exit;
    end;

    Arr := RespObj.Find('tasks', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(FTasks, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        TObj := Arr.Objects[I];
        FTasks[I].Id := TObj.Get('id', 0);
        FTasks[I].PortalId := TObj.Get('portal_id', 0);
        FTasks[I].PortalName := TObj.Get('portal_name', '');
        FTasks[I].PortalSlug := TObj.Get('portal_slug', '');
        FTasks[I].Title := TObj.Get('title', '');
        FTasks[I].Description := TObj.Get('description', '');
        FTasks[I].Status := TObj.Get('status', 'pendente');
        FTasks[I].Priority := TObj.Get('priority', 'media');
        FTasks[I].Progress := TObj.Get('progress', 0);
        FTasks[I].StartDate := TObj.Get('start_date', '');
        FTasks[I].DueDate := TObj.Get('due_date', '');
        FTasks[I].AssigneeName := TObj.Get('assignee_name', '');
      end;
    end;
    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.UpdateTaskStatus(ATaskId: Integer; const AStatus: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  PayloadObj, RespObj: TJSONObject;
  JsonData: TJSONData;
  ReqStream: TStringStream;
  RespBody: string;
begin
  Result := False;
  AError := '';
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  PayloadObj := TJSONObject.Create;
  JsonData := nil;
  ReqStream := nil;
  try
    PayloadObj.Add('action', 'status');
    PayloadObj.Add('task_id', ATaskId);
    PayloadObj.Add('status', AStatus);
    ReqStream := TStringStream.Create(PayloadObj.AsJSON);
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(FBaseUrl + '/api/v1/tasks.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao atualizar tarefa: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + FBaseUrl + '/api/v1/tasks.php', Http, RespBody);
      AError := 'Resposta inválida ao atualizar tarefa.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'update_task_failed');
      Exit;
    end;
    Result := True;
  finally
    if JsonData <> nil then
      JsonData.Free;
    if ReqStream <> nil then
      ReqStream.Free;
    PayloadObj.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchSipConfig(out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, SObj: TJSONObject;
begin
  Result := False;
  AError := '';
  FillChar(FSipConfig, SizeOf(FSipConfig), 0);
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(FBaseUrl + '/api/v1/sip.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao buscar configuração SIP: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + FBaseUrl + '/api/v1/sip.php', Http, RespBody);
      AError := 'Resposta inválida ao buscar SIP.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'fetch_sip_failed');
      Exit;
    end;

    SObj := RespObj.Find('sip', jtObject) as TJSONObject;
    if SObj <> nil then
    begin
      FSipConfig.Enabled := SObj.Get('enabled', False);
      FSipConfig.ServerUri := SObj.Get('server_uri', '');
      FSipConfig.Realm := SObj.Get('realm', 'salareuniao');
      FSipConfig.SipPort := SObj.Get('sip_port', 5060);
      FSipConfig.RtpPort := SObj.Get('rtp_port', 42000);
      FSipConfig.Ramal := SObj.Get('ramal', '');
      FSipConfig.UserName := SObj.Get('username', '');
    end;
    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.CreateRoom(const AName, ADescription, AStartsAt: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  ReqObj, RespObj: TJSONObject;
  ReqStream: TStringStream;
  JsonData: TJSONData;
  RespBody: string;
begin
  Result := False;
  AError := '';

  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  Http.IOTimeout := 300000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('name', Trim(AName));
    ReqObj.Add('description', Trim(ADescription));
    if Trim(AStartsAt) <> '' then
      ReqObj.Add('starts_at', Trim(AStartsAt));

    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);
    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(FBaseUrl + '/api/v1/rooms.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao criar sala: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + FBaseUrl + '/api/v1/rooms.php', Http, RespBody);
      AError := 'Resposta inválida ao criar sala.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'room_create_failed');
      Exit;
    end;

    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.GetBroadcastJoin(ARoomId: Integer; out AJoin: TBroadcastJoin; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData, X: TJSONData;
  RespObj, B, R: TJSONObject;
begin
  Result := False;
  AError := '';
  AJoin := Default(TBroadcastJoin);
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;
  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]));
    except
      on E: Exception do
      begin
        AError := 'Erro ao obter detalhes da sala: ' + E.Message;
        Exit;
      end;
    end;
    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]), Http, RespBody);
      AError := 'Resposta inválida do servidor.';
      Exit;
    end;
    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'room_detail_failed');
      Exit;
    end;
    X := RespObj.Find('broadcast');
    if X is TJSONObject then
    begin
      B := TJSONObject(X);
      AJoin.Enabled := B.Get('enabled', False);
      AJoin.Url := B.Get('url', '');
      AJoin.Origin := B.Get('origin', '');
    end;
    X := RespObj.Find('room');
    if X is TJSONObject then
    begin
      R := TJSONObject(X);
      if (R.Find('join_token') <> nil) and not R.Nulls['join_token'] then
        AJoin.RoomToken := R.Get('join_token', '');
      AJoin.RoomName := R.Get('name', '');
    end;
    if (RespObj.Find('join_token') <> nil) and not RespObj.Nulls['join_token'] then
      AJoin.InviteToken := RespObj.Get('join_token', '');
    if AJoin.Enabled and (AJoin.RoomToken = '') then
    begin
      AError := 'A sala não tem link de entrada (join_token).';
      Exit;
    end;
    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.GetRoomDetailJoinUrl(ARoomId: Integer; out AJoinUrl, AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody, HostToken: string;
  JsonData: TJSONData;
  RespObj: TJSONObject;
begin
  Result := False;
  AJoinUrl := '';
  AError := '';

  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]));
    except
      on E: Exception do
      begin
        AError := 'Erro ao obter detalhes da sala: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]), Http, RespBody);
      AError := 'Resposta inválida do servidor.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'room_detail_failed');
      Exit;
    end;

    // join_token = convite do próprio usuário (servidor novo); host_join_token só
    // para servidor antigo. room.php?id= não existe: sem convite, é erro.
    HostToken := '';
    if (RespObj.Find('join_token') <> nil) and not RespObj.Nulls['join_token'] then
      HostToken := RespObj.Get('join_token', '')
    else if (RespObj.Find('join_token') = nil) and (RespObj.Find('host_join_token') <> nil)
      and not RespObj.Nulls['host_join_token'] then
      HostToken := RespObj.Get('host_join_token', '');
    if HostToken = '' then
    begin
      AError := 'Você não tem convite aprovado nesta sala.';
      Exit;
    end;
    AJoinUrl := Format('%s/room.php?token=%s', [FBaseUrl, HostToken]);

    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.GetRoomDetails(ARoomId: Integer; out ARoom: TRoomItem;
  out AParticipants: TRoomParticipantArray; out AHostToken, AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, RoomObj, PObj: TJSONObject;
  PArr: TJSONArray;
  I: Integer;
begin
  Result := False;
  FillChar(ARoom, SizeOf(ARoom), 0);
  SetLength(AParticipants, 0);
  AHostToken := '';
  AError := '';

  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]));
    except
      on E: Exception do
      begin
        AError := 'Erro ao obter detalhes da sala: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]), Http, RespBody);
      AError := 'Resposta inválida do servidor.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'room_detail_failed');
      Exit;
    end;

    RoomObj := RespObj.Find('room', jtObject) as TJSONObject;
    if RoomObj <> nil then
    begin
      ARoom.Id := RoomObj.Get('id', ARoomId);
      ARoom.Name := RoomObj.Get('name', '');
      ARoom.Description := RoomObj.Get('description', '');
      ARoom.Status := RoomObj.Get('status', 'scheduled');
      ARoom.StartsAt := RoomObj.Get('starts_at', '');
      ARoom.OwnerName := RoomObj.Get('owner_name', '');
    end;

    AHostToken := RespObj.Get('host_join_token', '');
    PArr := RespObj.Find('participants', jtArray) as TJSONArray;
    if PArr <> nil then
    begin
      SetLength(AParticipants, PArr.Count);
      for I := 0 to PArr.Count - 1 do
      begin
        PObj := PArr.Objects[I];
        AParticipants[I].Id := PObj.Get('id', 0);
        AParticipants[I].Email := PObj.Get('email', '');
        AParticipants[I].DisplayName := PObj.Get('display_name', '');
        if AParticipants[I].DisplayName = '' then
          AParticipants[I].DisplayName := AParticipants[I].Email;
        AParticipants[I].Status := PObj.Get('status', 'invited');
      end;
    end;

    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.RoomAction(ARoomId: Integer; const AAction: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  ReqObj, RespObj: TJSONObject;
  ReqStream: TStringStream;
  JsonData: TJSONData;
  RespBody: string;
begin
  Result := False;
  AError := '';
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  Http.IOTimeout := 300000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('action', AAction);
    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);
    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]));
    except
      on E: Exception do
      begin
        AError := 'Erro ao executar ação na sala: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + Format('%s/api/v1/room.php?id=%d', [FBaseUrl, ARoomId]), Http, RespBody);
      AError := 'Resposta inválida do servidor.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'room_action_failed');
      Exit;
    end;
    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchChatHistory(const AJoinToken: string; out AMessages: TChatMessageArray; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, MObj: TJSONObject;
  Arr: TJSONArray;
  I: Integer;
begin
  Result := False;
  SetLength(AMessages, 0);
  AError := '';
  if AJoinToken = '' then
    Exit;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(Format('%s/api/chat_history.php?token=%s&limit=100', [FBaseUrl, AJoinToken]));
    except
      on E: Exception do
      begin
        AError := E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
      Exit;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'chat_history_failed');
      Exit;
    end;

    Arr := RespObj.Find('messages', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(AMessages, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        MObj := Arr.Objects[I];
        AMessages[I].Id := MObj.Get('id', 0);
        AMessages[I].DisplayName := MObj.Get('display_name', '');
        AMessages[I].MessageText := MObj.Get('message', '');
        AMessages[I].CreatedAt := MObj.Get('created_at', '');
      end;
    end;
    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.SendChatMessage(const AJoinToken, AMessage: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  ReqObj, RespObj: TJSONObject;
  ReqStream: TStringStream;
  JsonData: TJSONData;
  RespBody: string;
begin
  Result := False;
  AError := '';
  if (AJoinToken = '') or (Trim(AMessage) = '') then
    Exit;

  Http := CreateHttpClient;
  Http.IOTimeout := 300000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('token', AJoinToken);
    ReqObj.Add('message', Trim(AMessage));
    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);
    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(FBaseUrl + '/api/chat_send.php');
    except
      on E: Exception do
      begin
        AError := E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + FBaseUrl + '/api/chat_send.php', Http, RespBody);
      AError := 'Resposta inválida ao enviar mensagem.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'chat_send_failed');
      if AError = 'room_closed' then
        AError := 'Abra a sala antes de enviar mensagens no chat.';
      Exit;
    end;
    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchUsers(out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, UObj: TJSONObject;
  Arr: TJSONArray;
  I: Integer;
begin
  Result := False;
  AError := '';
  SetLength(FUsers, 0);
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(FBaseUrl + '/api/v1/users.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao buscar usuários: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + FBaseUrl + '/api/v1/users.php', Http, RespBody);
      AError := 'Resposta inválida ao listar usuários.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'fetch_users_failed');
      Exit;
    end;

    Arr := RespObj.Find('users', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(FUsers, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        UObj := Arr.Objects[I];
        FUsers[I].Id := UObj.Get('id', 0);
        FUsers[I].Name := UObj.Get('name', '');
        FUsers[I].Email := UObj.Get('email', '');
        FUsers[I].Role := UObj.Get('role', 'user');
        FUsers[I].IsAI := UObj.Get('is_ai', False);
        FUsers[I].UnreadCount := UObj.Get('unread_count', 0);
      end;
    end;
    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchDirectMessages(APeerId, AAfterId: Integer;
  out AMessages: TDirectMessageArray; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, MObj: TJSONObject;
  Arr: TJSONArray;
  I: Integer;
begin
  Result := False;
  SetLength(AMessages, 0);
  AError := '';
  if not IsAuthenticated then
    Exit;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(Format('%s/api/v1/dm.php?peer_id=%d&after_id=%d',
        [FBaseUrl, APeerId, AAfterId]));
    except
      on E: Exception do
      begin
        AError := E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
      Exit;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'dm_fetch_failed');
      Exit;
    end;

    Arr := RespObj.Find('messages', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(AMessages, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        MObj := Arr.Objects[I];
        AMessages[I].Id := MObj.Get('id', 0);
        AMessages[I].SenderId := MObj.Get('sender_id', 0);
        AMessages[I].RecipientId := MObj.Get('recipient_id', 0);
        AMessages[I].SenderName := MObj.Get('sender_name', '');
        AMessages[I].MessageText := MObj.Get('message', '');
        AMessages[I].AttachmentName := MObj.Get('attachment_name', '');
        AMessages[I].AttachmentSize := MObj.Get('attachment_size', Int64(0));
        AMessages[I].CreatedAt := MObj.Get('created_at', '');
      end;
    end;
    Result := True;
  finally
    JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.SendDirectMessage(APeerId: Integer; const AMessage: string;
  out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  ReqObj, RespObj: TJSONObject;
  ReqStream: TStringStream;
  JsonData: TJSONData;
  RespBody: string;
begin
  Result := False;
  AError := '';
  if (not IsAuthenticated) or (APeerId <= 0) or (Trim(AMessage) = '') then
    Exit;

  Http := CreateHttpClient;
  Http.IOTimeout := 300000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('peer_id', APeerId);
    ReqObj.Add('message', Trim(AMessage));
    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);
    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(FBaseUrl + '/api/v1/dm.php');
    except
      on E: Exception do
      begin
        AError := E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + FBaseUrl + '/api/v1/dm.php', Http, RespBody);
      AError := 'Resposta inválida ao enviar mensagem.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'dm_send_failed');
      Exit;
    end;
    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.SendDirectFile(APeerId: Integer; const AFilePath: string;
  out AError: string): Boolean;
var
  FS: TFileStream;
  RawBytes: RawByteString;
  B64: string;
  Http: TFPHTTPClient;
  ReqObj, RespObj: TJSONObject;
  ReqStream: TStringStream;
  JsonData: TJSONData;
  RespBody: string;
begin
  Result := False;
  AError := '';
  if (not IsAuthenticated) or (APeerId <= 0) or (not FileExists(AFilePath)) then
  begin
    AError := 'Arquivo inválido.';
    Exit;
  end;

  RawBytes := '';
  FS := TFileStream.Create(AFilePath, fmOpenRead or fmShareDenyWrite);
  try
    if FS.Size > 15 * 1024 * 1024 then
    begin
      AError := 'O arquivo excede o limite de 15 MB.';
      Exit;
    end;
    SetLength(RawBytes, FS.Size);
    if FS.Size > 0 then
      FS.ReadBuffer(RawBytes[1], FS.Size);
  finally
    FS.Free;
  end;

  B64 := EncodeStringBase64(RawBytes);
  Http := CreateHttpClient;
  Http.IOTimeout := 45000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('peer_id', APeerId);
    ReqObj.Add('file_name', ExtractFileName(AFilePath));
    ReqObj.Add('file_data_base64', B64);
    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);
    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(FBaseUrl + '/api/v1/dm_file.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao enviar arquivo: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + FBaseUrl + '/api/v1/dm_file.php', Http, RespBody);
      AError := 'Resposta inválida ao enviar arquivo.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'file_upload_failed');
      Exit;
    end;
    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.DownloadDirectFile(AMsgId: Integer; const ADestPath: string;
  out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  FS: TFileStream;
begin
  Result := False;
  AError := '';
  if (not IsAuthenticated) or (AMsgId <= 0) then
    Exit;

  Http := CreateHttpClient;
  Http.IOTimeout := 45000;
  FS := TFileStream.Create(ADestPath, fmCreate);
  try
    try
      Http.Get(Format('%s/api/v1/dm_file.php?id=%d', [FBaseUrl, AMsgId]), FS);
      Result := True;
    except
      on E: Exception do
        AError := 'Erro ao baixar arquivo: ' + E.Message;
    end;
  finally
    FS.Free;
    Http.Free;
  end;
end;

function TApiClient.ClearDirectHistory(APeerId: Integer; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  ReqObj, RespObj: TJSONObject;
  ReqStream: TStringStream;
  JsonData: TJSONData;
  RespBody: string;
begin
  Result := False;
  AError := '';
  if (not IsAuthenticated) or (APeerId <= 0) then
    Exit;

  Http := CreateHttpClient;
  Http.IOTimeout := 300000;
  ReqObj := TJSONObject.Create;
  ReqStream := nil;
  JsonData := nil;
  try
    ReqObj.Add('peer_id', APeerId);
    ReqObj.Add('action', 'clear_history');
    ReqStream := TStringStream.Create(ReqObj.AsJSON, TEncoding.UTF8);
    Http.AddHeader('Content-Type', 'application/json; charset=utf-8');
    Http.RequestBody := ReqStream;
    try
      RespBody := Http.Post(FBaseUrl + '/api/v1/dm.php');
    except
      on E: Exception do
      begin
        AError := 'Erro ao limpar histórico: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('POST ' + FBaseUrl + '/api/v1/dm.php', Http, RespBody);
      AError := 'Resposta inválida ao limpar histórico.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'clear_history_failed');
      Exit;
    end;
    Result := True;
  finally
    JsonData.Free;
    ReqStream.Free;
    ReqObj.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchPortalDocs(const APortalSlug: string;
  out ALibs: TPortalLibraryArray; out AFolders: TPortalFolderArray;
  out ADocs: TPortalDocArray; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, Obj: TJSONObject;
  Arr: TJSONArray;
  I: Integer;
begin
  Result := False;
  AError := '';
  SetLength(ALibs, 0);
  SetLength(AFolders, 0);
  SetLength(ADocs, 0);
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(FBaseUrl + '/api/v1/portal_data.php?site=' + EncodeURLElement(APortalSlug) + '&type=docs');
    except
      on E: Exception do
      begin
        AError := 'Erro ao buscar documentos do portal: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + FBaseUrl + '/api/v1/portal_data.php?site=' + EncodeURLElement(APortalSlug) + '&type=docs', Http, RespBody);
      AError := 'Resposta inválida ao listar documentos.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'fetch_portal_docs_failed');
      Exit;
    end;

    Arr := RespObj.Find('libraries', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(ALibs, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        Obj := Arr.Objects[I];
        ALibs[I].Id := Obj.Get('id', 0);
        ALibs[I].Name := Obj.Get('name', '');
        ALibs[I].Description := Obj.Get('description', '');
      end;
    end;

    Arr := RespObj.Find('folders', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(AFolders, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        Obj := Arr.Objects[I];
        AFolders[I].Id := Obj.Get('id', 0);
        AFolders[I].LibraryId := Obj.Get('library_id', 0);
        AFolders[I].ParentId := Obj.Get('parent_id', 0);
        AFolders[I].Name := Obj.Get('name', '');
      end;
    end;

    Arr := RespObj.Find('documents', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(ADocs, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        Obj := Arr.Objects[I];
        ADocs[I].Id := Obj.Get('id', 0);
        ADocs[I].LibraryId := Obj.Get('library_id', 0);
        ADocs[I].FolderId := Obj.Get('folder_id', 0);
        ADocs[I].OriginalName := Obj.Get('original_name', '');
        ADocs[I].MimeType := Obj.Get('mime_type', '');
        ADocs[I].CreatedAt := Obj.Get('created_at', '');
        ADocs[I].FileSize := Obj.Get('file_size', Int64(0));
      end;
    end;

    Result := True;
  finally
    if JsonData <> nil then
      JsonData.Free;
    Http.Free;
  end;
end;

function TApiClient.DownloadPortalDoc(const APortalSlug: string; ADocId: Integer;
  const ADestPath: string; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  FS: TFileStream;
  Dir: string;
begin
  Result := False;
  AError := '';
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Dir := ExtractFileDir(ADestPath);
  if (Dir <> '') and (not DirectoryExists(Dir)) then
    ForceDirectories(Dir);

  Http := CreateHttpClient;
  FS := TFileStream.Create(ADestPath, fmCreate);
  try
    try
      Http.Get(FBaseUrl + '/api/v1/portal_data.php?site=' + EncodeURLElement(APortalSlug) + '&type=download_doc&doc_id=' + IntToStr(ADocId), FS);
      Result := Http.ResponseStatusCode < 400;
      if not Result then
        AError := Format('Falha no download (HTTP %d).', [Http.ResponseStatusCode]);
    except
      on E: Exception do
        AError := 'Erro ao baixar documento: ' + E.Message;
    end;
  finally
    FS.Free;
    Http.Free;
  end;
end;

function TApiClient.FetchPortalLists(const APortalSlug: string;
  out ALists: TPortalListArray; out AError: string): Boolean;
var
  Http: TFPHTTPClient;
  RespBody: string;
  JsonData: TJSONData;
  RespObj, LObj, IObj: TJSONObject;
  Arr, ColArr, ItemsArr, CellsArr: TJSONArray;
  I, J, K: Integer;
begin
  Result := False;
  AError := '';
  SetLength(ALists, 0);
  if not IsAuthenticated then
  begin
    AError := 'Usuário não autenticado.';
    Exit;
  end;

  Http := CreateHttpClient;
  JsonData := nil;
  try
    try
      RespBody := Http.Get(FBaseUrl + '/api/v1/portal_data.php?site=' + EncodeURLElement(APortalSlug) + '&type=lists');
    except
      on E: Exception do
      begin
        AError := 'Erro ao buscar listas do portal: ' + E.Message;
        Exit;
      end;
    end;

    JsonData := ParseJsonSafe(RespBody);
    if not (JsonData is TJSONObject) then
    begin
      LogHttpFailure('GET ' + FBaseUrl + '/api/v1/portal_data.php?site=' + EncodeURLElement(APortalSlug) + '&type=lists', Http, RespBody);
      AError := 'Resposta inválida ao listar listas.';
      Exit;
    end;

    RespObj := TJSONObject(JsonData);
    if not RespObj.Get('ok', False) then
    begin
      AError := RespObj.Get('error', 'fetch_portal_lists_failed');
      Exit;
    end;

    Arr := RespObj.Find('lists', jtArray) as TJSONArray;
    if Arr <> nil then
    begin
      SetLength(ALists, Arr.Count);
      for I := 0 to Arr.Count - 1 do
      begin
        LObj := Arr.Objects[I];
        ALists[I].Id := LObj.Get('id', 0);
        ALists[I].Name := LObj.Get('name', '');
        ALists[I].Description := LObj.Get('description', '');

        ColArr := LObj.Find('columns', jtArray) as TJSONArray;
        if ColArr <> nil then
        begin
          SetLength(ALists[I].Columns, ColArr.Count);
          for J := 0 to ColArr.Count - 1 do
            ALists[I].Columns[J] := ColArr.Strings[J];
        end;

        ItemsArr := LObj.Find('items', jtArray) as TJSONArray;
        if ItemsArr <> nil then
        begin
          SetLength(ALists[I].Items, ItemsArr.Count);
          for J := 0 to ItemsArr.Count - 1 do
          begin
            IObj := ItemsArr.Objects[J];
            ALists[I].Items[J].Id := IObj.Get('id', 0);
            ALists[I].Items[J].CreatedAt := IObj.Get('created_at', '');
            CellsArr := IObj.Find('cells', jtArray) as TJSONArray;
            if CellsArr <> nil then
            begin
              SetLength(ALists[I].Items[J].Cells, CellsArr.Count);
              for K := 0 to CellsArr.Count - 1 do
                ALists[I].Items[J].Cells[K] := CellsArr.Strings[K];
            end;
          end;
        end;
      end;
    end;

    Result := True;
  finally
    if JsonData <> nil then
      JsonData.Free;
    Http.Free;
  end;
end;

end.
