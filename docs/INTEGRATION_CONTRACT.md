# Livliv Narration Module — Integration Contract

This document defines the HTTP contract Laravel 2 expects from the existing Livliv narration module (the system responsible for LLM text generation, local TTS engines (Realistic-Air FR / Habibi MAR AR), audio playback, and Livliv lip synchronization).

**Status: PROPOSED — must be verified against the real module before enabling the pipeline.**

The existing Livliv project could not be inspected from the development sandbox, so the values marked *PROPOSED* below were not verified against real endpoints. They are all configuration (`config/narration.php` / `NARRATION_*` env vars) — no code changes are needed to align them with reality.

## How to verify

```bash
php artisan pipeline:inspect-narration                          # probe + show the proposed mapping
php artisan pipeline:inspect-narration --submit-test "Bonjour"  # real submit + status round-trip
```

Use the checklist at the bottom of this document and correct `config/narration.php` for each difference found.

## 1. Submit narration

Laravel 2 sends the approved editorial script for generation.

| | Proposed value | Config key |
| --- | --- | --- |
| Method | `POST` | `narration.submit.method` |
| Path | `/jobs` | `narration.submit.path` |
| Body (JSON) | `{ "text", "language", "voice", "title", "source_ref" }` | `narration.submit.body` |
| Success | `2xx` with JSON containing the job id | — |
| Job id location | body field `id` | `narration.submit.id_field` (dot-path, e.g. `data.id`) |

- Payload field names are a template with `{{script}}`, `{{language}}`, `{{voice}}`, `{{title}}`, `{{source_ref}}` placeholders: rename or add fields to match the module's real API without code changes.
- Auth: none / bearer / basic / custom header (`NARRATION_AUTH_*`).

## 2. Poll status

| | Proposed value | Config key |
| --- | --- | --- |
| Method | `GET` | — |
| Path | `/jobs/{id}` | `narration.status.path` |
| Status field | body field `status` | `narration.status.status_field` (dot-path) |

The raw status string is mapped case-insensitively onto Laravel 2 phases using three configurable vocabularies:

| Phase | Proposed values | Config key |
| --- | --- | --- |
| completed | `completed, done, succeeded, finished` | `narration.status.completed_values` |
| failed | `failed, error, errored` | `narration.status.failed_values` |
| generating (in flight) | `generating, processing, running, pending, queued, synchronizing, rendering, in_progress` | `narration.status.generating_values` |

Any unmapped value is treated as *unknown* — treated as in-flight while polling continues (it will never be misreported as success). If the real module uses another vocabulary (e.g. `ready`), add it to the appropriate list.

Failure details: when the module reports failure, Laravel 2 reads an error description from the status body field `error` (fallback: `message`), and stores it on the submission and the run.

## 3. Fetch result (audio + narration metadata)

| | Proposed value | Config key |
| --- | --- | --- |
| Audio path | `GET /jobs/{id}/audio` → binary stream | `narration.result.audio.path` |
| Alternative | URL field in metadata (e.g. `audio_url`) | `narration.result.audio.url_field` |
| Metadata path | (empty = reuse the status body as metadata) | `narration.result.metadata.path` |

- If the module serves audio via a URL embedded in the metadata, set `url_field` and clear `path`.
- Content-Type is preserved and used as the stored file's mime type; the extension is derived from it (`.mp3`, `.wav`, `.ogg`, `.m4a`).
- Everything in the metadata body is stored on the registered asset (`metadata` JSON column), including any lip-sync data the module returns.

## 4. Behaviour requirements (implemented on Laravel 2's side)

- Submissions are retried with a bounded attempt limit (`narration_submit_max_attempts`, default 3).
- Polling uses a self-chaining queue job: interval and maximum generation window configurable (`poll_interval_seconds`, `max_poll_minutes`). Transient connection errors are tolerated up to `narration.poll.max_connection_errors` before failing the run.
- Duplicate submissions are prevented: a run with an already in-flight submission resumes polling instead of submitting again.
- Audio registration is idempotent: one audio asset per run; retries never duplicate.
- When the module reports failure, or when no audio is returned despite "completed", the run fails honestly with the module's own error message — never a fabricated success.

## 5. Verification checklist (fill in after inspecting the real module)

- [ ] Real submit path: `______` (POST/PUT? other?)
- [ ] Real submit payload fields: `______`
- [ ] Real external id field in the response: `______`
- [ ] Real status path: `______`
- [ ] Real status vocabulary: completed=`______`, failed=`______`, in-flight=`______`
- [ ] Real error field: `______`
- [ ] Audio delivery: fixed path `______` or metadata URL field `______`?
- [ ] Auth: `______`
- [ ] Smoke test result of `pipeline:inspect-narration --submit-test`: `______`

Update `config/narration.php` (or `NARRATION_*` env vars) accordingly. If the module exposes an interface that is NOT plain HTTP (CLI, message queue, direct PHP class...), implement the `App\Contracts\NarrationGateway` interface with the real mechanism and swap the binding in `App\Providers\AppServiceProvider` — the pipeline itself does not change.

## 6. Source records contract (for completeness)

Laravel 2 only READS the shared table: configured by `PIPELINE_SOURCE_TABLE`, the id / status / category columns, the canonical field map, and the values that mean "validated" (`PIPELINE_SOURCE_VALIDATED_STATUSES`). Verify with `php artisan pipeline:inspect-db`. It never writes to the source table and never crawls.
