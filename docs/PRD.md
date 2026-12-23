# Rootline: Product Requirements

## Problem
Developers and maintainers check several tools (Sentry, Grafana, Graylog, Laravel Telescope) to find problems. Errors pile up, sometimes unnoticed for about two weeks. For each one they then search the codebase, work out the architecture, find the root cause, fix it and merge.

## Users
Developers and maintainers of a project.

## Goal
Make that work easier: notice a problem early, and arrive at the relevant code with the evidence already collected.

## Features by stage
1. **Root cause:** receive errors, group them into incidents, show the deployed commit, suspect lines and recent changes.
2. **Detection:** more connectors, spike rules, alerts for new and unhandled incidents.
3. **Many projects:** several codebases and repos, following a failure across services.
4. **AI hotfix:** AI looks for a fix, proves it with a test, and opens a draft pull request (GitHub) or merge request (GitLab) for a human to review. After it was deployed and the error stayed away, the incident is resolved. *Built in the Laravel version, before stages 2 and 3, because grouping alone is what existing tools already do.*

## Notifications
- Telegram first.
- Channels are configurable: adding a channel's settings is enough for notifications to go there too, with no code change.
- Notify on a new incident, on a regression and when a fix is ready, not on every repeat. Sudden spikes follow in stage 2.

## Success measures
- From opening an incident to seeing the suspect file and line: under 2 minutes.
- A new incident is notified within 5 minutes, so none sits unnoticed for days.
- The suspect location is right for at least 7 of 10 test incidents.

## Non-goals
- It does not replace Sentry, Grafana or Graylog: it does not collect metrics or store all logs.
- It never merges or deploys code, and never changes production.

## Stage 1 scope
One error source (Sentry), any git repository (GitHub, GitLab, including self-hosted, or a plain git server), any number of environments. Telegram, Slack and generic webhook notifications. No AI in this stage.

## Open questions
- Which error source comes after Sentry?
- Should each project choose its own notification channels? Today every channel gets everything.
- The success measures have not been measured on real projects yet.
