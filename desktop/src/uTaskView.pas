unit uTaskView;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  uIcqTheme, uApiClient;

type
  { TFormTaskView }
  TFormTaskView = class(TForm)
  private
    FTask: TTaskItem;
    FPanelHeader: TPanel;
    FLblTitle: TLabel;
    FLblPortal: TLabel;
    FLblMeta: TLabel;
    FMemDesc: TMemo;
    FCboStatus: TComboBox;
    FBtnSave: TButton;
    FBtnClose: TButton;
    procedure BuildUI;
    procedure BtnSaveClick(Sender: TObject);
    procedure BtnCloseClick(Sender: TObject);
  public
    constructor CreateNew(AOwner: TComponent; Num: Integer = 0); override;
    procedure LoadTask(const ATask: TTaskItem);
  end;

implementation

function StatusToIndex(const AStatus: string): Integer;
begin
  if AStatus = 'em_andamento' then
    Result := 1
  else if AStatus = 'concluida' then
    Result := 2
  else
    Result := 0;
end;

function IndexToStatus(AIndex: Integer): string;
begin
  case AIndex of
    1: Result := 'em_andamento';
    2: Result := 'concluida';
  else
    Result := 'pendente';
  end;
end;

function PrettyPriority(const P: string): string;
begin
  if P = 'alta' then Result := 'Alta'
  else if P = 'baixa' then Result := 'Baixa'
  else if P = 'urgente' then Result := 'Urgente'
  else Result := 'Média';
end;

{ TFormTaskView }

constructor TFormTaskView.CreateNew(AOwner: TComponent; Num: Integer);
begin
  inherited CreateNew(AOwner, Num);
  BuildUI;
end;

procedure TFormTaskView.BuildUI;
var
  LblDesc, LblStatus: TLabel;
begin
  Caption := 'Tarefa · Sala Reunião';
  Width := 460;
  Height := 400;
  Constraints.MinWidth := 380;
  Constraints.MinHeight := 340;
  Position := poOwnerFormCenter;
  Color := ICQ_SILVER_BG;
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);

  FPanelHeader := TPanel.Create(Self);
  FPanelHeader.Parent := Self;
  FPanelHeader.Align := alTop;
  FPanelHeader.Height := 58;
  FPanelHeader.BevelOuter := bvNone;
  FPanelHeader.Color := ICQ_HEADER_BLUE;

  FLblTitle := TLabel.Create(Self);
  FLblTitle.Parent := FPanelHeader;
  FLblTitle.Left := 14;
  FLblTitle.Top := 10;
  FLblTitle.Width := 430;
  FLblTitle.Anchors := [akTop, akLeft, akRight];
  FLblTitle.AutoSize := False;
  FLblTitle.Height := 20;
  FLblTitle.Font.Color := clWhite;
  FLblTitle.Font.Height := -15;
  FLblTitle.Font.Style := [fsBold];

  FLblPortal := TLabel.Create(Self);
  FLblPortal.Parent := FPanelHeader;
  FLblPortal.Left := 14;
  FLblPortal.Top := 33;
  FLblPortal.Width := 430;
  FLblPortal.Anchors := [akTop, akLeft, akRight];
  FLblPortal.AutoSize := False;
  FLblPortal.Height := 16;
  FLblPortal.Font.Color := $00F0F0F0;
  FLblPortal.Font.Height := -11;

  FLblMeta := TLabel.Create(Self);
  FLblMeta.Parent := Self;
  FLblMeta.Left := 14;
  FLblMeta.Top := 70;
  FLblMeta.Width := 430;
  FLblMeta.Height := 46;
  FLblMeta.Anchors := [akTop, akLeft, akRight];
  FLblMeta.AutoSize := False;
  FLblMeta.WordWrap := True;
  FLblMeta.Font.Color := ICQ_TEXT_DARK;

  LblDesc := TLabel.Create(Self);
  LblDesc.Parent := Self;
  LblDesc.Left := 14;
  LblDesc.Top := 122;
  LblDesc.Caption := 'Descrição:';
  LblDesc.Font.Style := [fsBold];

  FMemDesc := TMemo.Create(Self);
  FMemDesc.Parent := Self;
  FMemDesc.Left := 14;
  FMemDesc.Top := 142;
  FMemDesc.Width := 432;
  FMemDesc.Height := 162;
  FMemDesc.Anchors := [akTop, akLeft, akRight, akBottom];
  FMemDesc.ReadOnly := True;
  FMemDesc.ScrollBars := ssVertical;

  LblStatus := TLabel.Create(Self);
  LblStatus.Parent := Self;
  LblStatus.Left := 14;
  LblStatus.Top := 318;
  LblStatus.Anchors := [akLeft, akBottom];
  LblStatus.Caption := 'Status:';
  LblStatus.Font.Style := [fsBold];

  FCboStatus := TComboBox.Create(Self);
  FCboStatus.Parent := Self;
  FCboStatus.Left := 68;
  FCboStatus.Top := 314;
  FCboStatus.Width := 160;
  FCboStatus.Anchors := [akLeft, akBottom];
  FCboStatus.Style := csDropDownList;
  FCboStatus.Items.Add('Pendente');
  FCboStatus.Items.Add('Em andamento');
  FCboStatus.Items.Add('Concluída');

  FBtnSave := TButton.Create(Self);
  FBtnSave.Parent := Self;
  FBtnSave.Left := 240;
  FBtnSave.Top := 354;
  FBtnSave.Width := 105;
  FBtnSave.Height := 28;
  FBtnSave.Anchors := [akRight, akBottom];
  FBtnSave.Caption := 'Salvar Status';
  FBtnSave.OnClick := @BtnSaveClick;

  FBtnClose := TButton.Create(Self);
  FBtnClose.Parent := Self;
  FBtnClose.Left := 354;
  FBtnClose.Top := 354;
  FBtnClose.Width := 92;
  FBtnClose.Height := 28;
  FBtnClose.Anchors := [akRight, akBottom];
  FBtnClose.Caption := 'Fechar';
  FBtnClose.Cancel := True;
  FBtnClose.OnClick := @BtnCloseClick;
