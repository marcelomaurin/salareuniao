#!/bin/bash
# Prepara o servidor para a tela Configurações › Certificado do Sala Reunião.
# Rode como root, uma vez:  sudo bash linuxsrv/ssl/instalar.sh [usuario-do-php]
set -euo pipefail
WEBUSER=${1:-www-data}
[[ $EUID -eq 0 ]] || { echo "rode como root (sudo)"; exit 1; }
id "$WEBUSER" >/dev/null 2>&1 || { echo "usuário $WEBUSER não existe"; exit 1; }
AQUI=$(cd "$(dirname "$0")" && pwd)

if command -v apt-get >/dev/null; then
  apt-get install -y certbot
  dpkg -l apache2 >/dev/null 2>&1 && apt-get install -y python3-certbot-apache || true
  dpkg -l nginx   >/dev/null 2>&1 && apt-get install -y python3-certbot-nginx  || true
elif command -v dnf >/dev/null; then
  dnf install -y certbot python3-certbot-apache || dnf install -y certbot
else
  echo "instale o certbot pelo gerenciador de pacotes do sistema"; exit 1
fi

install -o root -g root -m 0755 "$AQUI/salareuniao-ssl" /usr/local/sbin/salareuniao-ssl
TMP=$(mktemp)
sed "s/^www-data /$WEBUSER /" "$AQUI/sudoers.example" > "$TMP"
visudo -cf "$TMP"
install -o root -g root -m 0440 "$TMP" /etc/sudoers.d/salareuniao-ssl
rm -f "$TMP"
echo "pronto: abra Configurações › Certificado no site"
