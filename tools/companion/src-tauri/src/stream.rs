//! Listening on Portia's event server (since 0.5).
//!
//! When Portia's hello names a stream, the app keeps one connection open
//! there (Centrifugo, unidirectional server-sent events) instead of asking
//! for work every 25 seconds. The server only rings: each signal, and each
//! (re)connection, makes the app read its actions from the API until there
//! is none left. Nothing is ever asked on a timer.
//!
//! This module holds what can be decided without a network: reading the
//! events, what each one asks for, and how long to wait before coming back.

use serde_json::Value;
use std::collections::hash_map::RandomState;
use std::hash::{BuildHasher, Hasher};
use std::time::{Duration, SystemTime, UNIX_EPOCH};

/// The server pings every 25 s: a connection silent for this long is dead.
pub const SILENCE: Duration = Duration::from_secs(60);

const BACKOFF_FIRST: Duration = Duration::from_secs(1);
const BACKOFF_CAP: Duration = Duration::from_secs(30);

/// What one event of the stream says.
#[derive(Debug, PartialEq)]
pub enum Push {
    /// Admitted on our channel.
    Connected,
    /// Rung on our channel: work may wait.
    Signal,
    /// The server closes the connection, with its code.
    Disconnect(u64),
    /// A ping, or anything this app does not need.
    Nothing,
}

/// What the app does after an event.
#[derive(Debug, PartialEq)]
pub enum Next {
    /// Read the actions until there is none left.
    Drain,
    /// Keep listening.
    Listen,
    /// Refused (4500-4999): ask Portia whether the link still holds, then come back later.
    Refused,
    /// Closed for another reason: come back later.
    Reconnect,
}

/// Reads one event's data (`{"connect":…}`, `{"channel":…,"pub":…}`,
/// `{"disconnect":{"code":…}}`, `{}` for a ping).
pub fn classify(data: &str) -> Push {
    let Ok(Value::Object(push)) = serde_json::from_str::<Value>(data) else {
        return Push::Nothing;
    };
    if push.contains_key("connect") {
        return Push::Connected;
    }
    if push.contains_key("pub") {
        return Push::Signal;
    }
    if let Some(disconnect) = push.get("disconnect") {
        return Push::Disconnect(disconnect.get("code").and_then(Value::as_u64).unwrap_or(0));
    }
    Push::Nothing
}

pub fn next(push: &Push) -> Next {
    match push {
        // Admitted: what arrived while away is read once.
        Push::Connected | Push::Signal => Next::Drain,
        Push::Nothing => Next::Listen,
        Push::Disconnect(code) if (4500..=4999).contains(code) => Next::Refused,
        Push::Disconnect(_) => Next::Reconnect,
    }
}

/// The longest wait before coming back after `failures` failed attempts in a
/// row: 1 s, 2 s, 4 s … 30 s at most.
pub fn backoff_cap(failures: u32) -> Duration {
    BACKOFF_FIRST.saturating_mul(1u32 << failures.min(5)).min(BACKOFF_CAP)
}

/// A wait drawn between 0 and the cap, `fraction` in [0, 1): thousands of
/// computers cut off at once do not all come back at the same instant.
pub fn backoff(failures: u32, fraction: f64) -> Duration {
    backoff_cap(failures).mul_f64(fraction.clamp(0.0, 0.999_999))
}

/// A fraction in [0, 1), different in each process and at each call.
pub fn jitter() -> f64 {
    let mut hasher = RandomState::new().build_hasher();
    hasher.write_u128(SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_nanos()).unwrap_or(0));
    (hasher.finish() >> 11) as f64 / (1u64 << 53) as f64
}

/// The stream Portia names, if the app may send its token there: the same
/// address as Portia itself (scheme, host and port), never anywhere else.
pub fn accepted(server: &str, offered: &str) -> Option<String> {
    let server = reqwest::Url::parse(server).ok()?;
    let stream = reqwest::Url::parse(offered).ok()?;
    let web = matches!(stream.scheme(), "https" | "http");
    (web && stream.origin() == server.origin()).then(|| offered.to_string())
}

