# Guide for coding agents: Rust version

Read the [main guide](../AGENTS.md) first.

This is a [Loco](https://loco.rs) app. A reference for the exact version in use is in `.agents/skills/loco/`. Start with `SKILL.md`, and look up names in `api-index.md` instead of guessing.

Differences from a freshly generated Loco app:
- Self-contained parts live in `crates/`, so they can be tested and reused alone.
- Migrations are plain SQL, because the design depends on a partial unique index.
- Sign-in uses sessions. There is no registration, mailer or JWT.
