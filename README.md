# Candidaturas Tracker

**Navegação** · [Funcionalidades](#funcionalidades) · [Requisitos](#requisitos) · [Exemplo no terminal](#exemplo-no-terminal) · [Código e estudo](docs/ENGENHARIA_REVERSA.md)

Ferramenta local em **PHP 8.3** para acompanhar candidaturas de emprego, controlar etapas de seleção e consultar registros que estão há muito tempo sem atualização.

> **Escopo da versão local 1.0:** cadastro, transições, histórico, notas privadas, busca, indicadores, acompanhamento e CSV pela CLI, com API Laravel opcional somente leitura. Inclui associação opcional de rótulo de versão do currículo, mas não armazena documentos, envio de mensagens, sincronização com portais ou serviço público.

A implementação original de transições em `main.php` foi mantida. Sua entrada e saída aceitam até 1 MB; a saída privada é publicada completa sem sobrescrever arquivos existentes. A expansão adiciona biblioteca reutilizável, persistência local, CLI e testes independentes.

## Mapa de arquitetura

<!-- mapa-arquitetura: referencia-2026-12-17 -->

A CLI altera o catálogo local. A API Laravel é opcional e usa o mesmo modelo para consultas, sem oferecer rotas de escrita. O comando legado opera sobre um único JSON, sem modificar o catálogo.

```mermaid
flowchart TD
  subgraph APP["Componentes do projeto"]
    CLI("Comandos de terminal e saída verificada<br/>cli/tracker.php")
    API("API opcional · filtros declarados e não ambíguos<br/>laravel/routes/api.php")
    D("Regras, versão do currículo e validação de datas, campos, busca e resumos por período e data histórica<br/>src/Applications.php")
    S("Persistência JSON e trava vazia privada<br/>Recusa aliases em gravação · src/Storage.php")
    C("Exportação CSV<br/>src/CsvExporter.php")
    L("Transição legada e saída exclusiva privada<br/>main.php")
    O("Novo JSON independente")
    P("Empacotador Python · fontes limitadas e conferidas<br/>scripts/package_cli.py")
    Z("ZIP CLI · manifesto SHA-256")
    P -->|"publicação exclusiva"| Z
    L -->|"publica sem sobrescrever"| O
    CLI -->|"valida valores e transições"| D
    CLI -->|"consulta, verifica snapshot ou atualiza"| S
    CLI -->|"exporta registros selecionados"| C
    API -->|"consulta e resume candidaturas"| D
    API -->|"lê o catálogo configurado"| S
    S -->|"valida registros"| D
  end
  classDef card fill:#f1f3ff,stroke:#8b80ad,color:#222440;
  class CLI,API,D,S,C,L,O,P,Z card;
  style APP fill:#e4e8fb,stroke:#9b8cba,color:#232642;
```

Código: [`main.php`](main.php) · [`cli/tracker.php`](cli/tracker.php) · [`laravel/routes/api.php`](laravel/routes/api.php) · [`src/Applications.php`](src/Applications.php) · [`src/Storage.php`](src/Storage.php) · [`src/CsvExporter.php`](src/CsvExporter.php).

A [API Laravel](laravel/README.md) rejeita nomes de filtros não declarados, repetidos ou ambíguos antes de ler o catálogo, sem repetir os argumentos no erro. Também permite consultar apenas contagens de candidaturas sem atualização: `GET /api/applications/overdue?date=2026-11-28&days=14&resumo=1`. Com o token configurado, retorna total e distribuição por etapa, sem empresas, cargos, IDs, histórico ou valores. O catálogo original permanece intacto. Datas malformadas, inclusive com byte NUL codificado, retornam erro de validação HTTP 422 sem revelar o valor recebido.

## Funcionalidades

- Cadastro de candidaturas com identificador, empresa, cargo, origem, data de envio e pretensão opcional em centavos.
- Transições validadas: `enviada → triagem → entrevista → proposta → contratada`, com rejeição ou retirada nas etapas permitidas.
- Associação local de um identificador de versão do currículo enviado, sem armazenar o arquivo.
- Validação de campos textuais antes da gravação ou consulta: não aceita controles C0, DEL, C1, controles direcionais explícitos nem separadores U+2028/U+2029 em empresa, cargo e origem. Esses campos exigem ao menos uma letra, número, pontuação ou símbolo; marcas e formatos isolados são recusados, sem reescrever catálogos legados; as notas preservam tabulação e quebra de linha LF. Acentos e emojis válidos são aceitos. Os filtros de busca da CLI (`list`, `summary`, `csv`) recusam UTF-8 inválido, controles C0/C1/DEL e separadores U+2028/U+2029 antes de remover espaços; uma busca composta apenas de espaços comuns continua sem filtro. Consultas inválidas não emitem relatórios nem repetem seu conteúdo no erro.
- Verificação de integridade de catálogo ou backup existente com `verify [--strict-schema]`, sem imprimir registros, gravar ou criar trava.
- Prévia de exclusão por ID sem modificar o catálogo, com `remove ID --simular`: valida também o formato gravável e o limite de 1 MB após serialização.
- Histórico cronológico das transições, consultável por ID no terminal com `history ID`.
- Filtros por etapa e pesquisa por empresa, cargo ou ID, sem diferenciar letras maiúsculas de minúsculas, inclusive acentos em português (por exemplo, `ÁGUA` é encontrada por `água`). A busca mantém a diferença entre termos com e sem acento (`ação` e `acao`).
- Lista de candidaturas ativas há determinado número de dias sem atualização; não envia mensagens automaticamente.
- Priorização de retornos pendentes por dias sem atualização, sem enviar contatos ou alterar registros.
- Indicadores de candidaturas ativas, encerradas e distribuição por etapa.
- Exportação CSV para planilhas com neutralização de campos que parecem fórmulas, incluindo a lista de retornos prioritários sem gravar os dados.
- Arquivo JSON local versionado, com gravação usando arquivo temporário e substituição.
- Testes de regras de negócio, importação, consultas, exportação e comandos de terminal.

## Versão do currículo enviado

Registre um rótulo fictício no momento do envio ou associe/corrija uma candidatura existente:

```bash
php cli/tracker.php add cv-demo "Empresa Fictícia" "QA" 2026-12-01 --resume-version portfolio-v2
php cli/tracker.php resume-version cv-demo
php cli/tracker.php resume-version cv-demo portfolio-v3
php cli/tracker.php resume-version cv-demo --clear
```

O rótulo é opcional, reservado à consulta explícita pela CLI: use 1–48 letras ASCII, números, hífen e sublinhado, começando com letra ou número. Não use nomes pessoais, caminhos, links ou o conteúdo do currículo. A correção substitui apenas o rótulo, não representa um novo envio; registre cada envio independente em sua própria candidatura. A ausência do campo mantém o JSON legado válido. Não aparece na listagem, histórico, indicadores, CSV ou API HTTP. A associação usa a mesma gravação protegida por bloqueio do catálogo.

## Requisitos

PHP **8.3 CLI**, sem Composer e sem banco de dados. Para verificar:

```bash
php -l main.php
php main.php --self-test
php tests/ApplicationsTest.php
php tests/CliTest.php
```

## Exemplo no terminal

A partir da raiz do clone, rode este exemplo em Bash. Ele usa duas vagas
fictícias e um catálogo temporário: não lê nem altera o seu catálogo habitual.

```bash
(
  set -e
  demo=$(mktemp -d)
  trap 'rm -f -- "$demo/candidaturas.json" "$demo/candidaturas.json.lock"; rmdir -- "$demo"' EXIT
  tracker() { php cli/tracker.php --file "$demo/candidaturas.json" "$@"; }

  tracker add teste-001 "Empresa Exemplo" "Desenvolvedor PHP" 2026-11-08 portal 300000
  tracker add teste-002 "Loja Fictícia" "Suporte N1" 2026-11-22
  tracker advance teste-001 triagem 2026-11-09
  tracker list triagem
  tracker history teste-001
  tracker followup 2026-11-30 14 10
)
```

As últimas consultas devem mostrar:

```text
teste-001 | Empresa Exemplo | Desenvolvedor PHP | triagem | 2026-11-08
Histórico: teste-001
2026-11-08 | enviada
2026-11-09 | enviada → triagem
Prioridades de retorno: 1
teste-001 | Empresa Exemplo | Desenvolvedor PHP | triagem | 2026-11-09 | 21 dias
```

A segunda vaga não aparece na lista de retorno: em 30/11, passaram apenas
oito dias desde o envio. Para experimentar os outros comandos, adicione-os
dentro do bloco, antes do parêntese final: `tracker overdue 2026-11-30 14`,
`tracker summary`, `tracker csv triagem` ou `tracker remove teste-002`.
O catálogo de demonstração e o arquivo auxiliar de bloqueio são descartados
ao sair do bloco. Em um catálogo real, `remove ID` exclui o registro
e seu histórico. Adicione `--simular` ao final do comando para verificar
se o ID existe e se o catálogo resultante respeita as regras de domínio, campos conhecidos, caminho de destino (inclusive aliases físicos) e limite de 1 MB após serialização, sem
gravar o catálogo nem adquirir a trava de escrita. A prévia não reserva
a alteração, não testa a trava nem permissões de gravação e não confirma a exclusão
real: o comando sem a opção valida novamente sob bloqueio. Faça cópias de
segurança periódicas quando não houver outra gravação em curso e preserve as permissões de acesso.

Use `php cli/tracker.php --file copia.json verify` para verificar um backup
existente sem revelar seus registros. O comando retorna 0 e uma mensagem
fixa se o JSON e o domínio forem válidos; retorna 2 para arquivo ausente ou
inválido. Com `--strict-schema`, verifica adicionalmente restrições de caminho
de edição, campos da raiz e o limite de 1 MB do JSON canônico. Não verifica
trava, permissão de gravação ou alterações futuras: é uma validação pontual,
sem escrita. Consulte o [guia de instalação e recuperação](docs/INSTALACAO-CLI.md).

O comando `overdue-summary DATA [DIAS]` exporta apenas a data de referência, o total de candidaturas ativas sem atualização e a distribuição por etapa, em JSON, usando a mesma regra de `overdue` e da API Laravel com `resumo=1`. A janela é de 1–365 dias (padrão 14); não inclui candidaturas encerradas ou atualizações posteriores à data informada. Quando não houver resultados, retorna total zero e um objeto de etapas vazio. Não expõe nomes, cargos, IDs, notas, histórico ou valores e não modifica o catálogo.

O comando `summary [ETAPA|all] [BUSCA]` retorna os indicadores em JSON para os mesmos filtros de `list`. Sem argumentos, mostra o catálogo completo; sem resultados, retorna os indicadores zerados. Use `all` para buscar em todas as etapas. O comando não altera o catálogo.

`summary-period DATA_INICIAL DATA_FINAL` retorna as mesmas contagens JSON do resumo, limitadas às candidaturas enviadas no intervalo inclusivo. As etapas são as atuais, e não uma reconstrução histórica. Datas inválidas ou invertidas são recusadas, o catálogo inteiro é validado e não há alteração de dados nem exposição de identificadores, empresas, cargos ou notas. Exemplo: `php cli/tracker.php --file catalogo.json summary-period 2026-12-01 2026-12-31`. Contagens ainda podem ser sensíveis.

`summary-as-of DATA` reconstrói as contagens de etapas registradas até a data civil informada, incluindo os eventos desse dia na ordem do histórico. Exclui envios posteriores; valida todo o catálogo e não grava nem exporta registros individuais. Exemplo: `php cli/tracker.php --file catalogo.json summary-as-of 2026-12-31`. O resultado usa somente o catálogo atual e não recupera candidaturas excluídas ou alterações não registradas. Não representa decisões de contratação nem anonimização garantida.



O valor `300000` significa **R$ 3.000,00** em centavos, e não uma garantia de salário. A CLI aceita zeros à esquerda em valores e contagens, sempre em base dez. O comando `csv [ETAPA|all] [BUSCA]` exporta apenas as candidaturas que combinam com o filtro, com cabeçalho mesmo quando não há resultados. A exportação reutiliza a busca de `list` e protege células que poderiam ser interpretadas como fórmulas por planilhas. O arquivo CSV pode conter dados de vagas e empresas; mantenha-o privado.

`history ID` mostra a data de envio e cada mudança de etapa em ordem
cronológica, sem expor salário ou notas e sem gravar alterações no catálogo.
Use o ID exatamente como foi cadastrado.

`note ID` lê a observação privada daquela candidatura sem editar o arquivo.
Para substituir a observação, use `note ID --stdin < arquivo.txt`. O texto é
gravado como recebido, em UTF-8 e com até 1.000 bytes. Uma entrada vazia limpa
a observação. A nota não altera etapa, histórico ou urgência de retorno e não
é exibida em listagens, CSV ou na API HTTP. Mantenha o arquivo de entrada e o
catálogo fora do repositório.

`followup` retorna as candidaturas ativas que ultrapassaram a janela informada,
da mais antiga para a mais recente. A data é sempre explícita no comando para
que a lista seja reproduzível; nenhum contato é enviado automaticamente.

`followup-csv DATA [DIAS] [LIMITE]` exporta essas mesmas prioridades de retorno, com ID, empresa, cargo, etapa, data da última atualização e dias sem atualização. O arquivo usa somente a saída padrão, preserva a ordem de urgência e contém apenas o cabeçalho quando não há pendências. Campos que se parecem com fórmulas são neutralizados. **O exportador não edita candidaturas nem entra em contato com empresas.** Guarde o CSV fora do repositório.

Para utilizar um arquivo diferente, use `--file caminho.json` antes do comando:

```bash
php cli/tracker.php --file /tmp/candidaturas-teste.json summary
```

## Privacidade e limites

O comando legado `php main.php entrada.json NOVA_ETAPA DATA saida.json` preserva a entrada regular (não aceita link simbólico) e publica uma nova saída somente após gravação e sincronização do temporário privado. A publicação exclusiva requer suporte a links físicos no sistema de arquivos e rejeita nomes reservados `.lock`. O destino tem modo 0600 em Linux. Utilize um diretório privado e confiável; não há proteção contra troca maliciosa de caminhos pais.

Por padrão, o catálogo reside em `~/.gx-candidaturas/candidaturas.json` (ou no caminho definido por `GX_APPLICATIONS_FILE`). É um protótipo local sem criptografia, autenticação ou acesso multiusuário; não armazene senhas nem dados reais de recrutadores no GitHub.

A CLI serializa alterações concorrentes ao mesmo catálogo local com um arquivo auxiliar `.lock` ao lado do JSON. Ele não guarda candidaturas e deve permanecer no lugar enquanto houver processos usando o catálogo. Leitura e escrita recusam catálogos não regulares ou links simbólicos (inclusive quebrados). Gravações recusam catálogos com múltiplos links físicos, inclusive se o link aparecer durante a operação: substituir um nome deixaria o outro com dados antigos. Consultas e backups independentes de aliases físicos permanecem disponíveis. Escrita e backup exigem uma trava vazia, regular, sem links simbólicos ou múltiplos links físicos; nomes terminados em `.lock` são reservados e não podem receber catálogos ou backups. Em Linux, catálogo gravado e trava usam modo 0600. O diretório pai deve ser privado e confiável; não há garantia contra trocas concorrentes de caminhos por terceiros com acesso ao diretório. Para alterações concorrentes pela biblioteca, use `Storage::update()`: antes de publicar, compara os bytes (ou a ausência) do catálogo com a leitura original e recusa mudanças externas detectadas. A conferência não é uma operação atômica de comparação e troca; não coordena editores externos. `Storage::save()` apenas substitui um documento completo.

O sistema valida até **5.000 candidaturas**, **100 eventos por candidatura** e limita a leitura a **1.000.000 de bytes** (incluindo espaços e BOM). Chaves JSON duplicadas, inclusive equivalentes após decodificar escapes Unicode, são recusadas na CLI e API sem gravar alterações. O erro não divulga o nome da chave nem os valores. A busca textual é simples; não implementa sincronização com plataformas de vagas nem notificação de empregadores.

## Preparação para distribuição comercial

O CLI é executável localmente sem Composer. O empacotador do candidato exige arquivos fonte regulares sem links simbólicos ou múltiplos links físicos, em checkout confiável. Limita cada fonte a 2 MB e recusa alterações detectáveis durante a montagem. Não é um snapshot atômico: mantenha a árvore estável. O candidato 1.0.2 possui [pacote ZIP reproduzível, instalação, backup e recuperação](docs/INSTALACAO-CLI.md) e [histórico de versões](CHANGELOG.md). Ainda não é release comercial: falta a definição de licença do projeto (nenhum arquivo de licença declarado), validação de outras plataformas e revisão da proteção operacional dos dados pessoais em texto claro. A API opcional exige instalação das dependências bloqueadas pelo Composer e token local; exposição externa não faz parte do escopo atual.

## API reutilizável

```php
<?php
require 'src/Applications.php';

use GX\Applications\Applications;

$registro = Applications::create(
    'teste-001', 'Empresa Fictícia', 'Desenvolvedor PHP', '2026-11-08'
);
$registro = Applications::advance($registro, 'triagem', '2026-11-09');
print_r(Applications::summary([$registro]));
```

Consultas continuam lendo catálogos com campos extras na raiz. Os comandos
que alteram candidaturas recusam esses arquivos em vez de descartar os campos
extras ao salvar.

## Licença

Ainda não definida.

## Roteiro de qualidade

Consulte o [guia de validação e manutenção](docs/GUIA_DE_VALIDACAO.md) para reproduzir testes, entender as limitações e revisar mudanças com segurança.

A API `validateRegistry` exige uma lista indexada de candidaturas (não um mapa associativo), evitando aceitar JSON com formato incorreto. `overdue` apresenta resultados da última atualização mais antiga para a mais recente, com desempate pelo ID como texto, sem conversão para número (por exemplo, `01` vem antes de `1`, e `10` antes de `2`). Em empates, a ordem dos registros no arquivo não afeta `list`, `overdue`, `followup` nem suas exportações CSV.

## Código e roteiro de estudo

Como testar que um retorno recebido hoje altera o acompanhamento sem apagar o histórico da candidatura? O [guia de engenharia reversa](docs/ENGENHARIA_REVERSA.md) reúne o mapa dos módulos e uma pergunta técnica baseada no projeto.

Mantido por [João Junior](https://github.com/juniordev830).


## API HTTP opcional com Laravel 13

O diretório [`laravel/`](laravel/README.md) contém uma API HTTP **somente leitura** que reutiliza `GX\\Applications\\Applications` e `Storage` do domínio PHP existente. Ela não substitui a CLI, não grava nem altera candidaturas e não expõe observações, pretensão salarial ou versão do currículo. Requer PHP 8.3+ e Composer 2. Execute em loopback (`127.0.0.1`), configure `GX_APPLICATIONS_FILE` para apontar ao mesmo catálogo JSON usado pela CLI e consulte `laravel/README.md` para rotas e testes. Configure `LOCAL_API_TOKEN` e envie `Authorization: Bearer <token>`; a API é para um único proprietário local. Não a publique na internet nesta versão.

Antes de executar a API opcional, instale as versões do lock com `composer install` e confira as dependências com `composer audit --locked` no diretório `laravel/`. A CLI não depende desses pacotes.

## Integração Laravel 13

Proteção por token da API de consulta às candidaturas. [Instalação, endpoints, autenticação e testes](laravel/README.md). O módulo usa o mesmo catálogo e mantém os controles de leitura descritos acima.

A CLI rejeita comandos desconhecidos antes de consultar o catálogo, sem repetir o argumento no diagnóstico. Falhas detectadas na escrita de stdout retornam código 2; se a confirmação de uma alteração ou backup falhar, confira o catálogo ou arquivo de destino antes de repetir, pois a operação pode já ter sido concluída.
