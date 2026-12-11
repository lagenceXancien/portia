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
pub fn stream_client() -> reqwest::Client {
    reqwest::Client::builder()
        .connect_timeout(Duration::from_secs(10))
        .user_agent(concat!("Portia-Companion/", env!("CARGO_PKG_VERSION"), " (Windows)"))
        .build()
        .expect("stream client")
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

/// Opens the event server's stream with the token. The server answers 200
/// and says in the stream itself whether it admits us.
pub async fn open_stream(http: &reqwest::Client, url: &str, token: &str) -> Result<reqwest::Response, ApiError> {
    let res = http
        .post(url)
        .bearer_auth(token)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body("{}")
        .send()
        .await
        .map_err(net)?;
    match res.status().as_u16() {
        200 => Ok(res),
        s => Err(ApiError::Retry(format!("HTTP {s}"))),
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

pub async fn delete_device(http: &reqwest::Client, base: &str, token: &str) {
    let _ = http
        .delete(format!("{base}/api/companion/device"))
        .bearer_auth(token)
        .timeout(Duration::from_secs(10))
        .send()
        .await;
}
