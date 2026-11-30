#!/bin/bash
# Configura HTTPS do Sala Reunião com um comando só (rode como root):
#
#   sudo bash linuxsrv/ssl/configurar_https.sh --dominio maurinsoft.com.br --email voce@maurinsoft.com.br
#
# Faz, em ordem:
#   1. instala certbot, o auxiliar salareuniao-ssl e o sudoers (instalar.sh);
#   2. testa a emissão no ambiente de homologação do Let's Encrypt (--dry-run);
#   3. emite e instala o certificado (Apache/Nginx) ou só emite (webroot);
#   4. troca no config.php do site base_url para https:// e os public_url para wss://
#      (cópia de segurança config.php.antes-https-<data>);
#   5. troca allowed_origin do broadcast.conf para https:// e reinicia o bcastd.
#
# Opções:
#   --dominio D          domínio do site (obrigatório)
#   --email E            e-mail para avisos do Let's Encrypt (obrigatório)
#   --www                inclui www.<dominio> no certificado
#   --metodo M           apache | nginx | webroot   (padrão: detecta apache ou nginx)
#   --pasta P            pasta pública do site (só para webroot; dentro de /var/www)
#   --usuario-php U      usuário com que o PHP roda (padrão: www-data)
#   --config C           config.php do site (padrão: web/config.php ao lado deste repositório)
#   --broadcast-conf B   configuração do bcastd (padrão: /etc/salareuniao/broadcast.conf)
#   --so-testar          para depois do teste, sem emitir nem alterar nada
#   --sem-emitir         não chama o certbot (certificado já existe); só ajusta a configuração
set -euo pipefail

AQUI=$(cd "$(dirname "$0")" && pwd)
RAIZ=$(cd "$AQUI/../.." && pwd)
DOMINIO=""; EMAIL=""; WWW=0; METODO=""; PASTA=""; USUARIO_PHP="www-data"
CONFIG="$RAIZ/web/config.php"; BCCONF="/etc/salareuniao/broadcast.conf"
SO_TESTAR=0; SEM_EMITIR=0
AUX=/usr/local/sbin/salareuniao-ssl

erro() { echo "ERRO: $*" >&2; exit 1; }
passo() { echo; echo "== $*"; }

while [[ $# -gt 0 ]]; do
  case "$1" in
    --dominio) DOMINIO=${2:-}; shift 2 ;;
    --email) EMAIL=${2:-}; shift 2 ;;
    --www) WWW=1; shift ;;
    --metodo) METODO=${2:-}; shift 2 ;;
    --pasta) PASTA=${2:-}; shift 2 ;;
    --usuario-php) USUARIO_PHP=${2:-}; shift 2 ;;
    --config) CONFIG=${2:-}; shift 2 ;;
    --broadcast-conf) BCCONF=${2:-}; shift 2 ;;
    --so-testar) SO_TESTAR=1; shift ;;
    --sem-emitir) SEM_EMITIR=1; shift ;;
    -h|--help) sed -n '2,29p' "$0"; exit 0 ;;
    *) erro "opção desconhecida: $1 (use --help)" ;;
  esac
done

