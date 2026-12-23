//! Parses and checks repository URLs.
use crate::{GitError, Result};

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Scheme {
    Https,
    Http,
    Ssh,
}

/// A network repository URL split into its parts. It never holds a password.
#[derive(Debug, PartialEq, Eq)]
pub struct Remote<'a> {
    pub scheme: Scheme,
    pub host: &'a str,
    pub port: Option<u16>,
    /// Repository path without a leading slash.
    pub path: &'a str,
}

impl<'a> Remote<'a> {
    /// Accepts `https://`, `http://`, `ssh://` and `user@host:path`.
    pub fn parse(url: &'a str) -> Result<Self> {
        if url.len() > 2048
            || url.starts_with('-')
            || url.contains(|c: char| c.is_whitespace() || c.is_control() || "?#\\".contains(c))
        {
            return Err(GitError::Invalid("unsafe repository URL"));
        }
        let (scheme, user, host, port, path) = if let Some((scheme, rest)) = url.split_once("://") {
            let scheme = match scheme {
                "https" => Scheme::Https,
                "http" => Scheme::Http,
                "ssh" => Scheme::Ssh,
                _ => return Err(GitError::Invalid("repository URL must use https or ssh")),
            };
            let (authority, path) = rest
                .split_once('/')
                .ok_or(GitError::Invalid("repository URL has no path"))?;
            let (user, address) = match authority.rsplit_once('@') {
                Some((user, address)) => (Some(user), address),
                None => (None, authority),
            };
            let (host, port) = split_port(address)?;
            (scheme, user, host, port, path)
        } else {
            let unsupported = GitError::Invalid("repository URL must use https or ssh");
            let (address, path) = url.split_once(':').ok_or(unsupported)?;
            let (user, host) = address
                .split_once('@')
                .ok_or(GitError::Invalid("repository URL must use https or ssh"))?;
            if host.starts_with('[') || path.starts_with(':') {
                return Err(GitError::Invalid("unsafe repository URL"));
            }
            (Scheme::Ssh, Some(user), host, None, path)
        };
        match (scheme, user) {
            (Scheme::Ssh, Some(user)) if !is_name(user) => {
                return Err(GitError::Invalid(
                    "unsafe user or password in repository URL",
                ));
            }
            (Scheme::Https | Scheme::Http, Some(_)) => {
                return Err(GitError::Invalid("credentials are not allowed in the URL"));
            }
            _ => {}
        }
        if !is_host(host) {
            return Err(GitError::Invalid("invalid host in repository URL"));
        }
        let path = path.trim_start_matches('/');
        if path.trim_matches('/').is_empty() || path.starts_with('-') {
            return Err(GitError::Invalid("repository URL has no valid path"));
        }
        Ok(Self {
            scheme,
            host,
            port,
            path,
        })
    }

    pub fn is_loopback(&self) -> bool {
        matches!(self.host, "localhost" | "127.0.0.1")
    }

    /// `scheme://host[:port]`, the scope of a credential.
    pub fn origin(&self) -> String {
        let scheme = match self.scheme {
            Scheme::Https => "https",
            Scheme::Http => "http",
            Scheme::Ssh => "ssh",
        };
        let port = self.port.map(|port| format!(":{port}")).unwrap_or_default();
        format!("{scheme}://{}{port}", self.host)
    }
}

/// What a sync may connect to.
#[derive(Debug, PartialEq, Eq)]
pub struct Access {
    /// Value for `GIT_ALLOW_PROTOCOL`.
    pub protocol: &'static str,
    /// Where an HTTP credential may be sent.
    pub http_origin: Option<String>,
}

