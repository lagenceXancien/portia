//! Application state, the link with Portia (pairing, waiting for work,
//! results), approvals (decided in Portia, never on this computer), tray and
//! window.
//!
//! Since 0.3 the app is a silent engine: everything is driven from the
//! Portia web page and Chat. The window only shows the link status and the
//! pairing flow.
//!
//! Since 0.5, when Portia's hello names an event server, the app listens
//! there and reads its actions each time it is rung and once each time it
//! connects; an approval waiting reads its answer the same way. It never
//! asks on a timer. Without it, the long poll goes on (see `stream`).

use crate::actions;
use crate::api::{self, ApiError, PairingPoll, ResultError};
use crate::guard::{display, Guard};
use crate::places;
use crate::store::{self, Activity, Config, Folder, Paths};
use crate::stream::{self, Drained, Hello, Listened};
use serde::Serialize;
use serde_json::{json, Value};
use std::future::Future;
use std::path::PathBuf;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tauri::menu::{CheckMenuItem, Menu, MenuItem, PredefinedMenuItem};
use tauri::tray::{MouseButton, MouseButtonState, TrayIconBuilder, TrayIconEvent};
use tauri::{AppHandle, Emitter, Manager, WindowEvent};
use tauri_plugin_autostart::{MacosLauncher, ManagerExt as AutostartExt};
use tauri_plugin_dialog::DialogExt;
use tauri_plugin_opener::OpenerExt;
use tokio::sync::oneshot;

const APPROVAL_TIMEOUT: Duration = Duration::from_secs(120);
const DECISION_POLL: Duration = Duration::from_millis(1500);
const MSG_REFUSED: &str = "La personne a refusé dans Portia.";
const MSG_NO_ANSWER: &str = "Personne n'a répondu dans Portia.";
const MSG_UNKNOWN: &str = "Cette action n'est pas connue de cette version de Portia. Mettez l'application à jour.";
const MSG_UNREACHABLE: &str =
    "Impossible de joindre Portia. Vérifiez la connexion à Internet et l'adresse de Portia, puis réessayez.";
const NOTE_RULE: &str = "Autorisé (règle)";
const NOTE_PORTIA: &str = "Autorisé dans Portia";
const GRANT_MS: i64 = 60 * 60 * 1000;

// ------------------------------------------------------------------- state

#[derive(Clone, Copy, PartialEq, Serialize)]
#[serde(rename_all = "snake_case")]
enum Screen {
    NotLinked,
    Pairing,
    Linked,
}

#[derive(Clone, Serialize)]
struct PairingView {
    code: String,
    expires_at_ms: i64,
}

/// A decision given in Portia for a gated action.
#[derive(Debug, PartialEq)]
enum Choice {
    Approve,
    Refuse,
    /// Approve, and allow every later write in that authorized folder.
    AlwaysFolder,
    /// Approve, and allow commands of that conversation for one hour.
    ConversationHour,
}

/// Reads a `decision` value. The two "standing" values only make sense for
/// their own kind (and, for commands, with a conversation id); anywhere else
/// they mean a plain approval. Unknown values: keep waiting.
fn choice_for(kind: &str, decision: &str, has_conversation: bool) -> Option<Choice> {
    match decision {
        "approved" => Some(Choice::Approve),
        "refused" => Some(Choice::Refuse),
        "always_folder" if kind == "write_file" => Some(Choice::AlwaysFolder),
        "conversation_hour" if kind == "run_command" && has_conversation => Some(Choice::ConversationHour),
        "always_folder" | "conversation_hour" => Some(Choice::Approve),
        _ => None,
    }
}

/// Commands allowed for one conversation, in memory only.
#[derive(Clone)]
struct Grant {
    conversation_id: String,
    expires_at_ms: i64,
}

struct Inner {
    config: Config,
    screen: Screen,
    pairing: Option<PairingView>,
    verify_url: Option<String>,
    token: Option<String>,
    online: bool,
    message: Option<String>,
    activity: Vec<Activity>,
    hello_needed: bool,
    grants: Vec<Grant>,
    /// Where to listen, as the last hello said; None: the long poll.
    stream_url: Option<String>,
    /// The session listens on the event server (connected or coming back).
    listening: bool,
    /// The event server's stream is open and admitted us.
    stream_up: bool,
}

impl Inner {
    fn live_grant(&mut self, conversation_id: &str) -> bool {
        let now = now_ms();
        self.grants.retain(|g| g.expires_at_ms > now);
        self.grants.iter().any(|g| g.conversation_id == conversation_id)
    }

    fn folder_paths(&self) -> Vec<String> {
        self.config.folders.iter().map(|f| f.path.clone()).collect()
    }

    /// What Portia answered to hello: the account's name, and where to
    /// listen (only an address `stream::accepted` for this server: the token
    /// goes nowhere else). Returns whether the settings changed.
    fn heard_hello(&mut self, reply: api::HelloReply) -> bool {
        self.hello_needed = false;
        self.stream_url = stream::listen_url(&self.config.server_url, reply.stream.as_deref());
        if reply.stream.is_some() && self.stream_url.is_none() {
            log("flux d'événements ignoré : il n'est pas à l'adresse de Portia");
        }
        if reply.account.is_some() && reply.account != self.config.account_name {
            self.config.account_name = reply.account;
            return true;
        }
        false
    }

    /// A hello failed: offline, unless the event server's stream is open
    /// (it alone says whether Portia can reach this computer). Returns
    /// whether the flag changed.
    fn hello_failed(&mut self) -> bool {
        let changed = self.online && !self.stream_up;
        if changed {
            self.online = false;
        }
        changed
    }
}

#[derive(Clone, Serialize)]
struct Snapshot {
    screen: Screen,
    server_url: String,
    default_server: &'static str,
    computer_name: String,
    version: &'static str,
    account_name: Option<String>,
    online: bool,
    message: Option<String>,
    pairing: Option<PairingView>,
}

pub struct Core {
    inner: Mutex<Inner>,
    http: reqwest::Client,
    generation: AtomicU64,
    paths: Paths,
    /// « Réessayer maintenant »: cuts short the wait before reconnecting.
    wake: tokio::sync::Notify,
    /// Rung on each signal and each connection of the event server (and when
    /// listening stops): the drain and the approvals waiting read then.
    rings: tokio::sync::watch::Sender<u64>,
}

type Shared = Arc<Core>;

fn core(app: &AppHandle) -> Shared {
    app.state::<Shared>().inner().clone()
}

impl Core {
    fn current(&self, generation: u64) -> bool {
        self.generation.load(Ordering::SeqCst) == generation
    }
    fn bump(&self) -> u64 {
        self.generation.fetch_add(1, Ordering::SeqCst) + 1
    }
}

fn now_ms() -> i64 {
    chrono::Utc::now().timestamp_millis()
}

fn computer_name() -> String {
    std::env::var("COMPUTERNAME").unwrap_or_else(|_| "Ordinateur Windows".into())
}

fn log(msg: &str) {
    eprintln!("[portia {}] {msg}", chrono::Local::now().format("%H:%M:%S"));
}

fn dev_env(name: &str) -> Option<String> {
    if cfg!(debug_assertions) {
        std::env::var(name).ok()
    } else {
        None
    }
}

