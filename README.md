# Cliente Web — PHP + MySQL + WebRTC P2P

> **Novo: modo broadcast.** A pasta [`broadcast/`](broadcast/README.md) traz o `bcastd`, servidor em C (C90 + pthreads)
> que substitui o P2P por distribuição a partir do servidor: um orador por vez, sala de espera, levantar a mão, chat e
> funções do organizador. Ative com `'media' => ['transport' => 'broadcast']` no `config.php`; a página da sala passa a
> ser `broadcast.php`. Protocolo em [`broadcast/docs/PROTOCOL.md`](broadcast/docs/PROTOCOL.md); migração em `sql/014_broadcast.sql`.

O cliente Web do Sala Reunião usa **PHP 8.1+**, **MySQL/MariaDB** e **WebRTC** no navegador.

## Recursos implementados

- login por sessão PHP;
- perfis `admin` e `user`;
- administração de usuários;
- criação e abertura/encerramento de salas;
- convite por e-mail com token individual;
- sala de espera;
- aprovação/recusa pelo responsável;
- identidade automática para o anfitrião;
- sinalização WebRTC via PHP/MySQL;
- áudio e vídeo P2P;
- lista de participantes online;
- heartbeat de presença;
- estado de microfone, câmera e compartilhamento;
- compartilhamento de tela com `getDisplayMedia()` e `replaceTrack()`;
- remoção de participante pelo responsável;
- tratamento de ICE recebido antes da descrição remota;
- layout responsivo básico da videoconferência.

## Fluxo

1. Usuário autenticado cria uma sala.
2. O sistema cria automaticamente a identidade aprovada do anfitrião.
3. Os convidados recebem links individuais.
4. O convidado solicita entrada e fica em `waiting`.
5. O responsável autoriza ou rejeita.
6. Com a sala aberta, participantes aprovados entram em `room.php`.
7. Os browsers trocam `peer-ready`, `offer`, `answer`, `ice` e `leave`.
8. ICE/STUN negocia a rota e o WebRTC estabelece mídia P2P quando possível.

## Banco

Instalação nova:

```bash
mysql -u root -p < sql/schema.sql
```

Se o banco já foi criado antes da implementação de presença:

```bash
mysql -u root -p < sql/002_presence.sql
```

## Configuração

1. Copie `config.example.php` para `config.php`.
2. Configure MySQL, `base_url`, remetente de e-mail e ICE servers.
3. Gere uma senha com `password_hash()` e insira o primeiro administrador.
4. Publique o site em **HTTPS**.

HTTPS é necessário para câmera, microfone e compartilhamento de tela fora de `localhost`.

## Certificado HTTPS (Let's Encrypt) pela tela de configuração

Sem HTTPS o navegador bloqueia câmera e microfone, e o broadcast (`wss://`)
não conecta. O certificado gratuito do Let's Encrypt pode ser emitido e
renovado em **Configurações › Certificado (HTTPS)** (`admin_system.php?tipo=certificado`).

### Caminho rápido: tudo por um script (como root)

```
sudo bash linuxsrv/ssl/configurar_https.sh --dominio maurinsoft.com.br --email voce@maurinsoft.com.br --www
```

O script instala o certbot e o auxiliar, testa no ambiente de homologação
do Let's Encrypt, emite o certificado, troca no `config.php` o `base_url`
para `https://` e os `public_url` para `wss://` (com cópia de segurança
`config.php.antes-https-<data>`), troca o `allowed_origin` do
`/etc/salareuniao/broadcast.conf` para `https://` e reinicia o bcastd.
Se o teste falhar, ele para sem alterar nada. Opções: `--metodo apache|nginx|webroot`,
`--pasta` (webroot), `--usuario-php`, `--config`, `--broadcast-conf`,
`--so-testar` (só testa) e `--sem-emitir` (só ajusta a configuração).
`--help` mostra todas.

O caminho pela tela, passo a passo, está abaixo.

### 1. Preparar o servidor (uma vez, como root)

```
sudo bash linuxsrv/ssl/instalar.sh www-data
```

Troque `www-data` pelo usuário com que o PHP roda (`apache`, `nginx`...).
O instalador instala o `certbot` (e o módulo do Apache ou do Nginx, se
houver), copia o auxiliar `salareuniao-ssl` para `/usr/local/sbin/` e cria
`/etc/sudoers.d/salareuniao-ssl`, que libera **só** esse auxiliar para o
usuário do PHP. O PHP nunca roda o certbot diretamente.

### 2. Conferir os requisitos

- o domínio aponta (DNS) para este servidor;
- a porta 80 está aberta para a internet (o Let's Encrypt valida por
  `http://<domínio>/.well-known/acme-challenge/`);
- o Apache ou o Nginx atende esse domínio (ou use "Só emitir", com a pasta
  pública dentro de `/var/www`).