/// Server-sent events, read as they arrive. Lines end with `\n` (a `\r`
/// before it is dropped); a blank line ends an event; `:` starts a comment;
/// the `data` lines of one event are joined with `\n`; other fields are
/// ignored. An event the stream ends in the middle of is dropped.
#[derive(Default)]
pub struct Events {
    line: Vec<u8>,
    data: Option<String>,
}

impl Events {
    /// The data of every event this chunk completes, in order.
    pub fn feed(&mut self, chunk: &[u8]) -> Vec<String> {
        let mut done = Vec::new();
        for &byte in chunk {
            if byte != b'\n' {
                self.line.push(byte);
                continue;
            }
            if self.line.last() == Some(&b'\r') {
                self.line.pop();
            }
            let line = String::from_utf8_lossy(&std::mem::take(&mut self.line)).into_owned();
            if line.is_empty() {
                done.extend(self.data.take());
            } else {
                // A comment (`:` first) has an empty field name: ignored like every field but `data`.
                let (field, value) = match line.split_once(':') {
                    Some((field, value)) => (field, value.strip_prefix(' ').unwrap_or(value)),
                    None => (line.as_str(), ""),
                };
                if field == "data" {
                    match &mut self.data {
                        Some(data) => {
                            data.push('\n');
                            data.push_str(value);
                        }
                        None => self.data = Some(value.to_string()),
                    }
                }
            }
        }
        done
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn all(chunks: &[&str]) -> Vec<String> {
        let mut events = Events::default();
        chunks.iter().flat_map(|c| events.feed(c.as_bytes())).collect()
    }

    #[test]
    fn reads_what_centrifugo_sends() {
        // Copied from Centrifugo 6.10.4: a blank first line, then one event per push.
        let raw = "\r\ndata: {\"connect\":{\"client\":\"c1\",\"version\":\"6.10.4 OSS\",\"subs\":{\"device:alpha\":{}},\"ping\":25}}\n\n\
                   data: {\"channel\":\"device:alpha\",\"pub\":{\"data\":{\"t\":\"jobs\"}}}\n\n\
                   data: {}\n\n\
                   data: {\"disconnect\":{\"code\":4501,\"reason\":\"refused\"}}\n\n";
        let pushes: Vec<Push> = all(&[raw]).iter().map(|d| classify(d)).collect();
        assert_eq!(pushes, vec![Push::Connected, Push::Signal, Push::Nothing, Push::Disconnect(4501)]);
    }

    #[test]
    fn every_event_of_a_chunk_comes_out_the_last_one_too() {
        assert_eq!(all(&["data: a\n\ndata: b\n\ndata: c\n\n"]), vec!["a", "b", "c"]);
        assert_eq!(all(&["data: a\r\n\r\ndata: b\r\n\r\n"]), vec!["a", "b"]);
    }

    #[test]
    fn an_event_split_across_chunks_comes_out_once_whole() {
        let mut events = Events::default();
        assert!(events.feed(b"da").is_empty());
        assert!(events.feed(b"ta: {\"pub\"").is_empty());
        assert!(events.feed(b":{}}\n").is_empty());
        assert_eq!(events.feed(b"\n"), vec!["{\"pub\":{}}"]);
        // A character cut between two chunks is not mangled.
        let word = "é".as_bytes();
        assert!(events.feed(&[b"data: ".as_slice(), &word[..1]].concat()).is_empty());
        assert_eq!(events.feed(&[&word[1..], b"\n\n".as_slice()].concat()), vec!["é"]);
    }

    #[test]
    fn data_lines_are_joined_and_comments_and_other_fields_ignored() {
        assert_eq!(all(&[": ping\n\n"]), Vec::<String>::new());
        assert_eq!(all(&["event: x\nid: 3\nretry: 10\n\n"]), Vec::<String>::new(), "an event without data is none");
        assert_eq!(all(&[": hi\ndata: one\ndata:two\ndata\n\n"]), vec!["one\ntwo\n"]);
        assert_eq!(all(&["data:  spaced\n\n"]), vec![" spaced"], "only one leading space is dropped");
    }

    #[test]
    fn an_event_cut_by_the_end_of_the_stream_is_dropped() {
        let mut events = Events::default();
        assert!(events.feed(b"data: {\"pub\":{}}\n").is_empty());
        // No blank line came: nothing is dispatched, the reconnection drains anyway.
    }

    #[test]
    fn what_each_push_asks_for() {
        assert_eq!(next(&classify(r#"{"connect":{"subs":{"device:x":{}}}}"#)), Next::Drain);
        assert_eq!(next(&classify(r#"{"channel":"device:x","pub":{"data":{"t":"jobs"}}}"#)), Next::Drain);
        assert_eq!(next(&classify("{}")), Next::Listen);
        assert_eq!(next(&classify("not json")), Next::Listen);
        assert_eq!(next(&classify(r#"{"join":{}}"#)), Next::Listen);
        assert_eq!(next(&Push::Disconnect(4500)), Next::Refused);
        assert_eq!(next(&Push::Disconnect(4501)), Next::Refused);
        assert_eq!(next(&Push::Disconnect(4999)), Next::Refused);
        assert_eq!(next(&Push::Disconnect(4001)), Next::Reconnect, "unavailable: come back");
        assert_eq!(next(&Push::Disconnect(4499)), Next::Reconnect);
        assert_eq!(next(&Push::Disconnect(5000)), Next::Reconnect);
        assert_eq!(next(&Push::Disconnect(3001)), Next::Reconnect, "shutdown");
        assert_eq!(next(&Push::Disconnect(3005)), Next::Reconnect, "not prolonged: once more, the answer tells");
        assert_eq!(next(&classify(r#"{"disconnect":{"reason":"?"}}"#)), Next::Reconnect);
    }

    #[test]
    fn the_wait_doubles_up_to_thirty_seconds() {
        let caps: Vec<u64> = (0..8).map(|f| backoff_cap(f).as_secs()).collect();
        assert_eq!(caps, vec![1, 2, 4, 8, 16, 30, 30, 30]);
        assert_eq!(backoff_cap(u32::MAX), Duration::from_secs(30));
    }

    #[test]
    fn the_wait_is_drawn_below_the_cap() {
        assert_eq!(backoff(3, 0.0), Duration::ZERO);
        assert_eq!(backoff(3, 0.5), Duration::from_secs(4));
        assert!(backoff(3, 1.0) < Duration::from_secs(8));
        assert!(backoff(9, 7.0) < Duration::from_secs(30));
        for _ in 0..1000 {
            let f = jitter();
            assert!((0.0..1.0).contains(&f));
        }
        let draws: std::collections::HashSet<u64> = (0..50).map(|_| jitter().to_bits()).collect();
        assert!(draws.len() > 40, "not the same wait for everybody");
    }

    #[test]
    fn the_token_goes_only_to_portia_itself() {
        let ok = "https://app.example.com/connection/uni_sse";
        assert_eq!(accepted("https://app.example.com", ok).as_deref(), Some(ok));
        assert_eq!(accepted("https://app.example.com/", ok).as_deref(), Some(ok));
        assert_eq!(accepted("https://app.example.com", "https://evil.example.net/connection/uni_sse"), None);
        assert_eq!(accepted("https://app.example.com", "http://app.example.com/connection/uni_sse"), None);
        assert_eq!(accepted("https://app.example.com", "https://app.example.com:8443/connection/uni_sse"), None);
        assert_eq!(accepted("https://app.example.com", "file:///C:/x"), None);
        assert_eq!(accepted("https://app.example.com", "not a url"), None);
        let local = "http://localhost:8000/connection/uni_sse";
        assert_eq!(accepted("http://localhost:8000", local).as_deref(), Some(local));
    }
}
