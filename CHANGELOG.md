# Changelog

## 1.2.2 — 2026-12-31

- On SQLite, two runners that tick at the same moment no longer stop one of them with "database is locked".

## 1.2.1 — 2026-12-22

- A job with a 60-second interval now runs every minute. The next run was counted from the end of the last one, so
  such a job missed every other cron tick, and longer intervals slowly drifted. It is now counted from the start and
  lands on the whole minute. Daily jobs keep their hour.

## 1.2.0 — 2026-12-19

- Two MCP tools for app admins, with McpServer 0.7.0 or later. `foreman_jobs` lists the jobs and their runs, and
  `foreman_run` asks for a run now. The job is queued for the next tick and never runs inside the request.
- A run now ends its lease before it counts as finished, so a request made at that moment is no longer lost.
- A second request that repeats installation now skips existing tables and indexes.

## 1.1.1 — 2026-12-11

- One action row per job and a calmer row header.

## 1.1.0 — 2026-11-30

- Move Jobs scheduling to the Harbor settings kit with field descriptions and a single save bar. Job actions keep their own forms.

## 1.0.0 — 2026-11-24

- Runs every registered suite job from one crontab line: `* * * * * cd /var/www/app && php cli foreman:run`.
- Plugins register jobs with the `foreman:jobs` hook, as plain descriptors that return `done`, `more` or `failed`.
- One lease per job, so cron, a page visit and Run now never run the same job twice at once.
- Page-visit fallback after the response (Auto / Always / Never).
- Run log with 30-day retention; exception class only, never messages.
- Settings → Jobs page: run now, enable or disable, run history, crontab status and a stale warning.
- Admin alert bar for failing or stale jobs; `foreman.job.failed` and `foreman.job.recovered` events.
- Built-in `core.cronjob` (off by default) and `foreman.prune` jobs.
- `foreman:host` adapter for Floorboard.
