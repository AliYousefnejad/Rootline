# Shared specification

Both versions of Rootline must give the same answers. These files hold inputs and expected outputs, and the tests of each version check them.

| File | Checks |
|---|---|
| `sentry.json` | Reading Sentry webhooks, and the fingerprint that groups errors |
| `mask.json` | Removing secrets and personal data from text |
| `commits.json` | Finding the commit that was running, from the deployment history. Times are minutes |

To change a behaviour on purpose: change the Rust version, run `UPDATE_SPEC=1 cargo test -p rootline-signal --test spec` in `rust/` (edit `commits.json` by hand), review the diff, then change the Laravel version until it passes. Never put real error reports in here.
