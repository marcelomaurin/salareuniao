# Videoconferência com Chromium embutido (CEF4Delphi) · Sala Reunião Desktop

O programa de mesa mostra a videoconferência dentro da própria janela usando o
componente **`TAIChromiumBrowser`** do CHATGPT (`pacote/AI Input/AIChromiumBrowser`)
sobre o **CEF4Delphi**. A página carregada é a mesma do site
(`room.php?token=...`, que vai para `broadcast.php` quando o servidor usa o
broadcast), então sala de espera, palavra, vídeo, chat e funções do organizador
funcionam exatamente como no navegador.

---

## 1. Dois projetos

| Projeto | Chromium | Ao entrar numa sala |
| --- | --- | --- |
| `src/SalaReuniaoDesktop.lpi` | não | abre a sala no navegador padrão e mostra a janela de controle da reunião |
| `src/SalaReuniaoDesktopCEF.lpi` | sim (`-dUSE_CEF4DELPHI`) | abre a sala numa janela própria com o Chromium embutido |

O projeto com Chromium precisa:

- do pacote `CEF4Delphi_Lazarus` (versão fixada no CHATGPT em
  `tools/ci/compile_chromium.py`) instalado no Lazarus;
- da variável de ambiente `CHATGPT_ROOT` apontando para a cópia do CHATGPT
  (o projeto usa `$Env(CHATGPT_ROOT)\pacote\AI Input\AIChromiumBrowser`).

Se o runtime do Chromium não estiver ao lado do executável, o programa abre
normalmente e cai no navegador padrão (sem mensagem de erro do CEF).

## 2. Runtime (ao lado do executável, em `desktop/bin/`)

Os binários da distribuição do CEF correspondente à versão do CEF4Delphi:

```text
desktop/bin/
├── SalaReuniaoDesktop.exe
├── libcef.dll, chrome_elf.dll, d3dcompiler_47.dll, libEGL.dll, libGLESv2.dll
├── icudtl.dat, v8_context_snapshot.bin, snapshot_blob.bin
├── *.pak (resources.pak, chrome_100_percent.pak, ...)
└── locales/ (pt-BR.pak, en-US.pak, ...)
```

O cache do navegador fica em `GetAppConfigDir\cef_cache`.

## 3. Câmera e microfone

- No `.lpr`, `ConferenceStartCEF` (unidade `uConferenceBrowser`) cria o
  `GlobalCEFApp`, chama `TAIChromiumBrowser.ConfigureMediaSupport` e roda
  `StartMainProcess`. Os subprocessos do Chromium usam o mesmo executável e
  saem ali, antes do mutex de instância única e da LCL.
- A janela da reunião liga `AllowMediaDevices := True` e
  `MediaAllowedOrigins := <origem do servidor>`: só o servidor da Sala Reunião
  recebe câmera, microfone e compartilhamento de tela. Outra origem (um iframe
  de terceiros, `http://` no lugar de `https://`, domínio parecido) é negada.
- Fora de `localhost`, o navegador só libera câmera e microfone em **HTTPS**:
  veja Configurações › Certificado (HTTPS) no site.

## 4. Entrada na sala

`TApiClient.GetRoomDetailJoinUrl` pede `GET /api/v1/room.php?id=N` e usa
`join_token`, o convite aprovado **do próprio usuário** (o dono usa o dele).
Sem convite, o programa avisa em vez de entrar com o convite de outra pessoa.

## 5. Fechamento

1. Ao fechar a janela da reunião, se o navegador está ativo, o fechamento é
   adiado (`CanClose := False`) e é chamado `ChromiumWindow.CloseBrowser(True)`.
2. No `OnClose` do `TChromiumWindow`, a janela fecha de vez.
3. Na saída do programa, `ConferenceStopCEF` chama `DestroyGlobalCEFApp`.
