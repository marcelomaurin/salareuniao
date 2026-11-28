unit uAppConfig;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, IniFiles;

type
  { TAppConfig }
  TAppConfig = class
  private
    FConfigFile: string;
    FWebBaseUrl: string;
    FSavedEmail: string;
    FRememberLogin: Boolean;
    FAIToken: string;
    FAIProviderIndex: Integer;
  public
    constructor Create;
    procedure Load;
    procedure Save;

    property ConfigFile: string read FConfigFile;
    property WebBaseUrl: string read FWebBaseUrl write FWebBaseUrl;
    property SavedEmail: string read FSavedEmail write FSavedEmail;
    property RememberLogin: Boolean read FRememberLogin write FRememberLogin;
    property AIToken: string read FAIToken write FAIToken;
    property AIProviderIndex: Integer read FAIProviderIndex write FAIProviderIndex;
  end;

var
  AppConfig: TAppConfig = nil;

implementation

const
  DEFAULT_BASE_URL = 'https://maurinsoft.com.br/salareuniao';

{ TAppConfig }

constructor TAppConfig.Create;
var
  Dir: string;
begin
  inherited Create;
  Dir := IncludeTrailingPathDelimiter(GetAppConfigDir(False));
  if not DirectoryExists(Dir) then
    ForceDirectories(Dir);
  FConfigFile := Dir + 'config.ini';
  FWebBaseUrl := DEFAULT_BASE_URL;
  FSavedEmail := '';
  FRememberLogin := True;
  FAIToken := '';
  FAIProviderIndex := 0;
  Load;
end;

procedure TAppConfig.Load;
var
  Ini: TIniFile;
begin
  if not FileExists(FConfigFile) then
    Exit;
  Ini := TIniFile.Create(FConfigFile);
  try
    FWebBaseUrl := Trim(Ini.ReadString('Server', 'WebBaseUrl', DEFAULT_BASE_URL));
    if FWebBaseUrl = '' then
      FWebBaseUrl := DEFAULT_BASE_URL;
    FSavedEmail := Trim(Ini.ReadString('Auth', 'SavedEmail', ''));
    FRememberLogin := Ini.ReadBool('Auth', 'RememberLogin', True);
    FAIToken := Ini.ReadString('AI', 'Token', '');
    FAIProviderIndex := Ini.ReadInteger('AI', 'ProviderIndex', 0);
  finally
    Ini.Free;
  end;
end;

procedure TAppConfig.Save;
var
  Ini: TIniFile;
begin
  Ini := TIniFile.Create(FConfigFile);
  try
    Ini.WriteString('Server', 'WebBaseUrl', Trim(FWebBaseUrl));
    Ini.WriteBool('Auth', 'RememberLogin', FRememberLogin);
    if FRememberLogin then
      Ini.WriteString('Auth', 'SavedEmail', Trim(FSavedEmail))
    else
      Ini.WriteString('Auth', 'SavedEmail', '');
    Ini.WriteString('AI', 'Token', FAIToken);
    Ini.WriteInteger('AI', 'ProviderIndex', FAIProviderIndex);
  finally
    Ini.Free;
  end;
end;

end.
