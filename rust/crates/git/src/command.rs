//! Runs the `git` binary with a fixed, minimal environment.
use crate::remote::Access;
use crate::{Credential, GitError, Result};
use std::ffi::OsStr;
use std::path::Path;
use std::process::Stdio;
use std::time::Duration;
use tokio::io::{AsyncRead, AsyncReadExt};
use tokio::process::Command;

pub const NETWORK_TIMEOUT: Duration = Duration::from_secs(5 * 60);
const LOCAL_TIMEOUT: Duration = Duration::from_secs(15);
const OUTPUT_LIMIT: u64 = 5 * 1024 * 1024;
const ERROR_LIMIT: u64 = 64 * 1024;
const ERROR_CHARS: usize = 500;

/// The only inherited variables. Everything else, such as `GIT_DIR` or
/// `GIT_TRACE_CURL`, could change what git does or print a credential.
const INHERITED: &[&str] = &[
    "PATH",
    "HOME",
    "USER",
    "LOGNAME",
    "TMPDIR",
    "LD_LIBRARY_PATH",
    "SSH_AUTH_SOCK",
    "SSL_CERT_FILE",
    "SSL_CERT_DIR",
    "GIT_SSL_CAINFO",
    "GIT_EXEC_PATH",
    "http_proxy",
    "https_proxy",
    "HTTPS_PROXY",
    "all_proxy",
    "ALL_PROXY",
    "no_proxy",
    "NO_PROXY",
];

/// Git asks this helper for a login. The values stay in the environment, and
/// git only calls it for the origin it is configured for, also after a redirect.
const CREDENTIAL_HELPER: &str = r#"!f() { test "$1" = get && printf 'username=%s\npassword=%s\n' "$ROOTLINE_GIT_USERNAME" "$ROOTLINE_GIT_TOKEN"; }; f"#;

pub struct Git {
    command: Command,
    config: Vec<(String, String)>,
    secret: Option<String>,
    timeout: Duration,
    limit: u64,
}

pub struct Output {
    pub code: Option<i32>,
    pub stdout: Vec<u8>,
    /// The output was longer than the limit and was cut off.
    pub truncated: bool,
    stderr: String,
}

impl Git {
    /// A command that cannot use the network.
    pub fn new(dir: &Path) -> Self {
        let mut command = Command::new("git");
        command.env_clear().current_dir(dir);
        for name in INHERITED {
            if let Some(value) = std::env::var_os(name) {
                command.env(name, value);
            }
        }
        command
            .env("LC_ALL", "C")
            .env("GIT_CONFIG_NOSYSTEM", "1")
            .env("GIT_CONFIG_GLOBAL", "/dev/null")
            .env("GIT_ATTR_NOSYSTEM", "1")
            .env("GIT_TERMINAL_PROMPT", "0")
            // Empty also turns off SSH_ASKPASS and core.askPass.
            .env("GIT_ASKPASS", "")
            .env("GIT_SSH_COMMAND", "ssh -oBatchMode=yes -oConnectTimeout=20")
            .env("GIT_ALLOW_PROTOCOL", "")
            .env("GIT_LITERAL_PATHSPECS", "1")
            .env("GIT_NO_REPLACE_OBJECTS", "1")
            .env("GIT_OPTIONAL_LOCKS", "0")
            .stdin(Stdio::null())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .kill_on_drop(true);
        let config = [
            ("core.hooksPath", "/dev/null"),
            ("http.followRedirects", "initial"),
            ("gc.autoDetach", "false"),
            ("maintenance.autoDetach", "false"),
        ];
        Self {
            command,
            config: config.map(|(k, v)| (k.to_owned(), v.to_owned())).into(),
            secret: None,
            timeout: LOCAL_TIMEOUT,
            limit: OUTPUT_LIMIT,
        }
    }

    /// A command on an existing mirror.
    pub fn in_repo(repo: &Path) -> Self {
        let mut git = Self::new(repo);
        git.command.env("GIT_DIR", repo);
        git
    }

