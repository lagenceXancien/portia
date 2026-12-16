//! The Portia server protocol (JSON over HTTPS).

use serde::Deserialize;
use serde_json::{json, Value};
use std::time::Duration;

pub enum ApiError {
    /// 401: the link was revoked.
    Unauthorized,
    /// Network trouble or an unexpected answer: try again later.
    Retry(String),
}

#[derive(Deserialize)]
pub struct Pairing {
    pub id: String,
    pub code: String,
    pub secret: String,
    pub verify_url: String,
    #[serde(default = "default_expires")]
    pub expires_in: u64,
    #[serde(default = "default_interval")]
    pub interval: u64,
}
fn default_expires() -> u64 {
    600
}
fn default_interval() -> u64 {
    3
}

pub enum PairingPoll {
    Pending,
    Approved { token: String, account: Option<String> },
    Refused,
    Expired,
}

#[derive(Deserialize, Clone)]
pub struct Action {
    pub id: String,
    pub kind: String,
    #[serde(default)]
    pub params: Value,
    #[serde(default)]
    pub conversation: Option<Conversation>,
}

#[derive(Deserialize, Clone)]
pub struct Conversation {
    #[serde(default)]
    pub id: Option<String>,
}

pub fn client() -> reqwest::Client {
    reqwest::Client::builder()
        .timeout(Duration::from_secs(40))
        .connect_timeout(Duration::from_secs(10))
        .user_agent(concat!("Portia-Companion/", env!("CARGO_PKG_VERSION"), " (Windows)"))
        .build()
        .expect("http client")
}

/// For the event server's stream only: no overall time limit, the
/// connection is meant to stay open (silence is watched by the caller).
/// The token goes nowhere else: no redirect is followed, and with a Portia
/// reached over HTTPS (not on this computer), nothing but HTTPS is spoken.
pub fn stream_client(server: &str) -> reqwest::Client {
    reqwest::Client::builder()
        .connect_timeout(Duration::from_secs(10))
        .redirect(reqwest::redirect::Policy::none())
        .https_only(https_only(server))
        .user_agent(concat!("Portia-Companion/", env!("CARGO_PKG_VERSION"), " (Windows)"))
        .build()
        .expect("stream client")
}

/// Whether the stream must be reached over HTTPS: Portia is, and it is not
/// this computer (a local server for development speaks plain HTTP).
pub fn https_only(server: &str) -> bool {
    let Ok(url) = reqwest::Url::parse(server) else {
        return true;
    };
    let host = url.host_str().unwrap_or("").trim_start_matches('[').trim_end_matches(']');
    let local = host.eq_ignore_ascii_case("localhost") || host.parse::<std::net::IpAddr>().is_ok_and(|ip| ip.is_loopback());
    url.scheme() == "https" && !local
}

fn net(e: reqwest::Error) -> ApiError {
    ApiError::Retry(e.to_string())
}

fn account_name(v: &Value) -> Option<String> {
    v.get("account")?.get("name")?.as_str().map(str::to_string)
}

pub async fn create_pairing(http: &reqwest::Client, base: &str, name: &str) -> Result<Pairing, ApiError> {
    let res = http
        .post(format!("{base}/api/companion/pairings"))
        .json(&json!({ "name": name, "platform": "windows", "version": env!("CARGO_PKG_VERSION") }))
        .send()
        .await
        .map_err(net)?;
    let status = res.status().as_u16();
    if status != 200 && status != 201 {
        return Err(ApiError::Retry(format!("HTTP {status}")));
    }
    res.json::<Pairing>().await.map_err(net)
}

