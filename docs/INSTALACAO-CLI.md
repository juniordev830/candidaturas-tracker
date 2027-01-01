# Instalação local — candidato 1.0.2

Escopo: CLI PHP 8.3/8.4 em Linux; não requer Composer nem banco de dados.
Python 3 só é necessário para montar o candidato. O empacotador recusa fontes com links simbólicos ou múltiplos links físicos; limita cada fonte a 2 MB e confere sua identidade e metadados antes, durante e imediatamente antes da publicação. Recusa mudanças detectáveis; não é snapshot atômico. Use checkout estável e pasta de saída confiáveis. O ZIP não inclui Laravel,
dados, exemplos de perfis, dependências instaladas ou arquivos de currículo.
A licença do código ainda não está definida; não redistribua comercialmente
sem autorização dos titulares.

Na cópia de desenvolvimento:

```sh
python3 scripts/package_cli.py candidaturas-cli-1.0.2.zip
```

Extraia em diretório novo e confira `sha256sum -c SHA256SUMS`. O manifesto
detecta corrupção, não autentica a origem. Rode `php cli/tracker.php help`.
Use um catálogo separado do código, em diretório privado (permissão 0700
em Linux). O catálogo guarda informações pessoais em texto claro; não
compartilhe com terceiros e mantenha cópias em armazenamento privado.

## Prévia de exclusão

`php cli/tracker.php --file dados.json remove ID --simular` verifica um ID
sem modificar o catálogo nem mostrar empresa, cargo, histórico ou notas.
Valida os campos da raiz, o caminho gravável (sem aliases físicos) e o
limite de 1 MB após serializar o catálogo restante.
A prévia não reserva a exclusão nem verifica a trava ou permissões de gravação;
o comando `remove ID` repete a validação dentro da trava e exclui
definitivamente. Preserve um backup privado antes de excluir.

## Verificação sem exportação

`php cli/tracker.php --file copia.json verify` valida um catálogo existente
ou backup em uma leitura, sem imprimir registros, criar trava ou escrever.
Arquivo ausente não é confundido com um catálogo vazio. O modo opcional
`--strict-schema` também recusa nomes reservados, aliases físicos, metadados
desconhecidos na raiz e uma representação canônica acima de 1 MB. Um backup
com metadados preservados pode ser legível, mas não editável sem conversão.
Código 0 indica validação bem-sucedida, código 2 indica falha; não há teste de
permissão de escrita, trava ou garantia para uma futura edição. A verificação
não autentica a origem nem substitui cópias de segurança privadas.

## Backup e recuperação

Com o catálogo existente e um diretório privado de backups já criado:

```sh
php cli/tracker.php --file "$HOME/.gx-candidaturas/candidaturas.json" backup "$HOME/.gx-candidaturas/copia-1.json"
php cli/tracker.php --file "$HOME/.gx-candidaturas/copia-1.json" verify
php cli/tracker.php --file "$HOME/.gx-candidaturas/copia-1.json" backup "$HOME/.gx-candidaturas/recuperacao.json"
php cli/tracker.php --file "$HOME/.gx-candidaturas/recuperacao.json" list
```

O comando valida a estrutura e preserva exatamente os bytes lidos do
original. Ele recusa origem ausente, malformada, acima do limite ou link
simbólico; não sobrescreve arquivo existente, inclusive link quebrado.
A publicação da cópia usa link físico exclusivo na pasta de destino:
use filesystem local compatível; não há fallback inseguro. As cópias
contêm registros e metadados completos, não ficam criptografadas. O
comando não envia dados nem inclui caminhos/valores pessoais na saída
normal. Não use uma pasta acessível a outros usuários. A CLI recusa arquivos não regulares e links simbólicos no catálogo. Gravações exigem um único link físico; consultas e backups independentes continuam possíveis com aliases físicos. Use uma cópia validada em destino independente para editar sem deixar outra referência apontar para dados antigos. A trava deve ser vazia, regular e ter um único link físico. O sufixo `.lock` é reservado e não pode ser usado como destino de catálogo ou backup. O arquivo gravado e a trava usam modo 0600 em Linux; isso não criptografa os dados. O diretório pai precisa ser confiável: os testes não garantem proteção contra trocas concorrentes do caminho por terceiros com acesso à pasta. O backup usa trava compartilhada no mesmo arquivo auxiliar dos escritores,
que substituem o catálogo atomicamente. Não apague a trava; edição
manual concorrente não é suportada. `Storage::update()` compara o conteúdo ou a ausência do catálogo imediatamente antes da substituição e rejeita mudanças externas detectadas, sem eliminar a janela entre a conferência e a troca.

Para atualizar, exporte uma cópia validada previamente, extraia a nova
versão em pasta independente, teste com a cópia e só então use o catálogo
original. Para reverter, pare os processos e execute o código anterior com
uma cópia compatível preservada. Não substitua arquivos originais ou remova
travas em uso. O formato de catálogo não mudou. O pacote é preparado
somente para avaliação local, sem publicação e sem suporte de outros
sistemas operacionais comprovado. A API Laravel fica fora do ZIP.

### Compatibilidade com transição legada

`php main.php entrada.json NOVA_ETAPA AAAA-MM-DD saida.json` preserva a entrada regular sem links simbólicos e aceita até 1 MB por arquivo. A saída nova é preparada com modo 0600 em Linux, sincronizada e publicada exclusivamente por link físico, sem sobrescrever nem aceitar o sufixo reservado `.lock`. Use um sistema de arquivos que suporte links físicos e diretório privado confiável.

O CLI recusa controles C0, DEL e C1 nos campos empresa, cargo e origem; notas aceitam tabulação e LF. Catálogos existentes com esses caracteres proibidos precisam ser corrigidos em uma cópia privada; erros de validação não regravam o arquivo. Acentos e emojis UTF-8 válidos continuam disponíveis.

Comandos desconhecidos são rejeitados antes da abertura do catálogo, sem expor a entrada. Uma falha detectada de escrita ou descarga de stdout retorna código 2. Se o recibo de uma alteração ou backup não chegar, confira o catálogo ou destino antes de repetir: a escrita pode já ter sido concluída.

Nas consultas `list`, `summary` e `csv`, a pesquisa textual aceita UTF-8 válido e espaços comuns. Controles C0/C1/DEL, U+2028/U+2029 e UTF-8 inválido são recusados antes da normalização, sem emitir relatório nem alterar o catálogo.

Para uma consulta agregada sem identificar candidaturas, execute `php cli/tracker.php --file catalogo.json overdue-summary 2026-11-28 14`. O JSON contém data, total e contagens por etapa; não altera dados.

`summary-period DATA_INICIAL DATA_FINAL` retorna as mesmas contagens JSON do resumo, limitadas às candidaturas enviadas no intervalo inclusivo. As etapas são as atuais, e não uma reconstrução histórica. Datas inválidas ou invertidas são recusadas, o catálogo inteiro é validado e não há alteração de dados nem exposição de identificadores, empresas, cargos ou notas. Exemplo: `php cli/tracker.php --file catalogo.json summary-period 2026-12-01 2026-12-31`. Contagens ainda podem ser sensíveis.

`summary-as-of DATA` reconstrói as contagens de etapas registradas até a data civil informada, incluindo os eventos desse dia na ordem do histórico. Exclui envios posteriores; valida todo o catálogo e não grava nem exporta registros individuais. Exemplo: `php cli/tracker.php --file catalogo.json summary-as-of 2026-12-31`. O resultado usa somente o catálogo atual e não recupera candidaturas excluídas ou alterações não registradas. Não representa decisões de contratação nem anonimização garantida.