A aba mostra cada requisito como OK ou PENDENTE e deixa os botões desligados
enquanto faltar algum.

### 3. Emitir pela tela

1. Preencha o domínio (só o nome, sem `http://`), marque se inclui `www.` e
   informe o e-mail (o Let's Encrypt avisa nele se a renovação falhar).
2. Escolha o servidor web: **Apache** ou **Nginx** emitem, instalam no site e
   redirecionam `http` para `https`; **Só emitir** grava em
   `/etc/letsencrypt/live/<domínio>/` e você configura o servidor.
3. Clique em **Testar (sem emitir)**. O teste usa o ambiente de homologação
   do Let's Encrypt e não conta no limite semanal de emissões.
4. Com o teste aprovado, clique em **Emitir certificado**.

A saída do certbot aparece na própria tela.

### 4. Depois de emitir

No `config.php`:

- `app.base_url` passa a começar com `https://`;
- `broadcast.public_url` passa a começar com `wss://`.

A renovação automática é feita pelo `certbot.timer` do sistema; a aba mostra
se está ativa e tem o botão **Renovar agora**.

### Hospedagem compartilhada

Sem acesso root não há `sudo` nem `certbot`, e a aba mostra os requisitos
pendentes. Nesse caso, ative o SSL gratuito pelo painel da hospedagem.

Detalhes do auxiliar, do sudoers e do script: `linuxsrv/ssl/README.md`.

## P2P e NAT

O PHP não transmite vídeo. Ele faz autenticação, controle de sala e sinalização.

O WebRTC usa ICE para descobrir IPs/portas. STUN ajuda a descobrir o endereço público. Para redes onde a conexão direta não funciona, ainda será necessário configurar um servidor **TURN**.

## Próximos itens

- SMTP autenticado/PHPMailer e e-mails HTML (implementado);
- chat persistente da reunião (implementado);
- edição de reunião, novos convidados, reenvio e cancelamento (implementado);
- TURN/Coturn com credenciais temporárias (implementado; requer configuração do servidor);
- limpeza automática de sinalização antiga;
- troca do polling por WebSocket ou canal de eventos dedicado;
- cliente Desktop;
- integração ESP32.


## TURN em produção

O cliente gera credenciais TURN temporárias no servidor PHP usando o segredo compartilhado configurado em `webrtc.turn.secret`. O mesmo segredo deve ser configurado no Coturn em `static-auth-secret`.

Consulte `../../docs/PRODUCTION.md` e `../../deployment/coturn/turnserver.conf.example`.

O painel `admin_system.php` verifica os pré-requisitos básicos da instalação. Dentro da reunião, o indicador ICE mostra se a conexão está usando P2P direto ou TURN relay.


## Chat e histórico

O chat é persistido em MySQL na tabela `room_messages`. O cliente carrega as últimas mensagens ao entrar e faz polling incremental enquanto a reunião está aberta.

Para bancos já existentes, aplique:

```bash
mysql -u root -p salareuniao < apps/web/sql/003_chat.sql
```

O anfitrião e o administrador podem consultar o histórico em `room_history.php`.


## Gestão de reuniões

O responsável pela sala, e o administrador global, podem:
- editar nome, descrição e horários;
- adicionar convidados depois da criação;
- reenviar um convite existente;
- abrir e encerrar a sala;
- cancelar a reunião;
- remover participantes;
- consultar histórico de chat e participação.

A tabela `room_attendance` registra cada sessão de entrada/saída. Se um navegador desaparecer sem executar a saída normal, o heartbeat fecha a sessão usando o último `last_seen_at`.

Para bancos existentes:

```bash
mysql -u root -p salareuniao < apps/web/sql/004_attendance.sql
```


## WebSocket em tempo real

A sinalização WebRTC, presença e chat usam preferencialmente o serviço PHP Ratchet em `services/signaling`.

Quando a conexão WebSocket está disponível, a tela mostra `Conectado em tempo real`. Em caso de falha, o cliente retorna automaticamente aos endpoints HTTP de polling, permitindo implantação gradual e maior tolerância a falhas.


## SMTP e recuperação de senha

O cliente Web usa PHPMailer via Composer para SMTP autenticado.

```bash
cd apps/web
composer install --no-dev --optimize-autoloader
```

Configure a seção `mail` do `config.php`. O painel **Administração > Diagnóstico** verifica se o PHPMailer está instalado, se o SMTP foi configurado e permite enviar uma mensagem de teste para o administrador autenticado.

Os fluxos de e-mail incluem:
- convite inicial;
- reenvio de convite;
- aviso de cancelamento;
- recuperação de senha.

A recuperação usa token aleatório de 256 bits; somente o SHA-256 do token é salvo no banco. O link expira em 60 minutos e é invalidado após o uso.

Para bancos existentes:

```bash
mysql -u root -p salareuniao < apps/web/sql/005_password_reset.sql
```


---

## Arquitetura de Controle e Modo Apresentação

### 1. Parâmetro Persistente `max_mesh_participants`
- Gerenciável através do painel administrativo em **Sistema > WebRTC / Mídia**.
- Define o limite recomendado de participantes simultâneos em topologia WebRTC Mesh pura (padrão: `4`, configurável entre 2 e 100).
- Quando a sala ultrapassa este valor, o sistema alerta sobre a sobrecarga de upload dos clientes e orienta a utilização do **Modo Apresentação**.

### 2. Modo Normal vs. Modo Apresentação / Full
- **Modo Normal (Grade Colaborativa):** Todos os participantes com câmera ligada transmitem vídeo na resolução padrão (`640x360 @ 24fps`, ~350 kbps), adequado para reuniões em grupo reduzido.
- **Modo Apresentação (Otimização Extrema de Mídia):**
  - **Não é apenas uma alteração visual de layout.** É um modo de conservação de rede e elevação de qualidade.
  - O apresentador aprovado assume o palco principal com qualidade máxima (`1920x1080 @ 30fps` ou `1280x720 @ 30fps`, 1.2–2 Mbps).
  - Os demais participantes **suspendem o envio de vídeo** via `RTCRtpSender.replaceTrack(null)`, reduzindo drasticamente o consumo de banda de upload para zero bytes de vídeo, mantendo o hardware da câmera pronto para restauração imediata.
  - O áudio de todos permanece ativo para perguntas e comentários.
  - Ao término da apresentação, os vídeos anteriormente ativos são restaurados automaticamente, respeitando as preferências de quem já estava com a câmera desligada.

### 3. Pedir Palavra e Fila FIFO
- O participante clica em **✋ Pedir Palavra**, registrando `hand_requested_at` no servidor.
- O administrador visualiza uma fila estritamente ordenada por ordem de chegada (**FIFO**).
- O administrador pode **ACEITAR** (promovendo atomicamente o participante a apresentador e iniciando o Modo Apresentação) ou **RECUSAR** (notificando o solicitante e liberando a fila).
- Correção do bug de ressurreição: o heartbeat do cliente nunca sobrepõe uma recusa ou aprovação do servidor.

### 4. Canal WebSocket de Controle Administrativo (`/control`)
- Canal independente da sinalização WebRTC Mesh (`ControlSocket` em PHP Ratchet).
- Permite que o anfitrião mantenha autoridade total mesmo se as conexões de mídia P2P sofrerem degradação:
  - `participant.video.allow` / `participant.video.inhibit`
  - `participant.audio.allow` / `participant.audio.inhibit`
  - `participant.screen.allow` / `participant.screen.inhibit`
  - `participant.kick` (expulsão autoritativa com invalidação imediata no servidor)
  - `room.presentation.start` / `room.presentation.end`
- Cada comando possui `command_id` único para idempotência, versionamento monotônico de estado (`state_version`), confirmação formal por **ACK** e sincronização de estado (`state.sync`) após reconexão.

### 5. Scripts SQL desta Atualização
Para aplicar as migrações em instalações existentes:
```bash
mysql -u root -p salareuniao < sql/010_system_parameters.sql
mysql -u root -p salareuniao < sql/011_room_runtime_state.sql
mysql -u root -p salareuniao < sql/012_room_audit.sql
mysql -u root -p salareuniao < sql/013_room_access_and_bans.sql
```
*(O sistema também realiza auto-provisionamento automático destas tabelas via `lib/bootstrap.php`).*

Consulte a documentação técnica detalhada em:
- [docs/CONTROL_PROTOCOL.md](docs/CONTROL_PROTOCOL.md)
- [docs/PRESENTATION_MODE.md](docs/PRESENTATION_MODE.md)

### 6. Acesso Seguro por `room_token` e Gestão de Banimento por IP
- **Acesso Seguro:** O acesso público não aceita mais apenas `room_id=N`. Cada sala possui um `join_token` de 256 bits (`join.php?room_token=...`).
- **Regeneração de Link:** O organizador pode regenerar o `join_token` a qualquer momento em `room_manage.php`, invalidando o link público anterior sem cancelar os convites individuais.
- **Auditoria de IP:** Todo pedido na sala de espera registra `request_ip` e `request_user_agent`. O IP é visível apenas para administradores.
- **Recusar vs. Banir IP:**
  - **Recusar:** Remove da sala de espera, permitindo tentar novamente.
  - **Banir IP:** Registra o IP em `room_bans`. Tentativas futuras do mesmo IP são bloqueadas antes de entrar na sala de espera.
  - O administrador pode gerenciar e remover banimentos em `room_manage.php`.
- **Aba Participantes com Máximo de 2 Botões por Linha:** Layout padronizado em CSS grid com botões de microfone bidirecional (`Inibir / Liberar Áudio`), concessão de vídeo, Full mode, expulsão e banimento de IP.