pub async fn poll_pairing(http: &reqwest::Client, base: &str, id: &str, secret: &str) -> Result<PairingPoll, ApiError> {
    let res = http
        .post(format!("{base}/api/companion/pairings/{id}/token"))
        .json(&json!({ "secret": secret }))
        .send()
        .await
        .map_err(net)?;
    let status = res.status().as_u16();
    let body: Value = res.json().await.unwrap_or(Value::Null);
    let state = body.get("status").and_then(Value::as_str).unwrap_or("");
    match (status, state) {
        (202, _) => Ok(PairingPoll::Pending),
        (200, "approved") => match body.get("token").and_then(Value::as_str) {
            Some(t) if !t.is_empty() => Ok(PairingPoll::Approved { token: t.to_string(), account: account_name(&body) }),
            _ => Err(ApiError::Retry("missing token".into())),
        },
        (410, "refused") => Ok(PairingPoll::Refused),
        (410, _) | (404, _) => Ok(PairingPoll::Expired),
        _ => Err(ApiError::Retry(format!("HTTP {status}"))),
    }
}

/// What Portia answers to hello.
pub struct HelloReply {
    pub account: Option<String>,
    /// Where to listen instead of asking for work; absent: keep the long poll.
    pub stream: Option<String>,
}

fn stream_url(v: &Value) -> Option<String> {
    v.get("stream")?.get("url")?.as_str().filter(|u| !u.is_empty()).map(str::to_string)
}

pub async fn hello(http: &reqwest::Client, base: &str, token: &str, body: &Value) -> Result<HelloReply, ApiError> {
    let res = http
        .post(format!("{base}/api/companion/hello"))
        .bearer_auth(token)
        .json(body)
        .send()
        .await
        .map_err(net)?;
    match res.status().as_u16() {
        401 => Err(ApiError::Unauthorized),
        200..=299 => {
            let v: Value = res.json().await.unwrap_or(Value::Null);
            Ok(HelloReply { account: account_name(&v), stream: stream_url(&v) })
        }
        s => Err(ApiError::Retry(format!("HTTP {s}"))),
    }
}

pub async fn next_action(http: &reqwest::Client, base: &str, token: &str) -> Result<Option<Action>, ApiError> {
    let res = http
        .get(format!("{base}/api/companion/actions/next"))
        .bearer_auth(token)
        .send()
        .await
        .map_err(net)?;
    match res.status().as_u16() {
        204 => Ok(None),
        401 => Err(ApiError::Unauthorized),
        200 => res.json::<Action>().await.map(Some).map_err(net),
        s => Err(ApiError::Retry(format!("HTTP {s}"))),
    }
}

/// The oldest action waiting, answered at once (rung, or just connected):
/// None when there is none.
pub async fn take_action(http: &reqwest::Client, base: &str, token: &str) -> Result<Option<Action>, ApiError> {
    let res = http
        .get(format!("{base}/api/companion/actions/next?wait=0"))
        .bearer_auth(token)
        .timeout(Duration::from_secs(15))
        .send()
        .await
        .map_err(net)?;
    match res.status().as_u16() {
        204 => Ok(None),
        401 => Err(ApiError::Unauthorized),
        200 => res.json::<Action>().await.map(Some).map_err(net),
        s => Err(ApiError::Retry(format!("HTTP {s}"))),
    }
}

/// Why the stream did not open.
#[derive(Debug, PartialEq)]
pub enum StreamError {
    /// Something else than a stream answered there (404, 502, a redirect…).
    Status(u16),
    /// Network trouble.
    Net(String),
}

/// Opens the event server's stream with the token. The server answers 200
/// and says in the stream itself whether it admits us (a refused token is
/// a disconnect in the stream, never a 401).
pub async fn open_stream(http: &reqwest::Client, url: &str, token: &str) -> Result<reqwest::Response, StreamError> {
    let res = http
        .post(url)
        .bearer_auth(token)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body("{}")
        .send()
        .await
        .map_err(|e| StreamError::Net(e.to_string()))?;
    match res.status().as_u16() {
        200 => Ok(res),
        s => Err(StreamError::Status(s)),
    }
}

