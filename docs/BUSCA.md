# Busca do Portal

A caixa **🔎 Buscar no site** fica no topo do menu de cada site e abre a página **Buscar**.

- Procura no **nome e no conteúdo** dos documentos, em pastas e bibliotecas, itens de listas,
  tarefas, notícias e mensagens das conversas.
- Ignora maiúsculas e acentos: `medicacao` acha "Medicação". Todas as palavras precisam
  aparecer; use "aspas" para frase exata.
- Filtros por tipo e por biblioteca. Os resultados mostram o trecho com as palavras destacadas.
- **Respeita as permissões**: documento em pasta restrita só aparece para quem pode lê-lo;
  conversa privada só para quem participa do canal.

## Conteúdo dos documentos

O texto é lido uma vez e guardado em `portal_doc_text`, logo depois do envio (sem atrasar a
página), a cada nova versão e pelo agendador `bin/portal_flows.php`, que também lê os
documentos enviados antes da busca existir.

Formatos lidos: txt, csv, md, html, json, xml, rtf, docx, xlsx, pptx, odt, ods, odp e pdf.
O PDF precisa do programa `pdftotext` no servidor (`sudo apt install poppler-utils`).
PDF escaneado (só imagem) não tem texto; doc e xls antigos não são lidos.
