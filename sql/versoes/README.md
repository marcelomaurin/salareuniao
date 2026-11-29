# Patches do banco por versão da aplicação

O banco guarda a versão em que está na tabela `system_parameters`, chave `versao`.
A aplicação declara a sua em `web/lib/version.php` (`APP_VERSION`).

Quando a aplicação é mais nova que o banco, o primeiro acesso ao site aplica,
em ordem, os patches de cada versão maior que a do banco e menor ou igual à da
aplicação, e grava a nova versão em `versao` ao fim de cada uma.

```
sql/versoes/
  1.1/
    mysql/001_docfiles.sql
    pgsql/001_docfiles.sql
```

## Para lançar uma versão nova

1. Troque `APP_VERSION` em `web/lib/version.php` (por exemplo, `1.2`).
2. Crie `sql/versoes/1.2/mysql/` e `sql/versoes/1.2/pgsql/` com os arquivos
   `.sql` da versão. Eles rodam em ordem alfabética (`001_...`, `002_...`).
3. Publique. Nada mais precisa ser rodado à mão.

## Regras

- Banco sem a chave `versao` é tratado como **1.0** (anterior ao controle).
  Os arquivos antigos `sql/0*.sql` e `sql/schema.sql` são a versão 1.0.
- Comando que já estava aplicado (tabela, coluna, índice ou chave já existente)
  é ignorado, então um banco atualizado à mão não trava a atualização.
- `ALTER TABLE ... ADD` em tabela que ainda não existe é pulado (tabela criada
  sob demanda, como as do portal); quem cria a tabela cria a coluna.
- Qualquer outro erro para a atualização naquela versão: a chave `versao` não
  avança, o motivo fica em `versao_erro` e no log do PHP, e o próximo acesso
  tenta de novo. O diagnóstico do painel mostra "Versão do banco".
- No MySQL, comando de estrutura (`CREATE`/`ALTER`) não volta atrás em caso de
  erro: uma versão que parou no meio fica parcialmente aplicada, e a nova
  tentativa pula o que já existe.
- Comandos separados por `;`. Funções e gatilhos (blocos `$$` ou `DELIMITER`)
  precisam ficar sozinhos num arquivo.

## Linha de comando

```
php web/bin/db_update.php            mostra a versão do banco, a da aplicação e o que falta
php web/bin/db_update.php --aplicar  aplica agora
```
