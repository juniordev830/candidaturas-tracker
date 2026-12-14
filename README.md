# Candidaturas Tracker

**Navegação** · [Funcionalidades](#funcionalidades) · [Requisitos](#requisitos) · [Exemplo no terminal](#exemplo-no-terminal) · [Código e estudo](docs/ENGENHARIA_REVERSA.md)

Ferramenta local em **PHP 8.3** para acompanhar candidaturas de emprego, controlar etapas de seleção e consultar registros que estão há muito tempo sem atualização.

A implementação original de transições em `main.php` foi mantida. A expansão adiciona biblioteca reutilizável, persistência local, CLI e testes independentes.

## Funcionalidades

- Cadastro de candidaturas com identificador, empresa, cargo, origem, data de envio e pretensão opcional em centavos.
- Transições validadas: `enviada → triagem → entrevista → proposta → contratada`, com rejeição ou retirada nas etapas permitidas.
- Histórico cronológico das transições, consultável por ID no terminal com `history ID`.
- Filtros por etapa e pesquisa por empresa, cargo ou ID, sem diferenciar letras maiúsculas de minúsculas, inclusive acentos em português (por exemplo, `ÁGUA` é encontrada por `água`). A busca mantém a diferença entre termos com e sem acento (`ação` e `acao`).
- Lista de candidaturas ativas há determinado número de dias sem atualização; não envia mensagens automaticamente.
- Priorização de retornos pendentes por dias sem atualização, sem enviar contatos ou alterar registros.
- Indicadores de candidaturas ativas, encerradas e distribuição por etapa.
- Exportação CSV para planilhas com neutralização de campos que parecem fórmulas, incluindo a lista de retornos prioritários sem gravar os dados.
- Arquivo JSON local versionado, com gravação usando arquivo temporário e substituição.
- Testes de regras de negócio, importação, consultas, exportação e comandos de terminal.

## Requisitos

PHP **8.3 CLI**, sem Composer e sem banco de dados. Para verificar:

```bash
php -l main.php
php main.php --self-test
php tests/ApplicationsTest.php
php tests/CliTest.php
```

## Exemplo no terminal

Use apenas dados fictícios ao experimentar:

```bash
php cli/tracker.php add teste-001 "Empresa Exemplo" "Desenvolvedor PHP" 2026-11-08 portal 300000
php cli/tracker.php add teste-002 "Loja Fictícia" "Suporte N1" 2026-11-08
php cli/tracker.php advance teste-001 triagem 2026-11-09
php cli/tracker.php list
php cli/tracker.php list triagem
php cli/tracker.php history teste-001
php cli/tracker.php overdue 2026-11-30 14
php cli/tracker.php followup 2026-11-30 14 10
php cli/tracker.php followup-csv 2026-11-30 14 10 > retornos-privados.csv
php cli/tracker.php summary
php cli/tracker.php summary entrevista "Empresa Exemplo"
php cli/tracker.php csv > candidaturas-privadas.csv
php cli/tracker.php csv entrevista > entrevistas-privadas.csv
php cli/tracker.php csv all "Empresa Fictícia" > empresa-privada.csv
php cli/tracker.php remove teste-002
```

O comando `summary [ETAPA|all] [BUSCA]` retorna os indicadores em JSON para os mesmos filtros de `list`. Sem argumentos, mostra o catálogo completo; sem resultados, retorna os indicadores zerados. Use `all` para buscar em todas as etapas. O comando não altera o catálogo.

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

Por padrão, o catálogo reside em `~/.gx-candidaturas/candidaturas.json` (ou no caminho definido por `GX_APPLICATIONS_FILE`). É um protótipo local sem criptografia, autenticação ou acesso multiusuário; não armazene senhas nem dados reais de recrutadores no GitHub.

A CLI serializa alterações concorrentes ao mesmo catálogo local com um arquivo auxiliar `.lock` ao lado do JSON. Ele não guarda candidaturas e deve permanecer no lugar enquanto houver processos usando o catálogo. Para alterações concorrentes pela biblioteca, use `Storage::update()`; `Storage::save()` apenas substitui um documento completo.

O sistema valida até **5.000 candidaturas**, **100 eventos por candidatura** e um arquivo de até **1 MB**. A busca textual é simples; não implementa sincronização com plataformas de vagas nem notificação de empregadores.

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

O diretório [`laravel/`](laravel/README.md) contém uma API HTTP **somente leitura** que reutiliza `GX\\Applications\\Applications` e `Storage` do domínio PHP existente. Ela não substitui a CLI, não grava nem altera candidaturas e não expõe observações ou pretensão salarial. Requer PHP 8.3+ e Composer 2. Execute em loopback (`127.0.0.1`), configure `GX_APPLICATIONS_FILE` para apontar ao mesmo catálogo JSON usado pela CLI e consulte `laravel/README.md` para rotas e testes. Configure `LOCAL_API_TOKEN` e envie `Authorization: Bearer <token>`; a API é para um único proprietário local. Não a publique na internet nesta versão.

## Integração Laravel 13

Proteção por token da API de consulta às candidaturas. [Instalação, endpoints, autenticação e testes](laravel/README.md). A disponibilidade na branch principal depende da aprovação do PR desta integração.
