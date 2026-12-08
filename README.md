# JARVIS — Batch 1

A responsive, futuristic AI assistant interface built with semantic HTML, modern CSS, and vanilla JavaScript.

## Run locally

Open the project through Apache in XAMPP at `http://localhost/JARVIS/`. The protected application entry point is `index.php`; PHP and a configured database connection are now required.

The approved Batch 1 interface remains intact behind Batch 2C authentication. Simulated chat responses are still local and no external AI service is connected.

## Included

- Responsive sidebar navigation and mobile drawer
- Local simulated chat responses with a typing indicator
- Enter-to-send and Shift+Enter newline support
- Session-only chat history view
- Frontend-only motion and contrast preferences
- Keyboard focus states and reduced-motion support

## Scope

This remains a simulated chatbot demonstration. Batch 2C adds user registration, unified user/admin login, protected chatbot access, and secure logout; it does not yet store conversations or connect to an AI service.

## Backend foundation

The PHP foundation targets PHP 8.0 syntax for local XAMPP compatibility. PHP 8.0 is end-of-life and must not be used for a public production deployment; select a currently supported PHP release on Hostinger before deployment.

Required PHP extensions:

- PDO and `pdo_mysql`
- `mbstring`
- `openssl`
- `json`
- `session`
- `curl` (required by the future server-side Groq integration)

## Groq client foundation

The server-side Groq client is configured through the untracked `.env` file. Batch 3B.1 does not connect the browser to Groq and does not make live API requests. Copy the placeholder Groq settings from `.env.example`, keep the real API key server-side, and confirm the configured model is available before enabling a later chat endpoint.

Batch 3B.2 adds an authenticated, CSRF-protected `POST /api/chat.php` JSON endpoint with server-owned prompting and durable rolling user/IP rate limits. The endpoint reads at most 16,385 request bytes and accepts at most 16 KiB. It remains disconnected from the browser interface. Existing installations must apply `database/migrations/2026_10_10_001_add_ai_rate_limits.sql` manually before testing the endpoint; fresh installations receive the tables from `database/schema.sql`. Exclude the `tests` directory from production deployments where possible.

Batch 3D.2A adds the server-side conversation persistence foundation and private conversation/message APIs. Persistence is disabled by default through `CHAT_PERSISTENCE_ENABLED=false`; leave it disabled until the storage and provider-processing disclosure in `docs/conversation-persistence-disclosure-draft.md` is reviewed and published. The current frontend continues to use stateless single-turn chat while the flag is off. The response, timestamp, pagination, and duplicate-request rules are recorded in `docs/conversation-persistence-contract.md`; the initial contract does not provide server-side idempotency or an exactly-once guarantee.

Assistant responses use locally hosted, pinned markdown-it and DOMPurify assets for sanitized Markdown rendering. Raw HTML and automatic linkification are disabled, user messages remain plain text, and rendering failures fall back to `textContent`. Dependency versions, sources, hashes, and licenses are documented in `assets/vendor/README.md`.

Copy `.env.example` to an untracked `.env` file and supply local database credentials when backend testing begins. Never commit `.env` or production secrets. Configuration, database definitions, and logs are denied direct web access with Apache rules; production deployments should place private application files outside `public_html` whenever the hosting layout permits.

### Database baseline

`database/schema.sql` is the complete baseline for a fresh database. It does not create the database itself because XAMPP and shared-hosting database names and permissions differ. Select an empty target database before importing it.

Do not import the schema over an existing database. Future upgrades to an existing installation use reviewed, forward-only files under `database/migrations/`, while the consolidated baseline is kept current for new installations.
