//! Listening on Portia's event server (since 0.6).
//!
//! When Portia's hello names a stream, the app keeps one connection open
//! there (Centrifugo, unidirectional server-sent events) instead of asking
//! for work every 25 seconds. The server only rings: each signal, and each
//! (re)connection, makes the app read its actions from the API until there
//! is none left, and makes an approval that waits read its answer. Nothing
//! is ever asked on a timer while listening: a read that fails ends the
//! connection, and the reconnection (after its growing wait) reads again.
//!
//! The stream is read in its own task ([`keep_listening`]); it rings the
//! rest of the app through a counter ([`serve`] drains on it,
//! [`await_answer`] reads an answer on it), and is asked to drop the
//! connection through another counter (the cuts). Everything here is
//! written against small traits and closures, so it is tested without a
//! window or a network.

use serde_json::Value;
use std::collections::hash_map::RandomState;
use std::future::Future;
use std::hash::{BuildHasher, Hasher};
use std::sync::Mutex;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};
use tokio::sync::watch;

/// The server pings every 25 s: a connection silent for this long is dead.
pub const SILENCE: Duration = Duration::from_secs(60);

/// A connection that held this long was a good one: the next loss starts
/// the waits from the beginning again. Nothing else does.
pub const STEADY: Duration = Duration::from_secs(60);

/// The longest event this app reads (its own are a few hundred bytes).
/// Longer: the connection is treated as lost.
pub const MAX_EVENT: usize = 64 * 1024;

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

/// How a connection to the stream ended.
#[derive(Debug, PartialEq)]
pub enum End {
    /// Unlinked, revoked or replaced by a newer session.
    Stopped,
    /// 4500-4999: not admitted with this token.
    Refused,
    /// The stream's address answered this HTTP status instead of a stream.
    Rejected(u16),
    /// Closed, cut, silent or never opened: come back later.
    Lost(String),
}

/// What the app does after an event.
#[derive(Debug, PartialEq)]
pub enum Step {
    /// Admitted: online, and what arrived while away is read once.
    Admitted,
    /// Read the actions (and any answer awaited).
    Ring,
    /// Keep listening.
    Listen,
    /// The connection is over.
    End(End),
}

/// Why listening stopped, for the session.
#[derive(Debug, PartialEq)]
pub enum Listened {
    /// Unlinked or replaced by a newer session.
    Stopped,
    /// Portia says the link was removed (401).
    Revoked,
    /// Back to the long poll for this session.
    NoStream,
}

/// How a drain of the actions ended.
#[derive(Debug, PartialEq)]
pub enum Drained {
    /// Portia said there is nothing left.
    Empty,
    Stopped,
    Revoked,
    Failed(String),
}

/// What hello answered when asked after the stream turned the app away.
#[derive(Debug, PartialEq)]
pub enum Hello {
    Revoked,
    /// Could not ask (network): no news.
    Failed,
    /// The stream it names now, if any (already checked by [`listen_url`]).
    Names(Option<String>),
}

