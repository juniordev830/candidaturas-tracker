# Guia técnico — Candidaturas Tracker

## Estado atual

CLI PHP de acompanhamento local de candidaturas com histórico, indicadores e exportação CSV. A API Laravel opcional é somente leitura e usa o mesmo catálogo; veja [contrato e testes](../laravel/README.md).

## Referências de código

`main.php`, `cli/tracker.php`, `src/Applications.php`, `tests/ApplicationsTest.php`, `tests/CliTest.php`.

## Validar mudanças

`php -l main.php`; `php main.php --self-test`; `php tests/ApplicationsTest.php`; `php tests/CliTest.php`.

Para o módulo HTTP, execute em `laravel/`: `composer install --no-interaction --prefer-dist`, `composer validate --no-check-publish`, `composer audit`, `php artisan route:list --json` e `composer test`. Use um catálogo fictício e token local também ao testar o servidor em loopback.

Usar somente dados fictícios e registrar comandos executados com resultados no PR. A mera presença de um teste no repositório não comprova que ele passou.

## Cenários de regressão

Validar etapa desconhecida, data inválida, histórico ordenado, duplicidade de IDs e chaves JSON (inclusive escapes equivalentes), limites de leitura 999.999/1.000.000/1.000.001 bytes, ausência de mutação ao recusar JSON ambíguo, busca por acentos e neutralização de fórmulas no CSV.

## Próximo incremento

Arquivos JSON de candidaturas podem ser pessoais; manter fixtures sintéticas. Não incluir integração com portais nem mensagens automáticas sem consentimento.

## Critérios de revisão

- [ ] Código e documentação refletem o mesmo comportamento.
- [ ] Casos de fronteira estão protegidos por teste ou roteiro de validação.
- [ ] Arquivos e saídas geradas ficam fora do versionamento, quando contêm dados privados.
- [ ] Mudanças passam por branch e PR, sem integração automática.
