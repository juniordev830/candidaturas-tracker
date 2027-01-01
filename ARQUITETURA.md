# Arquitetura — Candidaturas Tracker

## Objetivo e escopo

A versão local acompanha candidaturas de emprego desde o envio até o
encerramento da seleção. Usa PHP 8.3+, catálogo JSON versionado e Laravel 13
opcional somente leitura. A associação de versão do currículo usa um rótulo
opcional local, sem armazenar arquivos. Livewire e MariaDB foram propostas
iniciais, mas não integram esta versão.

## Responsabilidades implementadas

| Componente | Responsabilidade |
| --- | --- |
| [scripts/package_cli.py](scripts/package_cli.py) | Montagem determinística com allowlist, limite de 2 MB por fonte e verificação de alterações detectáveis; saída exclusiva |
| [main.php](main.php) | Exemplo original de transições e autoteste |
| [cli/tracker.php](cli/tracker.php) | Argumentos, comandos e apresentação de resultados |
| [src/Applications.php](src/Applications.php) | Cadastro, validação, associação de versão do currículo, transições, histórico, filtros, atrasos e indicadores por período inclusivo e situação histórica pelas transições |
| [src/Storage.php](src/Storage.php) | Leitura, verificação pontual, bloqueio privado de escritores, backup e substituição do catálogo JSON |
| [src/CsvExporter.php](src/CsvExporter.php) | Exportação CSV com proteção contra fórmulas |
| [laravel/routes/api.php](laravel/routes/api.php) | Consultas HTTP, validação dos parâmetros originais por rota, projeções sem notas e salários, paginação e totais |
| [laravel/app/Http/Middleware/RequireApiToken.php](laravel/app/Http/Middleware/RequireApiToken.php) | Autenticação de proprietário local com token |

## Fluxo local

A CLI usa Applications para validar as alterações. Storage::update() adquire
o bloqueio do arquivo auxiliar, lê o documento atual, aplica a operação, valida
e grava em arquivo temporário antes da substituição do JSON. Leituras usam o
catálogo sem alterações. A API Laravel lê o mesmo catálogo e não dispõe de
rotas de escrita. Antes da leitura, confere os nomes dos filtros na consulta
original (e não no mapa que o PHP pode normalizar), recusando ambiguidades e
parâmetros fora do contrato com HTTP 422 sem repetir os argumentos. CSV é emitido na saída padrão. Catálogos não regulares ou por links simbólicos são recusados; gravações também recusam catálogos com múltiplos links físicos, inclusive antes da substituição final. Consultas e backups independentes preservam o acesso aos bytes originais. Backup e atualização usam a mesma rotina de abertura de trava regular vazia, sem múltiplos links físicos e com modo 0600 em Linux. O sufixo `.lock` é reservado para travas. O diretório pai precisa ser privado e confiável.

Consulte o [diagrama no README](README.md#mapa-de-arquitetura) e o
[contrato HTTP](laravel/README.md).

## Privacidade e limitações

Não há serviços externos conectados. O catálogo local contém dados
potencialmente privados, sem criptografia; guarde-o fora do repositório e
restrinja o acesso ao computador. A API exige token local, deve escutar apenas
em loopback e omite notas, pretensão salarial e versões de currículo, mas pode retornar nomes de
empresas e histórico. Não oferece autenticação multiusuário, publicação
externa, sincronização ou envio de mensagens. A exclusão pela CLI é definitiva
no arquivo escolhido; preserve cópias de segurança privadas. A opção `remove ID --simular` aplica a mesma transformação de domínio, validação do catálogo gravável e serialização limitada a 1 MB a uma leitura pontual, sem escrita nem trava, e não substitui a validação da exclusão real.

## Validação

As suítes da raiz exercitam domínio, persistência, CLI, histórico, filtros e
CSV. A suíte Laravel verifica consultas, autenticação, privacidade e limites
no kernel HTTP. Os workflows executam PHP 8.3 na raiz e PHP 8.3/8.4 para o
módulo Laravel. Consulte [guia de validação](docs/GUIA_DE_VALIDACAO.md) para
reproduzir as verificações; a presença de um teste não prova aprovação.

## Evolução futura

Interface Livewire e armazenamento em
banco de dados precisam de definição de escopo e justificativa técnica antes
de implementação. A versão local não requer essas tecnologias.

`verify [--strict-schema]` exige um arquivo existente e valida uma leitura sem trava ou escrita. O modo estrito chama as mesmas verificações de caminho, metadados e serialização da edição, sem testar a futura disponibilidade da trava ou a permissão de gravação. A saída de sucesso não inclui registros.
