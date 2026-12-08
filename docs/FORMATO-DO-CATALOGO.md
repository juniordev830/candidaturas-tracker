# Formato do catálogo local

O catálogo v1 é um objeto JSON. Os campos `applications` e `historico` são listas JSON, inclusive quando vazios. Cada candidatura e evento é um objeto; a ordem das chaves dos objetos não importa.

Objetos usados no lugar dessas listas são recusados mesmo quando não contêm campos ou têm chaves numéricas consecutivas. Consultas não exibem um catálogo inválido como se estivesse vazio; alterações devolvem erro sem regravar o arquivo. Não há conversão automática do formato. Documentos válidos, inclusive com BOM UTF-8, continuam aceitos.
