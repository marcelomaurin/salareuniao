unit uFileSecurityPrompt;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  {$IFDEF WINDOWS}Windows, ShellApi,{$ENDIF} LCLIntf, uIcqTheme;

type
  TFileChoiceAction = (fcaCancel, fcaSaveOnly, fcaSaveAndOpen);

  { TFormFileSecurityPrompt }
  TFormFileSecurityPrompt = class(TForm)
  private
    FChoice: TFileChoiceAction;
    FPanelHeader: TPanel;
    FLblHeaderTitle: TLabel;
    FLblHeaderSub: TLabel;
    FLblFileInfo: TLabel;
    FPanelRisk: TPanel;
    FLblRiskTitle: TLabel;
    FMemRiskDesc: TMemo;
    FBtnSaveOpen: TButton;
    FBtnSaveOnly: TButton;
    FBtnCancel: TButton;
    procedure BuildUI;
    procedure BtnSaveOpenClick(Sender: TObject);
    procedure BtnSaveOnlyClick(Sender: TObject);
    procedure BtnCancelClick(Sender: TObject);
  public
    constructor CreateNew(AOwner: TComponent; Num: Integer = 0); override;
    procedure ConfigureFile(const AFileName: string; AFileSize: Int64);
    property Choice: TFileChoiceAction read FChoice;
  end;

function AskFileDownloadAction(AOwner: TComponent; const AFileName: string;
  AFileSize: Int64): TFileChoiceAction;
function OpenLocalFileWithOS(const AFilePath: string): Boolean;

implementation

procedure ClassifyFileRisk(const AFileName: string; out ATypeLabel, ARiskTitle, ARiskDesc: string;
  out ARiskBg, ARiskFg: TColor);
var
  Ext: string;
begin
  Ext := LowerCase(ExtractFileExt(AFileName));
  if (Ext <> '') and (Ext[1] = '.') then
    Delete(Ext, 1, 1);

  if (Ext = 'exe') or (Ext = 'msi') or (Ext = 'bat') or (Ext = 'cmd') or
     (Ext = 'ps1') or (Ext = 'vbs') or (Ext = 'js') or (Ext = 'jse') or
     (Ext = 'wsf') or (Ext = 'scr') or (Ext = 'com') or (Ext = 'pif') or
     (Ext = 'reg') or (Ext = 'dll') or (Ext = 'sys') or (Ext = 'hta') or
     (Ext = 'lnk') then
  begin
    ATypeLabel := 'Executável / Script de Sistema (.' + Ext + ')';
    ARiskTitle := 'RISCO ALTO: Arquivo executável ou script';
    ARiskDesc := 'Este tipo de arquivo pode executar comandos ou programas diretamente no seu computador e causar danos ou vazamento de dados. Só carregue se você confiar plenamente no remetente.';
    ARiskBg := $00E6E6FF;
    ARiskFg := $001818B0;
  end
  else if (Ext = 'docm') or (Ext = 'xlsm') or (Ext = 'pptm') or
          (Ext = 'zip') or (Ext = 'rar') or (Ext = '7z') or (Ext = 'tar') or
          (Ext = 'gz') or (Ext = 'iso') or (Ext = 'html') or (Ext = 'htm') or
          (Ext = 'svg') or (Ext = 'pdf') or (Ext = 'doc') or (Ext = 'docx') or
          (Ext = 'xls') or (Ext = 'xlsx') or (Ext = 'ppt') or (Ext = 'pptx') then
  begin
    ATypeLabel := 'Documento / Compactado / Web (.' + Ext + ')';
    ARiskTitle := 'RISCO MODERADO: Verifique a procedência';
    ARiskDesc := 'Documentos Office (especialmente com macros), PDFs, páginas HTML ou arquivos compactados podem conter links suspeitos, macros ou outros arquivos internos. Confirme a origem antes de abrir.';
    ARiskBg := $00D8F3FF;
    ARiskFg := $00005A8D;
  end
  else if (Ext = 'txt') or (Ext = 'csv') or (Ext = 'md') or (Ext = 'log') or
          (Ext = 'json') or (Ext = 'xml') or (Ext = 'png') or (Ext = 'jpg') or
          (Ext = 'jpeg') or (Ext = 'gif') or (Ext = 'webp') or (Ext = 'bmp') or
          (Ext = 'mp3') or (Ext = 'wav') or (Ext = 'ogg') or (Ext = 'mp4') or
          (Ext = 'webm') then
  begin
    ATypeLabel := 'Texto simples ou Mídia (.' + Ext + ')';
    ARiskTitle := 'RISCO BAIXO: Arquivo de leitura ou mídia';
    ARiskDesc := 'Este formato normalmente não executa código automaticamente, mas recomenda-se confirmar se o arquivo era esperado antes de abri-lo.';
    ARiskBg := $00E8F8E8;
    ARiskFg := $00186820;
  end
  else
  begin
    if Ext <> '' then
      ATypeLabel := 'Formato .' + Ext
    else
      ATypeLabel := 'Sem extensão identificada';
    ARiskTitle := 'RISCO DESCONHECIDO: Formato não catalogado';
    ARiskDesc := 'A extensão deste arquivo não é reconhecida como formato seguro padrão. Avalie a procedência antes de salvar ou abrir na máquina.';
    ARiskBg := $00D8F3FF;
    ARiskFg := $00005A8D;
  end;
