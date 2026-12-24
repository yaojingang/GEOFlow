# GEOFlow 3.3.1

> Languages: [简体中文](../../README.md) | [English](README_en.md) | [日本語](README_ja.md) | [Español](README_es.md) | [Русский](README_ru.md) | [Português (BR)](README_pt_BR.md)

## GEOFlow em 60 segundos

Veja como o GEOFlow conecta conhecimento confiável, criação de conteúdo com IA, controle de qualidade, revisão humana e publicação em vários sites em um único fluxo de trabalho.

https://github.com/user-attachments/assets/8dbbf34e-e9c1-4139-977a-8e78394e34d9

*Vídeo de 60 segundos em chinês*

---

> Plataforma GEO de código aberto para operar sites empresariais

O GEOFlow conecta importação de conhecimento empresarial, artigos e tópicos com IA, seleção de imagens, controle de qualidade, revisão humana, distribuição multissite e análise de visibilidade em IA. Equipes de marca, crescimento e conteúdo podem operar sites corporativos, canais GEO, sites de referência ou plataformas internas, gerenciando fontes, versões de conteúdo, publicações e dados operacionais no mesmo painel.

[Início rápido](#início-rápido) · [Prévia da interface](#prévia-da-interface) · [Principais recursos](#principais-recursos-do-geoflow-331) · [Guia de implantação](../deployment/DEPLOYMENT.md) · [Histórico de alterações](../CHANGELOG_en.md) · [Site oficial](https://www.geoflow.me)

[![Source version](https://img.shields.io/badge/source-3.3.1-2563eb)](../../version.json)
[![Latest release](https://img.shields.io/github/v/release/yaojingang/GEOFlow?display_name=tag)](https://github.com/yaojingang/GEOFlow/releases/latest)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4)](https://www.php.net/)
[![CI](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml/badge.svg)](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml)
[![License](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)](../../LICENSE)
[![GitHub stars](https://img.shields.io/github/stars/yaojingang/GEOFlow?style=social)](https://github.com/yaojingang/GEOFlow/stargazers)

> **Status da versão:** A versão atual do código-fonte é a versão estável `3.3.1`. Consulte [`version.json`](../../version.json) para a versão exata e [GitHub Releases](https://github.com/yaojingang/GEOFlow/releases) para os pacotes e as instruções de atualização. A branch `main` continua recebendo mudanças; fixe uma tag de versão ou um commit revisado ao implantar.

---

## O problema que o GEOFlow resolve

Uma operação GEO empresarial precisa administrar conhecimento de marca, modelos, produção de conteúdo, revisão de qualidade, engenharia do site, distribuição e análise. Quando cada atividade fica em uma ferramenta, a relação entre as fontes, as decisões de revisão e o resultado publicado se perde.

O GEOFlow reúne esse fluxo em um único painel:

```mermaid
flowchart LR
    A[Conhecimento e materiais confiáveis] --> B[Produção de conteúdo com IA]
    B --> C[Controle de qualidade com IA]
    C --> D[Revisão humana]
    D --> E1[Site empresarial]
    D --> E2[Sites hospedados e canais]
    D --> E3[Publicação manual e Chrome]
    E1 --> F[Análise de tráfego e visibilidade em IA]
    E2 --> F
    E3 --> F
    F -. Aprendizado operacional .-> A
```

O sistema registra fontes de conhecimento, configuração de tarefas, chamadas de modelos, evidências de qualidade, liberações manuais, estado de publicação e logs dos canais.

---

## Prévia da interface

<table>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/01-ai-workspace-start.webp" alt="Área de ajuda ilustrada do GEOFlow Admin UI V3" /><br /><sub>Área de ajuda ilustrada</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/03-analytics-overview.webp" alt="Visão analítica do GEOFlow Admin UI V3" /><br /><sub>Visão analítica</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/05-task-list.webp" alt="Gestão de tarefas no GEOFlow Admin UI V3" /><br /><sub>Gestão de tarefas</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/10-article-quality.webp" alt="Inspeção de qualidade de artigos com IA no GEOFlow Admin UI V3" /><br /><sub>Qualidade de artigos com IA</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/19-hosted-sites.webp" alt="Sites de canal hospedados no GEOFlow Admin UI V3" /><br /><sub>Sites de canal hospedados</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/20-manual-publication.webp" alt="Área de publicação manual do GEOFlow Admin UI V3" /><br /><sub>Área de publicação manual</sub></td>
  </tr>
</table>

Essas telas anonimizadas fazem parte da ajuda incluída no 3.0 e cobrem assistência, tarefas, inspeção de qualidade, sites hospedados, publicação manual e análise.

---

## Principais recursos do GEOFlow 3.3.1

| Recurso | Fluxo atual |
|---------|-------------|
| Conhecimento e produção de conteúdo | Importa TXT, Markdown, DOCX, PDF e PPTX; gerencia conhecimento, títulos, palavras-chave, imagens, autores, prompts e modelos, com busca vetorial, seleção de imagens e testes de prompts em tempo real. |
| Controle de qualidade com IA | Verifica fontes, dados, citações, regras publicitárias e contexto; registra notas, posições no texto, sugestões e histórico, com otimização automática, aprovação por nota e revisão humana. |
| Tópicos e manutenção contínua | Organiza artigos existentes em tópicos com geração por IA, agrupamento, revisão, publicação e manutenção agendada; oferece cartões, guia de leitura e resumo cronológico. |
| Revisão e colaboração | Gerencia rascunhos, publicação, lixeira e exportações; os canais web de Toutiao, Sohu e NetEase criam tarefas manuais, recebidas pelo assistente do Chrome e concluídas com comprovantes. |
| Sites e distribuição multissite | Gera metadados SEO, Open Graph, Schema, arquivos de descoberta e URLs canônicas; oferece temas, vídeos curtos, sites hospedados, GEOFlow Agent, WordPress REST e APIs HTTP genéricas. |
| Links e recomendações | Gerencia links internos e externos verificados para o site principal e os sites próprios hospedados, com campanhas por categoria ou palavra-chave e métricas de saída, visibilidade e cliques. |
| Visibilidade em IA e operações | Analisa amostras de palavras-chave, tópicos, fontes, concorrentes, nuvens de palavras, tráfego e rastreadores; o Updater cuida de atualizações assinadas, backups completos, validação do ambiente e restauração. |
| Equipes e desenvolvedores | Admin UI V3 oferece seis idiomas, layout responsivo, PWA e ajuda ilustrada; API v1, CLI e Agent Skill fornecem operações de conteúdo disponíveis, rascunhos remotos de temas e prévias assinadas. |

### Atualizações recentes incluídas na versão 3.3.1

- Reforço de segurança: melhora o isolamento por projeto em subsites por cidade, tarefas e AI Butler, além da proteção de login, tokens, pacotes de sites de destino e implantação com um clique. A atualização é recomendada para todos os sites.
- Agendamento de tarefas: a publicação programada e a geração de artigos usam canais separados, a geração é limitada por vagas e a espera por limites do provedor não consome novas tentativas.
- Fluxo da inspeção à publicação: o editor mostra o progresso e o próximo passo, com liberações manuais por nível; somente superadministradores podem liberar artigos reprovados.
- RBAC em quatro níveis e gestão de projetos (SaaS V1): adiciona perfis de superadministrador, administrador, equipe e cliente, centro de projetos com alternador global, vínculo exclusivo de sites hospedados, criação rápida de clientes e isolamento por projeto em análises, leads, artigos, tarefas e tópicos.
- Subsites por cidade e modo somente rascunho: adiciona gestão e roteamento de subsites por cidade e modo de geração apenas de rascunhos em tarefas para revisão antes da publicação.
- Integração DeepSeek Harness Agent no AI Workspace: adiciona runtime Harness dedicado com comunicação assinada via HMAC, execução multi-turno de ferramentas, sessões persistentes, anexos e confirmação de ações protegidas.
- Compatibilidade universal de temas 3.x: pacotes de tema seguem usando `3.*` e permanecem compatíveis em toda a série 3.x; somente upgrades principais 4.0+ exigem readaptação.
- Controles do painel, estabilidade e segurança de dependências: padroniza espaçamento de seletores, corrige avisos de atualização, amplia o timeout de geração para 600 s, adiciona orçamento de raciocínio para GLM Preview e resolve avisos de segurança no Composer e npm (`dompurify`).

- Tópicos e tarefas de IA permitem agrupar, ordenar, criar em lote, revisar, publicar e manter artigos, com módulos na página inicial, navegação, links de retorno e entradas no Sitemap.
- O conjunto de links inclui verificação de importações, campanhas, controles por site, adaptação e reversão de temas e métricas de saída, visibilidade para leitores e cliques.
- Os testes de prompts em tempo real executam rascunhos não salvos com conhecimento e títulos selecionados, geram texto em streaming e permitem interromper a execução e localizar observações da IA no texto.
- Bases de conhecimento e conhecimento empresarial extraem texto de PDF e PPTX, além de TXT, Markdown e DOCX; documentos digitalizados ou compostos por imagens precisam de OCR prévio.
- A seleção de imagens usa notas e tags da biblioteca, respeita o limite da tarefa e recorre à inserção em intervalos quando o modelo não escolhe imagens.
- A publicação em Toutiao, Sohu e NetEase usa tarefas manuais, o assistente do Chrome e comprovantes de resultado; uma pessoa confirma a publicação final.
- A visibilidade em IA inclui classificação por tópicos, evidências de fontes e concorrentes, limpeza de nuvens de palavras e marcação de coletas bem-sucedidas nos últimos sete dias com nova coleta manual.
- A biblioteca de temas reúne destaques, temas próprios e arquivados e vídeos curtos validados; os pacotes são compatíveis por padrão com 3.x e verificam versões mínimas e dependências.
- As correções abrangem ações em lote, aprovação por nota da IA, publicação automática e embeddings multimodais da Volcengine, além de proxies de saída opcionais por host e atualizações de segurança.

Consulte [Links e testes de prompts](../operations/link-pool-and-prompt-test.md), [Importação de conhecimento](../knowledge-import.md), [Publicação assistida](../distribution/platform-web-assisted-publishing.md) e [Visibilidade em IA](../ai-visibility-operations.md). CLI e Skill mantêm suas próprias versões de prévia; o [escopo da gestão remota](../api/remote-management-preview.md) descreve os limites da publicação e reversão remotas de temas.

Consulte o [histórico em chinês](../CHANGELOG.md) e o [histórico em inglês](../CHANGELOG_en.md) para ver todas as alterações.

---

## Cenários de uso

| Cenário | Configuração recomendada | Principais recursos |
|---------|--------------------------|--------------------|
| Operação GEO de site empresarial | Produzir continuamente a partir de produtos, casos, perguntas frequentes, conhecimento do setor e regras de marca | Conhecimento empresarial, tarefas, qualidade, publicação no site, análise |
| Canal GEO em um site existente | Abrir um canal de informação, conhecimento ou soluções em um subdomínio ou caminho separado | Temas, categorias, SEO, agendamento, formulários de contato |
| Site de referência setorial | Manter conteúdo verificável sobre um setor, tema ou problema | RAG, revisão, saída preparada para citações, sitemap, `llms.txt` |
| Operação interna de conteúdo | Reduzir o peso do frontend público e centralizar produção e revisão das equipes | Materiais, API, CLI, publicação manual, permissões, auditoria |
| Operação multimarcas ou multissite | Administrar vários sites, categorias ou destinos em um painel | Sites hospedados, Agent, WordPress, APIs genéricas, logs de distribuição |

O GEOFlow foi projetado para equipes com materiais empresariais reais, responsáveis de revisão definidos e um plano contínuo de operação. A qualidade do conhecimento, o julgamento humano e a manutenção regular sustentam a confiança de usuários e sistemas de IA.

---

## Segurança e governança

| Área | Limite de projeto |
|------|-------------------|
| Qualidade do conteúdo | Evidências, versões de regras, notas, liberações manuais e expiração de resultados podem ser rastreadas. |
| Contas e permissões | Os acessos seguem permissões, ações sensíveis exigem superadministrador e as mudanças de estado mantêm histórico. |
| Operação no navegador | A extensão usa pareamento e Token com privilégio mínimo. Ela não armazena senhas, cookies ou credenciais OAuth de plataformas externas. |
| Requisições externas | Importação, distribuição, IA, referências de temas e verificações de atualização usam uma política que limita redes privadas, redirecionamentos e tamanho de resposta. |
| Atualização e recuperação | O Updater usa pacotes assinados, Unix socket local, validação, backups completos e pontos de restauração. Solicitações de alto risco exigem segundo fator. |
| Telemetria anônima | Vem desativada. Quando ativada, envia somente campos permitidos e exclui conteúdo, contas, e-mails, domínios, cookies e segredos. |

O [guia de implantação](../deployment/DEPLOYMENT.md) e as notas da versão escolhida definem os controles e o processo de atualização vigentes.

---

## Componentes e ambiente

| Componente | Versão ou estado atual do código | Descrição |
|------------|----------------------------------|-----------|
| GEOFlow Core | `3.3.1` | Aplicação Laravel, painel, frontend, API, filas e distribuição |
| GEOFlow CLI | `0.4.0-preview.2` | Incluído como `bin/geoflow`; compatível com macOS, Linux e WSL |
| Assistente do Chrome | `0.1.0` | Código e pacote em `browser-extension/` e `dist/browser-extension/` |
| GEOFlow Updater | Componente independente | Use uma versão assinada compatível com a versão alvo; consulte [geoflow-updater](https://github.com/yaojingang/geoflow-updater) |
| Agent de destino | Gerado por canal | Cria um pacote PHP configurado com página inicial, artigos, recursos, Schema, sitemap e `llms.txt` |

Requisitos:

| Componente | Requisito |
|------------|-----------|
| PHP | 8.3 ou superior; o Docker pode usar PHP 8.4 |
| Banco de dados | PostgreSQL; recomenda-se pgvector ou extensão compatível |
| Redis | Filas, cache e estado de execução |
| Node.js | Build do frontend; o CI usa Node.js 22 |
| Contêineres | Docker Compose; produção usa Nginx e php-fpm |

---

## Início rápido

### Docker para desenvolvimento e avaliação

```bash
git clone https://github.com/yaojingang/GEOFlow.git
cd GEOFlow
cp .env.example .env
docker compose build
docker compose up -d --remove-orphans
```

- Frontend: `http://localhost:18080`
- Painel: `http://localhost:18080/geo_admin/login`
- `APP_PORT` controla a porta e `ADMIN_BASE_PATH` controla o prefixo do painel.
- O serviço `init` executa as migrações e inicializa um banco vazio na primeira execução.

O [guia de implantação](../deployment/DEPLOYMENT.md) documenta a conta de desenvolvimento. Em produção, defina senha de administrador, HTTPS, cookies seguros e proxy reverso.

### Docker para produção

A produção usa `docker-compose.prod.yml` com Nginx e php-fpm. Prepare `.env.prod`, backups do banco, HTTPS, diretórios persistentes e supervisão de processos:

```bash
cp .env.prod.example .env.prod

docker compose --env-file .env.prod -f docker-compose.prod.yml build
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d postgres redis
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d init
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --wait ai-quality-deadlines-queue
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d app web queue ai-quality-queue ai-quality-backfill-queue ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue
```

Consulte [`docs/deployment/DEPLOYMENT.md`](../deployment/DEPLOYMENT.md) para produção, verificações de saúde, proxy reverso e recuperação.

### Atualização a partir do 2.x

Faça backup do banco, `.env`, uploads e `storage`. Interrompa os processos antigos e aguarde a conclusão antes de migrar, recompilar o frontend e reiniciar os serviços. Instalações iniciais do 2.x também precisam da verificação de imagens gerenciadas e da auditoria de segurança. Ative sites hospedados depois de configurar DNS e TLS curinga, proxies confiáveis e Nginx.

Instalações existentes devem seguir o [procedimento seguro de interrupção e migração](../deployment/DEPLOYMENT.md). Evite reconstruir contêineres imediatamente após `git pull`. Os comandos exatos e a compatibilidade seguem a versão escolhida no GitHub Releases.

---

## Acesso para desenvolvedores

### GEOFlow CLI

O `bin/geoflow` gerencia catálogos, tarefas, execuções, materiais e artigos pela API v1. Oferece configuração segura, login, arquivos JSON ou stdin, confirmação de exclusão e erros estruturados.

[Guia CLI em chinês](../GEOFLOW_CLI.md) | [Guia CLI em inglês](../GEOFLOW_CLI_en.md)

### GEOFlow Agent Skill

O repositório inclui o [GEOFlow Agent Skill](../../.agents/skills/geoflow/) para desenvolvimento Laravel, operações do painel, frontend público, pacotes de temas, sites de canal e migrações legadas. Ferramentas compatíveis podem descobri-lo no repositório, e usuários do Codex podem chamá-lo com `$geoflow`.

Consulte o [README do Skill](../../.agents/skills/geoflow/README.md) para instalação e restauração.

### Desenvolvimento e testes

```bash
composer install
npm ci
npm run build
composer test
npm run test:analytics
vendor/bin/pint --test
```

Leia o [guia de contribuição](../../CONTRIBUTING.md) antes de enviar alterações.

---

## Licença de código aberto e licença comercial

A versão atual do GEOFlow é publicada sob a [GNU Affero General Public License v3.0](../../LICENSE). Versões publicadas anteriormente sob Apache-2.0 mantêm a licença original; o texto histórico está em [`docs/licenses/Apache-2.0.txt`](../licenses/Apache-2.0.txt).

**Pessoas e empresas podem usar a edição de código aberto do GEOFlow sem pagar pela licença, inclusive para fins comerciais.** Os cenários abaixo dispensam uma licença comercial adicional do GEOFlow quando os termos da AGPL-3.0 são cumpridos. O uso interno em uma empresa, a prestação de serviços a clientes e a cobrança por esses serviços, por si só, não exigem a compra de uma licença comercial.

| Cenário de uso | Condições de licença |
|----------------|----------------------|
| Aprendizado pessoal, pesquisa, ensino, avaliação e testes | Uso, implantação e modificação gratuitos |
| Gestão interna de conhecimento, produção de conteúdo, inspeção de qualidade com IA e colaboração em equipe | Implantação gratuita para funcionários, inclusive em empresas com fins lucrativos |
| Operação de site corporativo, site de marca, subcanal GEO ou site de referência setorial próprio | Uso gratuito, inclusive em operações comerciais |
| Agências, estúdios ou consultorias que produzem conteúdo ou gerenciam operações de conteúdo para clientes | Uso gratuito; é permitido cobrar pela produção de conteúdo, consultoria e serviços de operação |
| Prestação de serviços de implantação, treinamento, manutenção ou desenvolvimento sob medida para clientes | Uso gratuito e possibilidade de cobrar pelos serviços; a entrega de cópias do software deve cumprir as obrigações aplicáveis da AGPL quanto à distribuição e ao fornecimento do código-fonte |
| Oferta de hospedagem ou serviços on-line (SaaS) com base no GEOFlow | Uso gratuito e possibilidade de cobrar pelos serviços; versões modificadas oferecidas pela rede devem disponibilizar aos usuários que interagem com elas uma forma gratuita de obter o código-fonte correspondente completo |
| Desenvolvimento sob medida, redistribuição e personalização de marca ou entrega OEM em conformidade com a AGPL | Uso gratuito; preserve os avisos exigidos e cumpra as obrigações aplicáveis de manter a mesma licença e fornecer o código-fonte. Os direitos de marca devem ser avaliados separadamente. |
| Necessidade de exceção às obrigações de código-fonte ou a outras condições da AGPL, como soluções de marca branca, OEM ou integrações proprietárias que exijam manter o código fechado quando essas obrigações forem aplicáveis | Solicite uma licença comercial separada ao titular dos direitos e use o software conforme o acordo assinado |

Antes de usar o GEOFlow:

- **O uso interno em empresas também está sujeito às condições aplicáveis.** Se os funcionários interagem pela rede com uma versão modificada do GEOFlow, a seção 13 da AGPL exige oferecer, de forma destacada, um meio gratuito de obter o código-fonte correspondente completo. A mesma exigência vale para serviços de rede modificados oferecidos a usuários externos. Quem deve receber a oferta do código depende da forma de uso e distribuição; a licença não exige sua publicação em um repositório público do GitHub, e os destinatários mantêm os direitos de redistribuição previstos na licença.
- **Dados de negócio e código-fonte são avaliados separadamente.** Materiais independentes da base de conhecimento, dados de clientes e artigos gerados geralmente não precisam ser divulgados sob a AGPL apenas pelo uso do GEOFlow. Se a saída contiver código do programa ou outras obras abrangidas pela licença, a avaliação depende do conteúdo.
- **Gratuito refere-se à licença do software.** Servidores, domínios, chamadas a APIs de modelos, serviços de terceiros e suporte técnico contratado separadamente ficam por conta do usuário.

Estes exemplos explicam a licença existente e não acrescentam exceções. Os direitos e as obrigações aplicáveis são definidos em [LICENSE](../../LICENSE); consulte a [seção 13 da AGPL](https://www.gnu.org/licenses/agpl-3.0.html#section13) e a [explicação do GNU sobre a saída dos programas](https://www.gnu.org/licenses/gpl-faq.en.html#WhatCaseIsOutputGPL). Recomenda-se uma avaliação jurídica prévia para integrações proprietárias complexas ou entregas que envolvam várias entidades.

Inicie uma consulta comercial por um [GitHub Issue](https://github.com/yaojingang/GEOFlow/issues/new). Issues são públicos, então não inclua contratos, preços, dados de clientes ou informações confidenciais. Após o contato inicial, a conversa pode seguir por um canal privado. O texto da licença e qualquer acordo assinado definem as obrigações aplicáveis.

Colaboradores externos mantêm os direitos autorais sobre suas contribuições e devem aceitar o [GEOFlow Contributor License Agreement v1.0](../../CLA.md) antes do merge. O CLA permite manter a edição AGPL e oferecer licenças comerciais separadas.

### Telemetria anônima

A telemetria anônima vem desativada. Quando o responsável pela implantação a ativa e configura um endpoint HTTPS, uma página autenticada do painel envia no máximo um evento de atividade por dia. Os dados se limitam a um ID aleatório da instância, um resumo irreversível do administrador, a versão do GEOFlow e o tipo de evento.

```dotenv
GEOFLOW_TELEMETRY_ENABLED=false
```

Não são enviados domínios, caminhos, contas, e-mails, artigos, cookies, `APP_KEY` ou segredos empresariais. Nenhuma requisição é feita quando o endpoint está vazio.

---

## Outros idiomas

- [简体中文 README](../../README.md)
- [English README](README_en.md)
- [日本語 README](README_ja.md)
- [Español README](README_es.md)
- [Русский README](README_ru.md)

---

## Histórico de estrelas

[![Star History Chart](https://star-history.dera.page/svg?repos=yaojingang/GEOFlow&type=Date)](https://star-history.dera.page/#yaojingang/GEOFlow&Date)