fn snapshot(core: &Core) -> Snapshot {
    let i = core.inner.lock().unwrap();
    Snapshot {
        screen: i.screen,
        server_url: i.config.server_url.clone(),
        default_server: store::DEFAULT_SERVER,
        computer_name: computer_name(),
        version: env!("CARGO_PKG_VERSION"),
        account_name: i.config.account_name.clone(),
        online: i.online,
        message: i.message.clone(),
        pairing: i.pairing.clone(),
    }
}

fn emit(app: &AppHandle) {
    let snap = snapshot(&core(app));
    // The window is usually hidden: the tray tooltip carries the status too.
    if let Some(tray) = app.tray_by_id("portia") {
        let tip = match snap.screen {
            Screen::Linked if snap.online => "Portia : relié".to_string(),
            Screen::Linked => "Portia : hors ligne".to_string(),
            _ => "Portia : pas relié".to_string(),
        };
        let _ = tray.set_tooltip(Some(tip));
    }
    let _ = app.emit("state", snap);
}

fn set_online(app: &AppHandle, online: bool) {
    let c = core(app);
    let changed = {
        let mut i = c.inner.lock().unwrap();
        let changed = i.online != online;
        i.online = online;
        changed
    };
    if changed {
        log(if online { "en ligne" } else { "hors ligne" });
        emit(app);
    }
}

/// A hello failed: offline, unless the event server's stream is open.
fn hello_failed(app: &AppHandle) {
    if core(app).inner.lock().unwrap().hello_failed() {
        log("hors ligne");
        emit(app);
    }
}

// ---------------------------------------------------------------- window

fn show_main(app: &AppHandle) {
    if let Some(w) = app.get_webview_window("main") {
        let _ = w.show();
        let _ = w.unminimize();
        let _ = w.set_focus();
    }
}

// ------------------------------------------------------------- unlinking

fn local_unlink(app: &AppHandle, message: Option<&str>) {
    let c = core(app);
    store::delete_token();
    {
        let mut i = c.inner.lock().unwrap();
        i.token = None;
        i.screen = Screen::NotLinked;
        i.pairing = None;
        i.online = false;
        i.message = message.map(str::to_string);
        i.config.account_name = None;
        i.grants.clear();
        i.stream_url = None;
        i.stream_up = false;
        store::save_config(&c.paths, &i.config);
    }
    emit(app);
}

/// A 401 from the server: the link was removed from Portia.
fn revoked(app: &AppHandle, generation: u64) {
    let c = core(app);
    if c
        .generation
        .compare_exchange(generation, generation + 1, Ordering::SeqCst, Ordering::SeqCst)
        .is_ok()
    {
        log("lien retiré par le serveur (401)");
        local_unlink(
            app,
            Some("Cet ordinateur n'est plus relié à Portia : le lien a été retiré depuis Portia. Vous pouvez le relier à nouveau."),
        );
    }
}

// ---------------------------------------------------------------- pairing

async fn begin_pairing(app: AppHandle) {
    let c = core(&app);
    let base = {
        let mut i = c.inner.lock().unwrap();
        if i.screen != Screen::NotLinked {
            return;
        }
        i.screen = Screen::Pairing;
        i.pairing = None;
        i.message = None;
        i.config.server_url.clone()
    };
    let generation = c.bump();
    emit(&app);

    let pairing = match api::create_pairing(&c.http, &base, &computer_name()).await {
        Ok(p) => p,
        Err(e) => {
            if let ApiError::Retry(why) = e {
                log(&format!("jumelage impossible : {why}"));
            }
            if c.current(generation) {
                let mut i = c.inner.lock().unwrap();
                i.screen = Screen::NotLinked;
                i.message = Some(MSG_UNREACHABLE.into());
            }
            emit(&app);
            return;
        }
    };
    if !c.current(generation) {
        return;
    }
    let expires = Instant::now() + Duration::from_secs(pairing.expires_in.max(30));
    {
        let mut i = c.inner.lock().unwrap();
        i.pairing = Some(PairingView {
            code: pairing.code.clone(),
            expires_at_ms: now_ms() + pairing.expires_in.max(30) as i64 * 1000,
        });
        i.verify_url = Some(pairing.verify_url.clone());
    }
    emit(&app);
    log(&format!("code de jumelage {}", pairing.code));
    if dev_env("PORTIA_COMPANION_AUTO_PAIR").as_deref() != Some("1") {
        open_verify_url(&app);
    }

    let interval = Duration::from_secs(pairing.interval.clamp(1, 30));
    loop {
        tokio::time::sleep(interval).await;
        if !c.current(generation) {
            return;
        }
        if Instant::now() > expires {
            pairing_failed(&app, generation, "Le code a expiré. Recommencez pour obtenir un nouveau code.");
            return;
        }
        match api::poll_pairing(&c.http, &base, &pairing.id, &pairing.secret).await {
            Ok(PairingPoll::Pending) | Err(_) => continue,
            Ok(PairingPoll::Refused) => {
                pairing_failed(&app, generation, "Le jumelage a été refusé dans Portia.");
                return;
            }
            Ok(PairingPoll::Expired) => {
                pairing_failed(&app, generation, "Le code a expiré. Recommencez pour obtenir un nouveau code.");
                return;
            }
            Ok(PairingPoll::Approved { token, account }) => {
                if !c.current(generation) {
                    return;
                }
                if let Err(e) = store::save_token(&token) {
                    pairing_failed(&app, generation, &e);
                    return;
                }
                {
                    let mut i = c.inner.lock().unwrap();
                    i.token = Some(token);
                    i.screen = Screen::Linked;
                    i.pairing = None;
                    i.verify_url = None;
                    i.online = true;
                    i.hello_needed = true;
                    i.config.account_name = account;
                    store::save_config(&c.paths, &i.config);
                }
                log("relié");
                emit(&app);
                tauri::async_runtime::spawn(session(app.clone(), generation));
                return;
            }
        }
    }
}

fn pairing_failed(app: &AppHandle, generation: u64, message: &str) {
    let c = core(app);
    if !c.current(generation) {
        return;
    }
    c.bump();
    {
        let mut i = c.inner.lock().unwrap();
        i.screen = Screen::NotLinked;
        i.pairing = None;
        i.verify_url = None;
        i.message = Some(message.into());
    }
    emit(app);
}

/// Only web pages: never let the server open a local file or program.
fn open_web(app: &AppHandle, url: &str) {
    if url.starts_with("https://") || url.starts_with("http://") {
        let _ = app.opener().open_url(url, None::<&str>);
    }
}

fn open_verify_url(app: &AppHandle) {
    let url = core(app).inner.lock().unwrap().verify_url.clone();
    if let Some(url) = url {
        open_web(app, &url);
    }
}

// ---------------------------------------------------------------- session

fn hello_body(config: &Config) -> Value {
    let rules: Vec<Value> = config
        .write_rules
        .iter()
        .map(|path| {
            let label = config.folders.iter().find(|f| f.path.eq_ignore_ascii_case(path)).map(|f| f.label.clone());
            json!({ "path": path, "label": label.unwrap_or_else(|| path.clone()) })
        })
        .collect();
    json!({
        "name": computer_name(),
        "platform": "windows",
        "version": env!("CARGO_PKG_VERSION"),
        "folders": config.folders,
        "rules": rules,
        "places": places::places()
            .into_iter()
            .map(|(label, path)| json!({ "label": label, "path": path }))
            .collect::<Vec<_>>(),
    })
}

