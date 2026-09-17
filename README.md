# composer-linked-packages

`linked-packages` mantém atualizados os repositórios git por trás dos
[repositórios `path`](https://getcomposer.org/doc/05-repositories.md#path) do Composer:
aquele padrão em que o app usa pacotes irmãos (`../meu-pacote`) por symlink.

Em vez de entrar em cada pasta e rodar `git pull`, você roda um comando no app:

```
$ linked-packages status
Linked packages of prezendi-web (status)
  • laravel-invitations [main]: 2 commit(s) behind · also used by: llm-lab
  • laravel-oidc-client [main]: up to date · also used by: sso-central
  • packages [main]: up to date

$ linked-packages pull
Linked packages of prezendi-web (pull)
  ✓ laravel-invitations [main]: 7fa3393 → 1c2d3e4 (2 commit(s))
    note: also used by: llm-lab — run their migrations and rebuild their caches
  ✓ laravel-oidc-client [main]: already up to date (6526919)
  ✓ packages [main]: already up to date (a1b2c3d)
```

- Lê os `repositories` do tipo `path` do `composer.json` (lista ou objeto, caminhos relativos ou absolutos, curingas como `../packages/*`).
- Resolve cada caminho até a raiz do repositório git: um monorepo com muitos pacotes recebe **um** pull.
- `pull` usa `git pull --ff-only` e **pula** repositórios com alterações locais, sem upstream ou com histórico divergente (saída com código `1`).
- Sinaliza projetos vizinhos (pastas irmãs com `composer.json`) que usam o mesmo repositório: eles recebem o código novo sem migrations nem caches recriados.
- Um único arquivo PHP, sem dependências, que **não inicializa o projeto**: funciona mesmo com o app quebrado.

Requer PHP 8.2+ e git.

## Instalação global

```bash
git clone https://github.com/prof-anderson-trindade/composer-linked-packages.git ~/composer-linked-packages
mkdir -p ~/.local/bin
ln -s ~/composer-linked-packages/bin/linked-packages ~/.local/bin/linked-packages
```

`~/.local/bin` costuma estar no `PATH` (no Ubuntu, após novo login). Se não estiver, use outra pasta do
`PATH` ou chame o caminho completo. Para atualizar a ferramenta: `git -C ~/composer-linked-packages pull`.

## Uso

```
linked-packages status [--path=DIR] [--no-siblings]
linked-packages pull   [--path=DIR] [--no-siblings]
linked-packages --help | --version
```

- `status` faz `git fetch` e mostra atrasos, commits à frente e alterações locais; não altera nada.
- `pull` atualiza os repositórios que estão atrás.
- `--path` indica o projeto (padrão: pasta atual); `--no-siblings` não procura projetos vizinhos.

Códigos de saída: `0` tudo certo, `1` algum repositório foi pulado ou falhou, `2` uso inválido.

O comando **nunca é interativo**: não faz perguntas e chama o git com a entrada ligada a `/dev/null`,
`GIT_TERMINAL_PROMPT=0` e SSH em `BatchMode=yes`. Um remoto que exigiria senha ou confirmação de host
aparece como `git fetch failed` (código `1`) em vez de travar o deploy.

### No deploy (ex.: Laravel Forge)

```bash
~/composer-linked-packages/bin/linked-packages pull
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php artisan migrate --force
php artisan optimize
```

Rode antes do `composer install`, para que o Composer enxergue as versões novas. Scripts de deploy
nem sempre carregam o `PATH` do login; por isso o exemplo usa o caminho completo.

## Configuração opcional

No `composer.json` do projeto:

```json
{
    "extra": {
        "linked-packages": {
            "exclude": ["repositorio-que-nao-deve-ser-atualizado"]
        }
    }
}
```

`exclude` aceita o nome da pasta raiz do repositório ou o caminho absoluto dela.

## Desenvolvimento

```bash
composer install
composer test
```

Os testes criam repositórios git temporários e executam o comando de verdade.

## Licença

MIT