/// The decision given in Portia for a gated action, as sent
/// ("approved", "refused", "always_folder", "conversation_hour"); None = not yet.
pub async fn web_decision(http: &reqwest::Client, base: &str, token: &str, id: &str) -> Result<Option<String>, ApiError> {
    let res = http
        .get(format!("{base}/api/companion/actions/{id}"))
        .bearer_auth(token)
        .timeout(Duration::from_secs(10))
        .send()
        .await
        .map_err(net)?;
    match res.status().as_u16() {
        401 => Err(ApiError::Unauthorized),
        200 => {
            let v: Value = res.json().await.map_err(net)?;
            Ok(v.get("decision").and_then(Value::as_str).filter(|d| !d.is_empty()).map(str::to_string))
        }
        s => Err(ApiError::Retry(format!("HTTP {s}"))),
    }
}

pub enum ResultError {
    Unauthorized,
    /// The server no longer wants this result (unknown or expired action).
    Gone,
    Retry,
}

pub async fn post_result(http: &reqwest::Client, base: &str, token: &str, id: &str, body: &Value) -> Result<(), ResultError> {
    let res = http
        .post(format!("{base}/api/companion/actions/{id}/result"))
        .bearer_auth(token)
        .json(body)
        .send()
        .await
        .map_err(|_| ResultError::Retry)?;
    match res.status().as_u16() {
        200..=299 => Ok(()),
        401 => Err(ResultError::Unauthorized),
        s if (400..500).contains(&s) && s != 408 && s != 429 => Err(ResultError::Gone),
        _ => Err(ResultError::Retry),
    }
}

/// Why the file of an import did not end up in the project.
pub enum SendError {
    /// 401: the link was revoked.
    Unauthorized,
    /// Portia refused it and says why (too heavy, not the file asked, the
    /// project refused it): the import is over.
    Refused(String),
    /// The network or Portia failed: the file did not arrive.
    Failed,
}

/// Longest an import may take to send: under the 7 minutes after which
/// Portia gives up an action the computer took (PR 8), with room left for
/// Portia to file a large video once it has it.
pub const SEND_LIMIT: Duration = Duration::from_secs(330);

/// Sends the file of an import, read from disk as it goes, never whole in
/// memory. Portia files it in the project and ends the action itself; what
/// it answers is the action's output.
pub async fn send_file(base: &str, token: &str, id: &str, file: &crate::actions::PreparedImport) -> Result<Value, SendError> {
    let handle = tokio::fs::File::open(&file.path).await.map_err(|_| SendError::Failed)?;
    let part = reqwest::multipart::Part::stream_with_length(reqwest::Body::from(handle), file.size).file_name(file.name.clone());
    let res = reqwest::Client::builder()
        .connect_timeout(Duration::from_secs(10))
        .timeout(SEND_LIMIT)
        .user_agent(concat!("Portia-Companion/", env!("CARGO_PKG_VERSION"), " (Windows)"))
        .build()
        .map_err(|_| SendError::Failed)?
        .post(format!("{base}/api/companion/actions/{id}/file"))
        .bearer_auth(token)
        .multipart(reqwest::multipart::Form::new().part("file", part))
        .send()
        .await
        .map_err(|_| SendError::Failed)?;
    let status = res.status().as_u16();
    let body: Value = res.json().await.unwrap_or(Value::Null);
    match status {
        200..=299 => Ok(body),
        401 => Err(SendError::Unauthorized),
        400..=499 => Err(SendError::Refused(
            body["message"].as_str().unwrap_or("Portia a refusé ce fichier.").to_string(),
        )),
        _ => Err(SendError::Failed),
    }
}