async fn send_hello(app: &AppHandle) -> Result<(), ApiError> {
    let c = core(app);
    let (base, token, body) = {
        let i = c.inner.lock().unwrap();
        let token = i.token.clone().ok_or(ApiError::Unauthorized)?;
        (i.config.server_url.clone(), token, hello_body(&i.config))
    };
    let reply = api::hello(&c.http, &base, &token, &body).await?;
    let listening = {
        let mut i = c.inner.lock().unwrap();
        if i.heard_hello(reply) {
            store::save_config(&c.paths, &i.config);
        }
        i.stream_url.is_some()
    };
    log("hello envoyé");
    // Listening, the app is online while its stream is open, not because Portia answered.
    if !listening {
        set_online(app, true);
    }
    emit(app);
    Ok(())
}

/// Folders or rules changed: tell Portia. Sent before the action's result,
/// so Portia already knows the new list when it reads the result.
async fn hello_now(app: &AppHandle) {
    let c = core(app);
    c.inner.lock().unwrap().hello_needed = true;
    let generation = c.generation.load(Ordering::SeqCst);
    match send_hello(app).await {
        Err(ApiError::Unauthorized) => revoked(app, generation),
        Err(ApiError::Retry(_)) => hello_failed(app), // the session loop retries
        Ok(()) => {}
    }
}

async fn session(app: AppHandle, generation: u64) {
    let c = core(&app);
    let mut backoff = 1u64;
    // Turned away by the event server once: the long poll until the next session.
    let mut may_listen = true;
    log("boucle des actions démarrée");
    loop {
        if !c.current(generation) {
            return;
        }
        let (base, token, need_hello) = {
            let i = c.inner.lock().unwrap();
            match &i.token {
                Some(t) => (i.config.server_url.clone(), t.clone(), i.hello_needed),
                None => return,
            }
        };
        if need_hello {
            match send_hello(&app).await {
                Ok(()) => backoff = 1,
                Err(ApiError::Unauthorized) => return revoked(&app, generation),
                Err(ApiError::Retry(why)) => {
                    log(&format!("hello impossible : {why}"));
                    hello_failed(&app);
                    tokio::time::sleep(Duration::from_secs(backoff)).await;
                    backoff = (backoff * 2).min(30);
                    continue;
                }
            }
        }
        let listen_at = c.inner.lock().unwrap().stream_url.clone().filter(|_| may_listen);
        if let Some(url) = listen_at {
            match listen(&app, generation, url).await {
                Listened::Stopped => return,
                Listened::Revoked => return revoked(&app, generation),
                // Portia names no stream, or the stream turned this token away: the long poll from now on.
                Listened::NoStream => {
                    may_listen = false;
                    continue;
                }
            }
        }
        let started = Instant::now();
        match api::next_action(&c.http, &base, &token).await {
            Ok(None) => {
                set_online(&app, true);
                backoff = 1;
                // A server that answers at once must not make us spin.
                if started.elapsed() < Duration::from_secs(1) {
                    tokio::time::sleep(Duration::from_secs(1)).await;
                }
            }
            Ok(Some(action)) => {
                set_online(&app, true);
                backoff = 1;
                handle_action(&app, generation, action).await;
            }
            Err(ApiError::Unauthorized) => return revoked(&app, generation),
            Err(ApiError::Retry(why)) => {
                log(&format!("attente des actions impossible : {why}"));
                set_online(&app, false);
                tokio::time::sleep(Duration::from_secs(backoff)).await;
                backoff = (backoff * 2).min(30);
            }
        }
    }
}

// ---------------------------------------------------------- event server

fn token_of(c: &Core) -> Option<(String, String)> {
    let i = c.inner.lock().unwrap();
    i.token.clone().map(|t| (i.config.server_url.clone(), t))
}

fn ring(c: &Core) {
    stream::ring(&c.rings);
}

/// The open stream, as `stream::read` reads it.
struct Response(reqwest::Response);

impl stream::Chunks for Response {
    async fn next_chunk(&mut self) -> Result<Option<Vec<u8>>, String> {
        self.0.chunk().await.map(|c| c.map(|b| b.to_vec())).map_err(|e| e.to_string())
    }
}

/// This app, for the task that listens on the event server.
struct AppLine {
    app: AppHandle,
    generation: u64,
    http: reqwest::Client,
}

impl stream::Line for AppLine {
    type Stream = Response;

    fn current(&self) -> bool {
        core(&self.app).current(self.generation)
    }

    fn open(&mut self, url: &str) -> impl Future<Output = Result<Response, stream::End>> + Send {
        let token = token_of(&core(&self.app)).map(|(_, token)| token);
        let (http, url) = (self.http.clone(), url.to_string());
        async move {
            let Some(token) = token else {
                return Err(stream::End::Stopped);
            };
            match api::open_stream(&http, &url, &token).await {
                Ok(response) => Ok(Response(response)),
                Err(api::StreamError::Status(status)) => Err(stream::End::Rejected(status)),
                Err(api::StreamError::Net(why)) => Err(stream::End::Lost(why)),
            }
        }
    }

    fn admitted(&mut self) {
        core(&self.app).inner.lock().unwrap().stream_up = true;
        log("relié au serveur d'événements");
        set_online(&self.app, true);
    }

    fn rung(&mut self) {
        ring(&core(&self.app));
    }

    fn down(&mut self) {
        let c = core(&self.app);
        c.inner.lock().unwrap().stream_up = false;
        if c.current(self.generation) {
            set_online(&self.app, false);
        }
    }

    fn hello(&mut self) -> impl Future<Output = Hello> + Send {
        let app = self.app.clone();
        async move {
            match send_hello(&app).await {
                Err(ApiError::Unauthorized) => Hello::Revoked,
                Err(ApiError::Retry(why)) => {
                    log(&format!("hello impossible : {why}"));
                    Hello::Failed
                }
                Ok(()) => Hello::Names(core(&app).inner.lock().unwrap().stream_url.clone()),
            }
        }
    }

    fn pause(&mut self, wait: Duration) -> impl Future<Output = ()> + Send {
        let app = self.app.clone();
        async move {
            let c = core(&app);
            tokio::select! {
                _ = tokio::time::sleep(wait) => {}
                _ = c.wake.notified() => {}
            }
        }
    }

    fn fraction(&mut self) -> f64 {
        stream::jitter()
    }

    fn log(&self, what: &str) {
        log(what);
    }
}

