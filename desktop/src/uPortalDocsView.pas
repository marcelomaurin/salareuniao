unit uPortalDocsView;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  ComCtrls, LCLIntf, uIcqTheme, uApiClient, uFileSecurityPrompt;

type
  { TFormPortalDocsView }
  TFormPortalDocsView = class(TForm)
  private
    FPortalSlug: string;
    FPortalName: string;
    FLibs: TPortalLibraryArray;
    FFolders: TPortalFolderArray;
    FDocs: TPortalDocArray;
    FPanelHeader: TPanel;
    FLblTitle: TLabel;
    FLblSub: TLabel;
    FTree: TTreeView;
    FPanelBottom: TPanel;
    FLblStatus: TLabel;
    FBtnOpen: TButton;
    FBtnRefresh: TButton;
    FBtnClose: TButton;
    procedure BuildUI;
    procedure PopulateTree;
    procedure OpenSelectedDoc;
    procedure TreeDblClick(Sender: TObject);
    procedure TreeChange(Sender: TObject; Node: TTreeNode);
    procedure BtnOpenClick(Sender: TObject);
    procedure BtnRefreshClick(Sender: TObject);
    procedure BtnCloseClick(Sender: TObject);
  public
    constructor CreateNew(AOwner: TComponent; Num: Integer = 0); override;
    procedure LoadPortal(const ASlug, AName: string);
  end;

implementation

function FormatDocBytes(ASize: Int64): string;
begin
  if ASize <= 0 then Exit('');
  if ASize < 1024 then Exit(IntToStr(ASize) + ' B');
  if ASize < 1048576 then Exit(Format('%.1f KB', [ASize / 1024]));
  Result := Format('%.1f MB', [ASize / 1048576]);
end;

function SanitizeFileName(const AName: string): string;
var
  I: Integer;
begin
  Result := Trim(AName);
  for I := 1 to Length(Result) do
    if Result[I] in ['\', '/', ':', '*', '?', '"', '<', '>', '|'] then
      Result[I] := '_';
  if Result = '' then
    Result := 'documento.bin';
end;

{ TFormPortalDocsView }

constructor TFormPortalDocsView.CreateNew(AOwner: TComponent; Num: Integer);
begin
  inherited CreateNew(AOwner, Num);
  BuildUI;
end;

procedure TFormPortalDocsView.BuildUI;
begin
  Caption := 'Documentos do Portal · Sala Reunião';
  Width := 620;
  Height := 480;
  Constraints.MinWidth := 460;
  Constraints.MinHeight := 360;
  Position := poOwnerFormCenter;
  Color := ICQ_SILVER_BG;
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);

  FPanelHeader := TPanel.Create(Self);
  FPanelHeader.Parent := Self;
  FPanelHeader.Align := alTop;
  FPanelHeader.Height := 54;
  FPanelHeader.BevelOuter := bvNone;
  FPanelHeader.Color := ICQ_HEADER_BLUE;

  FLblTitle := TLabel.Create(Self);
  FLblTitle.Parent := FPanelHeader;
  FLblTitle.Left := 14;
  FLblTitle.Top := 8;
  FLblTitle.Width := 590;
  FLblTitle.Height := 20;
  FLblTitle.Anchors := [akTop, akLeft, akRight];
  FLblTitle.AutoSize := False;
  FLblTitle.Caption := 'Documentos do Portal';
  FLblTitle.Font.Color := clWhite;
  FLblTitle.Font.Height := -15;
  FLblTitle.Font.Style := [fsBold];

  FLblSub := TLabel.Create(Self);
  FLblSub.Parent := FPanelHeader;
  FLblSub.Left := 14;
  FLblSub.Top := 30;
  FLblSub.Width := 590;
  FLblSub.Height := 16;
  FLblSub.Anchors := [akTop, akLeft, akRight];
  FLblSub.AutoSize := False;
  FLblSub.Caption := 'Duplo clique em um documento para baixar e abrir no leitor padrão';
  FLblSub.Font.Color := $00F0F0F0;
  FLblSub.Font.Height := -11;

  FPanelBottom := TPanel.Create(Self);
  FPanelBottom.Parent := Self;
  FPanelBottom.Align := alBottom;
  FPanelBottom.Height := 44;
  FPanelBottom.BevelOuter := bvNone;
  FPanelBottom.Color := ICQ_SILVER_BG;

  FLblStatus := TLabel.Create(Self);
  FLblStatus.Parent := FPanelBottom;
  FLblStatus.Left := 12;
  FLblStatus.Top := 14;
  FLblStatus.Width := 280;
  FLblStatus.Anchors := [akLeft, akRight, akBottom];
  FLblStatus.AutoSize := False;
  FLblStatus.Caption := 'Carregando...';

  FBtnOpen := TButton.Create(Self);
  FBtnOpen.Parent := FPanelBottom;
  FBtnOpen.Left := 304;
  FBtnOpen.Top := 8;
  FBtnOpen.Width := 118;
  FBtnOpen.Height := 28;
  FBtnOpen.Anchors := [akRight, akBottom];
  FBtnOpen.Caption := 'Abrir Documento';
  FBtnOpen.Enabled := False;
  FBtnOpen.OnClick := @BtnOpenClick;

  FBtnRefresh := TButton.Create(Self);
  FBtnRefresh.Parent := FPanelBottom;
  FBtnRefresh.Left := 428;
  FBtnRefresh.Top := 8;
  FBtnRefresh.Width := 88;
  FBtnRefresh.Height := 28;
  FBtnRefresh.Anchors := [akRight, akBottom];
  FBtnRefresh.Caption := 'Atualizar';
  FBtnRefresh.OnClick := @BtnRefreshClick;

  FBtnClose := TButton.Create(Self);
  FBtnClose.Parent := FPanelBottom;
  FBtnClose.Left := 522;
  FBtnClose.Top := 8;
  FBtnClose.Width := 86;
  FBtnClose.Height := 28;
  FBtnClose.Anchors := [akRight, akBottom];
  FBtnClose.Caption := 'Fechar';
  FBtnClose.Cancel := True;
  FBtnClose.OnClick := @BtnCloseClick;

  FTree := TTreeView.Create(Self);
  FTree.Parent := Self;
  FTree.Align := alClient;
  FTree.BorderSpacing.Around := 10;
  FTree.ReadOnly := True;
  FTree.ShowLines := True;
  FTree.ShowButtons := True;
  FTree.OnDblClick := @TreeDblClick;
  FTree.OnChange := @TreeChange;
