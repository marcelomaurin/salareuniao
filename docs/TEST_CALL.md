# Número de teste (chamada simulada)

Um número fixo (padrão `*0000`) que, ao ser chamado, faz aparecer na sala um
participante remoto simulado transmitindo um **vídeo de teste com áudio e vídeo**.
Serve para conferir alto-falante, decodificação e layout sem precisar de outra pessoa.

## Usuário de teste sempre online + chat eco

Na lista de **Participantes** de toda sala aparece **🤖 Número de Teste (*0000)**, sempre com
a bolinha verde, com dois botões:

- **📞 Ligar**: inicia a chamada de teste com vídeo e áudio (veja abaixo).
- **💬 Chat eco**: abre o chat com `@teste ` já digitado.

Toda mensagem do chat que começa com `@teste`, `@eco` ou `*0000` recebe uma resposta do usuário de
teste: `@teste olá` → `Eco: olá`. Só `@teste` responde com uma mensagem de ajuda. A resposta é
gravada em `room_messages` (`participant_key = 'test-call'`) por `api/chat_send.php`, então
todos os participantes da sala veem a conversa, inclusive no histórico. O usuário de teste
**não** entra em `room_presence`: ele é desenhado pelo cliente, para não abrir conexão WebRTC
nem aparecer nas contagens ou nos botões de administrador.

Pela API v1: `POST /api/v1/test_call.php` com `{"message":"olá"}` devolve
`{"ok":true,"from":{...},"message":"olá","reply":"Eco: olá"}`.
`GET /api/v1/test_call.php` informa `"online":true`, `"chat_echo"` e `"echo_prefixes"`.

## Como funciona

1. O cliente "disca" o número pela API (`api/test_call.php` na sala, `api/v1/test_call.php` para apps).
2. A API valida o número e devolve o descritor da chamada (nome, URL do vídeo, duração máxima).
3. `assets/js/meeting/testcall.js` toca o vídeo (ou gera barras coloridas + bipe de 880 Hz quando
   não há arquivo), desenha uma faixa "CHAMADA DE TESTE (SIMULADA)" com cronômetro e envia
   áudio e vídeo por um par `RTCPeerConnection` em loopback.
4. O bloco "Número de Teste" recebe as trilhas pelo `ontrack`, como um participante real.
   Se o loopback falhar, a mídia é exibida direto (o estado mostra "Teste · local").

Nada passa pelo servidor de mídia e nenhum registro é criado em `room_presence`, então os outros
participantes da sala não veem a chamada de teste.

## Na sala (web)

Menu **Ações da Reunião** → **📞 Ligar para o Número de Teste**. Para encerrar, clique em
**📞 Desligar** no bloco ou no mesmo item do menu. A chamada termina sozinha após `max_seconds`.
No console: `MeetingTestCall.start()` / `MeetingTestCall.stop()`.

## API v1 (Bearer)

```
GET  /api/v1/test_call.php
-> {"ok":true,"test_number":{"number":"*0000","display_name":"Número de Teste",
    "participant_key":"test-call","source":"video",
    "video_url":"https://.../assets/media/test_call.webm","loop":true,"max_seconds":120,
    "has_audio":true,"has_video":true}}

POST /api/v1/test_call.php   {"number":"*0000"}
-> {"ok":true,"call":{...mesmos campos..., "call_id":"9f2c...","state":"ringing","started_at":"..."}}
```

Erros: `number_required` (422), `number_not_found` (404), `test_call_disabled` (404),
`invalid_or_expired_token` (401). A discagem é registrada no `audit_log` como `test_call.dial`.

O cliente desktop/Android deve tocar `video_url` (ou gerar sinal sintético quando
`source = "synthetic"`) no bloco de um participante remoto com chave `participant_key`.

## Página da sala (token do convite)

```
GET  /api/test_call.php?token=<token>
POST /api/test_call.php   token=<token>&number=*0000
```

Exige convite com status `approved`.

## Configuração (`config.php`)

```php
'test_call' => [
    'enabled' => true,
    'number' => '*0000',
    'display_name' => 'Número de Teste',
    'video' => 'assets/media/test_call.webm', // relativo a web/, URL absoluta, ou '' para sinal sintético
    'loop' => true,
    'max_seconds' => 120,
    'chat_echo' => true,
    'echo_prefixes' => ['@teste', '@eco', '*0000'],
],
```

Sem essa seção valem os padrões acima. O arquivo incluído `web/assets/media/test_call.webm`
(20 s, 640x360, VP8 + Opus, barras coloridas com bipe) foi gerado com:

```
ffmpeg -f lavfi -i "testsrc2=size=640x360:rate=25:duration=20" \
       -f lavfi -i "sine=frequency=880:beep_factor=3:duration=20:sample_rate=48000" \
       -vf "drawtext=text='SALA REUNIAO - VIDEO DE TESTE':fontcolor=white:fontsize=26:box=1:boxcolor=black@0.6:x=(w-tw)/2:y=20" \
       -c:v libvpx -b:v 600k -c:a libopus -b:a 64k -ac 1 test_call.webm
```

Para usar outro vídeo, coloque o arquivo em `web/assets/media/` e aponte `video` para ele.