/// Listens on the event server until the link ends or listening gives way
/// to the long poll. The stream is read in its own task, which rings on
/// each signal and each connection; here, each ring reads the actions
/// until there is none left (`stream::serve`), while an approval that
/// waits reads its answer on the same rings (`wait_for_decision`).
async fn listen(app: &AppHandle, generation: u64, url: String) -> Listened {
    let c = core(app);
    log("écoute du serveur d'événements");
    let waits = Arc::new(Mutex::new(stream::Backoff::default()));
    let mut rings = c.rings.subscribe();
    let server = {
        let mut i = c.inner.lock().unwrap();
        i.listening = true;
        i.config.server_url.clone()
    };
    let mut line = AppLine { app: app.clone(), generation, http: api::stream_client(&server) };
    let mut listener = tauri::async_runtime::spawn({
        let waits = waits.clone();
        async move { stream::keep_listening(&mut line, url, &waits, stream::SILENCE).await }
    });
    let ended = stream::serve(
        &mut rings,
        async { (&mut listener).await.unwrap_or(Listened::Stopped) },
        || {
            let app = app.clone();
            async move { drain(&app, generation).await }
        },
        &waits,
        |failures| stream::backoff(failures, stream::jitter()),
    )
    .await;
    listener.abort();
    {
        let mut i = c.inner.lock().unwrap();
        i.listening = false;
        i.stream_up = false;
    }
    // An approval still waiting goes back to asking on its own.
    ring(&c);
    ended
}

/// Reads and handles the waiting actions one at a time, until Portia says
/// there is none left.
async fn drain(app: &AppHandle, generation: u64) -> Drained {
    let taken = stream::drain_all(
        || {
            let app = app.clone();
            async move { take_one(&app, generation).await }
        },
        |action| {
            let app = app.clone();
            async move { handle_action(&app, generation, action).await }
        },
    )
    .await;
    match taken {
        Ok(()) => Drained::Empty,
        Err(Drained::Failed(why)) => {
            log(&format!("lecture des actions impossible : {why}"));
            Drained::Failed(why)
        }
        Err(other) => other,
    }
}

/// The oldest action waiting, read at once; hello first when Portia must
/// hear of a change.
async fn take_one(app: &AppHandle, generation: u64) -> Result<Option<api::Action>, Drained> {
    let c = core(app);
    if !c.current(generation) {
        return Err(Drained::Stopped);
    }
    if c.inner.lock().unwrap().hello_needed {
        match send_hello(app).await {
            Ok(()) => {}
            Err(ApiError::Unauthorized) => return Err(Drained::Revoked),
            Err(ApiError::Retry(why)) => return Err(Drained::Failed(why)),
        }
    }
    let Some((base, token)) = token_of(&c) else {
        return Err(Drained::Stopped);
    };
    match api::take_action(&c.http, &base, &token).await {
        Ok(action) => Ok(action),
        Err(ApiError::Unauthorized) => Err(Drained::Revoked),
        Err(ApiError::Retry(why)) => Err(Drained::Failed(why)),
    }
}

// ---------------------------------------------------------------- actions

enum Outcome {
    Done(Value),
    Refused(String),
    Failed(String),
}

fn from_result(r: Result<Value, String>) -> Outcome {
    match r {
        Ok(v) => Outcome::Done(v),
        Err(e) => Outcome::Failed(e),
    }
}

async fn blocking<F: FnOnce() -> Result<Value, String> + Send + 'static>(f: F) -> Outcome {
    match tauri::async_runtime::spawn_blocking(f).await {
        Ok(r) => from_result(r),
        Err(_) => Outcome::Failed("Une erreur inattendue est survenue sur l'ordinateur.".into()),
    }
}

/// Action ids name backup files: only plain uuid-like ids qualify.
fn safe_id(id: &str) -> bool {
    !id.is_empty() && id.len() <= 64 && id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')
}

/// Everything a finished action leaves in the activity file.
struct Record {
    outcome: Outcome,
    note: Option<&'static str>,
    undo: Option<store::Undo>,
}

impl From<Outcome> for Record {
    fn from(outcome: Outcome) -> Self {
        Record { outcome, note: None, undo: None }
    }
}

async fn handle_action(app: &AppHandle, generation: u64, action: api::Action) {
    let c = core(app);
    let folders = c.inner.lock().unwrap().folder_paths();
    let guard = Guard::new(&folders);
    let conv_id = action.conversation.as_ref().and_then(|c| c.id.clone()).filter(|t| !t.is_empty());
    let params = action.params.clone();
    let param = |k: &str| params.get(k).and_then(Value::as_str).unwrap_or("").to_string();
    let summary = Some(param("summary")).filter(|s| !s.trim().is_empty());
    log(&format!("action {} ({})", action.id, action.kind));

    let (target, record): (String, Record) = match action.kind.as_str() {
        "list_folder" => {
            let (g, p) = (guard.clone(), params.clone());
            (param("path"), blocking(move || actions::list_folder(&g, &p)).await.into())
        }
        "read_file" => {
            let (g, p) = (guard.clone(), params.clone());
            (param("path"), blocking(move || actions::read_file(&g, &p)).await.into())
        }
        "write_file" => (param("path"), run_write(app, generation, &action, &guard, &folders).await),
        "run_command" => (param("command"), run_command(app, generation, &action, &guard, conv_id).await),
        "pick_folder" => (String::new(), pick_folder(app).await.into()),
        "browse" => {
            let raw = Some(param("path")).filter(|p| !p.is_empty());
            let target = raw.clone().unwrap_or_default();
            (target, blocking(move || places::browse(raw.as_deref(), &places::SystemDirs::detect())).await.into())
        }
        "add_folder" => (param("path"), add_folder(app, generation, &action).await.into()),
        "remove_folder" => (param("path"), remove_folder(app, &param("path")).await.into()),
        "remove_rule" => (param("path"), remove_rule(app, &param("path")).await.into()),
        "undo" => (param("action_id"), from_result(undo(app, &param("action_id")).await).into()),
        "reveal" => (param("path"), from_result(reveal(app, &guard, &param("path"))).into()),
        _ => (action.kind.clone(), Outcome::Failed(MSG_UNKNOWN.into()).into()),
    };

    record_activity(app, &action, &target, summary, &record);

    let mut body = match &record.outcome {
        Outcome::Done(v) => json!({ "status": "done", "output": v }),
        Outcome::Refused(e) => json!({ "status": "refused", "error": e }),
        Outcome::Failed(e) => json!({ "status": "failed", "error": e }),
    };
    if serde_json::to_vec(&body).map(|b| b.len()).unwrap_or(usize::MAX) > actions::MAX_BODY {
        body = json!({ "status": "failed", "error": "Le résultat est trop volumineux pour être envoyé." });
    }
    deliver(app, generation, &action.id, &body).await;
}

