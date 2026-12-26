# Formato do catálogo local

O catálogo v1 é um objeto JSON. Os campos `applications` e `historico` são listas JSON, inclusive quando vazios. Cada candidatura e evento é um objeto; a ordem das chaves dos objetos não importa.

Objetos usados no lugar dessas listas são recusados mesmo quando não contêm campos ou têm chaves numéricas consecutivas. Consultas não exibem um catálogo inválido como se estivesse vazio; alterações devolvem erro sem regravar o arquivo. Não há conversão automática do formato. Documentos válidos, inclusive com BOM UTF-8, continuam aceitos.

## Versão opcional de currículo

O registro aceita o campo opcional `versao_curriculo` (string ASCII de 1–48 caracteres, iniciada por letra/número, seguida de letras/números, hífen ou sublinhado). O campo ausente representa nenhuma associação; null ou outros formatos são recusados. O comando `resume-version ID --clear` remove o campo. Registros legados permanecem válidos sem migração. Não armazene arquivos, caminhos ou conteúdo pessoal. A API e os relatórios padrão omitem o campo.

## Caracteres de controle

Empresa, cargo e origem não aceitam caracteres de controle C0 (U+0000–U+001F), DEL (U+007F) ou C1 (U+0080–U+009F), inclusive nas bordas do valor antes de remover espaços. Em notas, somente tabulação e quebra de linha LF são exceções; UTF-8 válido com acentos e emojis é preservado. Se um catálogo antigo contiver controles agora proibidos, a consulta e a edição falham sem regravar o arquivo nem reproduzir o texto inválido. Corrija uma cópia privada do catálogo antes de reutilizá-lo.
