unit uPortalListsView;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  Grids, LCLIntf, uIcqTheme, uApiClient;

type
  { TFormPortalListsView }
  TFormPortalListsView = class(TForm)
  private
    FPortalSlug: string;
    FPortalName: string;
    FLists: TPortalListArray;
    FPanelHeader: TPanel;
    FLblTitle: TLabel;
    FLblSub: TLabel;
    FLstLists: TListBox;
    FGrid: TStringGrid;
    FPanelBottom: TPanel;
    FLblStatus: TLabel;
    FBtnExport: TButton;
    FBtnRefresh: TButton;
    FBtnClose: TButton;
    procedure BuildUI;
    procedure RenderSelectedList;
    procedure ListsClick(Sender: TObject);
    procedure BtnExportClick(Sender: TObject);
    procedure BtnRefreshClick(Sender: TObject);
    procedure BtnCloseClick(Sender: TObject);
  public
    constructor CreateNew(AOwner: TComponent; Num: Integer = 0); override;
    procedure LoadPortal(const ASlug, AName: string);
  end;

implementation

{ TFormPortalListsView }

constructor TFormPortalListsView.CreateNew(AOwner: TComponent; Num: Integer);
begin
  inherited CreateNew(AOwner, Num);
  BuildUI;
end;

procedure TFormPortalListsView.BuildUI;
begin
  Caption := 'Listas do Portal · Sala Reunião';
  Width := 760;
  Height := 500;
  Constraints.MinWidth := 520;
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
  FLblTitle.Width := 730;
  FLblTitle.Height := 20;
  FLblTitle.Anchors := [akTop, akLeft, akRight];
  FLblTitle.AutoSize := False;
  FLblTitle.Caption := 'Listas do Portal';
  FLblTitle.Font.Color := clWhite;
  FLblTitle.Font.Height := -15;
  FLblTitle.Font.Style := [fsBold];

  FLblSub := TLabel.Create(Self);
  FLblSub.Parent := FPanelHeader;
  FLblSub.Left := 14;
  FLblSub.Top := 30;
  FLblSub.Width := 730;
  FLblSub.Height := 16;
  FLblSub.Anchors := [akTop, akLeft, akRight];
  FLblSub.AutoSize := False;
  FLblSub.Caption := 'Selecione uma lista à esquerda para visualizar os registros';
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
  FLblStatus.Width := 400;
  FLblStatus.Anchors := [akLeft, akRight, akBottom];
  FLblStatus.AutoSize := False;
  FLblStatus.Caption := 'Carregando...';

  FBtnExport := TButton.Create(Self);
  FBtnExport.Parent := FPanelBottom;
  FBtnExport.Left := 430;
  FBtnExport.Top := 8;
  FBtnExport.Width := 132;
  FBtnExport.Height := 28;
  FBtnExport.Anchors := [akRight, akBottom];
  FBtnExport.Caption := 'Abrir em CSV / Excel';
  FBtnExport.Enabled := False;
  FBtnExport.OnClick := @BtnExportClick;

  FBtnRefresh := TButton.Create(Self);
  FBtnRefresh.Parent := FPanelBottom;
  FBtnRefresh.Left := 568;
  FBtnRefresh.Top := 8;
  FBtnRefresh.Width := 88;
  FBtnRefresh.Height := 28;
  FBtnRefresh.Anchors := [akRight, akBottom];
  FBtnRefresh.Caption := 'Atualizar';
  FBtnRefresh.OnClick := @BtnRefreshClick;

  FBtnClose := TButton.Create(Self);
  FBtnClose.Parent := FPanelBottom;
  FBtnClose.Left := 662;
  FBtnClose.Top := 8;
  FBtnClose.Width := 86;
  FBtnClose.Height := 28;
  FBtnClose.Anchors := [akRight, akBottom];
  FBtnClose.Caption := 'Fechar';
  FBtnClose.Cancel := True;
  FBtnClose.OnClick := @BtnCloseClick;

  FLstLists := TListBox.Create(Self);
  FLstLists.Parent := Self;
  FLstLists.Align := alLeft;
  FLstLists.Width := 210;
  FLstLists.BorderSpacing.Left := 10;
  FLstLists.BorderSpacing.Top := 10;
  FLstLists.BorderSpacing.Bottom := 10;
  FLstLists.OnClick := @ListsClick;

  FGrid := TStringGrid.Create(Self);
  FGrid.Parent := Self;
  FGrid.Align := alClient;
  FGrid.BorderSpacing.Around := 10;
  FGrid.FixedCols := 0;
  FGrid.FixedRows := 1;
  FGrid.Options := FGrid.Options + [goRowSelect, goColSizing, goThumbTracking];
  FGrid.ColCount := 1;
  FGrid.RowCount := 1;