/// What one read of an awaited answer gave.
#[derive(Debug, PartialEq)]
pub enum Read<R> {
    /// The wait is over, with this.
    Answer(R),
    /// Portia answered: nothing yet.
    NotYet,
    /// Portia could not be read (network, 5xx).
    Failed,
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

pub fn step(push: &Push) -> Step {
    match push {
        Push::Connected => Step::Admitted,
        Push::Signal => Step::Ring,
        Push::Nothing => Step::Listen,
        Push::Disconnect(code) if (4500..=4999).contains(code) => Step::End(End::Refused),
        Push::Disconnect(code) => Step::End(End::Lost(format!("fermé par le serveur ({code})"))),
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

/// The waits between connections. Being admitted proves nothing, nor does a
/// quick read of the actions (a server may close a moment later, each time):
/// the waits start over only once a connection held for [`STEADY`].
#[derive(Debug, Default)]
pub struct Backoff {
    failures: u32,
    up_since: Option<Instant>,
}

impl Backoff {
    /// Admitted on the channel at `now`.
    pub fn connected(&mut self, now: Instant) {
        self.up_since = Some(now);
    }

    /// The connection ended (or never opened) at `now`: how long to wait
    /// before the next one.
    pub fn lost(&mut self, now: Instant, fraction: f64) -> Duration {
        if self.up_since.take().is_some_and(|since| now.saturating_duration_since(since) >= STEADY) {
            self.failures = 0;
        }
        let wait = backoff(self.failures, fraction);
        self.failures = self.failures.saturating_add(1);
        wait
    }
}

/// The stream Portia names, if the app may send its token there: the same
/// address as Portia itself (scheme, host and port), never anywhere else,
/// with no user name, password, query or fragment.
pub fn accepted(server: &str, offered: &str) -> Option<String> {
    let server = reqwest::Url::parse(server).ok()?;
    let stream = reqwest::Url::parse(offered).ok()?;
    let web = matches!(stream.scheme(), "https" | "http");
    let plain = stream.username().is_empty()
        && stream.password().is_none()
        && stream.query().is_none()
        && stream.fragment().is_none();
    (web && plain && stream.origin() == server.origin()).then(|| offered.to_string())
}

/// Where to listen after a hello that offered `offered`: only a stream
/// [`accepted`] for this server; otherwise none (the long poll).
pub fn listen_url(server: &str, offered: Option<&str>) -> Option<String> {
    offered.and_then(|url| accepted(server, url))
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

/// An event longer than [`MAX_EVENT`].
#[derive(Debug, PartialEq)]
pub struct TooLong;

impl Events {
    /// The data of every event this chunk completes, in order.
    pub fn feed(&mut self, chunk: &[u8]) -> Result<Vec<String>, TooLong> {
        let mut done = Vec::new();
        for &byte in chunk {
            if byte != b'\n' {
                self.line.push(byte);
                if self.line.len() + self.data.as_ref().map_or(0, String::len) > MAX_EVENT {
                    return Err(TooLong);
                }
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
        Ok(done)
    }
}

/// An open stream, read chunk by chunk.
pub trait Chunks: Send {
    /// The next bytes; None when the server closed the stream.
    fn next_chunk(&mut self) -> impl Future<Output = Result<Option<Vec<u8>>, String>> + Send;
}

/// What listening needs from the rest of the app.
pub trait Line: Send {
    type Stream: Chunks;
    /// Still the session that listens (not unlinked, not replaced).
    fn current(&self) -> bool;
    /// Opens the stream at `url` with the token.
    fn open(&mut self, url: &str) -> impl Future<Output = Result<Self::Stream, End>> + Send;
    /// Admitted on the channel: the app is online.
    fn admitted(&mut self);
    /// Something may be waiting: wakes the drain and any approval waiting.
    fn rung(&mut self);
    /// The connection is over: offline until the next one.
    fn down(&mut self);
    /// Asks Portia whether the link holds and where to listen now.
    fn hello(&mut self) -> impl Future<Output = Hello> + Send;
    /// Waits before the next connection (« Réessayer maintenant » may cut it short).
    fn pause(&mut self, wait: Duration) -> impl Future<Output = ()> + Send;
    /// Where in the next wait to come back, in [0, 1).
    fn fraction(&mut self) -> f64;
    /// Listening is over: said at once, from the task that listened, so an
    /// approval waiting stops waiting for a ring that cannot come.
    fn stopped(&mut self, how: &Listened);
    fn log(&self, what: &str);
}

/// Waits until the app asks to drop the connection (never, once nobody can ask).
async fn cut_asked(cuts: &mut watch::Receiver<u64>) {
    if cuts.changed().await.is_err() {
        std::future::pending::<()>().await;
    }
}

/// Reads one open stream until it ends. Each connect reply and each signal
/// rings; nothing else does. A cut asked by the app (a read that failed)
/// ends it as lost.
pub async fn read<L: Line>(
    stream: &mut L::Stream,
    line: &mut L,
    waits: &Mutex<Backoff>,
    silence: Duration,
    cuts: &mut watch::Receiver<u64>,
) -> End {
    let mut events = Events::default();
    loop {
        let next = tokio::select! {
            next = tokio::time::timeout(silence, stream.next_chunk()) => next,
            _ = cut_asked(cuts) => return End::Lost("une lecture a échoué : reconnexion".into()),
        };
        let chunk = match next {
            Err(_) => return End::Lost(format!("aucune nouvelle du serveur depuis {} s", silence.as_secs())),
            Ok(Err(why)) => return End::Lost(why),
            Ok(Ok(None)) => return End::Lost("flux fermé".into()),
            Ok(Ok(Some(bytes))) => bytes,
        };
        let Ok(complete) = events.feed(&chunk) else {
            return End::Lost("événement trop long".into());
        };
        for data in complete {
            if !line.current() {
                return End::Stopped;
            }
            match step(&classify(&data)) {
                Step::Listen => {}
                Step::Admitted => {
                    waits.lock().unwrap().connected(Instant::now());
                    line.admitted();
                    line.rung();
                }
                Step::Ring => line.rung(),
                Step::End(end) => return end,
            }
        }
    }
}

/// Listens until the link ends or the stream turns the app away, then says
/// so ([`Line::stopped`]). After every lost connection: a random wait under
/// a cap that doubles (1 s … 30 s), then back.
///
/// Refused (4500-4999), the token is not admitted there: hello tells
/// whether the link still holds, and the app goes back to the long poll
/// for this session rather than offering the same token again. An HTTP
/// status instead of a stream: hello once, then the stream it names now.
pub async fn keep_listening<L: Line>(
    line: &mut L,
    url: String,
    waits: &Mutex<Backoff>,
    silence: Duration,
    cuts: &mut watch::Receiver<u64>,
) -> Listened {
    let how = listen_until_over(line, url, waits, silence, cuts).await;
    line.stopped(&how);
    how
}

async fn listen_until_over<L: Line>(
    line: &mut L,
    mut url: String,
    waits: &Mutex<Backoff>,
    silence: Duration,
    cuts: &mut watch::Receiver<u64>,
) -> Listened {
    loop {
        if !line.current() {
            return Listened::Stopped;
        }
        // A cut asked between two connections is answered by the next one's
        // first read: it does not drop that connection.
        cuts.borrow_and_update();
        let end = match line.open(&url).await {
            Ok(mut stream) => read(&mut stream, line, waits, silence, cuts).await,
            Err(end) => end,
        };
        line.down();
        match end {
            End::Stopped => return Listened::Stopped,
            End::Refused => {
                line.log("refusé par le serveur d'événements : vérification du lien");
                return match line.hello().await {
                    Hello::Revoked => Listened::Revoked,
                    _ => Listened::NoStream,
                };
            }
            End::Rejected(status) => {
                line.log(&format!("le serveur d'événements répond HTTP {status} : vérification du lien"));
                match line.hello().await {
                    Hello::Revoked => return Listened::Revoked,
                    Hello::Names(None) => return Listened::NoStream,
                    Hello::Names(Some(next)) => url = next,
                    Hello::Failed => {}
                }
            }
            End::Lost(why) => line.log(&format!("flux d'événements perdu : {why}")),
        }
        let fraction = line.fraction();
        let wait = waits.lock().unwrap().lost(Instant::now(), fraction);
        line.pause(wait).await;
    }
}

/// Rings: one more reason to read (on the rings), or to reconnect (on the cuts).
pub fn ring(rings: &watch::Sender<u64>) {
    rings.send_modify(|n| *n = n.wrapping_add(1));
}

/// Drains the actions each time the app is rung, until `listener` ends.
/// Rings heard before a drain starts are covered by it: they make one drain,
/// not one each. A drain that fails asks for the connection to be dropped
/// (`cut`): the reconnection, after its growing wait, rings and reads again.
/// No timer reads.
pub async fn serve<U, D, DF>(rings: &mut watch::Receiver<u64>, listener: U, mut drain: D, mut cut: impl FnMut()) -> Listened
where
    U: Future<Output = Listened>,
    D: FnMut() -> DF,
    DF: Future<Output = Drained>,
{
    tokio::pin!(listener);
    loop {
        tokio::select! {
            biased;
            ended = &mut listener => return ended,
            heard = rings.changed() => {
                if heard.is_err() {
                    return listener.await;
                }
            }
        }
        // rings.changed() marked every ring heard so far as read: this drain covers them all.
        match drain().await {
            Drained::Empty => {}
            Drained::Failed(_) => cut(),
            Drained::Stopped => return Listened::Stopped,
            Drained::Revoked => return Listened::Revoked,
        }
    }
}

/// Takes the waiting actions one at a time and handles each, until there
/// is none left (`Ok`) or taking one fails.
pub async fn drain_all<A, E, T, TF, H, HF>(mut take: T, mut handle: H) -> Result<(), E>
where
    T: FnMut() -> TF,
    TF: Future<Output = Result<Option<A>, E>>,
    H: FnMut(A) -> HF,
    HF: Future<Output = ()>,
{
    while let Some(action) = take().await? {
        handle(action).await;
    }
    Ok(())
}

/// Waits for the answer given in Portia until `deadline`. Listening
/// (`listening()`), it reads once at once, then once on each ring (each
/// signal, each reconnection, the end of listening), and the deadline is
/// only a local timer; a read that fails asks for the connection to be
/// dropped (`cut`), and the reconnection rings. Otherwise (the long poll of
/// servers without an event server, or once listening is over) it reads
/// every `poll`.
pub async fn await_answer<R, F, FF>(
    rings: &mut watch::Receiver<u64>,
    listening: impl Fn() -> bool,
    deadline: tokio::time::Instant,
    poll: Duration,
    mut read: F,
    mut cut: impl FnMut(),
) -> Option<R>
where
    F: FnMut() -> FF,
    FF: Future<Output = Read<R>>,
{
    let mut first = true;
    loop {
        if listening() {
            if !first {
                tokio::select! {
                    heard = rings.changed() => {
                        if heard.is_err() {
                            tokio::time::sleep_until(deadline).await;
                            return None;
                        }
                    }
                    _ = tokio::time::sleep_until(deadline) => return None,
                }
            }
        } else {
            if tokio::time::Instant::now() >= deadline {
                return None;
            }
            tokio::time::sleep(poll).await;
        }
        first = false;
        // A ring that comes while this read is on its way makes one more read.
        rings.borrow_and_update();
        match read().await {
            Read::Answer(answer) => return Some(answer),
            Read::NotYet => {}
            Read::Failed => {
                if listening() {
                    cut();
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::testhttp::within;
    use std::collections::VecDeque;
    use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
    use std::sync::Arc;

    fn all(chunks: &[&str]) -> Vec<String> {
        let mut events = Events::default();
        chunks.iter().flat_map(|c| events.feed(c.as_bytes()).unwrap()).collect()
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
        assert!(events.feed(b"da").unwrap().is_empty());
        assert!(events.feed(b"ta: {\"pub\"").unwrap().is_empty());
        assert!(events.feed(b":{}}\n").unwrap().is_empty());
        assert_eq!(events.feed(b"\n").unwrap(), vec!["{\"pub\":{}}"]);
        // A character cut between two chunks is not mangled.
        let word = "é".as_bytes();
        assert!(events.feed(&[b"data: ".as_slice(), &word[..1]].concat()).unwrap().is_empty());
        assert_eq!(events.feed(&[&word[1..], b"\n\n".as_slice()].concat()).unwrap(), vec!["é"]);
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
        assert!(events.feed(b"data: {\"pub\":{}}\n").unwrap().is_empty());
        // No blank line came: nothing is dispatched, the reconnection drains anyway.
    }

    #[test]
    fn an_endless_event_is_not_kept_in_memory() {
        let mut events = Events::default();
        let mut line = b"data: ".to_vec();
        line.resize(MAX_EVENT, b'x');
        assert_eq!(events.feed(&line), Ok(vec![]), "up to the limit, it is read");
        assert_eq!(events.feed(b"x"), Err(TooLong));
        // Many data lines that never end the event count together.
        let mut events = Events::default();
        let half = [b"data: ".as_slice(), &vec![b'y'; MAX_EVENT / 2], b"\n"].concat();
        assert_eq!(events.feed(&half), Ok(vec![]));
        assert_eq!(events.feed(&half), Err(TooLong));
        // A long run of short events is fine.
        let mut events = Events::default();
        for _ in 0..10_000 {
            assert_eq!(events.feed(b"data: {}\n\n"), Ok(vec!["{}".to_string()]));
        }
    }

    #[test]
    fn what_each_push_asks_for() {
        assert_eq!(step(&classify(r#"{"connect":{"subs":{"device:x":{}}}}"#)), Step::Admitted);
        assert_eq!(step(&classify(r#"{"channel":"device:x","pub":{"data":{"t":"jobs"}}}"#)), Step::Ring);
        assert_eq!(step(&classify("{}")), Step::Listen);
        assert_eq!(step(&classify("not json")), Step::Listen);
        assert_eq!(step(&classify(r#"{"join":{}}"#)), Step::Listen);
        assert_eq!(step(&Push::Disconnect(4500)), Step::End(End::Refused));
        assert_eq!(step(&Push::Disconnect(4501)), Step::End(End::Refused));
        assert_eq!(step(&Push::Disconnect(4999)), Step::End(End::Refused));
        let lost = |code: u64| matches!(step(&Push::Disconnect(code)), Step::End(End::Lost(_)));
        assert!(lost(4001), "unavailable: come back");
        assert!(lost(4499));
        assert!(lost(5000));
        assert!(lost(3001), "shutdown");
        assert!(lost(3005), "not prolonged: once more, the answer tells");
        assert!(matches!(step(&classify(r#"{"disconnect":{"reason":"?"}}"#)), Step::End(End::Lost(_))));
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

    fn halves(waits: &mut Backoff, now: Instant) -> u64 {
        waits.lost(now, 0.5).as_millis() as u64
    }

    #[test]
    fn being_admitted_does_not_start_the_waits_over() {
        let t = Instant::now();
        let mut waits = Backoff::default();
        assert_eq!(halves(&mut waits, t), 500);
        assert_eq!(halves(&mut waits, t), 1000);
        // Admitted, then cut at once (or the read after it failed): the waits keep growing.
        waits.connected(t);
        assert_eq!(halves(&mut waits, t + Duration::from_secs(1)), 2000);
        waits.connected(t);
        assert_eq!(halves(&mut waits, t + Duration::from_secs(59)), 4000);
    }

    #[test]
    fn the_waits_start_over_only_after_a_connection_that_held() {
        let t = Instant::now();
        let mut waits = Backoff::default();
        for _ in 0..4 {
            waits.lost(t, 0.5);
        }
        waits.connected(t);
        assert_eq!(halves(&mut waits, t + STEADY), 500, "up for a minute");

        for _ in 0..4 {
            waits.lost(t, 0.5);
        }
        assert_eq!(halves(&mut waits, t + STEADY * 2), 15_000, "not connected: time alone resets nothing");
        // The connection that counted is over: the next loss is counted from there.
        assert_eq!(halves(&mut waits, t + STEADY * 3), 15_000);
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

    #[test]
    fn the_token_never_goes_to_a_lookalike_address() {
        let server = "https://app.example.com";
        for offered in [
            "https://evilapp.example.com/connection/uni_sse",
            "https://app.example.com.evil.net/connection/uni_sse",
            "https://app.example.com@evil.net/connection/uni_sse",
            "http://app.example.com:443/connection/uni_sse",
            "wss://app.example.com/connection/uni_sse",
        ] {
            assert_eq!(accepted(server, offered), None, "{offered}");
        }
        // A port written out that is the scheme's own is the same address.
        let explicit = "https://app.example.com:443/connection/uni_sse";
        assert_eq!(accepted(server, explicit).as_deref(), Some(explicit));
        // Only http(s): a server address of another scheme never lets a token out.
        assert_eq!(accepted("ws://app.example.com", "ws://app.example.com/connection/uni_sse"), None);
    }

    #[test]
    fn the_stream_address_carries_nothing_but_the_address() {
        let server = "https://app.example.com";
        for offered in [
            "https://someone@app.example.com/connection/uni_sse",
            "https://someone:secret@app.example.com/connection/uni_sse",
            "https://:secret@app.example.com/connection/uni_sse",
            "https://app.example.com/connection/uni_sse?cf_connect=x",
            "https://app.example.com/connection/uni_sse?",
            "https://app.example.com/connection/uni_sse#x",
        ] {
            assert_eq!(accepted(server, offered), None, "{offered}");
        }
    }

    #[test]
    fn hello_makes_the_app_listen_only_at_an_accepted_address() {
        let server = "https://app.example.com";
        let ok = "https://app.example.com/connection/uni_sse";
        assert_eq!(listen_url(server, Some(ok)).as_deref(), Some(ok));
        assert_eq!(listen_url(server, Some("https://evil.example.net/connection/uni_sse")), None);
        assert_eq!(listen_url(server, None), None);
    }

    #[test]
    fn only_a_publication_rings_not_a_join_or_a_leave() {
        assert_eq!(classify(r#"{"channel":"device:x","join":{"info":{"user":"device:x"}}}"#), Push::Nothing);
        assert_eq!(classify(r#"{"channel":"device:x","leave":{"info":{"user":"device:x"}}}"#), Push::Nothing);
        assert_eq!(classify(r#"{"channel":"device:x","pub":{"data":{"t":"jobs"}}}"#), Push::Signal);
    }

    // ------------------------------------------------ listening, with fakes

    /// A stream that hands out its chunks, then ends (`then_close`) or stays
    /// silent forever.
    struct Script {
        chunks: VecDeque<Result<Vec<u8>, String>>,
        then_close: bool,
    }

    impl Chunks for Script {
        fn next_chunk(&mut self) -> impl Future<Output = Result<Option<Vec<u8>>, String>> + Send {
            let next = self.chunks.pop_front();
            let close = self.then_close;
            async move {
                match next {
                    Some(chunk) => chunk.map(Some),
                    None if close => Ok(None),
                    None => std::future::pending().await,
                }
            }
        }
    }

    fn script(chunks: &[&str]) -> Script {
        Script { chunks: chunks.iter().map(|c| Ok(c.as_bytes().to_vec())).collect(), then_close: true }
    }

    fn silent(chunks: &[&str]) -> Script {
        Script { then_close: false, ..script(chunks) }
    }

    /// The app as listening sees it: each call is written down.
    struct Fake {
        opens: VecDeque<Result<Script, End>>,
        hellos: VecDeque<Hello>,
        seen: Vec<String>,
        pauses: Vec<Duration>,
        current: bool,
        /// After this many pauses, the session is no longer current.
        stop_after_pauses: usize,
        /// What the app does when listening is over.
        on_stop: Option<Box<dyn FnMut() + Send>>,
    }

    fn fake(opens: Vec<Result<Script, End>>) -> Fake {
        Fake {
            opens: opens.into(),
            hellos: VecDeque::new(),
            seen: Vec::new(),
            pauses: Vec::new(),
            current: true,
            stop_after_pauses: usize::MAX,
            on_stop: None,
        }
    }

    impl Line for Fake {
        type Stream = Script;
        fn current(&self) -> bool {
            self.current
        }
        fn open(&mut self, url: &str) -> impl Future<Output = Result<Script, End>> + Send {
            self.seen.push(format!("open {url}"));
            let next = self.opens.pop_front().unwrap_or(Err(End::Stopped));
            async move { next }
        }
        fn admitted(&mut self) {
            self.seen.push("admitted".into());
        }
        fn rung(&mut self) {
            self.seen.push("rung".into());
        }
        fn down(&mut self) {
            self.seen.push("down".into());
        }
        fn hello(&mut self) -> impl Future<Output = Hello> + Send {
            self.seen.push("hello".into());
            let next = self.hellos.pop_front().unwrap_or(Hello::Failed);
            async move { next }
        }
        fn pause(&mut self, wait: Duration) -> impl Future<Output = ()> + Send {
            self.seen.push("pause".into());
            self.pauses.push(wait);
            if self.pauses.len() >= self.stop_after_pauses {
                self.current = false;
            }
            async {}
        }
        fn fraction(&mut self) -> f64 {
            0.5
        }
        fn stopped(&mut self, how: &Listened) {
            self.seen.push(format!("stopped {how:?}"));
            if let Some(on_stop) = self.on_stop.as_mut() {
                on_stop();
            }
        }
        fn log(&self, _: &str) {}
    }

    const CONNECT: &str = "data: {\"connect\":{\"subs\":{\"device:x\":{}}}}\n\n";
    const SIGNAL: &str = "data: {\"channel\":\"device:x\",\"pub\":{\"data\":{\"t\":\"jobs\"}}}\n\n";
    const PING: &str = "data: {}\n\n";
    const REFUSED: &str = "data: {\"disconnect\":{\"code\":4501,\"reason\":\"refused\"}}\n\n";

    /// A cut channel nobody uses.
    fn no_cuts() -> watch::Receiver<u64> {
        watch::channel(0u64).1
    }

    async fn read_all(line: &mut Fake, stream: &mut Script, waits: &Mutex<Backoff>) -> End {
        read(stream, line, waits, Duration::from_millis(200), &mut no_cuts()).await
    }

    async fn listening(line: &mut Fake, waits: &Mutex<Backoff>) -> Listened {
        keep_listening(line, "u1".into(), waits, Duration::from_secs(5), &mut no_cuts()).await
    }

    #[tokio::test]
    async fn the_connect_reply_and_each_signal_ring_and_nothing_else() {
        within(async move {
            let mut line = fake(vec![]);
            let waits = Mutex::new(Backoff::default());
            let mut stream = script(&["\r\n", CONNECT, PING, SIGNAL, ": comment\n\n", SIGNAL]);
            assert_eq!(read_all(&mut line, &mut stream, &waits).await, End::Lost("flux fermé".into()));
            assert_eq!(line.seen, vec!["admitted", "rung", "rung", "rung"]);
            assert!(waits.lock().unwrap().up_since.is_some(), "the connection counts as up from its connect reply");
        })
        .await
    }

    #[tokio::test]
    async fn a_refusal_ends_the_connection_as_refused_and_another_code_as_lost() {
        within(async move {
            let mut line = fake(vec![]);
            let waits = Mutex::new(Backoff::default());
            let mut stream = script(&[CONNECT, REFUSED, SIGNAL]);
            assert_eq!(read_all(&mut line, &mut stream, &waits).await, End::Refused);
            assert_eq!(line.seen, vec!["admitted", "rung"], "nothing is read after the refusal");

            let mut stream = script(&["data: {\"disconnect\":{\"code\":3001}}\n\n"]);
            assert!(matches!(read_all(&mut line, &mut stream, &waits).await, End::Lost(_)));
        })
        .await
    }

    #[tokio::test]
    async fn a_silent_broken_or_endless_stream_is_a_lost_connection() {
        within(async move {
            let mut line = fake(vec![]);
            let waits = Mutex::new(Backoff::default());
            let mut quiet = silent(&[]);
            let started = Instant::now();
            assert!(matches!(read_all(&mut line, &mut quiet, &waits).await, End::Lost(_)));
            assert!(started.elapsed() >= Duration::from_millis(200));

            let mut broken = Script { chunks: vec![Err("reset".to_string())].into(), then_close: true };
            assert_eq!(read_all(&mut line, &mut broken, &waits).await, End::Lost("reset".into()));

            let endless = format!("data: {}", "x".repeat(MAX_EVENT));
            let mut stream = script(&[&endless, SIGNAL]);
            assert_eq!(read_all(&mut line, &mut stream, &waits).await, End::Lost("événement trop long".into()));
            assert!(line.seen.is_empty());
        })
        .await
    }

    #[tokio::test]
    async fn a_session_replaced_meanwhile_stops_reading() {
        within(async move {
            let mut line = fake(vec![]);
            line.current = false;
            let waits = Mutex::new(Backoff::default());
            let mut stream = script(&[CONNECT]);
            assert_eq!(read_all(&mut line, &mut stream, &waits).await, End::Stopped);
            assert!(line.seen.is_empty());
        })
        .await
    }

    #[tokio::test]
    async fn after_each_lost_connection_it_waits_longer_then_comes_back() {
        within(async move {
            let mut line = fake(vec![Err(End::Lost("refused".into())), Ok(script(&[CONNECT])), Ok(script(&[CONNECT]))]);
            line.stop_after_pauses = 3;
            let waits = Mutex::new(Backoff::default());
            assert_eq!(listening(&mut line, &waits).await, Listened::Stopped);
            assert_eq!(
                line.pauses,
                vec![Duration::from_millis(500), Duration::from_millis(1000), Duration::from_millis(2000)],
                "a connection cut right after its connect reply does not start the waits over"
            );
            assert_eq!(
                line.seen,
                vec![
                    "open u1", "down", "pause", "open u1", "admitted", "rung", "down", "pause", "open u1", "admitted", "rung",
                    "down", "pause", "stopped Stopped",
                ]
            );
        })
        .await
    }

    #[tokio::test]
    async fn refused_it_asks_hello_and_goes_back_to_the_long_poll() {
        within(async move {
            for (hello, then) in [
                (Hello::Names(Some("u1".into())), Listened::NoStream),
                (Hello::Names(None), Listened::NoStream),
                (Hello::Failed, Listened::NoStream),
                (Hello::Revoked, Listened::Revoked),
            ] {
                let mut line = fake(vec![Ok(script(&[REFUSED])), Ok(script(&[CONNECT]))]);
                line.hellos.push_back(hello);
                let waits = Mutex::new(Backoff::default());
                assert_eq!(listening(&mut line, &waits).await, then);
                let stopped = format!("stopped {then:?}");
                assert_eq!(line.seen, vec!["open u1", "down", "hello", stopped.as_str()], "never the same token again");
            }
        })
        .await
    }

    #[tokio::test]
    async fn an_http_status_instead_of_a_stream_asks_hello_once_per_reconnection() {
        within(async move {
            // 404, Portia still names a stream (another one): it waits, then goes there.
            let mut line = fake(vec![Err(End::Rejected(404)), Err(End::Rejected(502))]);
            line.hellos = vec![Hello::Names(Some("u2".into())), Hello::Failed].into();
            line.stop_after_pauses = 2;
            let waits = Mutex::new(Backoff::default());
            assert_eq!(listening(&mut line, &waits).await, Listened::Stopped);
            assert_eq!(
                line.seen,
                vec!["open u1", "down", "hello", "pause", "open u2", "down", "hello", "pause", "stopped Stopped"]
            );
            assert_eq!(line.pauses, vec![Duration::from_millis(500), Duration::from_millis(1000)]);

            // Portia no longer names a stream: the long poll.
            let mut line = fake(vec![Err(End::Rejected(404))]);
            line.hellos.push_back(Hello::Names(None));
            let waits = Mutex::new(Backoff::default());
            assert_eq!(listening(&mut line, &waits).await, Listened::NoStream);
            assert_eq!(line.seen.last().map(String::as_str), Some("stopped NoStream"));

            let mut line = fake(vec![Err(End::Rejected(404))]);
            line.hellos.push_back(Hello::Revoked);
            let waits = Mutex::new(Backoff::default());
            assert_eq!(listening(&mut line, &waits).await, Listened::Revoked);
            assert_eq!(line.seen.last().map(String::as_str), Some("stopped Revoked"));
        })
        .await
    }

    #[tokio::test]
    async fn a_lost_connection_never_asks_hello() {
        within(async move {
            let mut line = fake(vec![Err(End::Lost("x".into())), Ok(script(&[]))]);
            line.stop_after_pauses = 2;
            let waits = Mutex::new(Backoff::default());
            listening(&mut line, &waits).await;
            assert_eq!(line.seen, vec!["open u1", "down", "pause", "open u1", "down", "pause", "stopped Stopped"]);
        })
        .await
    }

    #[tokio::test]
    async fn a_cut_drops_the_connection_and_it_comes_back_after_its_wait() {
        within(async move {
            let (cut, mut cuts) = watch::channel(0u64);
            tokio::spawn(async move {
                tokio::time::sleep(Duration::from_millis(50)).await;
                ring(&cut);
                tokio::time::sleep(Duration::from_secs(5)).await;
            });
            let mut line = fake(vec![Ok(silent(&[CONNECT])), Ok(script(&[CONNECT]))]);
            line.stop_after_pauses = 2;
            let waits = Mutex::new(Backoff::default());
            let started = Instant::now();
            let ended = keep_listening(&mut line, "u1".into(), &waits, Duration::from_secs(5), &mut cuts).await;
            assert_eq!(ended, Listened::Stopped);
            assert!(started.elapsed() < Duration::from_secs(2), "dropped when asked, not at the silence");
            assert_eq!(
                line.seen,
                vec!["open u1", "admitted", "rung", "down", "pause", "open u1", "admitted", "rung", "down", "pause", "stopped Stopped"]
            );
            assert_eq!(line.pauses, vec![Duration::from_millis(500), Duration::from_millis(1000)], "the wait keeps growing");
        })
        .await
    }

    #[tokio::test]
    async fn a_cut_asked_between_two_connections_spares_the_next_one() {
        within(async move {
            let (cut, mut cuts) = watch::channel(0u64);
            ring(&cut);
            let mut line = fake(vec![Ok(silent(&[CONNECT]))]);
            line.stop_after_pauses = 1;
            let waits = Mutex::new(Backoff::default());
            let started = Instant::now();
            keep_listening(&mut line, "u1".into(), &waits, Duration::from_millis(200), &mut cuts).await;
            assert!(started.elapsed() >= Duration::from_millis(200), "the new connection lived until its silence");
            drop(cut);
        })
        .await
    }

    // ----------------------------------------------- draining, with closures

    #[tokio::test]
    async fn a_drain_reads_until_nothing_is_left() {
        within(async move {
            let mut queue: VecDeque<u32> = vec![1, 2, 3].into();
            let mut handled = Vec::new();
            let taken = drain_all(
                || {
                    let next = queue.pop_front();
                    async move { Ok::<_, ()>(next) }
                },
                |a| {
                    handled.push(a);
                    async {}
                },
            )
            .await;
            assert_eq!(taken, Ok(()));
            assert_eq!(handled, vec![1, 2, 3]);

            let mut answers: VecDeque<Result<Option<u32>, &str>> = vec![Ok(Some(1)), Err("502"), Ok(Some(2))].into();
            let mut handled = Vec::new();
            let taken = drain_all(
                || {
                    let next = answers.pop_front().unwrap();
                    async move { next }
                },
                |a| {
                    handled.push(a);
                    async {}
                },
            )
            .await;
            assert_eq!(taken, Err("502"));
            assert_eq!(handled, vec![1]);
        })
        .await
    }

    struct Served {
        listened: Listened,
        drains: u32,
        cuts: u32,
    }

    /// Runs `serve` with drains that answer `outcomes` in order (Empty after),
    /// each taking 30 ms; `script` rings and ends the listener.
    async fn serving(
        outcomes: Vec<Drained>,
        script: impl FnOnce(watch::Sender<u64>, tokio::sync::oneshot::Sender<Listened>, Arc<Mutex<u32>>),
    ) -> Served {
        let (bell, mut rings) = watch::channel(0u64);
        let (end, ended) = tokio::sync::oneshot::channel();
        let drains = Arc::new(Mutex::new(0u32));
        let mut outcomes: VecDeque<Drained> = outcomes.into();
        let mut cuts = 0u32;
        let counter = drains.clone();
        script(bell, end, drains.clone());
        let listened = serve(
            &mut rings,
            async { ended.await.unwrap_or(Listened::Stopped) },
            || {
                *counter.lock().unwrap() += 1;
                let outcome = outcomes.pop_front().unwrap_or(Drained::Empty);
                async move {
                    tokio::time::sleep(Duration::from_millis(30)).await;
                    outcome
                }
            },
            || cuts += 1,
        )
        .await;
        let drains = *drains.lock().unwrap();
        Served { listened, drains, cuts }
    }

    #[tokio::test]
    async fn rings_heard_before_a_drain_make_one_drain() {
        within(async move {
            let served = serving(vec![], |bell, end, _| {
                tokio::spawn(async move {
                    ring(&bell);
                    ring(&bell);
                    ring(&bell);
                    tokio::time::sleep(Duration::from_millis(150)).await;
                    let _ = end.send(Listened::NoStream);
                });
            })
            .await;
            assert_eq!(served.listened, Listened::NoStream);
            assert_eq!(served.drains, 1);
        })
        .await
    }

    #[tokio::test]
    async fn a_ring_during_a_drain_makes_one_more() {
        within(async move {
            let served = serving(vec![], |bell, end, drains| {
                tokio::spawn(async move {
                    ring(&bell);
                    tokio::time::sleep(Duration::from_millis(10)).await;
                    if *drains.lock().unwrap() != 1 {
                        return; // the end is dropped: the test sees too few drains
                    }
                    ring(&bell);
                    ring(&bell);
                    tokio::time::sleep(Duration::from_millis(200)).await;
                    let _ = end.send(Listened::Stopped);
                });
            })
            .await;
            assert_eq!(served.drains, 2);
        })
        .await
    }

    #[tokio::test]
    async fn nothing_rung_nothing_read() {
        within(async move {
            let served = serving(vec![], |_bell, end, _| {
                tokio::spawn(async move {
                    tokio::time::sleep(Duration::from_millis(100)).await;
                    let _ = end.send(Listened::Revoked);
                });
            })
            .await;
            assert_eq!((served.listened, served.drains, served.cuts), (Listened::Revoked, 0, 0));
        })
        .await
    }

    #[tokio::test]
    async fn a_failed_drain_drops_the_connection_and_no_timer_reads_again() {
        within(async move {
            let served = serving(vec![Drained::Failed("502".into())], |bell, end, _| {
                tokio::spawn(async move {
                    ring(&bell);
                    tokio::time::sleep(Duration::from_millis(300)).await;
                    let _ = end.send(Listened::Stopped);
                });
            })
            .await;
            assert_eq!((served.drains, served.cuts), (1, 1), "read again only when the reconnection rings");

            let served = serving(vec![Drained::Failed("502".into())], |bell, end, _| {
                tokio::spawn(async move {
                    ring(&bell);
                    tokio::time::sleep(Duration::from_millis(100)).await;
                    ring(&bell); // the reconnection's connect reply
                    tokio::time::sleep(Duration::from_millis(100)).await;
                    let _ = end.send(Listened::Stopped);
                });
            })
            .await;
            assert_eq!((served.drains, served.cuts), (2, 1));
        })
        .await
    }

    #[tokio::test]
    async fn a_drain_to_the_end_drops_nothing() {
        within(async move {
            let served = serving(vec![Drained::Empty], |bell, end, _| {
                tokio::spawn(async move {
                    ring(&bell);
                    tokio::time::sleep(Duration::from_millis(100)).await;
                    let _ = end.send(Listened::Stopped);
                });
            })
            .await;
            assert_eq!((served.drains, served.cuts), (1, 0));
        })
        .await
    }

    #[tokio::test]
    async fn a_drain_that_meets_an_unlinked_computer_stops_listening() {
        within(async move {
            for (outcome, then) in [(Drained::Revoked, Listened::Revoked), (Drained::Stopped, Listened::Stopped)] {
                let served = serving(vec![outcome], |bell, end, _| {
                    ring(&bell);
                    // The listener never ends by itself here.
                    std::mem::forget(end);
                })
                .await;
                assert_eq!((served.listened, served.drains), (then, 1));
            }
        })
        .await
    }

    // ------------------------------------------------- waiting for an answer

    struct Waited {
        answer: Option<&'static str>,
        reads: Vec<Duration>,
        cuts: u32,
    }

    /// `await_answer` with reads that answer `script` in order (NotYet after),
    /// rings sent after `ring_after` ms each (one after another).
    async fn waiting_with(listening: bool, script: Vec<Read<&'static str>>, ring_after: &'static [u64], deadline: Duration) -> Waited {
        let (bell, mut rings) = watch::channel(0u64);
        tokio::spawn(async move {
            for after in ring_after {
                tokio::time::sleep(Duration::from_millis(*after)).await;
                ring(&bell);
            }
            tokio::time::sleep(Duration::from_secs(5)).await;
            drop(bell);
        });
        let started = Instant::now();
        let mut reads = Vec::new();
        let mut script: VecDeque<Read<&'static str>> = script.into();
        let mut cuts = 0u32;
        let answer = await_answer(
            &mut rings,
            || listening,
            tokio::time::Instant::now() + deadline,
            Duration::from_millis(40),
            || {
                reads.push(started.elapsed());
                let next = script.pop_front().unwrap_or(Read::NotYet);
                async move { next }
            },
            || cuts += 1,
        )
        .await;
        Waited { answer, reads, cuts }
    }

    async fn waiting(listening: bool, answer_at: usize, ring_after: &'static [u64], deadline: Duration) -> (Option<&'static str>, Vec<Duration>) {
        let mut script: Vec<Read<&'static str>> = (1..answer_at.min(100)).map(|_| Read::NotYet).collect();
        if answer_at < 100 {
            script.push(Read::Answer("approved"));
        }
        let waited = waiting_with(listening, script, ring_after, deadline).await;
        (waited.answer, waited.reads)
    }

    #[tokio::test]
    async fn listening_it_reads_the_answer_at_once_then_only_when_rung() {
        within(async move {
            let started = Instant::now();
            let (answer, reads) = waiting(true, usize::MAX, &[], Duration::from_millis(300)).await;
            assert_eq!(answer, None);
            assert!(started.elapsed() < Duration::from_secs(2), "given up at the deadline");
            assert_eq!(reads.len(), 1, "once at the start, then the deadline is a local timer");
            assert!(reads[0] < Duration::from_millis(30));

            let (answer, reads) = waiting(true, 3, &[50, 50], Duration::from_secs(3)).await;
            assert_eq!(answer, Some("approved"));
            assert_eq!(reads.len(), 3, "at the start, then at each ring");
            assert!(reads[2] < Duration::from_millis(500), "answered when rung, not at the deadline");
        })
        .await
    }

    #[tokio::test]
    async fn without_an_event_server_it_asks_on_its_own_as_before() {
        within(async move {
            let (answer, reads) = waiting(false, usize::MAX, &[], Duration::from_millis(300)).await;
            assert_eq!(answer, None);
            assert!(reads.len() >= 4, "every 40 ms: {reads:?}");
            assert!(reads[0] >= Duration::from_millis(40), "the first read comes after one wait, as before");

            let (answer, reads) = waiting(false, 2, &[], Duration::from_secs(3)).await;
            assert_eq!((answer, reads.len()), (Some("approved"), 2));
        })
        .await
    }

    #[tokio::test]
    async fn a_read_that_fails_while_listening_drops_the_connection_and_the_reconnection_reads_again() {
        within(async move {
            let waited = waiting_with(true, vec![Read::Failed, Read::Answer("approved")], &[80], Duration::from_secs(3)).await;
            assert_eq!(waited.answer, Some("approved"));
            assert_eq!(waited.cuts, 1);
            assert_eq!(waited.reads.len(), 2);
            assert!(waited.reads[1] >= Duration::from_millis(80), "read again at the reconnection, not on a timer");
        })
        .await
    }

    #[tokio::test]
    async fn a_read_that_fails_without_a_stream_is_simply_asked_again() {
        within(async move {
            let waited = waiting_with(false, vec![Read::Failed, Read::Answer("approved")], &[], Duration::from_secs(3)).await;
            assert_eq!((waited.answer, waited.cuts, waited.reads.len()), (Some("approved"), 0, 2));
        })
        .await
    }

    #[tokio::test]
    async fn a_ring_during_the_approvals_read_makes_one_more_read() {
        within(async move {
            let (bell, mut rings) = watch::channel(0u64);
            let bell = Arc::new(bell);
            let mut reads = 0u32;
            let started = Instant::now();
            let answer = await_answer(
                &mut rings,
                || true,
                tokio::time::Instant::now() + Duration::from_millis(800),
                Duration::from_millis(40),
                || {
                    reads += 1;
                    let (bell, n) = (bell.clone(), reads);
                    async move {
                        if n == 1 {
                            tokio::time::sleep(Duration::from_millis(30)).await;
                            ring(&bell); // decided and rung while this read was answered "not yet"
                            tokio::time::sleep(Duration::from_millis(30)).await;
                            return Read::NotYet;
                        }
                        Read::Answer("approved")
                    }
                },
                || {},
            )
            .await;
            assert_eq!(answer, Some("approved"));
            assert!(started.elapsed() < Duration::from_millis(400), "read again at once, not at the deadline");
        })
        .await
    }

    // ------------------------------------------- composed: the app's pieces together

    /// As the app does: the stream is read in its own task, which says when
    /// listening is over (clearing the flag approvals read and ringing them);
    /// the approval waits inside a drain. The stream is refused while the
    /// approval waits (hello: the long poll); the person answers in Portia
    /// 100 ms later. The approval must still get it, well before its deadline.
    #[tokio::test]
    async fn an_approval_waiting_when_the_stream_task_ends_still_hears_its_answer() {
        within(async move {
            let bell = Arc::new(watch::channel(0u64).0);
            let mut rings = bell.subscribe();
            let flag = Arc::new(AtomicBool::new(true));
            let reads = Arc::new(AtomicUsize::new(0));
            let answer: Arc<Mutex<Option<Option<&'static str>>>> = Arc::new(Mutex::new(None));
            let started = Instant::now();
            let mut line = fake(vec![Ok(script(&[REFUSED]))]);
            line.on_stop = Some(Box::new({
                let (bell, flag) = (bell.clone(), flag.clone());
                move || {
                    flag.store(false, Ordering::SeqCst);
                    ring(&bell);
                }
            }));
            let task = tokio::spawn(async move {
                tokio::time::sleep(Duration::from_millis(50)).await;
                let waits = Mutex::new(Backoff::default());
                keep_listening(&mut line, "u1".into(), &waits, Duration::from_secs(5), &mut no_cuts()).await
            });
            let mut first = true;
            let served = serve(
                &mut rings,
                async { task.await.unwrap_or(Listened::Stopped) },
                || {
                    let (bell, flag, reads, answer) = (bell.clone(), flag.clone(), reads.clone(), answer.clone());
                    let approval = std::mem::replace(&mut first, false);
                    async move {
                        if approval {
                            let mut mine = bell.subscribe();
                            let got = await_answer(
                                &mut mine,
                                || flag.load(Ordering::SeqCst),
                                tokio::time::Instant::now() + Duration::from_millis(600),
                                Duration::from_millis(40),
                                || {
                                    reads.fetch_add(1, Ordering::SeqCst);
                                    let decided = started.elapsed() > Duration::from_millis(100);
                                    async move { if decided { Read::Answer("approved") } else { Read::NotYet } }
                                },
                                || {},
                            )
                            .await;
                            *answer.lock().unwrap() = Some(got);
                        }
                        Drained::Empty
                    }
                },
                || {},
            );
            ring(&bell); // the connect reply: the drain starts and meets the approval
            assert_eq!(served.await, Listened::NoStream);
            assert_eq!(
                *answer.lock().unwrap(),
                Some(Some("approved")),
                "approved in Portia after the stream task ended: read {} time(s), gave up after {:?}",
                reads.load(Ordering::SeqCst),
                started.elapsed()
            );
            assert!(started.elapsed() < Duration::from_millis(400), "heard at once, not at the deadline");
        })
        .await
    }

    /// A stream that is admitted, then closed by the server 50 ms later, with
    /// Portia's API answering the drain in 5 ms: the waits between connections
    /// still grow (the stream does not hold), they do not start over each time.
    #[tokio::test]
    async fn a_stream_closed_shortly_after_each_connect_backs_off() {
        within(async move {
            struct Brief {
                sent: bool,
            }
            impl Chunks for Brief {
                fn next_chunk(&mut self) -> impl Future<Output = Result<Option<Vec<u8>>, String>> + Send {
                    let first = !std::mem::replace(&mut self.sent, true);
                    async move {
                        if first {
                            Ok(Some(CONNECT.as_bytes().to_vec()))
                        } else {
                            tokio::time::sleep(Duration::from_millis(50)).await;
                            Ok(None)
                        }
                    }
                }
            }
            struct Ringing {
                bell: Arc<watch::Sender<u64>>,
                pauses: Arc<Mutex<Vec<Duration>>>,
            }
            impl Line for Ringing {
                type Stream = Brief;
                fn current(&self) -> bool {
                    self.pauses.lock().unwrap().len() < 4
                }
                async fn open(&mut self, _: &str) -> Result<Brief, End> {
                    Ok(Brief { sent: false })
                }
                fn admitted(&mut self) {}
                fn rung(&mut self) {
                    ring(&self.bell);
                }
                fn down(&mut self) {}
                async fn hello(&mut self) -> Hello {
                    Hello::Failed
                }
                fn pause(&mut self, wait: Duration) -> impl Future<Output = ()> + Send {
                    self.pauses.lock().unwrap().push(wait);
                    async {}
                }
                fn fraction(&mut self) -> f64 {
                    0.5
                }
                fn stopped(&mut self, _: &Listened) {}
                fn log(&self, _: &str) {}
            }
            let bell = Arc::new(watch::channel(0u64).0);
            let mut rings = bell.subscribe();
            let pauses = Arc::new(Mutex::new(Vec::new()));
            let mut line = Ringing { bell: bell.clone(), pauses: pauses.clone() };
            let task = tokio::spawn(async move {
                let waits = Mutex::new(Backoff::default());
                keep_listening(&mut line, "u1".into(), &waits, Duration::from_secs(5), &mut no_cuts()).await
            });
            serve(
                &mut rings,
                async { task.await.unwrap_or(Listened::Stopped) },
                || async {
                    tokio::time::sleep(Duration::from_millis(5)).await;
                    Drained::Empty
                },
                || {},
            )
            .await;
            let pauses = pauses.lock().unwrap().clone();
            assert_eq!(
                pauses,
                vec![Duration::from_millis(500), Duration::from_millis(1000), Duration::from_millis(2000), Duration::from_millis(4000)],
                "a stream that never holds more than 50 ms"
            );
        })
        .await
    }
}
