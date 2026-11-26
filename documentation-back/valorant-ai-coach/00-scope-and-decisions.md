# 00 - Escopo e decisões iniciais

## Objetivo

O **Valorant AI Coach** recebe uma Riot ID (`gameName#tagLine`), coleta dados do jogador com a [HenrikDev API](https://docs.henrikdev.xyz), normaliza uma amostra de partidas e MMR e gera uma análise de IA. Obter o consentimento do jogador para uso de seus dados e verificar as condições do provedor para o projeto antes de disponibilizá-lo: a API é não oficial e impõe restrições a serviços analíticos e projetos de grande escala.

## Premissas e escopo

- Laravel 12, PHP 8.4, PostgreSQL, Redis e jobs assíncronos; a versão do PHP no `composer.json` deve ser alinhada numa fase futura.
- Esta etapa é apenas documentação: não implementar endpoints, migrations, integrações, interface ou Docker.
- A chave `HENRIK_API_KEY` fica no `.env` do backend e é enviada no header `Authorization`; nunca no frontend, repositório ou logs.
- Riot ID é a entrada, não o identificador estável: Account resolve `puuid` e região. Mudanças de nome devem atualizar o mesmo jogador. Se região não estiver disponível, não presumir `br`; sinalizar e resolver antes das chamadas que a exigem. A plataforma também deve ser conhecida (por exemplo `pc`), pois é parâmetro dos endpoints aplicáveis.

## Endpoints HenrikDev

Base: `https://api.henrikdev.xyz`. Consultar o [Account v1](https://docs.henrikdev.xyz/api-reference/valorant/get-account-v1) e o [contrato oficial](https://docs.henrikdev.xyz) para parâmetros e disponibilidade antes da implementação. Codificar componentes de caminho individualmente.

| Operação | Versão | Uso |
| --- | --- | --- |
| Account | v1 | Riot ID → PUUID, região e metadados disponíveis. |
| MMR | v3 | Rank e MMR atuais por região e plataforma; guardar snapshot temporal. |
| MMR history | v2 | Histórico de alterações de MMR disponíveis por região e plataforma. |
| Matches | v4 | Listar partidas disponíveis por jogador, região e plataforma, com filtros e paginação suportados. |
| Match details | v4 | Consultar detalhes por região e ID da partida quando necessários. |

A lista e o detalhe podem conter dados sobrepostos; verificar o contrato e buscar detalhe apenas quando faltarem dados necessários. Não presumir que os endpoints oferecem agregados de temporada, percentis, heatmap ou estatísticas de grupo: calcular apenas métricas sustentadas pela amostra, registrar período e tamanho, e representar dados indisponíveis como ausentes. Não inventar valores ou conclusões para a IA. Catálogos estáticos não fazem parte destes cinco endpoints; selecionar e documentar outra fonte antes de depender deles.

## Decisões

1. Executar coleta e IA em fila; a API retorna o identificador da análise.
2. Persistir identidade, snapshots de MMR, partidas e payloads brutos necessários em PostgreSQL para histórico e reprocessamento; normalizar os dados usados pelo produto.
3. Usar Redis para cache temporário, locks e controle compartilhado de requisições; relatórios são persistidos. TTL e falhas seguem [03](03-integrations-cache-queues-ai.md).
4. Usar Eloquent inicialmente, sem repositories prematuros. Services, DTOs, Actions e Jobs isolam integração, normalização e orquestração.
