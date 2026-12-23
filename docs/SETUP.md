# Connect a project

The steps are the same for both versions, only settings and commands differ. Examples use a project called `shop`. Project names may contain `a-z`, `0-9`, `-` and `_`.

## 1. Secrets
Secrets live in the config, usually filled from environment variables. Projects refer to them by name.

**Laravel:** add variables to `laravel/.env`. `ROOTLINE_SECRET_SHOP_SENTRY` becomes the secret `shop_sentry`.

```sh
ROOTLINE_SECRET_SHOP_SENTRY=...
ROOTLINE_SECRET_SHOP_DEPLOY=...
ROOTLINE_SECRET_SHOP_GIT=...      # private repositories only
```

**Rust:** in `rust/config/production.yaml` (or `development.local.yaml`, which git ignores):

```yaml
settings:
  secrets:
    shop_sentry: '<%= get_env(name="SHOP_SENTRY_SECRET") %>'
    shop_deploy: '<%= get_env(name="SHOP_DEPLOY_TOKEN") %>'
    shop_git: '<%= get_env(name="SHOP_GIT_TOKEN") %>'   # private repositories only
```

Loco fills in `<%= ... %>` even inside comments. Delete lines you do not need instead of commenting them out.

- `shop_sentry`: the **Client Secret** of your Sentry integration, see step 3.
- `shop_deploy`: any long random text, for example from `openssl rand -hex 32`.
- `shop_git`: a **read-only** access token for the repository.

Restart Rootline after changing the config.

## 2. Create the project
```sh
# Laravel
cd laravel
php artisan project:create shop https://gitlab.com/you/shop.git --host=gitlab \
  --ingest-secret=shop_sentry --deploy-token=shop_deploy --git-credential=shop_git

# Rust
cd rust
cargo loco task project_create name:shop repo:https://gitlab.com/you/shop.git host:gitlab \
  ingest_secret:shop_sentry deploy_token:shop_deploy git_credential:shop_git
```
`host` is `github`, `gitlab` or `plain`, and only decides what links look like. This command also checks that the repository can be read.

SSH addresses work too. They use the keys of the user running Rootline, and the server must already be in `known_hosts`.

## 3. Sentry
1. In Sentry, create an internal integration with this webhook URL: `https://YOUR-ROOTLINE/api/ingest/sentry/shop`
2. Enable it as an alert action, and add it to an alert rule. Business plans can subscribe to `error` instead, which sends every error.
3. Copy its Client Secret into `shop_sentry`.

With an alert rule, Rootline counts what the rule sends, not every error Sentry has seen.

## 4. The deployed commit
Best: set the Sentry **release** to the full commit SHA. Rootline then knows the commit exactly.

Also report deployments from CI/CD, for errors without a release:

```sh
curl -fsS https://YOUR-ROOTLINE/api/projects/shop/deployments \
  -H "Authorization: Bearer $SHOP_DEPLOY_TOKEN" -H "Content-Type: application/json" \
  -d "{\"environment\":\"production\",\"commit_sha\":\"$(git rev-parse HEAD)\",\"status\":\"started\"}"
```

Send `started` before and `succeeded` or `failed` after. Errors in between are marked ambiguous, because old and new code both run then. If you only send `succeeded`, Rootline cannot see that window. `environment` must match the name Sentry uses.

## 5. Notifications
**Laravel:** set `TELEGRAM_BOT_TOKEN` and `TELEGRAM_CHAT_ID`, `SLACK_WEBHOOK_URL` or `NOTIFY_WEBHOOK_URL` in `.env`. For more than one chat, add entries in `config/rootline.php`.

**Rust:**
```yaml
settings:
  notifications:
    - type: telegram
      name: team
      bot_token: '<%= get_env(name="TELEGRAM_BOT_TOKEN") %>'
      chat_id: '<%= get_env(name="TELEGRAM_CHAT_ID") %>'
    - type: slack
      name: team-slack
      webhook_url: '<%= get_env(name="SLACK_WEBHOOK_URL") %>'
```
Every channel in the list gets every new incident and regression. For Telegram, create a bot with [@BotFather](https://t.me/BotFather) and send it a message, or add it to your group.

## 6. Users
```sh
php artisan user:create you@example.com           # Laravel
cargo loco task user_create email:you@example.com  # Rust
```
This prints a random password. There is no public registration.

## 7. Automatic fixes (optional)
See [FIXES.md](FIXES.md).

## Production notes
Put a reverse proxy with HTTPS in front.

**Laravel**
- Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` (with `https://`), `APP_KEY`, `SESSION_SECURE_COOKIE=true` and `ALLOW_LOCAL_REPOS=false`. Run `php artisan optimize` after every change of `.env`.
- Keep `php artisan queue:work` running with a process manager such as systemd or Supervisor, and restart it on every deploy with `php artisan queue:restart`. Run `php artisan schedule:run` from cron every minute.
- Behind a proxy, configure [trusted proxies](https://laravel.com/docs/requests#configuring-trusted-proxies), or the sign-in limit counts all visitors as one.

**Rust**
- Set `LOCO_ENV=production`, `DATABASE_URL`, `BASE_URL` (with `https://`), `SESSION_SECRET` (`openssl rand -hex 32`) and `GIT_DIR_PATH`.
- Rate-limit `/sign-in` in the proxy. The Laravel version does this itself.
- `start --all` runs the server, worker and scheduler in one process. Run only one scheduler.
