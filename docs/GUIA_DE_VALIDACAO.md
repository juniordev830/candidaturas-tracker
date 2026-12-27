# Guia técnico — Candidaturas Tracker

## Estado atual

CLI PHP de acompanhamento local de candidaturas com histórico, indicadores e exportação CSV. A API Laravel opcional é somente leitura e usa o mesmo catálogo; veja [contrato e testes](../laravel/README.md).

## Referências de código

`main.php`, `cli/tracker.php`, `src/Applications.php`, `tests/ApplicationsTest.php`, `tests/CliTest.php`.

## Validar mudanças

`php -l main.php`; `php main.php --self-test`; `php tests/ApplicationsTest.php`; `php tests/CliTest.php`; `python3 tests/test_package.py` (Linux).

Para o módulo HTTP, execute em `laravel/`: `composer install --no-interaction --prefer-dist`, `composer validate --no-check-publish`, `composer audit`, `php artisan route:list --json` e `composer test`. Use um catálogo fictício e token local também ao testar o servidor em loopback. A suíte HTTP verifica filtros desconhecidos, duplicatas codificadas, nomes com notação de array, escapes inválidos e limite da consulta. Esses casos devem retornar 422, mesmo quando o catálogo está inválido, sem eco de argumentos nem escrita de dados.

Usar somente dados fictícios e registrar comandos executados com resultados no PR. A mera presença de um teste no repositório não comprova que ele passou.

## Cenários de regressão

Validar etapa desconhecida, data inválida, histórico ordenado, duplicidade de IDs e chaves JSON (inclusive escapes equivalentes), limites de leitura 999.999/1.000.000/1.000.001 bytes, ausência de mutação ao recusar JSON ambíguo, busca por acentos e neutralização de fórmulas no CSV. O teste Python constrói duas cópias idênticas do ZIP e valida os hashes, o fluxo de backup/recuperação e as regressões de alias físico, trava não vazia e sufixo reservado na CLI extraída; também recusa fontes com hard links no empacotador. Na transição legada, verifica modo 0600 com umask 022, entrada preservada, rejeição de links simbólicos, excesso de tamanho, nome reservado e destino existente; oito processos concorrentes devem produzir exatamente uma saída completa, na fonte e no ZIP extraído.

## Próximo incremento

Arquivos JSON de candidaturas podem ser pessoais; manter fixtures sintéticas. Não incluir integração com portais nem mensagens automáticas sem consentimento.

## Critérios de revisão

- [ ] Código e documentação refletem o mesmo comportamento.
- [ ] Casos de fronteira estão protegidos por teste ou roteiro de validação.
- [ ] Arquivos e saídas geradas ficam fora do versionamento, quando contêm dados privados.
- [ ] Mudanças passam por branch e PR, sem integração automática.

- Testar campos empresa, cargo e origem compostos apenas por marcas/formatos/espaços ou com controles direcionais e separadores Unicode. Cadastro, leitura e exportação devem recusar valores inválidos sem alterar o arquivo nem divulgar os valores; acentos, letras RTL e emojis com conteúdo gráfico continuam aceitos.
