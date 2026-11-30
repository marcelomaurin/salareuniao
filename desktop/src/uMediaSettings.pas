unit uMediaSettings;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, StdCtrls, ExtCtrls,
  MMSystem, uIcqTheme, setmain, aiwebm_media;

type
  { TFormMediaSettings }
  TFormMediaSettings = class(TForm)
  private
    CboMic: TComboBox;
    CboCam: TComboBox;
    ChkMicOn: TCheckBox;
    ChkCamOn: TCheckBox;
    procedure PopulateDevices;
    procedure BtnSaveClick(Sender: TObject);
    procedure BtnCancelClick(Sender: TObject);
  public
    constructor CreateNew(AOwner: TComponent; Num: Integer = 0); override;
  end;

implementation

function capGetDriverDescriptionA(wDriverIndex: Word; lpszName: PAnsiChar;
  cbName: Integer; lpszVer: PAnsiChar; cbVer: Integer): LongBool; stdcall;
  external 'avicap32.dll' name 'capGetDriverDescriptionA';

{ TFormMediaSettings }

constructor TFormMediaSettings.CreateNew(AOwner: TComponent; Num: Integer);
var
  PanelTop, PanelBody: TPanel;
  LblTitle, LblSub, LblMic, LblCam: TLabel;
  BtnSave, BtnCancel: TButton;
begin
  inherited CreateNew(AOwner, Num);
  Caption := 'Configurar Câmera e Microfone · Sala Reunião';
  Width := 420;
  Height := 290;
  Position := poScreenCenter;
  BorderStyle := bsDialog;
  Color := ICQ_SILVER_BG;
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);

  PanelTop := TPanel.Create(Self);
  PanelTop.Parent := Self;
  PanelTop.Align := alTop;
  PanelTop.Height := 48;
  PanelTop.BevelOuter := bvNone;
  PanelTop.Color := ICQ_HEADER_BLUE;

  LblTitle := TLabel.Create(Self);
  LblTitle.Parent := PanelTop;
  LblTitle.Left := 14;
  LblTitle.Top := 8;
  LblTitle.Font.Color := clWhite;
  LblTitle.Font.Size := 11;
  LblTitle.Font.Style := [fsBold];
  LblTitle.Caption := 'Áudio e Vídeo';

  LblSub := TLabel.Create(Self);
  LblSub.Parent := PanelTop;
  LblSub.Left := 14;
  LblSub.Top := 27;
  LblSub.Font.Color := $00F0F0F0;
  LblSub.Font.Size := 8;
  LblSub.Caption := 'Dispositivos padrão para reuniões';

  PanelBody := TPanel.Create(Self);
  PanelBody.Parent := Self;
  PanelBody.Align := alClient;
  PanelBody.BevelOuter := bvNone;
  PanelBody.Color := ICQ_SILVER_BG;

  LblMic := TLabel.Create(Self);
  LblMic.Parent := PanelBody;
  LblMic.Left := 16;
  LblMic.Top := 14;
  LblMic.Font.Style := [fsBold];
  LblMic.Caption := 'Microfone:';

  CboMic := TComboBox.Create(Self);
  CboMic.Parent := PanelBody;
  CboMic.Left := 16;
  CboMic.Top := 32;
  CboMic.Width := 382;
  CboMic.Style := csDropDownList;

  ChkMicOn := TCheckBox.Create(Self);
  ChkMicOn.Parent := PanelBody;
  ChkMicOn.Left := 16;
  ChkMicOn.Top := 60;
  ChkMicOn.Width := 360;
  ChkMicOn.Caption := 'Entrar na reunião com microfone ligado (Mic: ON)';

  LblCam := TLabel.Create(Self);
  LblCam.Parent := PanelBody;
  LblCam.Left := 16;
  LblCam.Top := 94;
  LblCam.Font.Style := [fsBold];
  LblCam.Caption := 'Câmera:';

  CboCam := TComboBox.Create(Self);
  CboCam.Parent := PanelBody;
  CboCam.Left := 16;
  CboCam.Top := 112;
  CboCam.Width := 382;
  CboCam.Style := csDropDownList;

  ChkCamOn := TCheckBox.Create(Self);
  ChkCamOn.Parent := PanelBody;
  ChkCamOn.Left := 16;
  ChkCamOn.Top := 140;
  ChkCamOn.Width := 360;
  ChkCamOn.Caption := 'Entrar na reunião com câmera ligada (Câm: ON)';

  BtnCancel := TButton.Create(Self);
  BtnCancel.Parent := PanelBody;
  BtnCancel.Left := 228;
  BtnCancel.Top := 182;
  BtnCancel.Width := 80;
  BtnCancel.Height := 28;
  BtnCancel.Caption := 'Cancelar';
  BtnCancel.ModalResult := mrCancel;
  BtnCancel.OnClick := @BtnCancelClick;

  BtnSave := TButton.Create(Self);
  BtnSave.Parent := PanelBody;
  BtnSave.Left := 316;
  BtnSave.Top := 182;
  BtnSave.Width := 82;
  BtnSave.Height := 28;
  BtnSave.Caption := 'Salvar';
  BtnSave.Default := True;
  BtnSave.OnClick := @BtnSaveClick;

  PopulateDevices;
