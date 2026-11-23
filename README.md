# Laravel 2 — Automated Content & Narration Orchestrator

An independent Laravel 12 application that orchestrates the complete workflow between collected source data and the Livliv narration system:

```
Validated source data → Editorial script (LLM) → Livliv narration module
                       → local TTS (Realistic-Air FR / Habibi MAR AR)
                       + avatar lip sync → registered narration
```

A newly validated record in the shared MySQL database is detected, turned into a complete editorial script, submitted to the narration module, and the finished audio is registered — all without manual intervention, observable from one dashboard.

## What it is (and is not)

- It **monitors** validated source records. It never crawls, scrapes, or manages source data.
- It **generates narration scripts** through a configurable LLM and editable editorial templates.
- It **delegates** all narration work (LLM text → local TTS engines (Realistic-Air FR / Habibi MAR AR) → playback → Livliv lip sync) to the existing narration module through its HTTP interface.
- It **does not** re-implement TTS, avatars, video editing, thumbnails, YouTube publishing, or Livliv itself.
- It **never fakes an integration**: an unconfigured source, LLM, or narration module fails the run explicitly with an actionable error. Nothing is reported as "successful" that was not.

## Stack

- PHP 8.2+ / Laravel 12 / MySQL
- Database queue (`jobs` table) — asynchronous, restart-safe, no extra services
- Livewire 3 dashboard + handcrafted CSS (no npm build, fully offline)
- PHPUnit test suite (HTTP fakes only inside tests, never in production code)

## Installation

```bash
unzip laravel2-orchestrator.zip && cd laravel2-orchestrator
composer install
cp .env.example .env        # then edit
php artisan key:generate
php artisan migrate --seed  # tables + French job-offer config + llama.cpp provider slot
php artisan pipeline:inspect-db        # align the source mapping (step 1 below)
php artisan pipeline:inspect-narration # align the narration endpoints (step 2 below)
php artisan queue:work &               # pipeline workers
php artisan schedule:work &           # scheduler (scan every minute, throttled by settings)
php artisan serve                      # dashboard at http://127.0.0.1:8000
```

The scheduler entry points (`pipeline:scan`, `pipeline:watchdog`) are also suitable for a real cron via `php artisan schedule:run`.

## Step 1 — Connect the source records (REQUIRED)

Point the application at the **actual** source table, then verify against the real schema:

```dotenv
PIPELINE_SOURCE_TABLE=jobs            # the real table name
PIPELINE_SOURCE_ID_COLUMN=id
PIPELINE_SOURCE_STATUS_COLUMN=status
PIPELINE_SOURCE_VALIDATED_STATUSES=validated
PIPELINE_FIELD_TITLE=title            # canonical → real column mapping
PIPELINE_FIELD_COMPANY=company
...
```

```bash
php artisan pipeline:inspect-db
```

The command lists the real columns, samples real rows, and flags every configured mapping that is MISSING so `.env` can be corrected before the pipeline runs. If source records live in a different database than Laravel 2's own tables, fill the `SOURCE_DB_*` values.

## Step 2 — Connect the Livliv narration module (REQUIRED)

Set the module's real base URL and verify the contract:

```dotenv
NARRATION_BASE_URL=http://127.0.0.1:9000
NARRATION_AUTH_TYPE=none|bearer|basic|header
NARRATION_AUTH_TOKEN=...
```

```bash
php artisan pipeline:inspect-narration
php artisan pipeline:inspect-narration --submit-test "Bonjour"
```

The HTTP paths, payload field names, external-id field, and status vocabulary proposed in `config/narration.php` (and documented in `docs/INTEGRATION_CONTRACT.md`) are **proposed defaults, not verified endpoints** — the inspection commands exist precisely to compare them with what the module really exposes. Align `config/narration.php` accordingly; no code changes are needed.

## Step 3 — Configure the LLM provider (REQUIRED)

Dashboard → *LLM providers*: the seeded default is a local **llama.cpp** llama-server slot (no invented credentials — fill the base URL and model, e.g. `http://127.0.0.1:8080` + `mistral-7b-instruct`). Drivers also cover any OpenAI-compatible API and local Ollama daemons; every parameter (endpoint, credentials, model, temperature, max tokens, timeout, JSON mode support) is runtime-configurable.

## Step 4 — Editorial configuration

Dashboard → *Editorial configs*: the seed ships a **French job-offer short-video** configuration (`job_offer_fr_v1.txt` template, category `job_offer`, audience, tone, 1.5-minute target). Templates are plain-text files in `resources/editorial-templates/` — editable, versionable, and overridable per-configuration directly from the dashboard without deployments. The engine is category-agnostic: a new content category is a new template + a new configuration row.

## Operating the pipeline

| Action | Where |
| --- | --- |
| Pause / resume automatic processing | Dashboard header toggle, Settings, or `php artisan pipeline:toggle --pause/--resume` |
| Trigger a scan now | Dashboard "Scan now" button or `php artisan pipeline:scan --force` |
| Configure frequency / batch / review mode / retry limits | Settings page (persisted, survives restarts) |
| Review, edit, approve scripts | Run detail page (optional review mode; off by default) |
| Retry a failed run from its failed step | Run detail "Retry" or `php artisan pipeline:retry <run>` |
| Watch processing history | History page (every step logged with status and context) |
| Inspect final narration assets | Run detail page (inline audio player + download) |

## Reliability model

- **Duplicate prevention**: unique `(source_table, source_id)` index, `firstOrCreate` runs, `firstOrCreate` submissions, `updateOrCreate` assets — a retry never duplicates work already committed.
- **Independent step retries**: each pipeline step is its own queue job with its own attempts; a failure records the exact step, and retry resumes from that step.
- **Restart safety**: everything (runs, scripts, submissions, assets, events, queue jobs, settings) lives in MySQL. `pipeline:watchdog` requeues steps that stalled because a worker died or the queue was down.
- **No lost work**: completed work from earlier steps (scripts, submissions) is preserved when a later step fails; the retry continues from the failure point.
- **Honest failures**: errors carry the real HTTP status / exception message and land on the dashboard, the history log, and `storage/logs`.

## Tests

```bash
php artisan test
```

Covers: script validation rules, shipped template, source scanning + duplicate prevention, pause semantics, honest failures when the LLM or narration module is unconfigured, a full end-to-end pipeline run, narration-module failure, and retry-from-step.

## Project structure

```
app/
  Contracts/          SourceReader + NarrationGateway interfaces
  Integration/        REAL adapters (DbSourceReader, HttpNarrationGateway)
  Services/Llm/      LlmManager + llama.cpp / OpenAI-compatible / Ollama drivers
  Services/Editorial/ Template loader, prompt composer, validator, service
  Services/Pipeline/ PipelineOrchestrator (state machine)
  Jobs/               Scan + one job per pipeline step
  Console/Commands/  scan, retry, watchdog, inspect-db, inspect-narration, toggle
  Livewire/           Dashboard + admin components
database/migrations/ queue tables, settings, configs, runs, scripts, submissions, assets, events
resources/editorial-templates/  prompt templates OUTSIDE the code
docs/INTEGRATION_CONTRACT.md     narration module interface contract
```

## Definition of Done — verification checklist

1. A new validated source row is inserted in the source table.
2. `pipeline:scan` (scheduled or manual) creates exactly one run for it.
3. The run generates a French editorial script via the configured LLM, stored with metadata.
4. Validation rules pass (or the run fails honestly with the violation list).
5. The script is submitted to the narration module; the external job id is registered.
6. Polling tracks generation; the audio is downloaded and registered on the storage disk.
7. The run reaches `completed` with the asset playable from the dashboard.
