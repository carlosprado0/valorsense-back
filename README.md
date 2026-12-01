# ValorSense backend

API Laravel 12 para o Valorant AI Coach. A aplicação coleta dados da HenrikDev em fila, persiste snapshots e gera relatórios de IA.

## Ambiente

Copie `.env.example` para `.env`, configure as chaves e gere `APP_KEY`. Com Docker e acesso ao Packagist:

```sh
docker compose build
docker compose run --rm --no-deps app composer install
docker compose run --rm --no-deps app php artisan key:generate
docker compose up -d postgres redis
docker compose run --rm app php artisan migrate
docker compose up -d
```

Por padrão, os containers PHP usam UID/GID 1000; se necessário, defina `APP_UID` e `APP_GID` no `.env` com os valores de `id -u` e `id -g`.

A API ficará disponível em `http://localhost:8080` e o healthcheck em `/up`. Não envie chaves ao frontend. Consulte [a especificação](documentation-back/valorant-ai-coach/README.md) para o roadmap e as decisões do projeto.

## API

- `POST /api/analyses`: corpo JSON com `riot_id` (ex.: `Player#BR1`), `platform` (`pc` ou `console`) e `consent: true`. Retorna 202 com o ID ou 200 ao reutilizar análise em andamento.
- `GET /api/analyses/{id}`: consulta o estado, o snapshot quando a coleta termina e o relatório quando a IA conclui.
- `POST /api/analyses/{id}/retry-coach`: tenta gerar apenas o texto do coach de uma análise que falhou após salvar o snapshot, sem coletar as partidas novamente.
- `GET /api/players/lookup?riotId=Player%23BR1`, `GET /api/players/{id}` e `GET /api/players/{id}/analyses`: consultam dados persistidos.

Configure `HENRIK_API_KEY`, `GEMINI_API_KEY` e `GEMINI_MODEL` em `.env`. O worker usa a fila `analysis`; o scheduler remove diariamente respostas expiradas e registros de requisições com mais de 90 dias (`HENRIK_LOG_RETENTION_DAYS`). A coleta pagina as partidas competitivas disponíveis da temporada atual por plataforma, com limite de segurança de 500 partidas. A temporada é identificada pelas datas em valorant-api.com; a HenrikDev pode retornar histórico incompleto. O relatório registra a amostra, calcula métricas da temporada e das últimas 10 partidas, e informa dados ausentes. `HENRIK_REQUESTS_PER_MINUTE` limita chamadas locais; o custo da HenrikDev também inclui requisições à Riot. Consulte a quota da chave, inclusive janelas e headers do provedor, antes do uso.

## Testes

Os testes usam PostgreSQL, Redis e fakes HTTP. Crie antes um banco separado chamado `valorsense_test`, pois a suíte executa migrations e limpa seus dados. O Redis de teste usa o banco 9, que também é limpo. Execute `docker compose run --rm app vendor/bin/phpunit`.

O limite anunciado pela HenrikDev pode incluir chamadas adicionais à Riot, cujo custo não é conhecido antes da resposta. O cliente serializa chamadas, usa um teto local conservador e respeita os headers recebidos e respostas 429; ajuste a configuração à quota da chave e monitore o uso.

A integração de IA usa a API Gemini. Configure `GEMINI_MODEL` com um modelo habilitado para sua chave e verifique se seu projeto usa a faixa gratuita antes de efetuar chamadas.

O acompanhamento de `GET /api/analyses/{id}` inclui `progress_stage` e `progress_matches`. A barra representa etapas concluídas, não uma previsão de tempo. O endpoint retorna também o `snapshot` associado ao relatório, preservando a referência histórica.

A coleta registra um checkpoint por página para retomar após falhas sem recomeçar do zero. Ela repete a última página como margem contra mudanças no histórico, mas não garante cobertura completa se a lista mudar. Após a coleta, as estatísticas ficam disponíveis mesmo que o Gemini esteja indisponível; o coach faz até três tentativas automáticas e pode ser solicitado novamente.
