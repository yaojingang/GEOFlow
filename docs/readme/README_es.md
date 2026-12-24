# GEOFlow 3.3.1

> Languages: [简体中文](../../README.md) | [English](README_en.md) | [日本語](README_ja.md) | [Español](README_es.md) | [Русский](README_ru.md) | [Português (BR)](README_pt_BR.md)

## GEOFlow en 60 segundos

Descubre cómo GEOFlow conecta conocimiento fiable, creación de contenido con IA, controles de calidad, revisión humana y publicación en varios sitios en un solo flujo de trabajo.

https://github.com/user-attachments/assets/8dbbf34e-e9c1-4139-977a-8e78394e34d9

*Vídeo de 60 segundos en chino*

---

> Plataforma GEO de código abierto para operar sitios web empresariales

GEOFlow conecta la importación de conocimiento empresarial, la creación de artículos y temas con IA, la selección de imágenes, los controles de calidad, la revisión humana, la distribución multisitio y el análisis de visibilidad en IA. Los equipos de marca, crecimiento y contenido pueden gestionar sitios corporativos, canales GEO, sitios especializados o plataformas internas, con fuentes, versiones de contenido, publicaciones y datos operativos en un mismo panel.

[Inicio rápido](#inicio-rápido) · [Vista de la interfaz](#vista-de-la-interfaz) · [Funciones principales](#funciones-principales-de-geoflow-331) · [Guía de despliegue](../deployment/DEPLOYMENT.md) · [Historial de cambios](../CHANGELOG_en.md) · [Sitio web](https://www.geoflow.me)

[![Source version](https://img.shields.io/badge/source-3.3.1-2563eb)](../../version.json)
[![Latest release](https://img.shields.io/github/v/release/yaojingang/GEOFlow?display_name=tag)](https://github.com/yaojingang/GEOFlow/releases/latest)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4)](https://www.php.net/)
[![CI](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml/badge.svg)](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml)
[![License](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)](../../LICENSE)
[![GitHub stars](https://img.shields.io/github/stars/yaojingang/GEOFlow?style=social)](https://github.com/yaojingang/GEOFlow/stargazers)

> **Estado de la versión:** La versión actual del código fuente es la versión estable `3.3.1`. Consulta [`version.json`](../../version.json) para ver la versión exacta y [GitHub Releases](https://github.com/yaojingang/GEOFlow/releases) para los paquetes y las instrucciones de actualización. La rama `main` sigue recibiendo cambios; fija una etiqueta de versión o un commit revisado al desplegar.

---

## Qué problema resuelve GEOFlow

Un programa GEO empresarial necesita gestionar conocimiento de marca, modelos, producción de contenido, control de calidad, ingeniería web, distribución y análisis. Cuando cada trabajo se realiza en una herramienta distinta, se pierde la relación entre las fuentes, las decisiones de revisión y los resultados publicados.

GEOFlow reúne el flujo operativo en un solo panel de administración:

```mermaid
flowchart LR
    A[Conocimiento y recursos fiables] --> B[Producción de contenido con IA]
    B --> C[Control de calidad con IA]
    C --> D[Revisión humana]
    D --> E1[Sitio web empresarial]
    D --> E2[Sitios alojados y canales]
    D --> E3[Publicación manual y Chrome]
    E1 --> F[Analítica de tráfico y visibilidad en IA]
    E2 --> F
    E3 --> F
    F -. Aprendizaje operativo .-> A
```

El sistema conserva las fuentes de conocimiento, la configuración de tareas, las llamadas a modelos, las pruebas de calidad, las autorizaciones manuales, el estado de publicación y los registros de cada canal.

---

## Vista de la interfaz

<table>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/01-ai-workspace-start.webp" alt="Área de ayuda ilustrada de GEOFlow Admin UI V3" /><br /><sub>Área de ayuda ilustrada</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/03-analytics-overview.webp" alt="Resumen analítico de GEOFlow Admin UI V3" /><br /><sub>Resumen analítico</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/05-task-list.webp" alt="Gestión de tareas en GEOFlow Admin UI V3" /><br /><sub>Gestión de tareas</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/10-article-quality.webp" alt="Control de calidad de artículos con IA en GEOFlow Admin UI V3" /><br /><sub>Control de calidad con IA</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/19-hosted-sites.webp" alt="Sitios de canal alojados en GEOFlow Admin UI V3" /><br /><sub>Sitios de canal alojados</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/20-manual-publication.webp" alt="Área de publicación manual de GEOFlow Admin UI V3" /><br /><sub>Área de publicación manual</sub></td>
  </tr>
</table>

Estas pantallas anonimizadas forman parte de la ayuda incluida en 3.0 y cubren asistencia, tareas, control de calidad, sitios alojados, publicación manual y analítica.

---

## Funciones principales de GEOFlow 3.3.1

| Función | Flujo actual |
|---------|--------------|
| Conocimiento y producción de contenido | Importa TXT, Markdown, DOCX, PDF y PPTX; gestiona conocimiento, títulos, palabras clave, imágenes, autores, prompts y modelos, con búsqueda vectorial, selección de imágenes y pruebas de prompts en vivo. |
| Controles de calidad con IA | Revisa fuentes, datos, citas, reglas publicitarias y contexto; guarda puntuaciones, ubicaciones, sugerencias e historial, con optimización automática, aprobación por puntuación y revisión humana. |
| Temas y mantenimiento continuo | Agrupa artículos existentes en temas con generación por IA, revisión, publicación y mantenimiento programado; ofrece diseños de tarjetas, guía de lectura y resumen cronológico. |
| Revisión y colaboración | Gestiona borradores, publicaciones, papelera y exportaciones; los canales web de Toutiao, Sohu y NetEase crean tareas manuales que se reciben y justifican mediante el asistente de Chrome. |
| Sitios y distribución multisitio | Genera metadatos SEO, Open Graph, Schema, archivos de descubrimiento y URL canónicas; admite temas, vídeos cortos, sitios alojados, GEOFlow Agent, WordPress REST y API HTTP genéricas. |
| Enlaces y recomendaciones | Gestiona enlaces internos y externos verificados para el sitio principal y los sitios alojados propios, con campañas por categoría o palabra clave y métricas de salida, visibilidad y clics. |
| Visibilidad en IA y operaciones | Analiza muestras de palabras clave, temas, fuentes, competidores, nubes de palabras, tráfico y rastreadores; Updater gestiona actualizaciones firmadas, copias completas, validación del entorno y restauración. |
| Equipos y desarrolladores | Admin UI V3 ofrece seis idiomas, diseño adaptable, PWA y ayuda ilustrada; API v1, CLI y Agent Skill permiten automatizar las operaciones de contenido disponibles, editar borradores de temas visuales y obtener vistas previas firmadas. |

### Actualizaciones recientes incluidas en 3.3.1

- Refuerzo de seguridad: mejora el aislamiento por proyecto en subsitios por ciudad, tareas y AI Butler, y protege mejor el inicio de sesión, los tokens, los paquetes de sitios de destino y el despliegue con un clic. Se recomienda actualizar todos los sitios.
- Programación de tareas: la publicación programada y la generación de artículos usan canales separados, la generación se limita por cupos y los límites del proveedor se esperan sin gastar reintentos.
- Flujo de inspección a publicación: el editor muestra el progreso y el siguiente paso, con autorizaciones manuales por nivel; solo un superadministrador puede autorizar artículos rechazados.
- Control de acceso en cuatro niveles y gestión de proyectos (SaaS V1): añade roles de superadministrador, administrador, personal y cliente, centro de proyectos con selector global, vinculación exclusiva de sitios alojados, creación rápida de clientes y aislamiento por proyecto en analítica, leads, artículos, tareas y temas.
- Subsitios por ciudad y tareas en modo solo borrador: incorpora gestión y enrutamiento por ciudad, así como generación de tareas únicamente como borrador antes de la revisión editorial.
- Integración de DeepSeek Harness Agent en AI Workspace: añade un entorno Harness dedicado con comunicación firmada por HMAC, ejecución de herramientas en varios turnos, sesiones persistentes, adjuntos y confirmación de acciones protegidas.
- Compatibilidad universal de temas 3.x: los paquetes de temas mantienen el rango `3.*` y permiten subir paquetes 3.x en toda la serie 3.x; solo los cambios mayores 4.0+ requieren readaptación.
- Controles del panel, estabilidad y seguridad de dependencias: unifica los selectores del panel, corrige avisos de actualización, amplía a 600 s el tiempo de espera de generación, añade presupuesto de razonamiento para GLM Preview y resuelve avisos de seguridad en Composer y npm (`dompurify`).

- Los temas y sus tareas de IA permiten agrupar, ordenar, crear por lotes, revisar, publicar y mantener artículos, con módulos de portada, navegación, enlaces de retorno y entradas en Sitemap.
- El conjunto de enlaces añade comprobación de importaciones, campañas, controles por sitio, adaptación y reversión de temas visuales, y métricas de salida, visibilidad y clics.
- Las pruebas de prompts en vivo ejecutan borradores sin guardar con conocimiento y títulos seleccionados, generan texto en streaming y permiten detener la ejecución y localizar observaciones de IA.
- Las bases de conocimiento y el conocimiento empresarial extraen texto de PDF y PPTX, además de TXT, Markdown y DOCX; los documentos escaneados o formados por imágenes requieren OCR previo.
- La selección de imágenes usa notas y etiquetas de la biblioteca, respeta el límite de la tarea y recurre a la inserción por intervalos cuando el modelo no elige imágenes.
- Toutiao, Sohu y NetEase se publican mediante tareas manuales, el asistente de Chrome y comprobantes; la publicación final la confirma una persona.
- La visibilidad en IA incorpora clasificación por temas, pruebas de fuentes y competidores, limpieza de nubes de palabras y marcas de muestreo correcto de los últimos siete días con repetición manual.
- La biblioteca de temas visuales añade secciones de destacados, propios y archivados y vídeos cortos validados; los paquetes son compatibles por defecto con 3.x y comprueban versiones mínimas y dependencias.
- Las correcciones cubren acciones masivas, aprobación por puntuación, publicación automática, embeddings multimodales de Volcengine, proxies de salida opcionales por host y actualizaciones de seguridad.

Consulta [Enlaces y pruebas de prompts](../operations/link-pool-and-prompt-test.md), [Importación de conocimiento](../knowledge-import.md), [Publicación asistida](../distribution/platform-web-assisted-publishing.md) y [Visibilidad en IA](../ai-visibility-operations.md). CLI y Skill mantienen sus propias versiones preliminares; el [alcance de la gestión remota](../api/remote-management-preview.md) describe los límites de publicación y reversión de temas visuales.

Consulta el [historial en chino](../CHANGELOG.md) y el [historial en inglés](../CHANGELOG_en.md) para ver todos los cambios.

---

## Casos de uso

| Caso | Configuración recomendada | Funciones principales |
|------|---------------------------|-----------------------|
| Operación GEO de un sitio empresarial | Publicar de forma continua a partir de productos, casos, preguntas frecuentes, conocimiento sectorial y reglas de marca | Conocimiento empresarial, tareas, calidad, publicación web, analítica |
| Canal GEO dentro de un sitio existente | Abrir un canal de información, conocimiento o soluciones en un subdominio o ruta separada | Temas, categorías, SEO, programación, formularios de contacto |
| Sitio especializado | Mantener contenido verificable sobre un sector, tema o problema | RAG, revisión, salida preparada para citas, sitemap, `llms.txt` |
| Operaciones internas de contenido | Dar menos peso al frontend público y centralizar la producción y revisión de marca, crecimiento y contenido | Recursos, API, CLI, publicación manual, permisos, auditoría |
| Operación multimarcas o multisitio | Gestionar varios sitios, categorías o destinos desde un solo panel | Sitios alojados, Agent, WordPress, API genéricas, registros de distribución |

GEOFlow está pensado para equipos con materiales empresariales reales, responsables de revisión definidos y un plan de operación continuo. La calidad del conocimiento, el criterio humano y el mantenimiento regular sostienen la confianza de usuarios y sistemas de IA.

---

## Seguridad y gobernanza

| Área | Límite de diseño |
|------|------------------|
| Calidad del contenido | Se pueden rastrear las pruebas, versiones de reglas, puntuaciones, autorizaciones manuales y caducidad de resultados. |
| Cuentas y permisos | Los accesos respetan permisos, las operaciones sensibles requieren un superadministrador y los cambios de estado conservan historial. |
| Operación en el navegador | La extensión usa emparejamiento y un Token con privilegios mínimos. No guarda contraseñas, cookies ni credenciales OAuth de plataformas externas. |
| Solicitudes salientes | La importación, distribución, IA, referencias de temas y comprobaciones de actualización comparten una política que limita redes privadas, redirecciones y tamaño de respuesta. |
| Actualización y recuperación | El Updater usa paquetes firmados, Unix socket local, validación, copias completas y puntos de restauración. Las solicitudes de alto riesgo requieren un segundo factor. |
| Telemetría anónima | Está desactivada de forma predeterminada. Al activarla solo envía campos autorizados y excluye contenido, cuentas, correos, dominios, cookies y secretos. |

La [guía de despliegue](../deployment/DEPLOYMENT.md) y las notas de la versión seleccionada definen los controles y el procedimiento de actualización vigentes.

---

## Componentes y entorno

| Componente | Versión o estado actual del código | Descripción |
|------------|------------------------------------|-------------|
| GEOFlow Core | `3.3.1` | Aplicación Laravel, panel, frontend, API, colas y distribución |
| GEOFlow CLI | `0.4.0-preview.2` | Incluido como `bin/geoflow`; compatible con macOS, Linux y WSL |
| Asistente de Chrome | `0.1.0` | Código y paquete en `browser-extension/` y `dist/browser-extension/` |
| GEOFlow Updater | Componente independiente | Usa una versión firmada compatible con la versión objetivo; consulta [geoflow-updater](https://github.com/yaojingang/geoflow-updater) |
| Agent de destino | Generado por canal | Crea un paquete PHP configurado con portada, artículos, recursos, Schema, sitemap y `llms.txt` |

Requisitos:

| Componente | Requisito |
|------------|-----------|
| PHP | 8.3 o posterior; Docker puede usar PHP 8.4 |
| Base de datos | PostgreSQL; se recomienda pgvector o una extensión compatible |
| Redis | Colas, caché y estado de ejecución |
| Node.js | Compilación del frontend; CI usa Node.js 22 |
| Contenedores | Docker Compose; producción usa Nginx y php-fpm |

---

## Inicio rápido

### Docker para desarrollo y evaluación

```bash
git clone https://github.com/yaojingang/GEOFlow.git
cd GEOFlow
cp .env.example .env
docker compose build
docker compose up -d --remove-orphans
```

- Frontend: `http://localhost:18080`
- Panel: `http://localhost:18080/geo_admin/login`
- `APP_PORT` controla el puerto y `ADMIN_BASE_PATH` el prefijo del panel.
- El servicio `init` ejecuta las migraciones e inicializa una base de datos vacía en el primer arranque.

La [guía de despliegue](../deployment/DEPLOYMENT.md) documenta la cuenta de desarrollo. En producción configura una contraseña de administrador, HTTPS, cookies seguras y el proxy inverso.

### Docker para producción

Producción usa `docker-compose.prod.yml` con Nginx y php-fpm. Prepara `.env.prod`, copias de la base de datos, HTTPS, directorios persistentes y supervisión de procesos:

```bash
cp .env.prod.example .env.prod

docker compose --env-file .env.prod -f docker-compose.prod.yml build
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d postgres redis
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d init
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --wait ai-quality-deadlines-queue
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d app web queue ai-quality-queue ai-quality-backfill-queue ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue
```

Consulta [`docs/deployment/DEPLOYMENT.md`](../deployment/DEPLOYMENT.md) para producción, comprobaciones de salud, proxy inverso y recuperación.

### Actualización desde 2.x

Haz una copia de la base de datos, `.env`, archivos subidos y `storage`. Detén los procesos antiguos y deja que terminen antes de migrar, recompilar el frontend y reiniciar servicios. Las primeras versiones 2.x también necesitan la comprobación de imágenes administradas y la auditoría de seguridad. Activa los sitios alojados después de configurar DNS y TLS comodín, proxies de confianza y Nginx.

Las instalaciones existentes deben seguir el [procedimiento seguro de parada y migración](../deployment/DEPLOYMENT.md). Evita reconstruir contenedores inmediatamente después de `git pull`. Los comandos exactos y la compatibilidad siguen la versión elegida en GitHub Releases.

---

## Acceso para desarrolladores

### GEOFlow CLI

`bin/geoflow` gestiona catálogos, tareas, ejecuciones, materiales y artículos mediante API v1. Admite configuración segura, inicio de sesión, archivos JSON o stdin, confirmación de borrado y errores estructurados.

[Guía CLI en chino](../GEOFLOW_CLI.md) | [Guía CLI en inglés](../GEOFLOW_CLI_en.md)

### GEOFlow Agent Skill

El repositorio incluye [GEOFlow Agent Skill](../../.agents/skills/geoflow/) para desarrollo Laravel, operaciones del panel, frontend público, paquetes de temas, sitios de canal y migraciones antiguas. Las herramientas compatibles pueden descubrirlo en el repositorio y Codex permite invocarlo con `$geoflow`.

Consulta el [README del Skill](../../.agents/skills/geoflow/README.md) para instalarlo o restaurarlo.

### Desarrollo y pruebas

```bash
composer install
npm ci
npm run build
composer test
npm run test:analytics
vendor/bin/pint --test
```

Lee la [guía de contribución](../../CONTRIBUTING.md) antes de enviar cambios.

---

## Licencia abierta y licencia comercial

La versión actual de GEOFlow se publica bajo la [GNU Affero General Public License v3.0](../../LICENSE). Las versiones publicadas previamente con Apache-2.0 conservan esa licencia; el texto histórico está en [`docs/licenses/Apache-2.0.txt`](../licenses/Apache-2.0.txt).

**Las personas y las empresas pueden utilizar la edición de código abierto de GEOFlow sin pagar una licencia, también con fines comerciales.** Los siguientes casos no requieren una licencia comercial adicional de GEOFlow si se cumple AGPL-3.0. El uso interno en una empresa, la prestación de servicios a clientes y el cobro por esos servicios no exigen por sí solos comprar una licencia comercial.

| Caso de uso | Condiciones de licencia |
|-------------|-------------------------|
| Aprendizaje personal, investigación, enseñanza, evaluación y pruebas | Uso, despliegue y modificación gratuitos |
| Gestión interna del conocimiento, producción de contenido, control de calidad con IA y colaboración en equipo | Despliegue gratuito para empleados, también en empresas con fines de lucro |
| Gestión de un sitio corporativo, de marca, un subcanal GEO o un sitio de referencia sectorial propio | Uso gratuito, incluida la actividad comercial |
| Agencias, estudios o consultoras que producen contenido o gestionan su publicación para clientes | Uso gratuito; se puede cobrar por la producción de contenido, la consultoría y la gestión operativa |
| Servicios de despliegue, formación, mantenimiento o desarrollo a medida para clientes | Uso gratuito y posibilidad de cobrar por los servicios; al entregar copias del software deben cumplirse las obligaciones aplicables de distribución y código fuente de AGPL |
| Servicios de alojamiento o servicios en línea (SaaS) basados en GEOFlow | Uso gratuito y posibilidad de cobrar por los servicios; las versiones modificadas que se ofrecen por una red deben dar a los usuarios que interactúan con ellas acceso gratuito al código fuente correspondiente completo |
| Desarrollo a medida, redistribución y personalización de marca o entregas OEM que cumplan AGPL | Uso gratuito; deben conservarse los avisos exigidos y cumplirse las obligaciones aplicables de mantener la misma licencia y proporcionar el código fuente. Los derechos de marca se evalúan por separado. |
| Necesidad de una excepción a las obligaciones de código fuente u otras condiciones de AGPL, como soluciones de marca blanca, OEM o integraciones propietarias que requieran mantener el código cerrado cuando esas obligaciones sean aplicables | Solicita una licencia comercial independiente al titular de los derechos y utiliza el software conforme al acuerdo firmado |

Antes de utilizar GEOFlow:

- **El uso interno en una empresa también está sujeto a las condiciones aplicables.** Si los empleados interactúan por una red con una versión modificada de GEOFlow, la sección 13 de AGPL exige ofrecerles de forma destacada una vía gratuita para obtener el código fuente correspondiente completo. El mismo requisito se aplica a los servicios de red modificados que se ofrecen a usuarios externos. Los destinatarios del código dependen del uso y la distribución; la licencia no exige publicarlo en un repositorio público de GitHub y los destinatarios conservan sus derechos de redistribución conforme a la licencia.
- **Los datos de negocio y el código fuente se evalúan por separado.** Por lo general, no es necesario divulgar bajo AGPL los materiales independientes de la base de conocimiento, los datos de clientes ni los artículos generados por el mero uso de GEOFlow. Si el resultado contiene código del programa u otras obras cubiertas por la licencia, debe evaluarse según su contenido.
- **La gratuidad se refiere a la licencia del software.** Los servidores, dominios, llamadas a API de modelos, servicios de terceros y soporte técnico contratado por separado corren a cargo del usuario.

Estos ejemplos explican la licencia existente y no añaden excepciones. Los derechos y obligaciones aplicables se definen en [LICENSE](../../LICENSE); consulta la [sección 13 de AGPL](https://www.gnu.org/licenses/agpl-3.0.html#section13) y la [explicación de GNU sobre los resultados de los programas](https://www.gnu.org/licenses/gpl-faq.en.html#WhatCaseIsOutputGPL). Las integraciones propietarias complejas o las entregas que impliquen a varias entidades deberían someterse a una evaluación jurídica previa.

Inicia una consulta comercial mediante un [GitHub Issue](https://github.com/yaojingang/GEOFlow/issues/new). Los Issues son públicos, así que no incluyas contratos, precios, datos de clientes ni información confidencial. Después del primer contacto se puede continuar por un canal privado. El texto de la licencia y cualquier acuerdo firmado determinan las obligaciones aplicables.

Los colaboradores externos conservan los derechos sobre sus aportaciones y deben aceptar el [GEOFlow Contributor License Agreement v1.0](../../CLA.md) antes de la fusión. El CLA permite mantener la edición AGPL y ofrecer licencias comerciales independientes.

### Telemetría anónima

La telemetría anónima está desactivada de forma predeterminada. Cuando se activa y se configura un endpoint HTTPS, una página autenticada del panel envía como máximo un evento de actividad al día. El contenido se limita a un ID aleatorio de instancia, un resumen irreversible del administrador, la versión de GEOFlow y el tipo de evento.

```dotenv
GEOFLOW_TELEMETRY_ENABLED=false
```

No se envían dominios, rutas, cuentas, correos, artículos, cookies, `APP_KEY` ni secretos empresariales. Si el endpoint está vacío, no se realiza ninguna solicitud.

---

## Otros idiomas

- [简体中文 README](../../README.md)
- [English README](README_en.md)
- [日本語 README](README_ja.md)
- [Русский README](README_ru.md)
- [Português (BR) README](README_pt_BR.md)

---

## Historial de estrellas

[![Star History Chart](https://star-history.dera.page/svg?repos=yaojingang/GEOFlow&type=Date)](https://star-history.dera.page/#yaojingang/GEOFlow&Date)
