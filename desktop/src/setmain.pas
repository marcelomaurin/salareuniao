// Objetivo: construir os parametros de setup da classe principal
// Padrao Marcelo Maurin Martins (setmain.pas -> AppData)

unit setmain;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils;

const
  filename = 'salareuniao.cfg';

type
  { TSetMain }
  TSetMain = class(TObject)
  private
    FArquivo: TStringList;
    FPath: string;
    FPosX: Integer;
    FPosY: Integer;
    FServerUrl: string;
    FEmail: string;
    FPassword: string;
    FRememberLogin: Boolean;
    FAIToken: string;
    FAIProviderIndex: Integer;
    FMicDevice: string;
    FCamDevice: string;
    FStartMicOn: Boolean;
    FStartCamOn: Boolean;
    procedure Default;
    procedure CarregaContexto;
  public
    constructor Create;
    destructor Destroy; override;
    procedure SalvaContexto;

    property ConfigFilePath: string read FPath;
    property PosX: Integer read FPosX write FPosX;
    property PosY: Integer read FPosY write FPosY;
    property ServerUrl: string read FServerUrl write FServerUrl;
    property Email: string read FEmail write FEmail;
    property Password: string read FPassword write FPassword;
    property RememberLogin: Boolean read FRememberLogin write FRememberLogin;
    property AIToken: string read FAIToken write FAIToken;
    property AIProviderIndex: Integer read FAIProviderIndex write FAIProviderIndex;
    property MicDevice: string read FMicDevice write FMicDevice;
    property CamDevice: string read FCamDevice write FCamDevice;
    property StartMicOn: Boolean read FStartMicOn write FStartMicOn;
    property StartCamOn: Boolean read FStartCamOn write FStartCamOn;
  end;

var
  FSetMain: TSetMain = nil;

implementation

const
  DEFAULT_SERVER_URL = 'http://172.17.241.200/salareuniao';

constructor TSetMain.Create;
begin
  inherited Create;
  FArquivo := TStringList.Create;
  FPath := IncludeTrailingPathDelimiter(GetAppConfigDir(False));
  if not DirectoryExists(FPath) then
    ForceDirectories(FPath);

  Default;
  if FileExists(FPath + filename) then
  begin
    FArquivo.LoadFromFile(FPath + filename);
    CarregaContexto;
  end
  else
  begin
    SalvaContexto;
  end;
end;

destructor TSetMain.Destroy;
begin
  SalvaContexto;
  FArquivo.Free;
  inherited Destroy;
end;

procedure TSetMain.Default;
begin
  FPosX := 100;
  FPosY := 100;
  FServerUrl := DEFAULT_SERVER_URL;
  FEmail := '';
  FPassword := '';
  FRememberLogin := True;
  FAIToken := '';
  FAIProviderIndex := 0;
  FMicDevice := 'Padrão do Sistema';
  FCamDevice := 'Padrão do Sistema';
  FStartMicOn := True;
  FStartCamOn := True;
end;

procedure TSetMain.CarregaContexto;
var
  I, P: Integer;
  Line, Key, Val: string;
begin
  for I := 0 to FArquivo.Count - 1 do
  begin
    Line := FArquivo[I];
    P := Pos(':', Line);
    if P <= 0 then
      Continue;
    Key := UpperCase(Trim(Copy(Line, 1, P - 1)));
    Val := Copy(Line, P + 1, MaxInt);

    if Key = 'POSX' then
      FPosX := StrToIntDef(Val, 100)
    else if Key = 'POSY' then
      FPosY := StrToIntDef(Val, 100)
    else if Key = 'SERVERURL' then
    begin
      if Trim(Val) <> '' then
        FServerUrl := Trim(Val);
    end
    else if Key = 'EMAIL' then
      FEmail := Trim(Val)
    else if Key = 'PASSWORD' then
      FPassword := Val
    else if Key = 'REMEMBER' then
      FRememberLogin := (Val = '1') or (LowerCase(Trim(Val)) = 'true')
    else if Key = 'AITOKEN' then
      FAIToken := Trim(Val)
    else if Key = 'AIPROVIDER' then
      FAIProviderIndex := StrToIntDef(Val, 0)
    else if Key = 'MICDEVICE' then
    begin
      if Trim(Val) <> '' then FMicDevice := Trim(Val);
    end
    else if Key = 'CAMDEVICE' then
    begin
      if Trim(Val) <> '' then FCamDevice := Trim(Val);
    end
    else if Key = 'STARTMICON' then
      FStartMicOn := (Val = '1') or (LowerCase(Trim(Val)) = 'true')
    else if Key = 'STARTCAMON' then
      FStartCamOn := (Val = '1') or (LowerCase(Trim(Val)) = 'true');
  end;
end;

procedure TSetMain.SalvaContexto;
begin
  FArquivo.Clear;
  FArquivo.Add('POSX:' + IntToStr(FPosX));
  FArquivo.Add('POSY:' + IntToStr(FPosY));
  FArquivo.Add('SERVERURL:' + Trim(FServerUrl));
  if FRememberLogin then
  begin
    FArquivo.Add('REMEMBER:1');
    FArquivo.Add('EMAIL:' + Trim(FEmail));
    FArquivo.Add('PASSWORD:' + FPassword);
  end
  else
  begin
    FArquivo.Add('REMEMBER:0');
    FArquivo.Add('EMAIL:');
    FArquivo.Add('PASSWORD:');
  end;
  FArquivo.Add('AITOKEN:' + Trim(FAIToken));
  FArquivo.Add('AIPROVIDER:' + IntToStr(FAIProviderIndex));
  FArquivo.Add('MICDEVICE:' + Trim(FMicDevice));
  FArquivo.Add('CAMDEVICE:' + Trim(FCamDevice));
  FArquivo.Add('STARTMICON:' + BoolToStr(FStartMicOn, '1', '0'));
  FArquivo.Add('STARTCAMON:' + BoolToStr(FStartCamOn, '1', '0'));
  FArquivo.SaveToFile(FPath + filename);
end;

end.