end;

procedure TFormTaskView.LoadTask(const ATask: TTaskItem);
var
  Meta: string;
begin
  FTask := ATask;
  Caption := 'Tarefa: ' + ATask.Title + ' · Sala Reunião';
  FLblTitle.Caption := ATask.Title;
  if ATask.PortalName <> '' then
    FLblPortal.Caption := 'Portal: ' + ATask.PortalName
  else
    FLblPortal.Caption := 'Portal';

  Meta := 'Prioridade: ' + PrettyPriority(ATask.Priority);
  if ATask.AssigneeName <> '' then
    Meta := Meta + '   |   Responsável: ' + ATask.AssigneeName;
  Meta := Meta + LineEnding;
  if ATask.StartDate <> '' then
    Meta := Meta + 'Início: ' + ATask.StartDate + '   |   ';
  if ATask.DueDate <> '' then
    Meta := Meta + 'Prazo: ' + ATask.DueDate + '   |   ';
  Meta := Meta + 'Progresso: ' + IntToStr(ATask.Progress) + '%';
  FLblMeta.Caption := Meta;

  if Trim(ATask.Description) <> '' then
    FMemDesc.Text := ATask.Description
  else
    FMemDesc.Text := '(Sem descrição cadastrada.)';

  FCboStatus.ItemIndex := StatusToIndex(ATask.Status);
end;

procedure TFormTaskView.BtnSaveClick(Sender: TObject);
var
  NewStatus, ErrMsg: string;
begin
  NewStatus := IndexToStatus(FCboStatus.ItemIndex);
  if ApiClient.UpdateTaskStatus(FTask.Id, NewStatus, ErrMsg) then
  begin
    FTask.Status := NewStatus;
    ModalResult := mrOk;
  end
  else
    ShowMessage('Não foi possível atualizar a tarefa: ' + ErrMsg);
end;

procedure TFormTaskView.BtnCloseClick(Sender: TObject);
begin
  ModalResult := mrCancel;
end;

end.