end;

function FormatSizeText(ASize: Int64): string;
begin
  if ASize <= 0 then Exit('Tamanho não informado');
  if ASize < 1024 then Exit(IntToStr(ASize) + ' B');
  if ASize < 1048576 then Exit(Format('%.1f KB', [ASize / 1024]));
  Result := Format('%.1f MB', [ASize / 1048576]);
end;

function AskFileDownloadAction(AOwner: TComponent; const AFileName: string;
  AFileSize: Int64): TFileChoiceAction;
var
  Dlg: TFormFileSecurityPrompt;
begin
  Dlg := TFormFileSecurityPrompt.CreateNew(AOwner);
  try
    Dlg.ConfigureFile(AFileName, AFileSize);
    Dlg.ShowModal;
    Result := Dlg.Choice;
  finally
    Dlg.Free;
  end;
end;

function OpenLocalFileWithOS(const AFilePath: string): Boolean;
{$IFDEF WINDOWS}
var
  WPath, WDir, WParams: UnicodeString;
  Res: PtrUInt;
begin
  WPath := UTF8Decode(AFilePath);
  WDir := UTF8Decode(ExtractFileDir(AFilePath));
  // lpOperation = nil usa o verbo padrão registrado no Windows para a extensão
  Res := PtrUInt(ShellExecuteW(0, nil, PWideChar(WPath), nil, PWideChar(WDir), SW_SHOWNORMAL));
  if Res <= 32 then
    Res := PtrUInt(ShellExecuteW(0, 'open', PWideChar(WPath), nil, PWideChar(WDir), SW_SHOWNORMAL));
  if Res <= 32 then
  begin
    // Se não houver associação padrão, abre o seletor "Abrir com..." do Windows
    WParams := 'shell32.dll,OpenAs_RunDLL ' + WPath;
    Res := PtrUInt(ShellExecuteW(0, nil, 'rundll32.exe', PWideChar(WParams), PWideChar(WDir), SW_SHOWNORMAL));
  end;
  Result := Res > 32;
  if not Result then
    Result := OpenDocument(AFilePath);
end;
{$ELSE}
begin
  Result := OpenDocument(AFilePath);
end;
{$ENDIF}

{ TFormFileSecurityPrompt }

constructor TFormFileSecurityPrompt.CreateNew(AOwner: TComponent; Num: Integer);
begin
  inherited CreateNew(AOwner, Num);
  FChoice := fcaCancel;
  BuildUI;
end;