/// Decides whether `url` may be cloned.
pub fn check(url: &str, allow_local: bool) -> Result<Access> {
    let local = url.strip_prefix("file://").unwrap_or(url);
    if local.starts_with('/') {
        if !allow_local {
            return Err(GitError::Invalid("local repositories are not allowed"));
        }
        if url.contains(char::is_control) {
            return Err(GitError::Invalid("unsafe repository URL"));
        }
        return Ok(Access {
            protocol: "file",
            http_origin: None,
        });
    }
    let remote = Remote::parse(url)?;
    match remote.scheme {
        Scheme::Ssh => Ok(Access {
            protocol: "ssh",
            http_origin: None,
        }),
        Scheme::Https => Ok(Access {
            protocol: "https",
            http_origin: Some(remote.origin()),
        }),
        Scheme::Http if remote.is_loopback() => Ok(Access {
            protocol: "http",
            http_origin: Some(remote.origin()),
        }),
        Scheme::Http => Err(GitError::Invalid(
            "http is only allowed for localhost; use https",
        )),
    }
}

fn split_port(address: &str) -> Result<(&str, Option<u16>)> {
    // The colons inside an IPv6 literal such as `[::1]` are not a port.
    let after_brackets = address.rfind(']').map_or(0, |end| end + 1);
    match address[after_brackets..].find(':') {
        None => Ok((address, None)),
        Some(at) => {
            let (host, port) = address.split_at(after_brackets + at);
            // `parse` alone would accept `+80`.
            let port = Some(&port[1..])
                .filter(|port| port.bytes().all(|b| b.is_ascii_digit()))
                .and_then(|port| port.parse().ok())
                .ok_or(GitError::Invalid("invalid port in URL"))?;
            Ok((host, Some(port)))
        }
    }
}

fn is_name(name: &str) -> bool {
    !name.is_empty()
        && !name.starts_with('-')
        && name
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b"._-".contains(&b))
}

fn is_host(host: &str) -> bool {
    match host.strip_prefix('[').and_then(|h| h.strip_suffix(']')) {
        Some(ip) => ip.parse::<std::net::Ipv6Addr>().is_ok(),
        None => is_name(host),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn accepts_network_urls() {
        for (url, protocol, origin) in [
            (
                "https://github.com/o/r.git",
                "https",
                Some("https://github.com"),
            ),
            (
                "https://git.example.com:8443/g/s/r",
                "https",
                Some("https://git.example.com:8443"),
            ),
            (
                "http://localhost:3000/o/r",
                "http",
                Some("http://localhost:3000"),
            ),
            ("http://127.0.0.1/o/r", "http", Some("http://127.0.0.1")),
            ("ssh://git@git.example.com:2222/g/r.git", "ssh", None),
            ("ssh://[::1]:22/r", "ssh", None),
            ("git@github.com:o/r.git", "ssh", None),
        ] {
            let access = check(url, false).unwrap();
            assert_eq!(access.protocol, protocol, "{url}");
            assert_eq!(access.http_origin.as_deref(), origin, "{url}");
        }
    }

    #[test]
    fn rejects_unsafe_urls() {
        for url in [
            "",
            "-u/x",
            "--upload-pack=touch /tmp/x",
            "ext::sh -c id",
            "ext::id",
            "git@ext::id",
            "fd::17",
            "git://github.com/o/r",
            "ftp://host/r",
            "http://github.com/o/r",
            "http://localhost.evil.com/o/r",
            "http://localhost@evil.com/o/r",
            "https://user:pass@github.com/o/r",
            "https://token@github.com/o/r",
            "https://github.com/o/r?private_token=x",
            "https://github.com",
            "https:///o/r",
            "https://host:notaport/r",
            "https://host:+80/r",
            "ssh://git:pass@host/r",
            "ssh://-oProxyCommand=id/r",
            "ssh://git@-oProxyCommand=id/r",
            "git@-oProxyCommand=id:r",
            "-git@host:r",
            "git@host:-r",
            "git@host:",
            "host:path",
            "C:\\repo",
            "relative/repo",
            "../repo",
            "https://host/a\nb",
            "/srv/repo",
            "file:///srv/repo",
        ] {
            assert!(
                matches!(check(url, false), Err(GitError::Invalid(_))),
                "{url:?}"
            );
        }
    }

    #[test]
    fn local_is_opt_in() {
        for url in ["/srv/repo", "file:///srv/repo"] {
            assert_eq!(check(url, true).unwrap().protocol, "file");
        }
        for url in ["srv/repo", "file://srv/repo", "ext::id"] {
            assert!(check(url, true).is_err(), "{url}");
        }
    }
}
