unit uLogin;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  LCLIntf, uIcqTheme, setmain, uApiClient;

type
  { TFormLogin }
  TFormLogin = class(TForm)
    BtnCancel: TButton;
    BtnLogin: TButton;
    ChkRemember: TCheckBox;
    EdtEmail: TEdit;
    EdtPassword: TEdit;
    EdtServer: TEdit;
    LblApiVersion: TLabel;
    LblEmail: TLabel;
    LblFeedback: TLabel;
    LblHeaderSub: TLabel;
    LblHeaderTitle: TLabel;
    LblPassword: TLabel;
    LblServer: TLabel;
    PaintBoxLogo: TPaintBox;
    PanelBody: TPanel;
    PanelHeader: TPanel;
    procedure BtnCancelClick(Sender: TObject);
    procedure BtnLoginClick(Sender: TObject);
    procedure FormCreate(Sender: TObject);
    procedure PaintBoxLogoPaint(Sender: TObject);
  private
    procedure SetBusy(ABusy: Boolean);
  public
    procedure SetInitialError(const AMsg: string);
  end;

var
  FormLogin: TFormLogin;

implementation

{$R *.lfm}

{ TFormLogin }

procedure TFormLogin.FormCreate(Sender: TObject);
begin
  if not Application.Icon.Empty then
    Icon.Assign(Application.Icon);
  Color := ICQ_SILVER_BG;
  PanelHeader.Color := ICQ_HEADER_BLUE;
  PanelBody.Color := ICQ_SILVER_BG;
  LblFeedback.Caption := '';
  LblApiVersion.Caption := 'API v' + APP_API_VERSION;

  if FSetMain <> nil then
  begin
    EdtServer.Text := FSetMain.ServerUrl;
    EdtEmail.Text := FSetMain.Email;
    EdtPassword.Text := FSetMain.Password;
    ChkRemember.Checked := FSetMain.RememberLogin;
  end;
end;

procedure TFormLogin.PaintBoxLogoPaint(Sender: TObject);
begin
  PaintBoxLogo.Canvas.Brush.Color := ICQ_HEADER_BLUE;
  PaintBoxLogo.Canvas.FillRect(0, 0, PaintBoxLogo.Width, PaintBoxLogo.Height);
  DrawIcqFlower(PaintBoxLogo.Canvas, PaintBoxLogo.Width div 2, PaintBoxLogo.Height div 2, 20, ICQ_GREEN, True);
end;

procedure TFormLogin.SetBusy(ABusy: Boolean);
begin
  EdtServer.Enabled := not ABusy;
  EdtEmail.Enabled := not ABusy;
  EdtPassword.Enabled := not ABusy;
  ChkRemember.Enabled := not ABusy;
  BtnLogin.Enabled := not ABusy;
  if ABusy then
    Screen.Cursor := crHourGlass
  else
    Screen.Cursor := crDefault;
end;

procedure TFormLogin.BtnLoginClick(Sender: TObject);
var
  ErrMsg, NewPwd, ConfirmPwd, SavedPwd: string;
begin
  LblFeedback.Font.Color := ICQ_TEXT_BLUE;
  LblFeedback.Caption := 'Autenticando no servidor...';
  SetBusy(True);
  Application.ProcessMessages;
  try
    if ApiClient.Login(EdtServer.Text, EdtEmail.Text, EdtPassword.Text, ErrMsg) then
    begin
      SavedPwd := EdtPassword.Text;
      if ApiClient.CurrentUser.MustChangePassword then
      begin
        SetBusy(False);
        while True do
        begin
          NewPwd := '';
          ConfirmPwd := '';
          if not InputQuery('Alteração Obrigatória de Senha',
            'Você precisa definir uma nova senha (mínimo 8 caracteres):', NewPwd) then
          begin
            ApiClient.Logout;
            LblFeedback.Font.Color := ICQ_RED;
            LblFeedback.Caption := 'Alteração de senha obrigatória para continuar.';
            Exit;
          end;
          if Length(NewPwd) < 8 then
          begin
            ShowMessage('A nova senha deve ter no mínimo 8 caracteres.');
            Continue;
          end;
          if not InputQuery('Confirmar Nova Senha', 'Digite novamente a nova senha:', ConfirmPwd) then
            Continue;
          if NewPwd <> ConfirmPwd then
          begin
            ShowMessage('As senhas não conferem.');
            Continue;
          end;
          if ApiClient.ChangePassword(NewPwd, ErrMsg) then
          begin
            SavedPwd := NewPwd;
            EdtPassword.Text := NewPwd;
            ShowMessage('Senha alterada com sucesso!');
            Break;
          end
          else
            ShowMessage('Erro ao alterar senha: ' + ErrMsg);
        end;
      end;

      if FSetMain <> nil then
      begin
        FSetMain.ServerUrl := Trim(EdtServer.Text);
        FSetMain.RememberLogin := ChkRemember.Checked;
        FSetMain.Email := Trim(EdtEmail.Text);
        FSetMain.Password := SavedPwd;
        FSetMain.SalvaContexto;
      end;
      ModalResult := mrOk;
    end
    else
    begin
      LblFeedback.Font.Color := ICQ_RED;
      LblFeedback.Caption := ErrMsg;
      if ApiClient.ApiVersionMismatch then
      begin
        MessageDlg('Atualização Obrigatória',
          ErrMsg + LineEnding + 'É necessário atualizar o aplicativo para continuar.',
          mtWarning, [mbOK], 0);
        if ApiClient.UpdateUrl <> '' then
        begin
          if Pos('http', LowerCase(ApiClient.UpdateUrl)) = 1 then
            OpenURL(ApiClient.UpdateUrl)
          else
            OpenURL(ApiClient.BaseUrl + ApiClient.UpdateUrl);
        end;
      end;
    end;
  finally
    SetBusy(False);
  end;
end;

procedure TFormLogin.BtnCancelClick(Sender: TObject);
begin
  ModalResult := mrCancel;
end;

procedure TFormLogin.SetInitialError(const AMsg: string);
begin
  if Trim(AMsg) <> '' then
  begin
    LblFeedback.Font.Color := ICQ_RED;
    LblFeedback.Caption := AMsg;
  end;
end;

end.
