# Valorant AI Coach - SPEC Index

Este diretório contém a especificação técnica inicial do backend do projeto **Valorant AI Coach**.

O objetivo desta etapa é documentar decisões de arquitetura, módulos, entidades, integrações e plano de implementação antes de iniciar qualquer funcionalidade.

## Ordem de leitura

1. [00 - Escopo e decisões iniciais](00-scope-and-decisions.md)
2. [01 - Arquitetura backend](01-backend-architecture.md)
3. [02 - Modelagem de dados](02-data-model.md)
4. [03 - HenrikDev, IA, cache e filas](03-integrations-cache-queues-ai.md)
5. [04 - Ambiente Docker](04-docker-development-environment.md)
6. [05 - Testes, confiabilidade e observabilidade](05-testing-reliability-observability.md)
7. [06 - Roadmap de implementação](06-implementation-roadmap.md)

## Principio guia

O backend deve ser simples o suficiente para evoluir rapido, mas organizado o bastante para suportar coleta externa, processamento assíncrono, persistência de snapshots e geração de análises por IA sem acoplar essas responsabilidades aos controllers.

