#!/usr/bin/env bash
# Tries Rootline locally with made-up data. Needs: git, curl, openssl, and Rootline running.
# Works with either version, whichever is running.
#   scripts/demo.sh setup        create a sample repository, a project and a user
#   scripts/demo.sh error [N]    send N identical errors (default 1)
#   scripts/demo.sh deploy       commit a change to the sample repository and report the deployment
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
base=${BASE_URL:-http://localhost:5150}
repo=${TMPDIR:-/tmp}/rootline-demo-shop
file=app/Services/PaymentService.php

commit() {
  mkdir -p "$repo/$(dirname "$file")"
  cat > "$repo/$file" <<PHP
<?php

namespace App\\Services;

// $1
class PaymentService
{
    public function charge(Order \$order): Receipt
    {
        \$card = \$order->customer->card;

        return \$this->gateway->charge(\$card->token, \$order->total);
    }
}
PHP
  git -C "$repo" add .
  git -C "$repo" -c user.name=Demo -c user.email=demo@example.com -c commit.gpgsign=false commit -qm "$1"
}

deploy() {
  curl -fsS -o /dev/null "$base/api/projects/demo-shop/deployments" \
    -H 'Authorization: Bearer demo-deploy-token' -H 'Content-Type: application/json' \
    -d "{\"environment\":\"production\",\"commit_sha\":\"$(git -C "$repo" rev-parse HEAD)\",\"status\":\"succeeded\"}"
  echo "Deployed $(git -C "$repo" log -1 --format='%h %s')"
}

send_one() {
  local id body signature
  id=$(openssl rand -hex 16)
  body='{"action":"triggered","data":{"event":{"event_id":"'$id'","title":"ErrorException: Attempt to read property \"token\" on null","environment":"production","datetime":"'$(date -u +%Y-%m-%dT%H:%M:%SZ)'","exception":{"values":[{"type":"ErrorException","value":"Attempt to read property \"token\" on null","stacktrace":{"frames":[{"filename":"/var/www/html/vendor/laravel/framework/src/Illuminate/Routing/Router.php","function":"dispatch","lineno":750,"in_app":false},{"filename":"/var/www/html/app/Services/PaymentService.php","function":"App\\Services\\PaymentService::charge","lineno":12,"in_app":true}]}}]}}}}'
  signature=$(printf '%s' "$body" | openssl dgst -sha256 -hmac demo-ingest-secret | sed 's/.* //')
  curl -fsS -o /dev/null "$base/api/ingest/sentry/demo-shop" -H 'Content-Type: application/json' \
    -H 'Sentry-Hook-Resource: event_alert' -H "Sentry-Hook-Signature: $signature" --data-binary "$body"
}
export -f send_one
export base

if [ $# -gt 0 ] && ! curl -fs -o /dev/null "$base/_health"; then
  echo "Rootline is not running at $base. Start it with rust: cargo loco start --all, or laravel: ./dev" >&2
  exit 1
fi

case ${1:-} in
  setup)
    if [ ! -d "$repo/.git" ]; then
      git init -q -b main "$repo"
      commit "Add payment service"
    fi
    # Only the Laravel version answers with a session cookie of this name.
    if curl -s -o /dev/null -D - "$base/sign-in" | grep -qi '^set-cookie: rootline'; then
      cd "$root/laravel"
      php artisan project:create demo-shop "$repo" --ingest-secret=demo_ingest --deploy-token=demo_deploy
      php artisan user:create demo@example.com
    else
      cd "$root/rust"
      cargo loco task project_create name:demo-shop "repo:$repo" host:plain ingest_secret:demo_ingest deploy_token:demo_deploy
      cargo loco task user_create email:demo@example.com
    fi
    deploy
    ;;
  error)
    seq "${2:-1}" | xargs -P 16 -I{} bash -c send_one
    echo "Sent ${2:-1}. Open $base"
    ;;
  deploy)
    commit "Change payment service ($(date +%H:%M:%S))"
    deploy
    ;;
  *) sed -n '2,6p' "$0"; exit 1 ;;
esac
