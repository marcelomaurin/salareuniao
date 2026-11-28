unit uNotifyHint;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls,
  PopupNotifier{$IFDEF WINDOWS}, MMSystem{$ENDIF};

type
  { TFormNotifyHint }
  TFormNotifyHint = class(TForm)
    PopupNotifier1: TPopupNotifier;
    Timer1: TTimer;
    procedure FormCreate(Sender: TObject);
    procedure Timer1Timer(Sender: TObject);
  private
    procedure PlayNotificationSound;
  public
    procedure MessageHint(const ATitle, AInfo: string);
  end;

var
  FormNotifyHint: TFormNotifyHint = nil;

procedure ShowMessagePopup(const ATitle, AInfo: string);
procedure PlayChatSound;

implementation

{$R *.lfm}

procedure PlayChatSound;
{$IFDEF WINDOWS}
var
  SoundPath: string;
begin
  SoundPath := ExtractFilePath(Application.ExeName) + 'som\icq.wav';
  if FileExists(SoundPath) then
    sndPlaySound(PChar(SoundPath), SND_ASYNC or SND_NODEFAULT);
end;
{$ELSE}
begin
end;
{$ENDIF}

procedure ShowMessagePopup(const ATitle, AInfo: string);
begin
  if FormNotifyHint = nil then
    FormNotifyHint := TFormNotifyHint.Create(Application);
  FormNotifyHint.MessageHint(ATitle, AInfo);
end;

{ TFormNotifyHint }

procedure TFormNotifyHint.FormCreate(Sender: TObject);
begin
  PopupNotifier1.Title := 'Nova Mensagem!';
  PopupNotifier1.Color := clInfoBk;
  Timer1.Enabled := False;
end;

procedure TFormNotifyHint.Timer1Timer(Sender: TObject);
begin
  Timer1.Enabled := False;
  PopupNotifier1.Hide;
end;

procedure TFormNotifyHint.PlayNotificationSound;
begin
  PlayChatSound;
end;

procedure TFormNotifyHint.MessageHint(const ATitle, AInfo: string);
var
  PosX, PosY: Integer;
begin
  if ATitle <> '' then
    PopupNotifier1.Title := ATitle
  else
    PopupNotifier1.Title := 'Nova Mensagem!';
  PopupNotifier1.Text := AInfo;

  if not Application.Icon.Empty then
    PopupNotifier1.Icon.Assign(Application.Icon);

  PosX := Screen.WorkAreaWidth - 330;
  PosY := Screen.WorkAreaHeight - 130;
  if PosX < 0 then PosX := 0;
  if PosY < 0 then PosY := 0;

  PopupNotifier1.ShowAtPos(PosX, PosY);
  PopupNotifier1.Show;
  PlayNotificationSound;

  Timer1.Enabled := False;
  Timer1.Interval := 10000;
  Timer1.Enabled := True;
end;

end.
