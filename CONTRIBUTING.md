# Contributing

Forks and pull requests are welcome.

1. Get it running with the [README](README.md).
2. Read the rules in [AGENTS.md](AGENTS.md). They apply to people too, and are short.
3. Write a test that fails without your change.
4. Run the checks from AGENTS.md. CI runs the same ones.
5. Changing behaviour? Change both versions. If you only know one of the languages, say so in the pull request, and someone else can do the other half.

## Common changes
| You want to | Start here |
|---|---|
| Support another error tool | [`rust/crates/signal/README.md`](rust/crates/signal/README.md) |
| Add a notification channel | [`rust/crates/notify/README.md`](rust/crates/notify/README.md) |
| Add links for another git host | [`rust/crates/git/README.md`](rust/crates/git/README.md) |
| Work on the Laravel version | [`laravel/AGENTS.md`](laravel/AGENTS.md) |
| Change how errors are grouped | [`spec/README.md`](spec/README.md), then `fingerprint()` in `rust/crates/signal` |
| Change how the commit is found | `guess_commit()` in `rust/src/models/deployments.rs` |

Never put real error reports, tokens or company data in tests. Use made-up data and `example.com`.
