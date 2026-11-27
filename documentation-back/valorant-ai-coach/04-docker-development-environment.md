# 04 - Ambiente Docker

## Objetivo

Criar um ambiente de desenvolvimento reproduzível com:

- Aplicação Laravel.
- PHP-FPM.
- Nginx.
- PostgreSQL.
- Redis.
- Worker de filas.

## Containers planejados

### `app`

Container PHP-FPM para executar Laravel.

Responsabilidades:

- Rodar PHP 8.4.
- Instalar extensões necessárias.
- Servir aplicação para Nginx via FPM.
- Executar comandos Artisan sob demanda.

Extensões previstas:

```text
pdo_pgsql
redis
mbstring
xml
ctype
curl
zip
bcmath
intl
opcache
```

### `nginx`

Responsável por expor HTTP local.

Responsabilidades:

- Servir `public/index.php`.
- Encaminhar PHP para `app:9000`.
- Expor porta local, por exemplo `8080`.

### `postgres`

Banco de dados principal.

Responsabilidades:

- Persistir dados em volume Docker.
- Expor porta local opcional `5432`.
- Usar database dedicada, por exemplo `valorant_ai_coach`.

### `redis`

Cache, locks e fila.

Responsabilidades:

- Cache HenrikDev.
- Laravel Queue.
- Rate limiting.
- Locks de análise.

### `worker`

Container para Laravel Queue.

Responsabilidades:

- Executar `php artisan queue:work redis --queue=analysis,default`.
- Compartilhar a mesma imagem do `app`.
- Reiniciar em falhas.

### `node` ou execução local

Como o foco atual é backend, Node pode ficar fora do Docker inicialmente. Se o frontend continuar no mesmo repo, uma fase posterior pode adicionar container `node` para Vite.

## Estrutura de arquivos proposta

```text
docker/
  php/
    Dockerfile
    php.ini
    opcache.ini
  nginx/
    default.conf
  entrypoint/
    app-entrypoint.sh

docker-compose.yml
.env.example
```

## Estratégia de volumes

Volumes bind:

```text
.:/var/www/html
```

Volumes nomeados:

```text
postgres_data
redis_data
composer_cache
```

Cuidados:

- Não montar `vendor` como volume separado inicialmente, para evitar confusão entre host Windows e container.
- Se performance no Windows ficar ruim, avaliar volume dedicado para `vendor` e workflow de Composer dentro do container.

## Variáveis de ambiente

Variáveis principais:

```dotenv
APP_NAME="Valorant AI Coach"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8080

DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=valorant_ai_coach
DB_USERNAME=valorant
DB_PASSWORD=secret

CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis

REDIS_HOST=redis
REDIS_PASSWORD=null
REDIS_PORT=6379

HENRIK_BASE_URL=https://api.henrikdev.xyz
HENRIK_API_KEY=
HENRIK_TIMEOUT=10
HENRIK_CONNECT_TIMEOUT=3

GEMINI_API_KEY=
GEMINI_MODEL=gemini-3.8-flash
GEMINI_COACH_PROMPT_VERSION=v1
```

Observação:

- `GEMINI_MODEL` deve ser um modelo disponível na conta e na faixa de uso desejada.
- Chaves reais nunca devem ser commitadas.

## Processo de inicialização

Fluxo planejado para desenvolvimento:

```text
docker compose build
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
docker compose exec app php artisan queue:work redis --queue=analysis,default
```

Quando o worker existir como serviço, o último comando será substituído por:

```text
docker compose up -d worker
```

## Healthchecks

Healthchecks recomendados:

- `postgres`: `pg_isready`.
- `redis`: `redis-cli ping`.
- `nginx`: request HTTP para `/`.
- `worker`: processo ativo de `queue:work`; em produção, preferir Supervisor ou healthcheck customizado.

## Observações sobre Sail

O projeto já possui `laravel/sail` como dependência de desenvolvimento. Ainda assim, para este projeto a SPEC propõe Docker Compose próprio porque:

- O usuário pediu containers explícitos para PHP-FPM, Nginx, PostgreSQL, Redis e worker.
- Sail pode ser usado como referência, mas não precisa ditar a estrutura.
- A imagem customizada permite alinhar PHP 8.4 e extensões necessárias.

