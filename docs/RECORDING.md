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

## Autorização dos participantes

Com `'seguranca' => ['exigir_consentimento_gravacao' => true]` (o padrão), a gravação
só começa depois que todos os presentes autorizam:

1. O administrador pede para gravar; o servidor cria o pedido (`action=consent_request`)
   e registra cada participante presente como "sem resposta". Quem pediu já conta como autorizado.
2. Cada participante vê na tela a pergunta "Você autoriza que sua imagem e sua voz sejam
   gravadas?" e responde (`action=consent_answer`). A resposta é gravada com data, hora,
   IP e navegador, e também vai para o registro de auditoria.
3. Se alguém recusar, ou se nem todos responderem em 2 minutos, o pedido é cancelado.
   O servidor recusa `action=start` enquanto houver recusa ou falta de resposta.
4. Quem entra durante a gravação também recebe a pergunta. Se recusar, é avisado de que
   a reunião já está sendo gravada e pode sair da sala.

As respostas aparecem no Histórico da sala, em "Autorizações", ao lado de cada gravação.

## Criptografia no disco

Com `'cifrar_gravacoes' => true` (o padrão), o MP4 final é cifrado com AES-256-GCM em
blocos de 1 MiB (`reuniao_….mp4.enc`). `recording_file.php` decifra só os trechos pedidos
pelo player, então avançar e retroceder continuam funcionando, e o download sai como MP4.

A chave fica em `'chave_gravacoes'` (32 bytes em base64 ou 64 caracteres hexadecimais) ou,
se vazia, em `web/storage/.chave_gravacoes`, criada na primeira gravação. **Guarde uma cópia
da chave fora do servidor**: sem ela as gravações não abrem. A criptografia protege cópias
e backups da pasta de gravações; quem tiver acesso total ao servidor também tem a chave.

O arquivo bruto (`.part`) fica em claro só enquanto a reunião é gravada e é apagado na
conversão. Gravações antigas, feitas antes de ligar a opção, são cifradas pelo cron abaixo.

## Prazo de guarda

`'dias_guarda_gravacoes' => N` exclui (arquivo e registro) as gravações com mais de N dias.
`0` desliga a exclusão. Cada exclusão fica no registro de auditoria (`room.recording_expired`).
A exclusão, a criptografia das gravações antigas e o cancelamento de pedidos de autorização
abandonados rodam no `bin/convert_recordings.php`, pelo cron.
