# rootline-signal

Turns an error report from an observability tool into one common `Signal`. It does no I/O: bytes and
headers go in, a `Signal` comes out.

1. `connector(name)` finds the connector for a tool.
2. `verify` checks the signature of the raw request body.
3. `parse` reads the payload and masks secrets and personal data in its free text.
4. `fingerprint` gives the same hash for the same bug, whatever the line number or deploy.

| File | Content |
| --- | --- |
| `src/lib.rs` | `Signal`, the `Connector` trait, `connector()` |
| `src/sentry.rs` | Sentry webhooks (`event_alert`, `error`) |
| `src/mask.rs` | Masking of secrets and personal data |
| `src/fingerprint.rs` | Grouping |
| `fixtures/` | Synthetic example payloads |

## Add a connector

1. Save an example payload in `fixtures/`. Use made-up data only (`example.com`).
2. Create `src/<tool>.rs` with a struct that implements `Connector`. `sentry.rs` is a good template.
   - `verify`: reject an empty secret and compare signatures in constant time (`Mac::verify_slice`).
   - `parse`: return `Ok(None)` for deliveries that are not errors, put the most recent frame first,
     and pass free text through `mask` before shortening it.
3. In `src/lib.rs`, add the module and list the struct in `connector()`.
4. Test a good and a bad signature, the fixture, and a payload with missing fields.

## Check

Run from the `rust` folder:

```sh
cargo test -p rootline-signal
cargo clippy -p rootline-signal --all-targets -- -D warnings
cargo fmt -p rootline-signal --check
```
