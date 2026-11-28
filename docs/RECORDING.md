# Gravação das reuniões (MP4)

O administrador da sala (dono, administrador da sala ou administrador do sistema)
grava a reunião pelo menu de ações da sala: **⏺ Gravar reunião (MP4)**. Um selo
"● REC" aparece no topo; clicar nele para a gravação. O chat avisa a todos quando
a gravação começa e termina.

## Como funciona

1. `web/assets/js/meeting/recording.js` compõe todos os vídeos da sala num canvas
   1280x720 (palco grande + participantes ao lado, ou grade) e mistura todos os
   áudios (microfone local + participantes).
2. O navegador grava com `MediaRecorder` em MP4 (Chrome/Edge recentes, Safari) ou
   WebM (Firefox) e envia um pedaço a cada 4 s para `web/api/recording.php`.
3. Ao parar (ou ao sair da sala) o servidor gera o MP4 final com ffmpeg
   (H.264 + AAC, `+faststart`). Se a origem já for MP4, só reorganiza o arquivo.
4. O MP4 aparece em **Histórico da sala** (`room_history.php`, seção
   "Gravações da Reunião"), com player, download e exclusão.

Arquivos em `web/storage/recordings/<sala>/`, protegidos por `.htaccess`
(criado sozinho). Só são servidos por `web/recording_file.php`, que exige login
e permissão de administrador da sala.

## Requisitos do servidor

- **ffmpeg** instalado (`sudo apt install ffmpeg`). Sem ele, gravações MP4 do
  navegador são publicadas como estão e as WebM ficam "Aguardando ffmpeg".
  Caminho diferente: parâmetro `recording.ffmpeg_path` ou variável `SALA_FFMPEG`.
- PHP com `exec()` habilitado.
- `post_max_size` de pelo menos 8M (cada pedaço tem ~1 MB).
- Permissão de escrita do Apache em `web/storage/`.
- Tamanho máximo por gravação: parâmetro `recording.max_mb` (padrão 4096).
- Cron opcional para finalizar gravações que ficaram abertas:
  `0-59/5 * * * * php /var/www/salareuniao/bin/convert_recordings.php`
