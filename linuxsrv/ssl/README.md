# Certificado HTTPS (Let's Encrypt) pela tela de configuração

Câmera, microfone e o broadcast (`wss://`) só funcionam no navegador com HTTPS.
A tela **Configurações › Certificado (HTTPS)** emite e renova o certificado
gratuito do Let's Encrypt.

## Preparar o servidor (uma vez, como root)

```
sudo bash linuxsrv/ssl/instalar.sh www-data
```

Troque `www-data` pelo usuário com que o PHP roda. O instalador:

- instala o `certbot` (e o módulo do Apache ou do Nginx, se houver);
- copia `salareuniao-ssl` para `/usr/local/sbin/`;
- cria `/etc/sudoers.d/salareuniao-ssl`, liberando **só** esse programa para o
  usuário do PHP, sem senha.

O PHP nunca roda o certbot diretamente. Ele chama `sudo -n salareuniao-ssl`,
que aceita apenas `status`, `testar`, `emitir` e `renovar`, com domínio, e-mail,
método e pasta validados. Nada do que é digitado na tela vai para o shell.

## Requisitos para emitir

- o domínio aponta (DNS) para este servidor;
- a porta 80 está aberta na internet (o Let's Encrypt valida por
  `http://<domínio>/.well-known/acme-challenge/`);
- Apache ou Nginx atendendo esse domínio, ou a pasta pública dentro de
  `/var/www` no método "Só emitir".

Use **Testar** antes de **Emitir**: o teste usa o ambiente de homologação do
Let's Encrypt e não conta no limite semanal de emissões.

Depois de emitir, troque no `config.php` o `base_url` para `https://` e o
`public_url` do broadcast para `wss://`.

## Hospedagem compartilhada

Sem acesso root não há `sudo` nem `certbot`; a tela mostra os requisitos
pendentes. Nesse caso, ative o SSL gratuito pelo painel da hospedagem.

## Tudo de uma vez: `configurar_https.sh`

```
sudo bash linuxsrv/ssl/configurar_https.sh --dominio maurinsoft.com.br --email voce@maurinsoft.com.br --www
```

1. roda o `instalar.sh`;
2. testa a emissão (`--dry-run`) e para se falhar, sem alterar nada;
3. emite e instala o certificado;
4. troca no `web/config.php` (e no `config.local.php`, se existir) `base_url` para
   `https://` e os `public_url` para `wss://`, guarda cópia `*.antes-https-<data>` e
   confere que o arquivo continua válido (senão restaura a cópia);
5. troca `allowed_origin` do `broadcast.conf` para `https://` e reinicia o
   `salareuniao-broadcast`.

Rodar de novo é seguro: o que já estiver em https/wss fica como está.
`--help` lista as opções.