end;

procedure TFormPortalDocsView.LoadPortal(const ASlug, AName: string);
var
  ErrMsg: string;
begin
  FPortalSlug := ASlug;
  FPortalName := AName;
  if AName <> '' then
  begin
    Caption := 'Documentos · ' + AName;
    FLblTitle.Caption := 'Documentos · ' + AName;
  end;
  FLblStatus.Caption := 'Carregando bibliotecas e documentos...';
  Application.ProcessMessages;

  if ApiClient.FetchPortalDocs(FPortalSlug, FLibs, FFolders, FDocs, ErrMsg) then
  begin
    PopulateTree;
    FLblStatus.Caption := Format('%d biblioteca(s), %d pasta(s), %d documento(s)',
      [Length(FLibs), Length(FFolders), Length(FDocs)]);
  end
  else
  begin
    FTree.Items.Clear;
    FLblStatus.Caption := 'Erro: ' + ErrMsg;
  end;
end;

procedure TFormPortalDocsView.PopulateTree;
  procedure AddFolderDocs(AParentNode: TTreeNode; ALibId, AFolderId: Integer);
  var
    I: Integer;
    SizeStr, Cap: string;
    DocNode: TTreeNode;
  begin
    for I := 0 to High(FDocs) do
    begin
      if (FDocs[I].LibraryId = ALibId) and (FDocs[I].FolderId = AFolderId) then
      begin
        SizeStr := FormatDocBytes(FDocs[I].FileSize);
        if SizeStr <> '' then
          Cap := '📄 ' + FDocs[I].OriginalName + ' (' + SizeStr + ')'
        else
          Cap := '📄 ' + FDocs[I].OriginalName;
        DocNode := FTree.Items.AddChild(AParentNode, Cap);
        DocNode.Data := Pointer(PtrInt(I + 1)); // +1 para diferenciar de nil (pastas/bibliotecas)
      end;
    end;
  end;

  procedure AddSubFolders(AParentNode: TTreeNode; ALibId, AParentFolderId: Integer);
  var
    I: Integer;
    FNode: TTreeNode;
  begin
    for I := 0 to High(FFolders) do
    begin
      if (FFolders[I].LibraryId = ALibId) and (FFolders[I].ParentId = AParentFolderId) then
      begin
        FNode := FTree.Items.AddChild(AParentNode, '📁 ' + FFolders[I].Name);
        FNode.Data := nil;
        AddSubFolders(FNode, ALibId, FFolders[I].Id);
        AddFolderDocs(FNode, ALibId, FFolders[I].Id);
      end;
    end;
  end;