[[ $EUID -eq 0 ]] || erro "rode como root: sudo bash $0 ..."
DOMINIO=$(echo "$DOMINIO" | tr 'A-Z' 'a-z')
[[ "$DOMINIO" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || erro "informe --dominio (só o nome, ex.: maurinsoft.com.br)"
[[ "$EMAIL" =~ ^[A-Za-z0-9._%+-]+@([A-Za-z0-9-]+\.)+[A-Za-z]{2,63}$ ]] || erro "informe --email válido"
[[ -f "$CONFIG" ]] || erro "config.php não encontrado em $CONFIG (use --config)"
command -v php >/dev/null || erro "php não encontrado"

if [[ -z "$METODO" ]]; then
  if systemctl is-active --quiet apache2 2>/dev/null || systemctl is-active --quiet httpd 2>/dev/null; then METODO=apache
  elif systemctl is-active --quiet nginx 2>/dev/null; then METODO=nginx
  else erro "não achei Apache nem Nginx ativos: use --metodo webroot --pasta /var/www/..."; fi
fi
[[ "$METODO" =~ ^(apache|nginx|webroot)$ ]] || erro "--metodo deve ser apache, nginx ou webroot"
[[ "$METODO" != webroot || -n "$PASTA" ]] || erro "--metodo webroot precisa de --pasta"

echo "Domínio: $DOMINIO$([[ $WWW == 1 ]] && echo " (+ www.$DOMINIO)")"
echo "E-mail:  $EMAIL"
echo "Método:  $METODO"
echo "Site:    $CONFIG"

# 1. Instalação --------------------------------------------------------------
passo "1/5 Instalando certbot, auxiliar e sudoers"
bash "$AQUI/instalar.sh" "$USUARIO_PHP"

# 2. Teste -------------------------------------------------------------------
if [[ $SEM_EMITIR -eq 0 ]]; then
  passo "2/5 Testando a emissão (homologação, não conta no limite)"
  if ! "$AUX" testar "$DOMINIO" "$EMAIL" "$METODO" "$WWW" "$PASTA"; then
    erro "o teste falhou. Confira: DNS de $DOMINIO aponta para este servidor e a porta 80 está aberta."
  fi
  if [[ $SO_TESTAR -eq 1 ]]; then echo; echo "Teste aprovado. Nada foi emitido nem alterado (--so-testar)."; exit 0; fi

  # 3. Emissão ---------------------------------------------------------------
  passo "3/5 Emitindo o certificado"
  "$AUX" emitir "$DOMINIO" "$EMAIL" "$METODO" "$WWW" "$PASTA" || erro "a emissão falhou (veja a saída acima)"
else
  passo "2-3/5 Emissão pulada (--sem-emitir)"
fi

# 4. config.php --------------------------------------------------------------
passo "4/5 Ajustando o config.php para https:// e wss://"
DATA=$(date +%Y%m%d-%H%M%S)
for f in "$CONFIG" "$(dirname "$CONFIG")/config.local.php"; do
  [[ -f "$f" ]] || continue
  cp -p "$f" "$f.antes-https-$DATA"
  # 'base_url' => 'http://...'   ->  https://
  # 'public_url' => 'ws://...'   ->  wss://   (websocket, broadcast, bridge)
  perl -0pi -e "s/(['\"]base_url['\"]\s*=>\s*['\"])http:\/\//\${1}https:\/\//g; s/(['\"]public_url['\"]\s*=>\s*['\"])ws:\/\//\${1}wss:\/\//g" "$f"
  if ! php -l "$f" >/dev/null 2>&1 || ! php -r 'exit(is_array(require $argv[1]) ? 0 : 1);' "$f" 2>/dev/null; then
    cp -p "$f.antes-https-$DATA" "$f"
    erro "$f ficou inválido depois da troca; restaurei a cópia"
  fi
  if cmp -s "$f" "$f.antes-https-$DATA"; then
    echo "$f: já estava com https/wss (nada mudou)"
    rm -f "$f.antes-https-$DATA"
  else
    echo "$f: alterado (cópia em $f.antes-https-$DATA)"
    diff "$f.antes-https-$DATA" "$f" | grep '^[<>]' | sed 's/^/   /' || true
  fi
done
BASE=$(php -r '$c = require $argv[1]; echo $c["app"]["base_url"] ?? "";' "$CONFIG")
[[ "$BASE" == https://* ]] || echo "AVISO: base_url continua '$BASE'; confira o config.php à mão"

# 5. bcastd ------------------------------------------------------------------
passo "5/5 Servidor de transmissão (bcastd)"
if [[ -f "$BCCONF" ]]; then
  cp -p "$BCCONF" "$BCCONF.antes-https-$DATA"
  sed -i -E "/^allowed_origin\s*=/ s#http://#https://#g" "$BCCONF"
  if ! grep -Eq "^allowed_origin\s*=.*https://(www\.)?$DOMINIO" "$BCCONF"; then
    echo "AVISO: allowed_origin em $BCCONF não contém https://$DOMINIO; confira à mão"
  fi
  if cmp -s "$BCCONF" "$BCCONF.antes-https-$DATA"; then
    rm -f "$BCCONF.antes-https-$DATA"; echo "$BCCONF: sem mudança"
  else
    echo "$BCCONF: alterado (cópia em $BCCONF.antes-https-$DATA)"
  fi
  if systemctl list-unit-files 2>/dev/null | grep -q '^salareuniao-broadcast'; then
    systemctl restart salareuniao-broadcast && echo "bcastd reiniciado"
  fi
else
  echo "$BCCONF não existe (broadcast não instalado): nada a fazer"
fi

echo
echo "Pronto. Abra https://$DOMINIO e confira em Configurações › Certificado (HTTPS)."
echo "A renovação é automática (certbot.timer); a tela também tem \"Renovar agora\"."
