# Servidor SIP — Sala Reunião (`salareuniao_sipd`)

Servidor SIP/RTP baseado no componente `TAISIPServer` (`CHATGPT/pacote/AI Communication/AISIP`) e na ponte nativa `chatgpt_sip_bridge` (PJSIP 2.17).

## Compilação (Linux / FPC)

```bash
fpc -Mobjfpc -Sh -Fu../../../CHATGPT/pacote/AI\ Communication/AISIP salareuniao_sipd.lpr
```

## Execução

Variáveis de ambiente suportadas:
- `SIP_BRIDGE_LIB`: caminho para `libchatgpt_sip_bridge.so` (padrão: ao lado do binário)
- `SIP_BIND`: IP de escuta (padrão: `0.0.0.0`)
- `SIP_PORT`: porta SIP UDP (padrão: `5060`)
- `RTP_PORT`: porta base RTP (padrão: `42000`)
- `SIP_REALM`: realm SIP (padrão: `salareuniao`)
- `SIP_SECRET`: segredo compartilhado (se vazio, usa o próprio ramal para testes em LAN)

## Descoberta pelo Desktop

O cliente Desktop consulta `GET /api/v1/sip.php` para obter `server_uri`, `realm` e o `ramal` do usuário logado.
