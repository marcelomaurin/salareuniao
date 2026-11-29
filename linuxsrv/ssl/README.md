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