procedure TFormFileSecurityPrompt.BuildUI;
begin
  Caption := 'Verificação de Arquivo · Sala Reunião';
  Width := 480;
  Height := 330;
  BorderStyle := bsDialog;
  Position := poOwnerFormCenter;
  Color := ICQ_SILVER_BG;
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);

  FPanelHeader := TPanel.Create(Self);
  FPanelHeader.Parent := Self;
  FPanelHeader.Align := alTop;
  FPanelHeader.Height := 52;
  FPanelHeader.BevelOuter := bvNone;
  FPanelHeader.Color := ICQ_HEADER_BLUE;

  FLblHeaderTitle := TLabel.Create(Self);
  FLblHeaderTitle.Parent := FPanelHeader;
  FLblHeaderTitle.Left := 14;
  FLblHeaderTitle.Top := 8;
  FLblHeaderTitle.Width := 450;
  FLblHeaderTitle.Caption := 'Arquivo disponível para download';
  FLblHeaderTitle.Font.Color := clWhite;
  FLblHeaderTitle.Font.Height := -14;
  FLblHeaderTitle.Font.Style := [fsBold];

  FLblHeaderSub := TLabel.Create(Self);
  FLblHeaderSub.Parent := FPanelHeader;
  FLblHeaderSub.Left := 14;
  FLblHeaderSub.Top := 29;
  FLblHeaderSub.Width := 450;
  FLblHeaderSub.Caption := 'Escolha se deseja carregar na máquina e abrir o arquivo';
  FLblHeaderSub.Font.Color := $00F0F0F0;
  FLblHeaderSub.Font.Height := -11;

  FLblFileInfo := TLabel.Create(Self);
  FLblFileInfo.Parent := Self;
  FLblFileInfo.Left := 14;
  FLblFileInfo.Top := 64;
  FLblFileInfo.Width := 452;
  FLblFileInfo.Height := 54;
  FLblFileInfo.AutoSize := False;
  FLblFileInfo.WordWrap := True;
  FLblFileInfo.Font.Color := ICQ_TEXT_DARK;

  FPanelRisk := TPanel.Create(Self);
  FPanelRisk.Parent := Self;
  FPanelRisk.Left := 14;
  FPanelRisk.Top := 124;
  FPanelRisk.Width := 452;
  FPanelRisk.Height := 136;
  FPanelRisk.BevelOuter := bvLowered;

  FLblRiskTitle := TLabel.Create(Self);
  FLblRiskTitle.Parent := FPanelRisk;
  FLblRiskTitle.Left := 10;
  FLblRiskTitle.Top := 8;
  FLblRiskTitle.Width := 430;
  FLblRiskTitle.Font.Style := [fsBold];

  FMemRiskDesc := TMemo.Create(Self);
  FMemRiskDesc.Parent := FPanelRisk;
  FMemRiskDesc.Left := 10;
  FMemRiskDesc.Top := 30;
  FMemRiskDesc.Width := 430;
  FMemRiskDesc.Height := 96;
  FMemRiskDesc.BorderStyle := bsNone;
  FMemRiskDesc.ReadOnly := True;
  FMemRiskDesc.TabStop := False;

  FBtnSaveOpen := TButton.Create(Self);
  FBtnSaveOpen.Parent := Self;
  FBtnSaveOpen.Left := 14;
  FBtnSaveOpen.Top := 280;
  FBtnSaveOpen.Width := 138;
  FBtnSaveOpen.Height := 30;
  FBtnSaveOpen.Caption := 'Carregar e Abrir';
  FBtnSaveOpen.OnClick := @BtnSaveOpenClick;

  FBtnSaveOnly := TButton.Create(Self);
  FBtnSaveOnly.Parent := Self;
  FBtnSaveOnly.Left := 160;
  FBtnSaveOnly.Top := 280;
  FBtnSaveOnly.Width := 138;
  FBtnSaveOnly.Height := 30;
  FBtnSaveOnly.Caption := 'Apenas Carregar...';
  FBtnSaveOnly.OnClick := @BtnSaveOnlyClick;

  FBtnCancel := TButton.Create(Self);
  FBtnCancel.Parent := Self;
  FBtnCancel.Left := 306;
  FBtnCancel.Top := 280;
  FBtnCancel.Width := 160;
  FBtnCancel.Height := 30;
  FBtnCancel.Caption := 'Não Carregar';
  FBtnCancel.Cancel := True;
  FBtnCancel.Default := True;
  FBtnCancel.OnClick := @BtnCancelClick;
end;

procedure TFormFileSecurityPrompt.ConfigureFile(const AFileName: string; AFileSize: Int64);
var
  TypeLbl, RiskTitle, RiskDesc: string;
  RiskBg, RiskFg: TColor;
begin
  ClassifyFileRisk(AFileName, TypeLbl, RiskTitle, RiskDesc, RiskBg, RiskFg);

  FLblFileInfo.Caption :=
    'Arquivo: ' + AFileName + LineEnding +
    'Tipo: ' + TypeLbl + LineEnding +
    'Tamanho: ' + FormatSizeText(AFileSize);

  FPanelRisk.Color := RiskBg;
  FLblRiskTitle.Caption := RiskTitle;
  FLblRiskTitle.Font.Color := RiskFg;
  FMemRiskDesc.Color := RiskBg;
  FMemRiskDesc.Font.Color := ICQ_TEXT_DARK;
  FMemRiskDesc.Text := RiskDesc;
end;

procedure TFormFileSecurityPrompt.BtnSaveOpenClick(Sender: TObject);
begin
  FChoice := fcaSaveAndOpen;
  ModalResult := mrOk;
end;

procedure TFormFileSecurityPrompt.BtnSaveOnlyClick(Sender: TObject);
begin
  FChoice := fcaSaveOnly;
  ModalResult := mrOk;
end;

procedure TFormFileSecurityPrompt.BtnCancelClick(Sender: TObject);
begin
  FChoice := fcaCancel;
  ModalResult := mrCancel;
end;

end.
