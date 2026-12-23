# Guide for coding agents: Laravel version

Read the [main guide](../AGENTS.md) first. Its rules apply here too.

| Path | Content |
|---|---|
| `app/Http/Controllers/` | Webhooks, deployments, pages, signing in |
| `app/Jobs/` | `ProcessSignal`, then `CollectEvidence` and `SendNotification`, then `FixIncident` |
| `app/Models/` | Domain logic. `Incident` counts and groups, `Deployment` finds the commit |
| `app/Modules/Signal` | Reads error reports. Add a tool in `Connectors` |
| `app/Modules/Git` | Reads repositories. The only place that starts git |
| `app/Modules/Notify` | Sends messages. Add a channel in `ChannelFactory` |
| `app/Modules/Ai` | Talks to AI providers. Add one in `ModelFactory` |
| `app/Modules/Fix` | Looks for a fix and proves it. `Fixer` holds the instructions and tools, `Proof` the checks |
| `app/Support/Settings.php` | Typed access to `config/rootline.php` |
| `tests/Feature/RootlineTest.php` | End-to-end tests, the best description of the behaviour |

Check your work with `composer check`.

- `app/Modules` must not use models, jobs or controllers.
- Call `env()` only in `config/`.
- The timeout of a job must stay below `retry_after` in `config/queue.php`, or it runs twice at the same time.
- A change of behaviour goes into both versions, and into `spec/` where it fits.