var
  I: Integer;
  LibNode: TTreeNode;
begin
  FTree.Items.BeginUpdate;
  try
    FTree.Items.Clear;
    for I := 0 to High(FLibs) do
    begin
      LibNode := FTree.Items.Add(nil, '📚 ' + FLibs[I].Name);
      LibNode.Data := nil;
      AddSubFolders(LibNode, FLibs[I].Id, 0);
      AddFolderDocs(LibNode, FLibs[I].Id, 0);
      LibNode.Expand(False);
    end;
    if Length(FLibs) = 0 then
      FTree.Items.Add(nil, '(Nenhuma biblioteca ou documento neste portal)');
  finally
    FTree.Items.EndUpdate;
  end;
  FBtnOpen.Enabled := False;
end;

procedure TFormPortalDocsView.TreeChange(Sender: TObject; Node: TTreeNode);
begin
  FBtnOpen.Enabled := (Node <> nil) and (Node.Data <> nil);
end;

procedure TFormPortalDocsView.OpenSelectedDoc;
var
  Node: TTreeNode;
  DocIdx: Integer;
  DestDir, DestPath, ErrMsg, SafeName: string;
  Choice: TFileChoiceAction;
  SaveDlg: TSaveDialog;
begin
  Node := FTree.Selected;
  if Node = nil then
    Exit;
  if Node.Data = nil then
  begin
    if Node.Expanded then
      Node.Collapse(False)
    else
      Node.Expand(False);
    Exit;
  end;

  DocIdx := PtrInt(Node.Data) - 1;
  if (DocIdx < 0) or (DocIdx >= Length(FDocs)) then
    Exit;

  Choice := AskFileDownloadAction(Self, FDocs[DocIdx].OriginalName, FDocs[DocIdx].FileSize);
  if Choice = fcaCancel then
    Exit;

  SafeName := SanitizeFileName(FDocs[DocIdx].OriginalName);
  if Choice = fcaSaveOnly then
  begin
    SaveDlg := TSaveDialog.Create(Self);
    try
      SaveDlg.FileName := SafeName;
      if not SaveDlg.Execute then
        Exit;
      DestPath := SaveDlg.FileName;
    finally
      SaveDlg.Free;
    end;
  end
  else
  begin
    DestDir := IncludeTrailingPathDelimiter(GetTempDir(False)) + 'SalaReuniaoDocs';
    if not DirectoryExists(DestDir) then
      ForceDirectories(DestDir);
    DestPath := IncludeTrailingPathDelimiter(DestDir) +
      IntToStr(FDocs[DocIdx].Id) + '_' + SafeName;
  end;

  FLblStatus.Caption := 'Baixando ' + FDocs[DocIdx].OriginalName + '...';
  Application.ProcessMessages;

  if ApiClient.DownloadPortalDoc(FPortalSlug, FDocs[DocIdx].Id, DestPath, ErrMsg) then
  begin
    if Choice = fcaSaveOnly then
    begin
      FLblStatus.Caption := 'Salvo em: ' + DestPath;
      ShowMessage('Arquivo salvo em:' + LineEnding + DestPath);
    end
    else
    begin
      FLblStatus.Caption := 'Abrindo ' + FDocs[DocIdx].OriginalName + '...';
      if not OpenLocalFileWithOS(DestPath) then
        ShowMessage('Arquivo salvo em:' + LineEnding + DestPath + LineEnding +
          'Mas não foi possível iniciar o leitor padrão.');
    end;
  end
  else
  begin
    FLblStatus.Caption := 'Erro: ' + ErrMsg;
    ShowMessage('Erro ao baixar documento: ' + ErrMsg);
  end;
end;

procedure TFormPortalDocsView.TreeDblClick(Sender: TObject);
begin
  OpenSelectedDoc;
end;

procedure TFormPortalDocsView.BtnOpenClick(Sender: TObject);
begin
  OpenSelectedDoc;
end;

procedure TFormPortalDocsView.BtnRefreshClick(Sender: TObject);
begin
  LoadPortal(FPortalSlug, FPortalName);
end;

procedure TFormPortalDocsView.BtnCloseClick(Sender: TObject);
begin
  ModalResult := mrCancel;
end;

end.
