# rootline-notify

Sends incident messages to the channels listed in the config file. It knows
nothing about the database or the queue: the caller decides when to send and
when to try again.

```rust
let channel = rootline_notify::build(&config)?;
channel.send(&message).await?;
```

- `NotifyError::Retry`: network error, 429 or 5xx. Wait for `after` if it is set.
- `NotifyError::Permanent`: wrong settings. Trying again will not help.

## Configuration

Each entry needs a `type` and a unique `name`. Tokens and URLs are secrets:
pass them through the environment, do not commit them.

```yaml
settings:
  notifications:
    - type: telegram
      name: ops-telegram
      bot_token: "<token from @BotFather>"
      chat_id: "-1001234567890"
      # api_url: "https://api.telegram.org"   # only for a self-hosted Bot API server

    - type: slack
      name: team-slack
      webhook_url: "<incoming webhook URL>"

    - type: webhook
      name: my-service
      url: "https://example.com/hooks/rootline"
```

A `webhook` receives this body. `location` and `commit` can be `null`. Any 2xx
status counts as delivered; redirects are not followed.

```json
{
  "reason": "new",
  "project": "shop",
  "environment": "production",
  "title": "TypeError: x is undefined",
  "location": "src/cart.ts:42",
  "commit": "0123456789abcdef",
  "url": "https://rootline.example.com/incidents/1"
}
```

## Adding a channel type

1. Add a variant with its settings to `ChannelConfig` in `src/lib.rs`. The
   compiler then points to `name()`, `Debug` and `build`. Redact secrets in `Debug`.
2. Create `src/<type>.rs` and implement `Channel`. `src/slack.rs` is a short
   example. Check settings with `required`, and send with `http::Endpoint`: it
   sets the timeouts, sorts errors into retry or permanent, and removes the URL
   from error texts. Call `.hide(secret)` for any other secret.
3. Use `text::compose` for chat text. Titles are untrusted, so escape whatever
   markup the service understands.
4. Add tests to `tests/channels.rs` and an example to this file.

## Tests

```sh
cargo test -p rootline-notify
```

The tests use a local server and need no accounts.
