# Automatic fixes

Rootline can let an AI look for a fix when a new incident opens. The Laravel version has this today, the Rust version does not yet.

It never merges. You always get a draft to review.

## How it works
1. A new incident has one known commit and a file in your repository.
2. Rootline exports your target branch into a throwaway container, installs the dependencies and checks that your tests pass.
3. The AI reads files through Rootline, writes a test that shows the bug, and changes the code.
4. Rootline checks the result itself with three runs:
   - The new test **fails** without the fix.
   - All tests pass with the fix.
   - Your existing tests, **unchanged**, pass with the fix.
5. Only then it pushes a branch `rootline/fix-N` and opens a draft pull or merge request.
6. When you merged and deployed it, and the error stayed away for 24 hours, the incident is resolved. If the error comes back from fixed code, Rootline says so.

Without proof nothing is published. You still see what the AI found out about the cause.

A passing check is strong evidence, not a guarantee. Read the change before you merge it.

## Turn it on
You need Docker (or Podman, set `DOCKER_BINARY=podman`) on the machine of the worker, and a project whose tests run **without network**, so also without a database server. SQLite in memory is fine.

1. Choose a model in `laravel/.env`, then restart Rootline:

   ```sh
   # OpenAI, or any service with the same API. For a local server, for example Ollama:
   # AI_URL=http://localhost:11434/v1
   AI_PROVIDER=openai
   AI_MODEL=...
   AI_KEY=...

   # Or Anthropic
   AI_PROVIDER=anthropic
   ```

2. Create a token that may push branches and open requests, and add it as `ROOTLINE_SECRET_SHOP_PUSH`:
   - GitHub: fine-grained token for this repository, with write access to Contents and Pull requests.
   - GitLab: project access token with the scope `api` and the role Developer.

   Protect your main branch, so the token cannot change it.

3. Turn it on for a project. This runs the tests once and changes nothing if they fail:

   ```sh
   php artisan project:fix shop --image=composer:2 \
     --setup="composer install --no-interaction --no-scripts" --test="vendor/bin/phpunit" --credential=shop_push
   ```

   `--branch` chooses another target branch, `--off` turns it off again.

A worker for the `fixes` queue must run. `./dev` starts one. In production: `php artisan queue:work fixes --queue=fixes --timeout=3600`.

## Cost
Every fix costs money at your AI provider. These limits are in `.env`:

| Setting | Default | Meaning |
|---|---|---|
| `FIXES_PER_DAY` | 5 | New fixes per project in 24 hours |
| `FIX_MAX_TOKENS` | 400000 | Tokens per fix. The last request may go over it |
| `FIX_RUN_TIMEOUT` | 300 | Seconds for one run of the setup or the tests |
| `FIX_QUIET_HOURS` | 24 | Hours without the error until the incident is resolved |

Each incident gets one try. A regression is a new incident and gets a new one, which is told what did not work before. Set a spending limit at your provider as well.

## Privacy and safety
- **Code leaves your machine.** The files the AI reads, the error text and the test output are sent to the provider you chose. Use a local model if that is not acceptable.
- The AI cannot read `.env` files or private keys, but a secret written into ordinary code is readable like any other line.
- It cannot change CI files, `.env`, Docker files, git settings or dependencies in `vendor`.
- Changes live in memory. Tests run in a container without network, without extra rights and without Rootline's secrets. Only the setup command has network, and it runs before the AI does anything.
- Error messages can contain text from strangers who try to give the AI orders. That is why it has so few abilities, and why a person merges.
- In a public repository the draft is public, including the masked error message.
