# Teste da reunião nativa (uBroadcastRoom)

Abre a janela da reunião como organizador e coloca um visitante pelo
`TAIBroadcastClient`, contra um bcastd real. O teste clica nos botões da própria
tela e confere 18 itens: conexão, lista de pessoas, histórico do chat, espera,
**Aceitar**, chat nos dois sentidos (com acento), **Mãos**, **Dar a palavra**,
transmissão chegando, AO VIVO no palco e **Retirar**.

```
export CHATGPT_ROOT=/caminho/do/CHATGPT
lazbuild teste_tela.lpi
# bcastd com o banco de teste (linuxsrv/broadcast/tests/integration/seed_mysql.sql)
# e allowed_origin = https://maurinsoft.com.br
./teste_tela ws://127.0.0.1:8090/salareuniao/broadcast src.webm [prefixo-das-capturas]
```

`src.webm` é gerado como em `pacote/samples/AI Communication/broadcast_client_test`
do CHATGPT. No Linux sem tela, use `xvfb-run -a ./teste_tela ...`.

Resultado em 30/11/2026 (Linux, Lazarus 3.0): 18 ok, 0 falhas.
