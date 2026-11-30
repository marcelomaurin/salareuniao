unit uConferenceBrowser;

{ Entrada na videoconferência a partir do programa de mesa.

  Enquanto a tela nativa (cliente do protocolo do bcastd pelo componente
  TAIBroadcastClient do CHATGPT) não está pronta, a sala abre no navegador
  padrão e a janela de controle da reunião continua aparecendo. }

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, LCLIntf;

type
  TConferenceOpenMode = (comEmbedded, comExternalBrowser, comFailed);

{ Abre a videoconferência. AServerUrl fica para a tela nativa. }
function OpenConference(AOwner: TComponent; const AJoinUrl, AServerUrl, ATitle: string;
  out AError: string): TConferenceOpenMode;

implementation

function OpenConference(AOwner: TComponent; const AJoinUrl, AServerUrl, ATitle: string;
  out AError: string): TConferenceOpenMode;
begin
  AError := '';
  if Trim(AJoinUrl) = '' then
  begin
    AError := 'Endereço da sala vazio.';
    Exit(comFailed);
  end;
  if OpenURL(AJoinUrl) then
    Result := comExternalBrowser
  else
  begin
    AError := 'Não foi possível abrir o navegador padrão.';
    Result := comFailed;
  end;
end;

end.
