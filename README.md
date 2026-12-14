# Sakai-Sound

**Sakai-Sound** é um reprodutor de músicas web que funciona como uma biblioteca pessoal de áudio: você importa suas próprias músicas, organiza playlists, favoritos e histórico, e tudo fica disponível direto no navegador — sem instalar aplicativos e sem depender de serviços de streaming para a sua própria biblioteca.

🔗 **Demonstração:** [sakai-sound.vercel.app](https://sakai-sound.vercel.app)

## O que é o Sakai-Sound?

O Sakai-Sound é uma aplicação web de música com **dois modos de uso que compartilham exatamente a mesma interface**:

| Modo | Onde os dados ficam | Como funciona |
| --- | --- | --- |
| **Convidado** | No navegador (IndexedDB) | Você importa arquivos de áudio locais; nada sai do dispositivo, sem cadastro e sem banco de dados. |
| **Conta** | No MySQL | As músicas são enviadas ao servidor e reproduzidas em streaming; playlists, favoritos, histórico e preferências ficam sincronizados em qualquer dispositivo. |

Quem começa no modo convidado pode **migrar a biblioteca para uma conta** quando quiser: a migração é voluntária e confirmada, informa quantas músicas foram migradas, puladas ou falharam, e não apaga as cópias locais sem uma segunda confirmação.

Em resumo, o Sakai-Sound é:

- um **reprodutor local privado** (modo convidado);
- um **servidor de música pessoal com conta** (modo conta);
- um **descobridor de músicas** via YouTube, com letras via Musixmatch.

Tudo em uma única interface, sem trocar de aplicativo.

## O que ele faz

- **Biblioteca própria:** importação de arquivos de áudio com validação real de MIME, tamanho e checksum SHA-256.
- **Reprodução completa:** barra de progresso, volume, anterior/próximo, aleatório, repetição, fila de reprodução e continuidade ao navegar entre as telas.
- **Organização:** playlists editáveis com reordenação, favoritos sem duplicatas e histórico por evento de reprodução.
- **Descoberta:** busca de músicas no YouTube e reprodução embutida via IFrame Player API; letras via Musixmatch.
- **Personalização:** 8 temas visuais (Dark Editorial, Minimal, Glassmorphism, Retro, Cyberpunk, Neon, Monocromático e Personalizado) com preferências persistentes.
- **Conta segura:** senhas hasheadas, sessões PHP seguras, proteção CSRF e limite de tentativas de login.
- **Uploads grandes:** arquivos acima do limite de uma única requisição são enviados por fragmentos de 3 MB e remontados no servidor.

## Como é feito (stack)

O projeto foi feito de propósito **sem Node.js, npm, React, Vue ou Angular** — não há etapa de build: o navegador carrega os módulos ES6 diretamente. A stack é enxuta e direta:

- **PHP 8** — API REST (arquivos `.php` em `public/api/`), autenticação, streaming com suporte a `Range` e lógica privada em `app/` (controladores, serviços, repositórios e middleware).
- **MySQL 8 / MariaDB** — contas, playlists, favoritos, histórico, preferências e as próprias músicas, armazenadas como `LONGBLOB`.
- **JavaScript ES6 com módulos** — interface SPA, reprodutor único (`PlaybackManager`) e camada híbrida de dados (`LibraryService`, IndexedDB + API).
- **CSS puro** — layout e temas.

## Estrutura do projeto

| Caminho | O que contém |
| --- | --- |
| `public/` | Document root: `index.php`, interface, assets JS/CSS e a API HTTP |
| `public/api/` | ~30 endpoints JSON (auth, biblioteca, playlists, favoritos, histórico, saúde, YouTube, Musixmatch) |
| `public/assets/js/` | `app.js`, `services/` e `playback/` — SPA e reprodutor |
| `app/` | Lógica privada do servidor, fora do document root |
| `database/` | Esquema canônico (`schema.sql`), scripts CLI e testes |
| `Dockerfile*`, `Caddyfile`, `docker/` | Implantação em contêiner (Vercel, Render) |

A tabela completa de endpoints da API está em [`database/README.md`](database/README.md). As escrituras exigem o cabeçalho `X-CSRF-Token`.

## Integrações externas

| Serviço | Uso | Chave |
| --- | --- | --- |
| **YouTube Data API v3** | Busca global de músicas (até 15 resultados por pesquisa) | `YOUTUBE_API_KEY` |
| **YouTube IFrame Player API** | Reprodução embutida dos resultados, sem download de áudio | Não requer chave |
| **Musixmatch** | Letras das músicas encontradas | `MUSIXMATCH_API_KEY` (opcional) |

Nenhuma das chaves chega ao navegador: elas são lidas apenas em PHP a partir do `.env`. O Sakai-Sound não baixa nem extrai áudio do YouTube.

## Privacidade

- **Modo convidado:** os arquivos de áudio **nunca saem do navegador**.
- **Modo conta:** só são enviados os arquivos que você escolhe subir ou migrar.
- O `.env` fica fora de `public/` e o endpoint de saúde (`api/health.php`) não expõe configurações nem credenciais.

## Execução local

Requer PHP 8.0+ com `pdo_mysql` (MySQL só é necessário para o modo conta):

```
cp .env.example .env     # ajuste as credenciais
php -S localhost:8000 -t public
```

Abra [http://localhost:8000](http://localhost:8000). Para rodar os testes: `php database/tests/run_all.php`.

## Implantação

O Sakai-Sound roda em qualquer hospedagem PHP + MySQL. A aplicação publicada na [demonstração](https://sakai-sound.vercel.app) usa um contêiner FrankenPHP na Vercel com TiDB Cloud. Há configuração pronta para:

- **Vercel** — `Dockerfile.vercel` + `vercel.json`, com subidas grandes por fragmentos e sessões em banco para o ambiente sem estado;
- **Render** — `Dockerfile` + `render.yaml` (guia em [`RENDER_DEPLOY.md`](RENDER_DEPLOY.md));
- **EthioDeploy** — nginx + PHP-FPM com addon MySQL (a aplicação não depende de `.htaccess`).

## Limites conhecidos

- Upload de até 64 MiB por música (limitado pelo menor entre o teto próprio, `upload_max_filesize`, `post_max_size` e `max_allowed_packet`).
- A leitura do áudio é feita por blocos a partir do MySQL — pensada para uso local ou demonstração, não para alta concorrência.
- FLAC depende dos códecs do navegador; a forma de onda é uma visualização compacta, não uma análise de PCM.
- O YouTube não oferece API pública oficial de catálogo: a integração usa YouTube Data API + IFrame Player, sem extração de áudio.
