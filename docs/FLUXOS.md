# Fluxos do Portal

Cada site do Portal tem a página **⚡ Fluxos**. Um fluxo tem **um gatilho** (quando roda) e
**um ou mais passos** (o que faz). Só proprietários do site criam e editam fluxos; membros
executam os manuais e os do botão ⚡.

## Gatilhos

| Grupo | Gatilhos |
|---|---|
| Manual | execução manual; documento escolhido (botão ⚡ no documento); item escolhido (botão ⚡ no item) |
| Documentos | enviado; nova versão; movido; excluído — com filtro de biblioteca e pasta (inclui subpastas) |
| Listas | item adicionado, alterado, excluído; **data de uma coluna chegando** (lembrete de vencimento) |
| Tarefas | criada; concluída; perto do prazo; atrasada |
| Aprovações | aprovação terminada (filtro pelo fluxo de origem e pelo resultado) |
| Agenda | todo dia, toda semana, todo mês ou a cada N horas |
| Site e reuniões | membro adicionado; reunião marcada; reunião encerrada; gravação pronta; participante entrou |
| Outros sistemas | chamada de outro sistema (`api/portal_flow_hook.php`, com chave) |

## Passos

E-mail aos membros com acesso ao item · e-mail a uma pessoa (responsável, autor, coluna...) ·
e-mail para endereços · aviso dentro do sistema · mensagem num canal · criar tarefa com
responsável, prazo e prioridade · mudar estado da tarefa · alterar coluna do item · criar item
em outra lista · copiar ou mover documento · mudar permissão do documento · **pedir aprovação**
· chamar outro sistema · parar.

Todo passo pode ter uma condição ("só executar se `campo:Prioridade` é igual a `alta`").
Para "se... senão", use dois passos com condições opostas, ou o passo **parar**.

### Pessoas

Nos campos de pessoa: `grupo` (quem tem acesso ao item), `membros`, `proprietarios`,
`usuario` (quem fez a ação), `criado_por`, `alterado_por`, `responsavel`, `id:N`, ou
`campo:Coluna` (a coluna traz o e-mail ou o nome de um membro). Vários separados por vírgula.
Só membros do site recebem. **Avisos e e-mails sobre documentos só vão para quem pode ler o
documento** (permissão por pasta).

### Variáveis

`{{portal}} {{usuario}} {{data}} {{hora}} {{link}}` e, conforme o gatilho,
`{{documento}} {{biblioteca}} {{pasta}} {{versao}} {{comentario}}`,
`{{lista}} {{item}} {{campo:Coluna}}`, `{{tarefa}} {{responsavel}} {{prazo}}`,
`{{sala}} {{participante}}`, `{{resultado}} {{aprovador}} {{comentario_aprovacao}}`,
`{{dados:campo.subcampo}}` (chamada de outro sistema). A tela do fluxo mostra a lista.

## Aprovações

O passo **pedir aprovação** escolhe os aprovadores, se basta o primeiro ou precisa de todos,
prazo, lembrete e o que acontece se o prazo vencer. Tem os passos **se aprovado** e
**se recusado ou prazo vencido**. Os aprovadores recebem aviso e e-mail e respondem na página
**🗳️ Aprovações**, com comentário. O documento mostra o estado (aguardando, aprovado, recusado).
Quem pediu ou um proprietário pode cancelar. Tudo vai para a auditoria.

## Seguir (me avise quando mudar)

O botão **🔔 Seguir** em bibliotecas, pastas, documentos e listas avisa a pessoa (no sistema e
por e-mail) quando algo muda ali, respeitando a permissão por pasta. Os avisos ficam em **🔔 Avisos**.

## Execução

Os eventos entram numa fila e rodam depois que a página já foi entregue, sem travar a tela.
Se um passo falha, o fluxo tenta de novo em 1, 5 e 15 minutos **a partir do passo que falhou**.
Cada execução guarda o resultado de cada passo no histórico. Depois de 5 execuções com erro
seguidas, o fluxo é pausado sozinho.

Agende no cron (obrigatório para agenda, datas, prazos e lembretes de aprovação):

    * * * * * php /var/www/salareuniao/web/bin/portal_flows.php >> /var/log/salareuniao-fluxos.log 2>&1

## Chamada de outro sistema

    POST api/portal_flow_hook.php?site=<slug>&fluxo=<id>
    X-Chave: <chave mostrada na tela do fluxo>
    Content-Type: application/json

O passo **chamar outro sistema** envia `{"evento": ..., "dados": {...}}` por POST. Com chave,
manda o cabeçalho `X-Assinatura` (HMAC-SHA256 do corpo). Endereços da rede interna são
bloqueados, a não ser que estejam em `config.php`:

    'fluxos' => [
        'enderecos_permitidos' => ['sistema.prefeitura.gov.br'],
        'executar_apos_pagina' => true,   // false = só o cron processa a fila
    ],

## Modelos prontos

Aprovação de documento enviado · enviar documento para aprovação (botão ⚡) · aviso de novo
arquivo · lembrete de vencimento · tarefa atrasada · gravação de reunião pronta · lembrete semanal.

Fluxos criados antes desta versão (uma ação só) continuam funcionando como um passo.