async fn run_write(app: &AppHandle, generation: u64, action: &api::Action, guard: &Guard, folders: &[String]) -> Record {
    let prep = match actions::prepare_write(guard, &action.params) {
        Ok(p) => p,
        Err(e) => return Outcome::Failed(e).into(),
    };
    let c = core(app);
    let rules = c.inner.lock().unwrap().config.write_rules.clone();
    let note = if crate::guard::rule_covers(&rules, folders, &prep.raw_path) {
        log(&format!("écriture couverte par une règle : {}", action.id));
        NOTE_RULE
    } else {
        match wait_for_decision(app, generation, &action.id, &action.kind, false).await {
            Err(refusal) => return Outcome::Refused(refusal).into(),
            Ok(Choice::AlwaysFolder) => {
                if let Some(folder) = crate::guard::folder_of(folders, &prep.raw_path).cloned() {
                    let added = {
                        let mut i = c.inner.lock().unwrap();
                        let fresh = !i.config.write_rules.iter().any(|r| r.eq_ignore_ascii_case(&folder));
                        if fresh {
                            i.config.write_rules.push(folder);
                            store::save_config(&c.paths, &i.config);
                        }
                        fresh
                    };
                    if added {
                        hello_now(app).await;
                    }
                }
                NOTE_PORTIA
            }
            Ok(_) => NOTE_PORTIA,
        }
    };

    let backup = safe_id(&action.id).then(|| c.paths.backups.join(&action.id));
    let hash = actions::sha256(prep.content.as_bytes());
    let g = guard.clone();
    let b = backup.clone();
    let result = tauri::async_runtime::spawn_blocking(move || actions::write_file(&g, &prep, b.as_deref()))
        .await
        .unwrap_or_else(|_| Err("Une erreur inattendue est survenue sur l'ordinateur.".into()));
    let backups_dir = c.paths.backups.clone();
    tauri::async_runtime::spawn_blocking(move || actions::prune_backups(&backups_dir, store::MAX_ACTIVITY));
    match result {
        Ok(v) => {
            let undo = backup.map(|_| store::Undo { created: v["created"].as_bool().unwrap_or(false), hash });
            Record { outcome: Outcome::Done(v), note: Some(note), undo }
        }
        Err(e) => Record { outcome: Outcome::Failed(e), note: Some(note), undo: None },
    }
}

async fn run_command(
    app: &AppHandle,
    generation: u64,
    action: &api::Action,
    guard: &Guard,
    conversation_id: Option<String>,
) -> Record {
    let prep = match actions::prepare_command(guard, &action.params) {
        Ok(p) => p,
        Err(e) => return Outcome::Failed(e).into(),
    };
    let c = core(app);
    let granted = conversation_id.as_deref().map(|id| c.inner.lock().unwrap().live_grant(id)).unwrap_or(false);
    let note = if granted {
        log(&format!("commande couverte par l'accord de la conversation : {}", action.id));
        NOTE_RULE
    } else {
        match wait_for_decision(app, generation, &action.id, &action.kind, conversation_id.is_some()).await {
            Err(refusal) => return Outcome::Refused(refusal).into(),
            Ok(Choice::ConversationHour) => {
                if let Some(id) = conversation_id {
                    let mut i = c.inner.lock().unwrap();
                    i.grants.retain(|g| g.conversation_id != id);
                    i.grants.push(Grant { conversation_id: id, expires_at_ms: now_ms() + GRANT_MS });
                }
                NOTE_PORTIA
            }
            Ok(_) => NOTE_PORTIA,
        }
    };
    let mut record: Record = from_result(actions::run_command(&prep).await).into();
    record.note = Some(note);
    record
}

/// Waits up to 120 s for the decision on a gated action. Listening on the
/// event server, it reads the decision at once, then each time it is rung
/// (Portia rings when the person answers) and at each reconnection; the
/// 120 s are a local timer. Otherwise it asks Portia every 1.5 s, as before.
/// No window, no notification: the person answers in Portia.
async fn wait_for_decision(
    app: &AppHandle,
    generation: u64,
    id: &str,
    kind: &str,
    has_conversation: bool,
) -> Result<Choice, String> {
    if dev_env("PORTIA_COMPANION_AUTO_APPROVE").as_deref() == Some("1") {
        log(&format!("[test] accord automatique pour {id} (build de développement)"));
        return Ok(Choice::Approve);
    }
    let c = core(app);
    let mut rings = c.rings.subscribe();
    let deadline = tokio::time::Instant::now() + APPROVAL_TIMEOUT;
    log(&format!("en attente de la décision dans Portia pour {id}"));
    let answer = stream::await_answer(
        &mut rings,
        || c.inner.lock().unwrap().listening,
        deadline,
        DECISION_POLL,
        || read_decision(app, generation, id, kind, has_conversation),
    )
    .await;
    answer.unwrap_or_else(|| {
        log(&format!("sans réponse dans Portia pour {id}"));
        Err(MSG_NO_ANSWER.into())
    })
}

/// The decision given in Portia so far: Some when the wait is over.
async fn read_decision(
    app: &AppHandle,
    generation: u64,
    id: &str,
    kind: &str,
    has_conversation: bool,
) -> Option<Result<Choice, String>> {
    let c = core(app);
    if !c.current(generation) {
        return Some(Err(MSG_REFUSED.into()));
    }
    let Some((base, token)) = token_of(&c) else {
        return Some(Err(MSG_REFUSED.into()));
    };
    match api::web_decision(&c.http, &base, &token, id).await {
        Ok(Some(decision)) => match choice_for(kind, &decision, has_conversation) {
            Some(Choice::Refuse) => {
                log(&format!("refusé dans Portia : {id}"));
                Some(Err(MSG_REFUSED.into()))
            }
            Some(choice) => {
                log(&format!("autorisé dans Portia : {id} ({decision})"));
                Some(Ok(choice))
            }
            None => None,
        },
        Ok(None) => None,
        // The session loop sees the 401 too and unlinks; stop waiting here.
        Err(ApiError::Unauthorized) => Some(Err(MSG_REFUSED.into())),
        Err(ApiError::Retry(_)) => None,
    }
}

/// The only way a folder gets authorized: the person picks it on this
/// computer. Portia can ask for the picker, never name a path itself.
async fn pick_folder(app: &AppHandle) -> Outcome {
    let picked: Option<PathBuf> = if let Some(stub) = dev_env("PORTIA_COMPANION_PICK_STUB") {
        // Test builds only: the file holds the folder to "pick" (empty = cancel).
        let answer = std::fs::read_to_string(&stub).unwrap_or_default();
        log(&format!("[test] sélecteur simulé : « {} »", answer.trim()));
        Some(answer.trim().to_string()).filter(|s| !s.is_empty()).map(PathBuf::from)
    } else {
        native_folder_picker(app).await
    };
    let Some(path) = picked else {
        return Outcome::Refused("Aucun dossier choisi.".into());
    };
    match add_folder_path(app, &path) {
        Ok(folder) => {
            hello_now(app).await;
            Outcome::Done(json!({ "path": folder.path, "label": folder.label }))
        }
        Err(e) => Outcome::Failed(e),
    }
}

async fn native_folder_picker(app: &AppHandle) -> Option<PathBuf> {
    let window = app.get_webview_window("main");
    let was_visible = window.as_ref().and_then(|w| w.is_visible().ok()).unwrap_or(false);
    // Windows keeps background apps from taking the foreground: the status
    // window is raised above everything and owns the picker, so the picker
    // shows on top. It goes back to hidden afterwards.
    if let Some(w) = &window {
        let _ = w.show();
        let _ = w.unminimize();
        let _ = w.set_always_on_top(true);
        let _ = w.set_focus();
    }
    let (tx, rx) = oneshot::channel();
    let mut dialog = app.dialog().file().set_title("Choisir un dossier pour Portia");
    if let Some(w) = &window {
        dialog = dialog.set_parent(w);
    }
    dialog.pick_folder(move |picked| {
        let _ = tx.send(picked);
    });
    let picked = rx.await.ok().flatten();
    if let Some(w) = &window {
        let _ = w.set_always_on_top(false);
        if !was_visible {
            let _ = w.hide();
        }
    }
    picked.and_then(|p| p.into_path().ok())
}

