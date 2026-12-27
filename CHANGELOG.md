# Histórico

## Não publicado

- API Laravel recusa filtros desconhecidos, repetidos ou ambíguos na consulta original antes de ler o catálogo, evitando resultados ampliados silenciosamente.

- Busca da CLI recusa controles e UTF-8 inválido antes de normalizar, evitando relatórios sem filtro involuntários.
- Diagnósticos não repetem comandos desconhecidos; falhas de escrita em stdout retornam código 2, sem repetir alterações.
- Comando `verify [--strict-schema]` para validar catálogos e backups existentes, distinguindo ausência de um catálogo vazio, sem escrita nem exposição de registros.
- A prévia de exclusão recusa catálogos com metadados desconhecidos, aliases físicos ou resultado serializado acima de 1 MB, sem escrever nem adquirir trava.
- Segurança da API Laravel opcional: Carbon atualizado de 3.15.2 para 3.17.0, corrigindo [GHSA-5cvh-686p-h46c](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c) e [GHSA-3hfg-7jjg-93f8](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8). O pacote CLI não distribui Laravel nem Carbon.
- Prévia local de exclusão por ID com `remove ID --simular`, sem escrita, usando a mesma validação de domínio.
- Atualizações recusam alterações externas detectadas (edição, criação ou remoção), preservando o catálogo e limpando o temporário.
- Proteção da saída da transição legada: temporário privado, sincronização e publicação exclusiva; entrada regular limitada a 1 MB.
- Gravações recusam aliases físicos de catálogos; consultas e backups independentes permanecem disponíveis.
- Travas vazias e de link físico único, com sufixo reservado para o protocolo de bloqueio.
- Empacotador CLI recusa links físicos de arquivos fonte após validação do descritor.

## 1.0.2 (candidato local)
- CLI e leitor de catálogo recusam links simbólicos, inclusive quebrados.
- Escrita e cópia compartilham validação da trava regular, sem aliases físicos.
- Arquivos temporários e travas privadas em Linux; testes de indirection e permissões.

## 1.0.1 (candidato local)
- ZIP CLI reproduzível, manifesto de integridade e instruções de instalação/retorno.
- Comando `backup` copia um catálogo validado sem sobrescrever, preservando seus bytes.
- Teste real do pacote extraído e recuperação em arquivo novo. API permanece separada.

A versão não representa publicação comercial. Licença do projeto ainda não definida.
