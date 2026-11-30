program teste_tela;
{$mode objfpc}{$H+}
uses
  {$IFDEF UNIX}cthreads,{$ENDIF}
  Interfaces, Forms, Classes, SysUtils, LazUTF8, aibroadcast_client, uBroadcastRoom;

type
  TGuest = class
    Chats: TStringList; You: Boolean; Bye: string; Gen: Integer;
    constructor Create;
    procedure OnChat(Sender: TObject; const AFromKey, AFromName, AText: string; APrivate: Boolean);
    procedure OnYou(Sender: TObject; AGeneration, AWidth, AHeight, AFps, AKbps: Integer);
    procedure OnBye(Sender: TObject; const AState, AReason: string);
  end;
constructor TGuest.Create; begin Chats := TStringList.Create; end;
procedure TGuest.OnChat(Sender: TObject; const AFromKey, AFromName, AText: string; APrivate: Boolean);
begin Chats.Add(AFromName + ': ' + AText); end;
procedure TGuest.OnYou(Sender: TObject; AGeneration, AWidth, AHeight, AFps, AKbps: Integer); begin You := True; Gen := AGeneration; end;
procedure TGuest.OnBye(Sender: TObject; const AState, AReason: string); begin Bye := AReason; end;

var
  Falhas: Integer = 0; Oks: Integer = 0;
  F: TFormBroadcastRoom; G: TAIBroadcastClient; GL: TGuest;
  Url, Shot: string; Web: RawByteString; FS: TFileStream; Off, N: Integer;

procedure Check(C: Boolean; const M: string);
begin
  if C then begin Inc(Oks); WriteLn('  ok    ', M); end else begin Inc(Falhas); WriteLn('  FALHA ', M); end;
end;

function Cond(Id: Integer): Boolean;
begin
  case Id of
    0: Result := F.LstPeople.Count = 1;
    1: Result := Pos('Bem-vindos', F.MemoChat.Text) > 0;
    2: Result := F.LstWaiting.Count = 1;
    3: Result := (F.LstPeople.Count = 2) and (F.LstWaiting.Count = 0);
    4: Result := Pos('Visitante Ação: olá, organizador', F.MemoChat.Text) > 0;
    5: Result := GL.Chats.IndexOf('Organizador: bem-vindo, visitante') >= 0;
    6: Result := F.LstHands.Count = 1;
    7: Result := GL.You;
    8: Result := Pos('Visitante Ação', F.LblSpeaker.Caption) > 0;
    9: Result := F.MediaFrames > 0;
    10: Result := Pos('AO VIVO', F.LblSpeaker.Caption) > 0;
    11: Result := GL.Bye = 'kicked';
    12: Result := F.LstPeople.Count = 1;
  else Result := False;
  end;
end;

function Wait(Id: Integer; Ms: Integer = 5000): Boolean;
var T0: QWord;
begin
  T0 := GetTickCount64;
  repeat
    Application.ProcessMessages; CheckSynchronize(10); Sleep(10);
    if Cond(Id) then Exit(True);
  until GetTickCount64 - T0 > QWord(Ms);
  Result := False;
end;

procedure Pump(Ms: Integer);
var T0: QWord;
begin
  T0 := GetTickCount64;
  repeat Application.ProcessMessages; CheckSynchronize(10); Sleep(10); until GetTickCount64 - T0 > QWord(Ms);
end;

procedure Snap(const AName: string);
begin
  if Shot <> '' then
  begin
    Pump(300);
    ExecuteProcess('/usr/bin/import', ['-window', 'root', Shot + '_' + AName + '.png']);
  end;
end;

var E: string;
begin
  Url := ParamStr(1); Shot := ParamStr(3);
  Application.Initialize;
  F := TFormBroadcastRoom.CreateRoom(nil, Url, 'https://maurinsoft.com.br', StringOfChar('a', 64),
    StringOfChar('b', 64), 'Organizador', 'Sala de Teste', 'http://exemplo/room.php?token=b');
  GL := TGuest.Create;
  G := TAIBroadcastClient.Create(nil);
  G.Url := Url; G.Origin := 'https://maurinsoft.com.br'; G.RoomToken := StringOfChar('a', 64);
  G.DisplayName := 'Visitante Ação'; G.OnChat := @GL.OnChat; G.OnSpeakerYou := @GL.OnYou; G.OnGoodbye := @GL.OnBye;
  try
    WriteLn('[tela do organizador]');
    Check(F.Start(E), 'tela conecta como organizador (' + E + ')');
    F.Show;
    Check(Wait(0), 'lista de pessoas mostra o organizador');
    Check(Pos('organizador', F.LstPeople.Items.Text) > 0, 'marcado como organizador: ' + Trim(F.LstPeople.Items.Text));
    Check(Wait(1), 'histórico do chat aparece');

    WriteLn('[espera e entrada]');
    Check(G.Connect, 'visitante conecta pelo link público');
    Check(Wait(2), 'visitante aparece na aba Espera');
    Check(Pos('Visitante Ação', F.LstWaiting.Items.Text) > 0, 'nome com acento na espera: ' + Trim(F.LstWaiting.Items.Text));
    Snap('1_espera');
    F.ClickAdmit;
    Check(Wait(3), 'botão Aceitar: visitante passa para Pessoas');

    WriteLn('[chat]');
    G.ChatSend('olá, organizador');
    Check(Wait(4), 'chat do visitante aparece na tela');
    F.EdtChat.Text := 'bem-vindo, visitante';
    F.ClickSend;
    Check(Wait(5), 'chat digitado na tela chega ao visitante');
    Check(F.EdtChat.Text = '', 'campo do chat limpa depois de enviar');

    WriteLn('[mão e palavra]');
    G.HandRaise;
    Check(Wait(6), 'mão levantada aparece na aba Mãos');
    F.ClickHandAccept;
    Check(Wait(7), 'botão Dar a palavra: visitante recebe a vez');
    Check(Wait(8), 'palco mostra o orador: ' + F.LblSpeaker.Caption);
    G.MediaInit('video/webm;codecs=vp8,opus', GL.Gen, 320, 240); Pump(300);
    FS := TFileStream.Create(ParamStr(2), fmOpenRead);
    try SetLength(Web, FS.Size); FS.ReadBuffer(Web[1], FS.Size); finally FS.Free; end;
    Off := 1; N := 0;
    while Off <= Length(Web) do
    begin
      if N = 0 then G.SendMediaFrame(BC_FRAME_INIT, GL.Gen, Copy(Web, Off, 8192)) else G.SendMediaFrame(BC_FRAME_DATA, GL.Gen, Copy(Web, Off, 8192));
      Inc(Off, 8192); Inc(N); if N mod 4 = 0 then Pump(20);
    end;
    Check(Wait(9), Format('tela recebe a transmissão (%d pedaços)', [F.MediaFrames]));
    Check(Wait(10), 'palco mostra AO VIVO: ' + F.LblSpeaker.Caption);
    Snap('2_ao_vivo');

    WriteLn('[retirar]');
    F.LstPeople.ItemIndex := 1;
    if Pos('Visitante', F.LstPeople.Items[1]) = 0 then F.LstPeople.ItemIndex := 0;
    F.ClickKick;
    Check(Wait(11), 'botão Retirar: visitante recebe goodbye kicked');
    Check(Wait(12), 'lista volta a ter só o organizador');
  finally
    G.Disconnect; G.Free;
    F.Close; Pump(200); F.Free; GL.Free;
  end;
  WriteLn; WriteLn(Oks, ' ok, ', Falhas, ' falhas');
  if Falhas > 0 then Halt(1);
end.