/// A folder chosen in Portia's explorer of this computer. Checked here first
/// (hard rule, already authorized), then approved in Portia unless the
/// person clicked it themselves on the « My computers » page (`confirmed`).
async fn add_folder(app: &AppHandle, generation: u64, action: &api::Action) -> Outcome {
    let raw = action.params.get("path").and_then(Value::as_str).unwrap_or("");
    let Some(path) = places::canonical_folder(raw) else {
        return Outcome::Failed("Ce dossier est introuvable.".into());
    };
    if let Err(e) = check_new_folder(app, &path) {
        return Outcome::Failed(e);
    }
    let confirmed = action.params.get("confirmed").and_then(Value::as_bool) == Some(true);
    if !confirmed {
        if let Err(refusal) = wait_for_decision(app, generation, &action.id, &action.kind, false).await {
            return Outcome::Refused(refusal);
        }
    }
    match add_folder_path(app, &path) {
        Ok(folder) => {
            hello_now(app).await;
            Outcome::Done(json!({ "path": folder.path, "label": folder.label }))
        }
        Err(e) => Outcome::Failed(e),
    }
}

/// The hard local rule, then « already authorized » (same folder, or a
/// folder inside one that is). `canonical` is a canonical folder path.
fn check_new_folder(app: &AppHandle, canonical: &std::path::Path) -> Result<(), String> {
    if places::forbidden(canonical, &places::SystemDirs::detect(), true) {
        return Err(places::CANNOT_ADD.into());
    }
    let folders = core(app).inner.lock().unwrap().folder_paths();
    if Guard::new(&folders).resolve(&display(canonical)).is_ok() {
        return Err("Ce dossier est déjà autorisé.".into());
    }
    Ok(())
}

fn add_folder_path(app: &AppHandle, path: &std::path::Path) -> Result<Folder, String> {
    let canonical = std::fs::canonicalize(path).map_err(|_| "Ce dossier est introuvable.".to_string())?;
    if !canonical.is_dir() {
        return Err("Ce chemin n'est pas un dossier.".into());
    }
    // Checked again here: also covers pick_folder, and anything that changed
    // while Portia was deciding.
    check_new_folder(app, &canonical)?;
    let shown = display(&canonical);
    let label = dunce::simplified(&canonical)
        .file_name()
        .map(|n| n.to_string_lossy().into_owned())
        .unwrap_or_else(|| shown.clone());
    let c = core(app);
    let folder = Folder { path: shown, label };
    {
        let mut i = c.inner.lock().unwrap();
        if i.config.folders.iter().any(|f| f.path.to_lowercase() == folder.path.to_lowercase()) {
            return Err("Ce dossier est déjà autorisé.".into());
        }
        i.config.folders.push(folder.clone());
        store::save_config(&c.paths, &i.config);
    }
    log(&format!("dossier autorisé : {}", folder.path));
    Ok(folder)
}

/// Same folder for the user: same text ignoring case, or same canonical path.
fn same_folder(stored: &str, asked: &str) -> bool {
    if stored.to_lowercase() == asked.to_lowercase() {
        return true;
    }
    match (std::fs::canonicalize(stored), std::fs::canonicalize(asked)) {
        (Ok(a), Ok(b)) => a.to_string_lossy().to_lowercase() == b.to_string_lossy().to_lowercase(),
        _ => false,
    }
}

async fn remove_folder(app: &AppHandle, path: &str) -> Outcome {
    let c = core(app);
    let removed = {
        let mut i = c.inner.lock().unwrap();
        let before = i.config.folders.len();
        let gone: Vec<String> = i.config.folders.iter().filter(|f| same_folder(&f.path, path)).map(|f| f.path.clone()).collect();
        i.config.folders.retain(|f| !gone.contains(&f.path));
        // Its standing write rule goes with it.
        i.config.write_rules.retain(|r| !gone.iter().any(|g| g.eq_ignore_ascii_case(r)));
        store::save_config(&c.paths, &i.config);
        i.config.folders.len() != before
    };
    if removed {
        log(&format!("dossier retiré : {path}"));
        hello_now(app).await;
    }
    Outcome::Done(json!({ "removed": removed }))
}

async fn remove_rule(app: &AppHandle, path: &str) -> Outcome {
    let c = core(app);
    let removed = {
        let mut i = c.inner.lock().unwrap();
        let before = i.config.write_rules.len();
        i.config.write_rules.retain(|r| !same_folder(r, path));
        store::save_config(&c.paths, &i.config);
        i.config.write_rules.len() != before
    };
    if removed {
        log(&format!("règle retirée : {path}"));
        hello_now(app).await;
    }
    Outcome::Done(json!({ "removed": removed }))
}

/// Puts a file back as it was before one of Portia's writes.
async fn undo(app: &AppHandle, action_id: &str) -> Result<Value, String> {
    let c = core(app);
    let (row, folders) = {
        let i = c.inner.lock().unwrap();
        let row = i.activity.iter().find(|a| a.action_id.as_deref() == Some(action_id) && a.kind == "write_file").cloned();
        (row, i.folder_paths())
    };
    let row = row.ok_or_else(|| "Cette écriture n'est plus dans l'historique de cet ordinateur.".to_string())?;
    if row.undone {
        return Err("Cette écriture a déjà été annulée.".into());
    }
    let (Some(undo), Some(raw)) = (row.undo.clone(), row.path.clone()) else {
        return Err("Cette écriture ne peut pas être annulée.".into());
    };
    if !safe_id(action_id) {
        return Err("Cette écriture ne peut pas être annulée.".into());
    }
    let backup = c.paths.backups.join(action_id);
    let created = undo.created;
    tauri::async_runtime::spawn_blocking(move || actions::undo_write(&Guard::new(&folders), &raw, undo.created, &undo.hash, &backup))
        .await
        .map_err(|_| "Une erreur inattendue est survenue sur l'ordinateur.".to_string())??;
    log(&format!("écriture {action_id} annulée"));
    {
        let mut i = c.inner.lock().unwrap();
        if let Some(a) = i.activity.iter_mut().find(|a| a.action_id.as_deref() == Some(action_id)) {
            a.undone = true;
        }
        store::save_activity(&c.paths, &i.activity);
    }
    let _ = std::fs::remove_file(c.paths.backups.join(action_id));
    Ok(json!({ "restored": !created, "deleted": created }))
}

/// Shows a file or folder in the Explorer, selected. Authorized folders only.
fn reveal(app: &AppHandle, guard: &Guard, raw: &str) -> Result<Value, String> {
    let path = guard.resolve(raw)?;
    if !path.exists() {
        return Err("Ce fichier ou ce dossier n'existe pas.".into());
    }
    let shown = display(&path);
    if dev_env("PORTIA_COMPANION_STUB_REVEAL").as_deref() == Some("1") {
        log(&format!("[test] affichage simulé : {shown}"));
    } else {
        app.opener()
            .reveal_item_in_dir(&shown)
            .map_err(|_| "Windows n'a pas pu l'afficher.".to_string())?;
    }
    Ok(json!({ "path": shown }))
}