pub async fn delete_device(http: &reqwest::Client, base: &str, token: &str) {
    let _ = http
        .delete(format!("{base}/api/companion/device"))
        .bearer_auth(token)
        .timeout(Duration::from_secs(10))
        .send()
        .await;
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::testhttp::within;
    use crate::testhttp::serve_once;
    use crate::testhttp::serve_routes;

    fn request_line(request: &str) -> &str {
        request.lines().next().unwrap_or("")
    }

    fn has_header(request: &str, header: &str) -> bool {
        request.lines().any(|l| l.eq_ignore_ascii_case(header))
    }

    #[tokio::test]
    async fn rung_the_app_reads_at_once_and_never_long_polls() {
        within(async move {
            let (base, seen) = serve_once("HTTP/1.1 204 No Content\r\nContent-Length: 0\r\n\r\n");
            let taken = take_action(&client(), &base, "pc_tok").await;
            assert!(matches!(taken, Ok(None)), "204: nothing waits");
            let request = seen.recv().unwrap();
            assert_eq!(request_line(&request), "GET /api/companion/actions/next?wait=0 HTTP/1.1");
            assert!(has_header(&request, "authorization: Bearer pc_tok"));
        })
        .await
    }

    #[tokio::test]
    async fn an_action_waiting_is_read_and_a_revoked_token_is_told() {
        within(async move {
            let body = r#"{"id":"a1","kind":"list_folder","params":{"path":"C:\\"}}"#;
            let reply: &'static str =
                Box::leak(format!("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\n\r\n{body}", body.len()).into_boxed_str());
            let (base, _) = serve_once(reply);
            match take_action(&client(), &base, "pc_tok").await {
                Ok(Some(action)) => assert_eq!((action.id.as_str(), action.kind.as_str()), ("a1", "list_folder")),
                _ => panic!("the waiting action is read"),
            }

            let (base, _) = serve_once("HTTP/1.1 401 Unauthorized\r\nContent-Length: 0\r\n\r\n");
            assert!(matches!(take_action(&client(), &base, "pc_tok").await, Err(ApiError::Unauthorized)));
        })
        .await
    }

    /// At most once (PR 8): Portia answers 409 to a result it no longer waits for (the action was given up); the app
    /// must take that as Gone and stop, not as a failure to try again.
    #[tokio::test]
    async fn a_result_portia_no_longer_waits_for_is_gone_not_retried() {
        within(async move {
            for (status, expected) in [
                (200u16, "ok"),
                (401, "unauthorized"),
                (404, "gone"),
                (409, "gone"),
                (410, "gone"),
                (408, "retry"),
                (429, "retry"),
                (503, "retry"),
            ] {
                let (base, _) = serve_routes(move |_| (status, "application/json", "{}".to_string()));
                let got = match post_result(&client(), &base, "pc_tok", "a1", &json!({ "status": "done" })).await {
                    Ok(()) => "ok",
                    Err(ResultError::Unauthorized) => "unauthorized",
                    Err(ResultError::Gone) => "gone",
                    Err(ResultError::Retry) => "retry",
                };
                assert_eq!(got, expected, "HTTP {status}");
            }
        })
        .await
    }

    /// PR 3: the file goes to its own route, multipart, with the token, and
    /// what Portia says of a refusal is kept.
    #[tokio::test]
    async fn an_import_sends_the_file_itself_and_keeps_portias_refusal() {
        within(async move {
            let tmp = tempfile::tempdir().unwrap();
            let path = tmp.path().join("Devis.pdf");
            std::fs::write(&path, "%PDF-contenu").unwrap();
            let file = crate::actions::PreparedImport { path, name: "Devis.pdf".into(), size: 12 };

            let body = r#"{"target":"document","id":"doc-1"}"#;
            let reply: &'static str =
                Box::leak(format!("HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: {}\r\n\r\n{body}", body.len()).into_boxed_str());
            let (base, seen) = serve_once(reply);
            match send_file(&base, "pc_tok", "a1", &file).await {
                Ok(v) => assert_eq!(v["id"], "doc-1"),
                _ => panic!("the file is filed"),
            }
            let request = seen.recv().unwrap();
            assert_eq!(request_line(&request), "POST /api/companion/actions/a1/file HTTP/1.1");
            assert!(has_header(&request, "authorization: Bearer pc_tok"));
            assert!(request.contains("name=\"file\"; filename=\"Devis.pdf\""));
            assert!(request.contains("\r\n\r\n%PDF-contenu\r\n"), "the file's own bytes");

            let (base, _) = serve_routes(|_| (413, "application/json", r#"{"message":"Trop gros."}"#.to_string()));
            assert!(matches!(send_file(&base, "pc_tok", "a1", &file).await, Err(SendError::Refused(m)) if m == "Trop gros."));
            let (base, _) = serve_routes(|_| (401, "application/json", "{}".to_string()));
            assert!(matches!(send_file(&base, "pc_tok", "a1", &file).await, Err(SendError::Unauthorized)));
            let (base, _) = serve_routes(|_| (502, "text/html", "".to_string()));
            assert!(matches!(send_file(&base, "pc_tok", "a1", &file).await, Err(SendError::Failed)));
        })
        .await
    }

    #[test]
    fn hello_names_a_stream_only_with_a_url() {
        assert_eq!(stream_url(&json!({"stream": {"url": "https://p.example/connection/uni_sse"}})).as_deref(), Some("https://p.example/connection/uni_sse"));
        assert_eq!(stream_url(&json!({"stream": {"url": ""}})), None, "an empty url is no stream");
        assert_eq!(stream_url(&json!({"stream": {}})), None);
        assert_eq!(stream_url(&json!({"device": {}})), None);
        assert_eq!(stream_url(&json!({"stream": {"url": 42}})), None);
    }

    #[tokio::test]
    async fn the_stream_is_opened_with_the_token() {
        within(async move {
            let (base, seen) = serve_once("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nContent-Length: 0\r\n\r\n");
            let url = format!("{base}/connection/uni_sse");
            assert!(open_stream(&stream_client(&base), &url, "pc_tok").await.is_ok());
            let request = seen.recv().unwrap();
            assert_eq!(request_line(&request), "POST /connection/uni_sse HTTP/1.1");
            assert!(has_header(&request, "authorization: Bearer pc_tok"));
            assert!(request.ends_with("\r\n\r\n{}"), "an empty connect command");
        })
        .await
    }

    #[tokio::test]
    async fn the_stream_follows_no_redirect_and_says_what_answered_instead() {
        within(async move {
            let (base, _) = serve_once("HTTP/1.1 302 Found\r\nLocation: https://evil.example.net/steal\r\nContent-Length: 0\r\n\r\n");
            let url = format!("{base}/connection/uni_sse");
            assert_eq!(open_stream(&stream_client(&base), &url, "pc_tok").await.err(), Some(StreamError::Status(302)));

            let (base, _) = serve_once("HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n");
            let url = format!("{base}/connection/uni_sse");
            assert_eq!(open_stream(&stream_client(&base), &url, "pc_tok").await.err(), Some(StreamError::Status(404)));
        })
        .await
    }

    #[tokio::test]
    async fn for_a_portia_reached_over_https_the_stream_speaks_nothing_else() {
        within(async move {
            let (base, _) = serve_once("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
            let url = format!("{base}/connection/uni_sse");
            let opened = open_stream(&stream_client("https://app.example.com"), &url, "pc_tok").await;
            assert!(matches!(opened, Err(StreamError::Net(_))), "plain HTTP refused before anything is sent");
        })
        .await
    }

    #[test]
    fn https_is_required_unless_portia_runs_on_this_computer() {
        assert!(https_only("https://app.example.com"));
        assert!(https_only("https://app.example.com:8443/"));
        assert!(!https_only("http://app.example.com"), "an http Portia: the stream is accepted on its address only");
        assert!(!https_only("https://localhost:8000"));
        assert!(!https_only("https://LOCALHOST"));
        assert!(!https_only("https://127.0.0.1:8000"));
        assert!(!https_only("https://127.8.9.10"));
        assert!(!https_only("https://[::1]:8000"));
        assert!(https_only("https://localhost.example.com"));
        assert!(https_only("not a url"));
    }
}
