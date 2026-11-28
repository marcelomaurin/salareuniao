unit uAIAssistant;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  chatgpt, uIcqTheme, setmain;

type
  { TFormAIAssistant }
  TFormAIAssistant = class(TForm)
    BtnSend: TButton;
    CboProvider: TComboBox;
    EdtApiKey: TEdit;
    EdtPrompt: TEdit;
    LblApiKey: TLabel;
    LblHeader: TLabel;
    LblProvider: TLabel;
    MemoChat: TMemo;
    PaintBoxAI: TPaintBox;
    PanelBottom: TPanel;
    PanelConfig: TPanel;
    PanelHeader: TPanel;
    procedure BtnSendClick(Sender: TObject);
    procedure EdtPromptKeyDown(Sender: TObject; var Key: Word; Shift: TShiftState);
    procedure FormCreate(Sender: TObject);
    procedure FormDestroy(Sender: TObject);
    procedure PaintBoxAIPaint(Sender: TObject);
  private
    FChatGPT: TCHATGPT;
    procedure AppendChat(const ASender, AText: string);
  public
  end;

var
  FormAIAssistant: TFormAIAssistant;

implementation

uses
  LCLType;

{$R *.lfm}

{ TFormAIAssistant }

procedure TFormAIAssistant.FormCreate(Sender: TObject);
begin
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);
  Color := ICQ_SILVER_BG;
  PanelHeader.Color := ICQ_HEADER_BLUE;
  PanelConfig.Color := ICQ_SILVER_BG;
  PanelBottom.Color := ICQ_SILVER_BG;

  FChatGPT := TCHATGPT.Create(Self);
  GetAIProviderList(CboProvider.Items);
  if CboProvider.Items.Count > 0 then
  begin
    if (FSetMain <> nil) and (FSetMain.AIProviderIndex >= 0) and
       (FSetMain.AIProviderIndex < CboProvider.Items.Count) then
      CboProvider.ItemIndex := FSetMain.AIProviderIndex
    else
      CboProvider.ItemIndex := 0;
  end;

  if FSetMain <> nil then
    EdtApiKey.Text := FSetMain.AIToken;

  AppendChat('Sistema', 'Assistente TCHATGPT (v' + UTF8Encode(FChatGPT.VersaoBiblioteca) + ') pronto.');
end;

procedure TFormAIAssistant.FormDestroy(Sender: TObject);
begin
  if FSetMain <> nil then
  begin
    FSetMain.AIToken := Trim(EdtApiKey.Text);
    FSetMain.AIProviderIndex := CboProvider.ItemIndex;
    FSetMain.SalvaContexto;
  end;
  FreeAndNil(FChatGPT);
end;

procedure TFormAIAssistant.PaintBoxAIPaint(Sender: TObject);
begin
  PaintBoxAI.Canvas.Brush.Color := ICQ_HEADER_BLUE;
  PaintBoxAI.Canvas.FillRect(0, 0, PaintBoxAI.Width, PaintBoxAI.Height);
  DrawIcqFlower(PaintBoxAI.Canvas, PaintBoxAI.Width div 2, PaintBoxAI.Height div 2, 14, ICQ_GREEN, True);
end;

procedure TFormAIAssistant.AppendChat(const ASender, AText: string);
begin
  MemoChat.Lines.Add(Format('[%s] %s: %s', [FormatDateTime('hh:nn', Now), ASender, AText]));
end;

procedure TFormAIAssistant.BtnSendClick(Sender: TObject);
var
  PromptText: string;
begin
  PromptText := Trim(EdtPrompt.Text);
  if PromptText = '' then
    Exit;

  FChatGPT.Provider := GetAIProviderFromIndex(CboProvider.ItemIndex);
  FChatGPT.TOKEN := UTF8Decode(Trim(EdtApiKey.Text));
  FChatGPT.MaxTokens := 800;

  if FSetMain <> nil then
  begin
    FSetMain.AIToken := Trim(EdtApiKey.Text);
    FSetMain.AIProviderIndex := CboProvider.ItemIndex;
    FSetMain.SalvaContexto;
  end;

  AppendChat('Você', PromptText);
  EdtPrompt.Clear;
  BtnSend.Enabled := False;
  Screen.Cursor := crHourGlass;
  Application.ProcessMessages;
  try
    if FChatGPT.SendQuestion(UTF8Decode(PromptText)) then
      AppendChat('IA (' + UTF8Encode(FChatGPT.ProviderName) + ')', UTF8Encode(FChatGPT.Response))
    else
      AppendChat('Erro', 'Não foi possível obter resposta. Verifique o provedor e a chave API.');
  finally
    Screen.Cursor := crDefault;
    BtnSend.Enabled := True;
    if EdtPrompt.CanFocus then
      EdtPrompt.SetFocus;
  end;
end;

procedure TFormAIAssistant.EdtPromptKeyDown(Sender: TObject; var Key: Word; Shift: TShiftState);
begin
  if Key = VK_RETURN then
  begin
    Key := 0;
    BtnSendClick(Sender);
  end;
end;

end.