async fn deliver(app: &AppHandle, generation: u64, id: &str, body: &Value) {
    let c = core(app);
    let mut wait = 1u64;
    for _ in 0..8 {
        if !c.current(generation) {
            return;
        }
        let (base, token) = {
            let i = c.inner.lock().unwrap();
            match &i.token {
                Some(t) => (i.config.server_url.clone(), t.clone()),
                None => return,
            }
        };
        match api::post_result(&c.http, &base, &token, id, body).await {
            Ok(()) => {
                log(&format!("résultat envoyé pour {id} ({})", body["status"]));
                return;
            }
            Err(ResultError::Unauthorized) => return revoked(app, generation),
            Err(ResultError::Gone) => {
                log(&format!("le serveur n'attend plus le résultat de {id}"));
                return;
            }
            Err(ResultError::Retry) => {
                set_online(app, false);
                tokio::time::sleep(Duration::from_secs(wait)).await;
                wait = (wait * 2).min(30);
            }
        }
    }
    log(&format!("résultat de {id} abandonné après plusieurs essais"));
}

fn record_activity(app: &AppHandle, action: &api::Action, target: &str, summary: Option<String>, record: &Record) {
    let c = core(app);
    let (status, detail, output) = match &record.outcome {
        Outcome::Done(v) => ("done", None, Some(v)),
        Outcome::Refused(e) => ("refused", Some(e.clone()), None),
        Outcome::Failed(e) => ("failed", Some(e.clone()), None),
    };
    let mut target = target.to_string();
    if target.len() > 500 {
        let mut cut = 500;
        while !target.is_char_boundary(cut) {
            cut -= 1;
        }
        target.truncate(cut);
        target.push('…');
    }
    let path = output.and_then(|v| v.get("path")).and_then(Value::as_str).map(str::to_string);
    {
        let mut i = c.inner.lock().unwrap();
        i.activity.insert(
            0,
            Activity {
                time: chrono::Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, true),
                kind: action.kind.clone(),
                target,
                status: status.into(),
                detail,
                action_id: Some(action.id.clone()),
                summary,
                note: record.note.filter(|_| status == "done").map(str::to_string),
                path,
                is_folder: matches!(action.kind.as_str(), "list_folder" | "pick_folder"),
                undo: record.undo.clone(),
                undone: false,
            },
        );
        i.activity.truncate(store::MAX_ACTIVITY);
        store::save_activity(&c.paths, &i.activity);
    }
}

// --------------------------------------------------------------- commands

#[tauri::command]
fn get_state(app: AppHandle) -> Snapshot {
    snapshot(&core(&app))
}

#[tauri::command]
fn set_server_url(app: AppHandle, url: String) -> Result<(), String> {
    let url = if url.trim().is_empty() { store::DEFAULT_SERVER.to_string() } else { store::normalize_server_url(&url)? };
    let c = core(&app);
    {
        let mut i = c.inner.lock().unwrap();
        if i.screen != Screen::NotLinked {
            return Err("Déliez d'abord cet ordinateur pour changer d'adresse.".into());
        }
        i.config.server_url = url;
        store::save_config(&c.paths, &i.config);
    }
    emit(&app);
    Ok(())
}

#[tauri::command]
fn start_pairing(app: AppHandle) {
    tauri::async_runtime::spawn(begin_pairing(app));
}

#[tauri::command]
fn cancel_pairing(app: AppHandle) {
    let c = core(&app);
    c.bump();
    {
        let mut i = c.inner.lock().unwrap();
        if i.screen == Screen::Pairing {
            i.screen = Screen::NotLinked;
            i.pairing = None;
            i.verify_url = None;
            i.message = None;
        }
    }
    emit(&app);
}

#[tauri::command]
fn reopen_verify(app: AppHandle) {
    open_verify_url(&app);
}

/// « Ouvrir Portia »: the page where this computer is managed.
#[tauri::command]
fn open_portia(app: AppHandle) {
    let base = core(&app).inner.lock().unwrap().config.server_url.clone();
    open_web(&app, &format!("{base}/app/settings/computers"));
}

#[tauri::command]
async fn unlink(app: AppHandle) {
    let c = core(&app);
    c.bump();
    let (base, token) = {
        let i = c.inner.lock().unwrap();
        (i.config.server_url.clone(), i.token.clone())
    };
    if let Some(token) = token {
        api::delete_device(&c.http, &base, &token).await;
    }
    log("délié par la personne");
    local_unlink(&app, Some("Cet ordinateur n'est plus relié à Portia."));
}

/// « Démarrer avec Windows » in the widget (Yves 24/11), the same switch as the tray menu's.
#[tauri::command]
fn get_autostart(app: AppHandle) -> bool {
    app.autolaunch().is_enabled().unwrap_or(false)
}

#[tauri::command]
fn set_autostart(app: AppHandle, on: bool) -> bool {
    let auto = app.autolaunch();
    let _ = if on { auto.enable() } else { auto.disable() };
    auto.is_enabled().unwrap_or(on)
}

/// « Réessayer maintenant » while offline: one hello at once; the session loop keeps retrying anyway.
#[tauri::command]
async fn retry_now(app: AppHandle) {
    let generation = core(&app).generation.load(Ordering::SeqCst);
    // Listening: come back to the event server now rather than after the wait.
    core(&app).wake.notify_waiters();
    match send_hello(&app).await {
        Ok(()) => {}
        Err(ApiError::Unauthorized) => revoked(&app, generation),
        Err(ApiError::Retry(_)) => hello_failed(&app),
    }
}

#[tauri::command]
fn dismiss_message(app: AppHandle) {
    core(&app).inner.lock().unwrap().message = None;
    emit(&app);
}

// ------------------------------------------------------------------ start

fn build_tray(app: &AppHandle) -> tauri::Result<()> {
    let open = MenuItem::with_id(app, "open", "Ouvrir", true, None::<&str>)?;
    let enabled = app.autolaunch().is_enabled().unwrap_or(false);
    let autostart = CheckMenuItem::with_id(app, "autostart", "Démarrer avec Windows", true, enabled, None::<&str>)?;
    let separator = PredefinedMenuItem::separator(app)?;
    let quit = MenuItem::with_id(app, "quit", "Quitter", true, None::<&str>)?;
    let menu = Menu::with_items(app, &[&open, &autostart, &separator, &quit])?;
    let check = autostart.clone();
    let mut tray = TrayIconBuilder::with_id("portia")
        .tooltip("Portia")
        .menu(&menu)
        .show_menu_on_left_click(false)
        .on_menu_event(move |app, event| match event.id().as_ref() {
            "open" => show_main(app),
            "autostart" => {
                let auto = app.autolaunch();
                let on = auto.is_enabled().unwrap_or(false);
                let _ = if on { auto.disable() } else { auto.enable() };
                let _ = check.set_checked(auto.is_enabled().unwrap_or(!on));
            }
            "quit" => app.exit(0),
            _ => {}
        })
        .on_tray_icon_event(|tray, event| {
            if let TrayIconEvent::Click { button: MouseButton::Left, button_state: MouseButtonState::Up, .. } = event {
                show_main(tray.app_handle());
            }
        });
    if let Some(icon) = app.default_window_icon() {
        tray = tray.icon(icon.clone());
    }
    tray.build(app)?;
    Ok(())
}