end;

procedure TFormPortalListsView.LoadPortal(const ASlug, AName: string);
var
  I: Integer;
  ErrMsg: string;
begin
  FPortalSlug := ASlug;
  FPortalName := AName;
  if AName <> '' then
  begin
    Caption := 'Listas · ' + AName;
    FLblTitle.Caption := 'Listas · ' + AName;
  end;
  FLblStatus.Caption := 'Carregando listas...';
  Application.ProcessMessages;

  FLstLists.Items.Clear;
  if ApiClient.FetchPortalLists(FPortalSlug, FLists, ErrMsg) then
  begin
    for I := 0 to High(FLists) do
      FLstLists.Items.Add(Format('%s (%d)', [FLists[I].Name, Length(FLists[I].Items)]));
    if Length(FLists) > 0 then
    begin
      FLstLists.ItemIndex := 0;
      RenderSelectedList;
    end
    else
    begin
      FGrid.ColCount := 1;
      FGrid.RowCount := 1;
      FGrid.Cells[0, 0] := 'Nenhuma lista cadastrada neste portal.';
      FBtnExport.Enabled := False;
      FLblStatus.Caption := '0 lista(s)';
    end;
  end
  else
  begin
    FLblStatus.Caption := 'Erro: ' + ErrMsg;
  end;
end;

procedure TFormPortalListsView.RenderSelectedList;
var
  Idx, Cols, Rows, C, R: Integer;
begin
  Idx := FLstLists.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FLists)) then
  begin
    FBtnExport.Enabled := False;
    Exit;
  end;

  Cols := Length(FLists[Idx].Columns);
  if Cols = 0 then Cols := 1;
  Rows := Length(FLists[Idx].Items);

  FGrid.ColCount := Cols;
  FGrid.RowCount := Rows + 1;
  FGrid.FixedRows := 1;

  for C := 0 to Cols - 1 do
  begin
    if C < Length(FLists[Idx].Columns) then
      FGrid.Cells[C, 0] := FLists[Idx].Columns[C]
    else
      FGrid.Cells[C, 0] := 'Valor';
    FGrid.ColWidths[C] := 140;
  end;

  for R := 0 to Rows - 1 do
  begin
    for C := 0 to Cols - 1 do
    begin
      if C < Length(FLists[Idx].Items[R].Cells) then
        FGrid.Cells[C, R + 1] := FLists[Idx].Items[R].Cells[C]
      else
        FGrid.Cells[C, R + 1] := '';
    end;
  end;

  FBtnExport.Enabled := True;
  FLblStatus.Caption := Format('%s · %d registro(s)', [FLists[Idx].Name, Rows]);
end;

procedure TFormPortalListsView.ListsClick(Sender: TObject);
begin
  RenderSelectedList;
end;

procedure TFormPortalListsView.BtnExportClick(Sender: TObject);
var
  Idx, R, C: Integer;
  SL: TStringList;
  Line, Cell, DestDir, DestPath: string;
begin
  Idx := FLstLists.ItemIndex;
  if (Idx < 0) or (Idx >= Length(FLists)) then
    Exit;

  SL := TStringList.Create;
  try
    for R := 0 to FGrid.RowCount - 1 do
    begin
      Line := '';
      for C := 0 to FGrid.ColCount - 1 do
      begin
        Cell := StringReplace(FGrid.Cells[C, R], '"', '""', [rfReplaceAll]);
        if C > 0 then Line := Line + ';';
        Line := Line + '"' + Cell + '"';
      end;
      SL.Add(Line);
    end;
    DestDir := IncludeTrailingPathDelimiter(GetTempDir(False)) + 'SalaReuniaoDocs';
    if not DirectoryExists(DestDir) then
      ForceDirectories(DestDir);
    DestPath := IncludeTrailingPathDelimiter(DestDir) + 'lista_' + IntToStr(FLists[Idx].Id) + '.csv';
    SL.SaveToFile(DestPath, TEncoding.UTF8);
  finally
    SL.Free;
  end;

  OpenDocument(DestPath);
end;

procedure TFormPortalListsView.BtnRefreshClick(Sender: TObject);
begin
  LoadPortal(FPortalSlug, FPortalName);
end;

procedure TFormPortalListsView.BtnCloseClick(Sender: TObject);
begin
  ModalResult := mrCancel;
end;

end.
