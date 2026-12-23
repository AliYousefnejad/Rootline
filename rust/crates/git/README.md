# rootline-git

Reads code from any git server through the `git` binary: GitHub, GitLab, self-hosted or plain,
over HTTPS or SSH, with SHA-1 or SHA-256 repositories.

- `Mirrors` keeps one bare mirror per project (`<root>/<key>.git`) and reads files, history and
  commit relations from it. Call `sync` first; the other methods never use the network.
- `GitHost` builds web links to commits and lines.

Needs git 2.31 or newer (tested with 2.56) and `sh` (git uses it for the credential helper). SSH needs `ssh`, a key and
the server in `known_hosts` for the user running Rootline; unknown servers are refused.

## Safety rules

Keep these when you change the crate:

1. Never start a shell. All commands go through `Git` in `src/command.rs`, which sets a clean
   environment, a timeout and an output limit.
2. Check every outside value in `src/validate.rs` or `src/remote.rs` before git sees it, and put
   `--end-of-options` or `--` in front of it.
3. A credential only travels in the environment of the git process. It is never in an argument, a
   URL, a config file, an error or a log, and git only gets it for the origin of the repository URL.
4. Each command may use one protocol. Local repositories need `Mirrors::allow_local()`, which is
   for tests and development.
5. User and system git config and hooks are ignored.
6. A clone is made in a temporary folder and renamed when complete. A `<key>.lock` file makes
   syncs of one mirror take turns, also between processes on one machine.

If a URL changes to a repository with another hash format, delete `<root>/<key>.git` and sync again.

## Add another host

Reading code already works with any server. For web links:

1. Add a variant to `GitHost` in `src/lib.rs`.
2. Add its name to `parse` and its URL layout to `object_url` in `src/host.rs`.
   If its line anchor is not `#L<n>`, change `line_url` too.
3. Add cases to the tests in the same file.

## Test

```sh
cargo test -p rootline-git
cargo clippy -p rootline-git --all-targets -- -D warnings
cargo fmt -p rootline-git --check
```

The tests create repositories in temporary folders and need no network.
