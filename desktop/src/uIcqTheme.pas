unit uIcqTheme;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Graphics, Math;

const
  // Paleta clássica ICQ (2000a / 2003b / ICQ5)
  ICQ_HEADER_BLUE   = $00C87A2E; // Azul barra superior ICQ (BGR)
  ICQ_HEADER_DARK   = $008C4B12; // Azul escuro borda
  ICQ_SILVER_BG     = $00ECE9E4; // Cinza clássico janela ICQ
  ICQ_PANEL_LIGHT   = $00F8F6F2; // Painel claro
  ICQ_LIST_BG       = $00FFFFFF; // Fundo da lista de contatos/salas
  ICQ_LIST_GROUP_BG = $00E3DFD7; // Cabeçalho de grupo
  ICQ_LIST_SEL_BG   = $00FCE8D0; // Item selecionado
  ICQ_BORDER_GRAY   = $00B5AFA6; // Borda 3D suave

  // Cores da flor ICQ por status
  ICQ_GREEN         = $0028B41E; // Online / Sala Aberta
  ICQ_RED           = $002B2BD8; // Offline / Encerrada / Pétala vermelha
  ICQ_YELLOW        = $0014B4F0; // Away / Agendada
  ICQ_GRAY          = $00909090; // Invisível / Desconectado

  ICQ_TEXT_DARK     = $00222222;
  ICQ_TEXT_BLUE     = $00A04010;
  ICQ_TEXT_MUTED    = $006E6A63;

procedure DrawIcqFlower(ACanvas: TCanvas; ACenterX, ACenterY, ARadius: Integer;
  APetalColor: TColor; AIncludeRedPetal: Boolean = True);

implementation

{$R appicon.res}

procedure DrawIcqFlower(ACanvas: TCanvas; ACenterX, ACenterY, ARadius: Integer;
  APetalColor: TColor; AIncludeRedPetal: Boolean = True);
var
  I: Integer;
  Angle: Double;
  PetalDist, PetalR, PX, PY, CenterR: Integer;
begin
  if ARadius < 4 then
    ARadius := 4;

  PetalDist := Round(ARadius * 0.58);
  PetalR := Max(2, Round(ARadius * 0.36));
  CenterR := Max(2, Round(ARadius * 0.34));

  ACanvas.Pen.Style := psSolid;
  ACanvas.Pen.Width := 1;
  ACanvas.Pen.Color := $00202020;

  // 8 pétalas coloridas em camadas formando uma rosa (logo Sala Reunião)
  for I := 0 to 7 do
  begin
    Angle := (I * Pi) / 4.0;
    PX := ACenterX + Round(Cos(Angle) * PetalDist);
    PY := ACenterY + Round(Sin(Angle) * PetalDist);

    if AIncludeRedPetal then
    begin
      case I of
        0: ACanvas.Brush.Color := $004B3CE8; // Vermelho-rosa
        1: ACanvas.Brush.Color := $002088F5; // Laranja
        2: ACanvas.Brush.Color := $0028C8F5; // Dourado
        3: ACanvas.Brush.Color := $0048B838; // Verde esmeralda
        4: ACanvas.Brush.Color := $00D0B020; // Turquesa
        5: ACanvas.Brush.Color := $00D87828; // Azul royal
        6: ACanvas.Brush.Color := $00C84898; // Violeta
        7: ACanvas.Brush.Color := $008840E8; // Magenta
      end;
    end
    else
      ACanvas.Brush.Color := APetalColor;

    ACanvas.Ellipse(PX - PetalR, PY - PetalR, PX + PetalR, PY + PetalR);
  end;

  // Camada interna da rosa (5 pétalas menores rotacionadas)
  if AIncludeRedPetal and (ARadius >= 10) then
  begin
    for I := 0 to 4 do
    begin
      Angle := (I * 2.0 * Pi) / 5.0 + 0.35;
      PX := ACenterX + Round(Cos(Angle) * (PetalDist * 0.55));
      PY := ACenterY + Round(Sin(Angle) * (PetalDist * 0.55));
      case I of
        0: ACanvas.Brush.Color := $006E5CFF;
        1: ACanvas.Brush.Color := $0040B0FF;
        2: ACanvas.Brush.Color := $006AD860;
        3: ACanvas.Brush.Color := $00E89840;
        4: ACanvas.Brush.Color := $00D868B8;
      end;
      ACanvas.Ellipse(PX - Max(2, PetalR - 2), PY - Max(2, PetalR - 2),
                      PX + Max(2, PetalR - 2), PY + Max(2, PetalR - 2));
    end;
  end;

  // Miolo dourado da rosa
  ACanvas.Brush.Color := $0028D4FF;
  ACanvas.Ellipse(ACenterX - CenterR, ACenterY - CenterR,
                  ACenterX + CenterR, ACenterY + CenterR);
end;

end.
