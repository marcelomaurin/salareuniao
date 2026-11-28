unit uSplash;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Controls, Graphics, Dialogs, ExtCtrls, StdCtrls,
  ComCtrls, uIcqTheme;

type
  { TFormSplash }
  TFormSplash = class(TForm)
    LblSubtitle: TLabel;
    LblStatus: TLabel;
    LblTitle: TLabel;
    PaintBoxSplash: TPaintBox;
    PanelBorder: TPanel;
    ProgressBar1: TProgressBar;
    TimerSplash: TTimer;
    procedure FormCreate(Sender: TObject);
    procedure PaintBoxSplashPaint(Sender: TObject);
    procedure TimerSplashTimer(Sender: TObject);
  private
    FStep: Integer;
  public
  end;

var
  FormSplash: TFormSplash;

implementation

{$R *.lfm}

{ TFormSplash }

procedure TFormSplash.FormCreate(Sender: TObject);
begin
  FStep := 0;
  Color := ICQ_SILVER_BG;
  PanelBorder.Color := ICQ_SILVER_BG;
  ProgressBar1.Position := 0;
  LblStatus.Caption := 'Inicializando Sala Reunião...';
end;

procedure TFormSplash.PaintBoxSplashPaint(Sender: TObject);
var
  C: TCanvas;
begin
  C := PaintBoxSplash.Canvas;
  // Fundo azul clássico ICQ no topo do splash
  C.Brush.Color := ICQ_HEADER_BLUE;
  C.FillRect(0, 0, PaintBoxSplash.Width, PaintBoxSplash.Height);

  C.Pen.Color := ICQ_HEADER_DARK;
  C.Pen.Width := 2;
  C.Rectangle(0, 0, PaintBoxSplash.Width, PaintBoxSplash.Height);

  // Flor clássica do ICQ centralizada
  DrawIcqFlower(C, PaintBoxSplash.Width div 2, PaintBoxSplash.Height div 2, 34, ICQ_GREEN, True);
end;

procedure TFormSplash.TimerSplashTimer(Sender: TObject);
begin
  Inc(FStep, 5);
  if FStep <= 100 then
    ProgressBar1.Position := FStep;

  case FStep of
    20: LblStatus.Caption := 'Carregando configurações...';
    50: LblStatus.Caption := 'Preparando módulo TCHATGPT...';
    80: LblStatus.Caption := 'Pronto para autenticação no servidor...';
  end;

  if FStep >= 100 then
  begin
    TimerSplash.Enabled := False;
    ModalResult := mrOk;
  end;
end;

end.