    /// Allows one protocol, and one credential for one origin.
    pub fn network(mut self, access: &Access, credential: Option<&Credential>) -> Result<Self> {
        self.timeout = NETWORK_TIMEOUT;
        self.command.env("GIT_ALLOW_PROTOCOL", access.protocol);
        if let (Some(origin), Some(credential)) = (&access.http_origin, credential) {
            let bad = |value: &str| value.is_empty() || value.contains(char::is_control);
            if bad(&credential.username) || bad(&credential.token) {
                return Err(GitError::Invalid(
                    "credential is empty or has control characters",
                ));
            }
            self.command
                .env("ROOTLINE_GIT_USERNAME", &credential.username)
                .env("ROOTLINE_GIT_TOKEN", &credential.token);
            self.config.push((
                format!("credential.{origin}.helper"),
                CREDENTIAL_HELPER.into(),
            ));
            self.secret = Some(credential.token.clone());
        }
        Ok(self)
    }

    pub fn timeout(mut self, timeout: Duration) -> Self {
        self.timeout = timeout;
        self
    }

    pub fn limit(mut self, bytes: u64) -> Self {
        self.limit = bytes;
        self
    }

    pub fn args<S: AsRef<OsStr>>(mut self, args: impl IntoIterator<Item = S>) -> Self {
        self.command.args(args);
        self
    }

    /// Runs to the end and returns the output for any exit code.
    pub async fn output(mut self) -> Result<Output> {
        self.command
            .env("GIT_CONFIG_COUNT", self.config.len().to_string());
        for (i, (key, value)) in self.config.iter().enumerate() {
            self.command
                .env(format!("GIT_CONFIG_KEY_{i}"), key)
                .env(format!("GIT_CONFIG_VALUE_{i}"), value);
        }
        // Dropping the child on timeout kills it.
        let (code, mut stdout, stderr) =
            tokio::time::timeout(self.timeout, run(&mut self.command, self.limit))
                .await
                .map_err(|_| GitError::Timeout)??;
        let truncated = stdout.len() as u64 > self.limit;
        if truncated {
            stdout.pop();
        }
        let mut stderr = String::from_utf8_lossy(&stderr).into_owned();
        if let Some(secret) = &self.secret {
            // Git does not print it, but a server message could echo it.
            // Before trimming, or a token that ends in a space would no longer match.
            stderr = stderr.replace(secret.as_str(), "[redacted]");
        }
        let mut stderr = stderr.trim().to_owned();
        if let Some((end, _)) = stderr.char_indices().nth(ERROR_CHARS) {
            stderr.truncate(end);
        }
        Ok(Output {
            code,
            stdout,
            truncated,
            stderr,
        })
    }

    /// Runs and returns the whole output. Fails on a non-zero exit code.
    pub async fn success(self) -> Result<Vec<u8>> {
        let output = self.output().await?;
        if output.truncated {
            return Err(GitError::Failed("output is too large".into()));
        }
        if output.code != Some(0) {
            return Err(output.into_error());
        }
        Ok(output.stdout)
    }
}

impl Output {
    pub fn into_error(self) -> GitError {
        GitError::Failed(match (self.stderr.is_empty(), self.code) {
            (false, _) => self.stderr,
            (true, Some(code)) => format!("exit code {code}"),
            (true, None) => "stopped by a signal".into(),
        })
    }
}

async fn run(command: &mut Command, limit: u64) -> Result<(Option<i32>, Vec<u8>, Vec<u8>)> {
    let mut child = command.spawn()?;
    // One extra byte tells "exactly the limit" from "more than the limit".
    // Closing the pipe early makes git stop writing and exit.
    let (stdout, stderr) = tokio::join!(
        read(child.stdout.take(), limit + 1),
        read_all(child.stderr.take())
    );
    let status = child.wait().await?;
    Ok((status.code(), stdout?, stderr?))
}

async fn read(pipe: Option<impl AsyncRead + Unpin>, limit: u64) -> std::io::Result<Vec<u8>> {
    let mut data = Vec::new();
    if let Some(pipe) = pipe {
        pipe.take(limit).read_to_end(&mut data).await?;
    }
    Ok(data)
}

/// Keeps the start of the messages but reads to the end, so git never blocks.
async fn read_all(pipe: Option<impl AsyncRead + Unpin>) -> std::io::Result<Vec<u8>> {
    let mut data = Vec::new();
    if let Some(mut pipe) = pipe {
        (&mut pipe).take(ERROR_LIMIT).read_to_end(&mut data).await?;
        tokio::io::copy(&mut pipe, &mut tokio::io::sink()).await?;
    }
    Ok(data)
}
