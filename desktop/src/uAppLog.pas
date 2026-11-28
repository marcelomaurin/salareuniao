unit uAppLog;

{$mode objfpc}{$H+}

interface

uses
  Classes, SysUtils, Forms, Dialogs;

function AppLogFilePath: string;
procedure LogError(const AContext, AMessage: string);
procedure LogException(const AContext: string; E: Exception; AShowDialog: Boolean = False);
procedure InstallExceptionHandler;

implementation

function WriteLineToFile(const AFilePath, AText: string): Boolean;
var
  F: TextFile;
  Dir: string;
begin
  Result := False;
  try
    Dir := ExtractFileDir(AFilePath);
    if (Dir <> '') and (not DirectoryExists(Dir)) then
      ForceDirectories(Dir);
    AssignFile(F, AFilePath);
    if FileExists(AFilePath) then
      Append(F)
    else
      Rewrite(F);
    try
      WriteLn(F, AText);
      Result := True;
    finally
      CloseFile(F);
    end;
  except
    Result := False;
  end;
end;

function AppLogFilePath: string;
begin
  Result := IncludeTrailingPathDelimiter(ExtractFilePath(ParamStr(0))) + 'salareuniao_error.log';
end;

procedure LogError(const AContext, AMessage: string);
var
  Entry, FallbackPath: string;
begin
  Entry := Format('[%s] [%s] %s', [
    FormatDateTime('yyyy-mm-dd hh:nn:ss', Now),
    AContext,
    AMessage
  ]);
  if not WriteLineToFile(AppLogFilePath, Entry) then
  begin
    FallbackPath := IncludeTrailingPathDelimiter(GetAppConfigDir(False)) + 'salareuniao_error.log';
    WriteLineToFile(FallbackPath, Entry);
  end;
end;

function BuildBackTraceText: string;
var
  I: Integer;
  Frames: PPointer;
  FrameCount: Integer;
  SL: TStringList;
begin
  Result := '';
  SL := TStringList.Create;
  try
    try
      if ExceptAddr <> nil then
        SL.Add('  ExceptAddr: ' + BackTraceStrFunc(ExceptAddr));
      FrameCount := ExceptFrameCount;
      Frames := ExceptFrames;
      for I := 0 to FrameCount - 1 do
        SL.Add('  Frame[' + IntToStr(I) + ']: ' + BackTraceStrFunc(Frames[I]));
      Result := SL.Text;
    except
      Result := '';
    end;
  finally
    SL.Free;
  end;
end;

procedure LogException(const AContext: string; E: Exception; AShowDialog: Boolean = False);
var
  Msg, Trace, ErrSummary: string;
begin
  if E <> nil then
  begin
    Msg := Format('%s: %s', [E.ClassName, E.Message]);
    ErrSummary := E.Message;
  end
  else
  begin
    Msg := 'Exceção desconhecida (nil)';
    ErrSummary := 'Erro desconhecido';
  end;

  Trace := BuildBackTraceText;
  if Trace <> '' then
    Msg := Msg + LineEnding + Trace;

  LogError(AContext, Msg);

  if AShowDialog then
  begin
    try
      MessageDlg(
        'Sala Reunião - Erro',
        'Ocorreu um erro em "' + AContext + '":' + LineEnding + LineEnding +
        ErrSummary + LineEnding + LineEnding +
        'Detalhes gravados em:' + LineEnding + AppLogFilePath,
        mtError, [mbOK], 0);
    except
    end;
  end;
end;

type
  TAppLogHandler = class
  public
    procedure HandleException(Sender: TObject; E: Exception);
  end;

var
  GLogHandler: TAppLogHandler = nil;

procedure TAppLogHandler.HandleException(Sender: TObject; E: Exception);
var
  SenderName: string;
begin
  if Sender <> nil then
    SenderName := Sender.ClassName
  else
    SenderName := 'Application';
  LogException('Application.OnException (' + SenderName + ')', E, True);
end;

procedure InstallExceptionHandler;
begin
  if GLogHandler = nil then
    GLogHandler := TAppLogHandler.Create;
  Application.OnException := @GLogHandler.HandleException;
end;

initialization

finalization
  FreeAndNil(GLogHandler);

end.