end;

procedure TFormMediaSettings.PopulateDevices;
var
  I, NumMics, Idx: Integer;
  Caps: TWaveInCapsA;
  CamName, CamVer: array[0..255] of AnsiChar;
  FFVideo, FFAudio: TStringList;
begin
  CboMic.Items.Clear;
  CboMic.Items.Add('Padrão do Sistema');
  CboCam.Items.Clear;
  CboCam.Items.Add('Padrão do Sistema');
  // Nomes que o ffmpeg reconhece (DirectShow): são os usados na reunião.
  FFVideo := TStringList.Create;
  FFAudio := TStringList.Create;
  try
    TAIWebMCapture.ListDevices('', FFVideo, FFAudio);
    CboCam.Items.AddStrings(FFVideo);
    CboMic.Items.AddStrings(FFAudio);
  finally
    FFVideo.Free;
    FFAudio.Free;
  end;
  if CboMic.Items.Count > 1 then NumMics := 0 else
  NumMics := waveInGetNumDevs;
  for I := 0 to NumMics - 1 do
  begin
    FillChar(Caps, SizeOf(Caps), 0);
    if waveInGetDevCapsA(I, @Caps, SizeOf(Caps)) = MMSYSERR_NOERROR then
      CboMic.Items.Add(Trim(string(Caps.szPname)));
  end;

  if CboCam.Items.Count = 1 then
  for I := 0 to 9 do
  begin
    FillChar(CamName, SizeOf(CamName), 0);
    FillChar(CamVer, SizeOf(CamVer), 0);
    if capGetDriverDescriptionA(I, @CamName[0], SizeOf(CamName), @CamVer[0], SizeOf(CamVer)) then
    begin
      if Trim(string(CamName)) <> '' then
        CboCam.Items.Add(Trim(string(CamName)));
    end;
  end;

  CboMic.ItemIndex := 0;
  CboCam.ItemIndex := 0;
  ChkMicOn.Checked := True;
  ChkCamOn.Checked := True;

  if FSetMain <> nil then
  begin
    Idx := CboMic.Items.IndexOf(FSetMain.MicDevice);
    if Idx >= 0 then
      CboMic.ItemIndex := Idx;
    Idx := CboCam.Items.IndexOf(FSetMain.CamDevice);
    if Idx >= 0 then
      CboCam.ItemIndex := Idx;
    ChkMicOn.Checked := FSetMain.StartMicOn;
    ChkCamOn.Checked := FSetMain.StartCamOn;
  end;
end;

procedure TFormMediaSettings.BtnSaveClick(Sender: TObject);
begin
  if FSetMain <> nil then
  begin
    if CboMic.ItemIndex >= 0 then
      FSetMain.MicDevice := CboMic.Items[CboMic.ItemIndex];
    if CboCam.ItemIndex >= 0 then
      FSetMain.CamDevice := CboCam.Items[CboCam.ItemIndex];
    FSetMain.StartMicOn := ChkMicOn.Checked;
    FSetMain.StartCamOn := ChkCamOn.Checked;
    FSetMain.SalvaContexto;
  end;
  ModalResult := mrOk;
end;

procedure TFormMediaSettings.BtnCancelClick(Sender: TObject);
begin
  ModalResult := mrCancel;
end;

end.