fn data_paths(app: &AppHandle) -> Paths {
    if let Some(dir) = dev_env("PORTIA_COMPANION_DATA_DIR") {
        let dir = PathBuf::from(dir);
        return Paths { config: dir.join("config.json"), activity: dir.join("activity.json"), backups: dir.join("backups") };
    }
    let config_dir = app.path().app_config_dir().unwrap_or_else(|_| std::env::temp_dir().join("Portia"));
    let data_dir = app.path().app_data_dir().unwrap_or_else(|_| config_dir.clone());
    Paths {
        config: config_dir.join("config.json"),
        activity: data_dir.join("activity.json"),
        backups: data_dir.join("backups"),
    }
}

/// Debug builds get their own identifier: their own single-instance lock and
/// data folders, so a test run never wakes, blocks or shares anything with an
/// installed Portia on the same computer.
fn context() -> tauri::Context<tauri::Wry> {
    let mut context = tauri::generate_context!();
    if cfg!(debug_assertions) {
        context.config_mut().identifier = "com.avatawork.portia.companion.dev".into();
        if let Some(w) = context.config_mut().app.windows.first_mut() {
            w.title = "Portia (dev)".into();
        }
    }
    context
}

pub fn run() {
    tauri::Builder::default()
        .plugin(tauri_plugin_single_instance::init(|app, _args, _cwd| show_main(app)))
        .plugin(tauri_plugin_autostart::init(MacosLauncher::LaunchAgent, Some(vec!["--minimized"])))
        .plugin(tauri_plugin_dialog::init())
        .plugin(tauri_plugin_opener::init())
        .setup(|app| {
            let handle = app.handle().clone();
            let paths = data_paths(&handle);
            let config = store::load_config(&paths);
            let activity = store::load_activity(&paths);
            let token = store::load_token();
            let linked = token.is_some();
            log(&format!("démarrage, réglages dans {}", paths.config.display()));
            app.manage(Arc::new(Core {
                inner: Mutex::new(Inner {
                    config,
                    screen: if linked { Screen::Linked } else { Screen::NotLinked },
                    pairing: None,
                    verify_url: None,
                    token,
                    online: false,
                    message: None,
                    activity,
                    hello_needed: true,
                    grants: Vec::new(),
                    stream_url: None,
                    listening: false,
                    stream_up: false,
                }),
                http: api::client(),
                generation: AtomicU64::new(1),
                paths,
                wake: tokio::sync::Notify::new(),
                rings: tokio::sync::watch::Sender::new(0),
            }));
            build_tray(&handle)?;
            emit(&handle);

            // Linked: start silently in the notification area. Not linked:
            // show the window, pairing is the one thing done here.
            if !linked && !std::env::args().any(|a| a == "--minimized") {
                show_main(&handle);
            }
            if linked {
                tauri::async_runtime::spawn(session(handle.clone(), 1));
            } else if dev_env("PORTIA_COMPANION_AUTO_PAIR").as_deref() == Some("1") {
                tauri::async_runtime::spawn(begin_pairing(handle.clone()));
            }
            Ok(())
        })
        .on_window_event(|window, event| {
            if let WindowEvent::CloseRequested { api, .. } = event {
                // Closing keeps Portia running in the notification area.
                api.prevent_close();
                let _ = window.hide();
            }
        })
        .invoke_handler(tauri::generate_handler![
            get_state,
            set_server_url,
            start_pairing,
            cancel_pairing,
            reopen_verify,
            open_portia,
            unlink,
            dismiss_message,
            get_autostart,
            set_autostart,
            retry_now
        ])
        .run(context())
        .expect("Portia n'a pas pu démarrer");
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn decisions_map_per_kind() {
        use Choice::*;
        assert_eq!(choice_for("write_file", "approved", false), Some(Approve));
        assert_eq!(choice_for("run_command", "refused", true), Some(Refuse));
        assert_eq!(choice_for("write_file", "always_folder", false), Some(AlwaysFolder));
        assert_eq!(choice_for("run_command", "always_folder", true), Some(Approve));
        assert_eq!(choice_for("run_command", "conversation_hour", true), Some(ConversationHour));
        assert_eq!(choice_for("run_command", "conversation_hour", false), Some(Approve));
        assert_eq!(choice_for("write_file", "conversation_hour", true), Some(Approve));
        assert_eq!(choice_for("write_file", "", false), None);
        assert_eq!(choice_for("write_file", "maybe", false), None);
    }

    fn inner() -> Inner {
        Inner {
            config: Config::default(),
            screen: Screen::Linked,
            pairing: None,
            verify_url: None,
            token: None,
            online: true,
            message: None,
            activity: Vec::new(),
            hello_needed: true,
            grants: Vec::new(),
            stream_url: None,
            listening: false,
            stream_up: false,
        }
    }

    fn reply(account: Option<&str>, stream: Option<&str>) -> api::HelloReply {
        api::HelloReply { account: account.map(str::to_string), stream: stream.map(str::to_string) }
    }

    #[test]
    fn hello_makes_the_app_listen_only_at_portias_own_address() {
        let mut i = inner();
        i.config.server_url = "https://app.example.com".into();
        let ok = "https://app.example.com/connection/uni_sse";

        i.heard_hello(reply(None, Some(ok)));
        assert_eq!(i.stream_url.as_deref(), Some(ok));
        assert!(!i.hello_needed);

        // The token would go to that address: never one Portia does not live at.
        i.heard_hello(reply(None, Some("https://evil.example.net/connection/uni_sse")));
        assert_eq!(i.stream_url, None);
        i.heard_hello(reply(None, Some(ok)));
        i.heard_hello(reply(None, None));
        assert_eq!(i.stream_url, None, "no stream named: the long poll");
    }

    #[test]
    fn hello_keeps_the_account_name_it_gives() {
        let mut i = inner();
        assert!(i.heard_hello(reply(Some("Yves S."), None)));
        assert_eq!(i.config.account_name.as_deref(), Some("Yves S."));
        assert!(!i.heard_hello(reply(Some("Yves S."), None)), "unchanged: nothing to save");
        assert!(!i.heard_hello(reply(None, None)), "no name given: the one known stays");
        assert_eq!(i.config.account_name.as_deref(), Some("Yves S."));
    }

    #[test]
    fn a_failed_hello_leaves_the_app_online_while_its_stream_is_open() {
        let mut i = inner();
        i.stream_up = true;
        assert!(!i.hello_failed());
        assert!(i.online, "the stream says Portia reaches this computer");

        i.stream_up = false;
        assert!(i.hello_failed());
        assert!(!i.online);
        assert!(!i.hello_failed(), "already offline: nothing changes");
    }

    #[test]
    fn grants_expire() {
        let mut i = Inner {
            grants: vec![
                Grant { conversation_id: "a".into(), expires_at_ms: now_ms() + 60_000 },
                Grant { conversation_id: "b".into(), expires_at_ms: now_ms() - 1 },
            ],
            ..inner()
        };
        assert!(i.live_grant("a"));
        assert!(!i.live_grant("b"));
        assert!(!i.live_grant("c"));
        assert_eq!(i.grants.len(), 1);
    }

    #[test]
    fn safe_ids_only() {
        assert!(safe_id("3f2a-99"));
        assert!(!safe_id("..\\..\\x"));
        assert!(!safe_id(""));
    }
}
