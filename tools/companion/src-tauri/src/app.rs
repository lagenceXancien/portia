//! Application state, the link with Portia (pairing, waiting for work,
//! results), approvals (decided in Portia, never on this computer), tray and
//! window.
//!
//! Since 0.3 the app is a silent engine: everything is driven from the
//! Portia web page and Chat. The window only shows the link status and the
//! pairing flow.
//!
//! Since 0.6, when Portia's hello names an event server, the app listens
//! there and reads its actions each time it is rung and once each time it
//! connects; an approval waiting reads its answer the same way. It never
//! asks on a timer. Without it, the long poll goes on (see `stream`).

use crate::actions;
use crate::api::{self, ApiError, PairingPoll, ResultError};
use crate::guard::{display, Guard};
use crate::places;
use crate::store::{self, Activity, Config, Folder, Paths};
use crate::stream::{self, Drained, Hello, Listened, Read};
use crate::update;
use serde::Serialize;
use serde_json::{json, Value};
use std::future::Future;
use std::path::PathBuf;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tauri::menu::{CheckMenuItem, Menu, MenuItem, PredefinedMenuItem};
use tauri::tray::{MouseButton, MouseButtonState, TrayIconBuilder, TrayIconEvent};
use tauri::{AppHandle, Emitter, Manager, Runtime, WindowEvent};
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

    /// Portia could not be reached (a hello, a result): offline, unless the
    /// event server's stream is open (it alone says whether Portia can reach
    /// this computer). Returns whether the flag changed.
    fn unreachable(&mut self) -> bool {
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
    /// Rung when a read of Portia fails while listening: the connection is
    /// dropped, and the reconnection (after its growing wait) reads again.
    cuts: tokio::sync::watch::Sender<u64>,
    /// Held while the loop asks for an action and runs it. An update installs
    /// only once it gets it: the installer closes the app.
    gate: tokio::sync::Mutex<()>,
}

type Shared = Arc<Core>;

fn core<R: Runtime>(app: &AppHandle<R>) -> Shared {
    app.state::<Shared>().inner().clone()
}

impl Core {
    fn current(&self, generation: u64) -> bool {
        self.generation.load(Ordering::SeqCst) == generation
    }
    fn bump(&self) -> u64 {
        self.generation.fetch_add(1, Ordering::SeqCst) + 1
    }

    /// The session listens on the event server: an approval reads on rings.
    fn listening(&self) -> bool {
        self.inner.lock().unwrap().listening
    }

    /// Listening is over for the session `generation`: approvals go back to
    /// asking on their own. A session that is no longer current leaves the
    /// flags alone: they may be the next session's. Returns whether it cleared them.
    fn stop_listening(&self, generation: u64) -> bool {
        let mut i = self.inner.lock().unwrap();
        if !self.current(generation) {
            return false;
        }
        i.listening = false;
        i.stream_up = false;
        true
    }

    /// The stream of the session `generation` is down. Returns whether that
    /// session is still current (and the app goes offline).
    fn stream_down(&self, generation: u64) -> bool {
        let mut i = self.inner.lock().unwrap();
        if !self.current(generation) {
            return false;
        }
        i.stream_up = false;
        true
    }

    /// Returns whether the flag changed.
    fn set_online(&self, online: bool) -> bool {
        let mut i = self.inner.lock().unwrap();
        let changed = i.online != online;
        i.online = online;
        changed
    }

    /// Asks for the event server's connection to be dropped (and opened again).
    fn cut(&self) {
        stream::ring(&self.cuts);
    }
}

/// What the link with Portia needs from the window, so that it is tested
/// without one.
trait Ui: Send + Sync + 'static {
    /// The status shown changed.
    fn emit(&self);
    /// A 401: the link was removed from Portia (if `generation` is still the session).
    fn revoked(&self, generation: u64);
}

/// The window.
struct AppUi<R: Runtime = tauri::Wry>(AppHandle<R>);

impl<R: Runtime> Clone for AppUi<R> {
    fn clone(&self) -> Self {
        AppUi(self.0.clone())
    }
}

impl<R: Runtime> Ui for AppUi<R> {
    fn emit(&self) {
        emit(&self.0);
    }
    fn revoked(&self, generation: u64) {
        revoked(&self.0, generation);
    }
}

fn online_to(c: &Core, ui: &impl Ui, online: bool) {
    if c.set_online(online) {
        log(if online { "en ligne" } else { "hors ligne" });
        ui.emit();
    }
}

/// Portia could not be reached: offline, unless the event server's stream is open.
fn unreachable_to(c: &Core, ui: &impl Ui) {
    if c.inner.lock().unwrap().unreachable() {
        log("hors ligne");
        ui.emit();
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

fn emit<R: Runtime>(app: &AppHandle<R>) {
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
    online_to(&core(app), &AppUi(app.clone()), online);
}

/// A hello failed: offline, unless the event server's stream is open.
fn unreachable(app: &AppHandle) {
    unreachable_to(&core(app), &AppUi(app.clone()));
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

fn local_unlink<R: Runtime>(app: &AppHandle<R>, message: Option<&str>) {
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
        i.listening = false;
        i.stream_up = false;
        store::save_config(&c.paths, &i.config);
    }
    emit(app);
}

/// A 401 from the server: the link was removed from Portia.
fn revoked<R: Runtime>(app: &AppHandle<R>, generation: u64) {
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
    send_hello_to(&core(app), &AppUi(app.clone())).await
}

async fn send_hello_to(c: &Core, ui: &impl Ui) -> Result<(), ApiError> {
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
        online_to(c, ui, true);
    }
    ui.emit();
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
        Err(ApiError::Retry(_)) => unreachable(app), // the session loop retries
        Ok(()) => {}
    }
}

/// How a session waits for its work: on the event server Portia names,
/// until that server turns it away once; then the long poll, until the next
/// session.
struct Mode {
    may_listen: bool,
}

/// What the session does once listening is over.
#[derive(Debug, PartialEq)]
enum Next {
    Stop,
    Revoke,
    LongPoll,
}

impl Mode {
    fn new() -> Self {
        Mode { may_listen: true }
    }

    /// Where to listen, given the stream the last hello named.
    fn listen_at(&self, stream_url: Option<String>) -> Option<String> {
        stream_url.filter(|_| self.may_listen)
    }

    fn after(&mut self, how: Listened) -> Next {
        match how {
            Listened::Stopped => Next::Stop,
            Listened::Revoked => Next::Revoke,
            // Portia names no stream, or the stream turned this token away: the long poll from now on.
            Listened::NoStream => {
                self.may_listen = false;
                Next::LongPoll
            }
        }
    }
}

async fn session(app: AppHandle, generation: u64) {
    let c = core(&app);
    let mut backoff = 1u64;
    let mut mode = Mode::new();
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
                    unreachable(&app);
                    tokio::time::sleep(Duration::from_secs(backoff)).await;
                    backoff = (backoff * 2).min(30);
                    continue;
                }
            }
        }
        let listen_at = mode.listen_at(c.inner.lock().unwrap().stream_url.clone());
        if let Some(url) = listen_at {
            match mode.after(listen(&app, generation, url).await) {
                Next::Stop => return,
                Next::Revoke => return revoked(&app, generation),
                Next::LongPoll => continue,
            }
        }
        let started = Instant::now();
        let gate = c.gate.lock().await;
        // A relink may have started a new loop while this one waited.
        if !c.current(generation) {
            return;
        }
        match api::next_action(&c.http, &base, &token).await {
            Ok(None) => {
                drop(gate);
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
                drop(gate);
            }
            Err(ApiError::Unauthorized) => return revoked(&app, generation),
            Err(ApiError::Retry(why)) => {
                drop(gate);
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
struct AppLine<U> {
    core: Shared,
    ui: U,
    generation: u64,
    http: reqwest::Client,
}

impl<U: Ui + Clone> stream::Line for AppLine<U> {
    type Stream = Response;

    fn current(&self) -> bool {
        self.core.current(self.generation)
    }

    fn open(&mut self, url: &str) -> impl Future<Output = Result<Response, stream::End>> + Send {
        let token = token_of(&self.core).map(|(_, token)| token);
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
        self.core.inner.lock().unwrap().stream_up = true;
        log("relié au serveur d'événements");
        online_to(&self.core, &self.ui, true);
    }

    fn rung(&mut self) {
        ring(&self.core);
    }

    fn down(&mut self) {
        if self.core.stream_down(self.generation) {
            online_to(&self.core, &self.ui, false);
        }
    }

    fn hello(&mut self) -> impl Future<Output = Hello> + Send {
        let (c, ui) = (self.core.clone(), self.ui.clone());
        async move {
            match send_hello_to(&c, &ui).await {
                Err(ApiError::Unauthorized) => Hello::Revoked,
                Err(ApiError::Retry(why)) => {
                    log(&format!("hello impossible : {why}"));
                    Hello::Failed
                }
                Ok(()) => Hello::Names(c.inner.lock().unwrap().stream_url.clone()),
            }
        }
    }

    fn pause(&mut self, wait: Duration) -> impl Future<Output = ()> + Send {
        let c = self.core.clone();
        async move {
            tokio::select! {
                _ = tokio::time::sleep(wait) => {}
                _ = c.wake.notified() => {}
            }
        }
    }

    fn fraction(&mut self) -> f64 {
        stream::jitter()
    }

    /// Said from the task that listened, at once: an approval waiting inside
    /// a drain hears it now (the flag goes down, a ring wakes it), not at its
    /// deadline; a 401 met here unlinks now, before the ring, so that no
    /// drain runs again with the removed link.
    fn stopped(&mut self, how: &Listened) {
        self.core.stop_listening(self.generation);
        if *how == Listened::Revoked {
            self.ui.revoked(self.generation);
        }
        ring(&self.core);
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
    let handle = |action| {
        let app = app.clone();
        async move { handle_action(&app, generation, action).await }
    };
    listen_with(&core(app), AppUi(app.clone()), generation, url, &handle).await
}

/// `listen`, with what handles each action given (`handle`).
async fn listen_with<U, H, HF>(c: &Shared, ui: U, generation: u64, url: String, handle: &H) -> Listened
where
    U: Ui + Clone,
    H: Fn(api::Action) -> HF,
    HF: Future<Output = ()>,
{
    log("écoute du serveur d'événements");
    let mut rings = c.rings.subscribe();
    let mut cuts = c.cuts.subscribe();
    let server = {
        let mut i = c.inner.lock().unwrap();
        i.listening = true;
        i.config.server_url.clone()
    };
    let drains = ui.clone();
    let mut line = AppLine { core: c.clone(), ui, generation, http: api::stream_client(&server) };
    let mut listener = tauri::async_runtime::spawn(async move {
        let waits = Mutex::new(stream::Backoff::default());
        stream::keep_listening(&mut line, url, &waits, stream::SILENCE, &mut cuts).await
    });
    // A drain that fails drops the connection: the reconnection reads again. No timer.
    let ended = stream::serve(
        &mut rings,
        async { (&mut listener).await.unwrap_or(Listened::Stopped) },
        || drain(c, &drains, generation, handle),
        || c.cut(),
    )
    .await;
    listener.abort();
    c.stop_listening(generation);
    // An approval still waiting goes back to asking on its own.
    ring(c);
    ended
}

/// Reads and handles the waiting actions one at a time, until Portia says
/// there is none left.
async fn drain<H, HF>(c: &Core, ui: &impl Ui, generation: u64, handle: &H) -> Drained
where
    H: Fn(api::Action) -> HF,
    HF: Future<Output = ()>,
{
    // An update installs only between two drains (update::when_idle).
    let _gate = c.gate.lock().await;
    match stream::drain_all(|| take_one(c, ui, generation), handle).await {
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
async fn take_one(c: &Core, ui: &impl Ui, generation: u64) -> Result<Option<api::Action>, Drained> {
    if !c.current(generation) {
        return Err(Drained::Stopped);
    }
    if c.inner.lock().unwrap().hello_needed {
        match send_hello_to(c, ui).await {
            Ok(()) => {}
            Err(ApiError::Unauthorized) => return Err(Drained::Revoked),
            Err(ApiError::Retry(why)) => return Err(Drained::Failed(why)),
        }
    }
    let Some((base, token)) = token_of(c) else {
        return Err(Drained::Stopped);
    };
    match api::take_action(&c.http, &base, &token).await {
        Ok(action) => Ok(action),
        Err(ApiError::Unauthorized) => Err(Drained::Revoked),
        Err(ApiError::Retry(why)) => Err(Drained::Failed(why)),
    }
}

/// Asks Portia for a newer version at start, then every few hours, and
/// installs it between two actions. Debug builds skip it unless asked: their
/// installer would be the real app's.
async fn updates(app: AppHandle) {
    if cfg!(debug_assertions) && dev_env("PORTIA_COMPANION_UPDATES").as_deref() != Some("1") {
        return;
    }
    tokio::time::sleep(update::FIRST_CHECK).await;
    loop {
        let server = core(&app).inner.lock().unwrap().config.server_url.clone();
        match update::fetch(&app, &server, None).await {
            Ok(Some((found, bytes))) => {
                log(&format!("version {} téléchargée, installée entre deux actions", found.version));
                let c = core(&app);
                update::when_idle(&c.gate, || async {
                    if let Err(e) = found.install(&bytes) {
                        log(&format!("installation de la mise à jour impossible : {e}"));
                    }
                })
                .await;
            }
            Ok(None) => {}
            Err(why) => log(&format!("recherche de mise à jour impossible : {why}")),
        }
        tokio::time::sleep(update::CHECK_EVERY).await;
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
        "import_file" => (param("path"), import_file(app, generation, &action, &guard).await.into()),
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

/// « Importer » clicked in a project (PR 3): the click was the approval. The
/// file is checked here, then sent to Portia, which files it and ends the
/// action itself; the result posted afterwards only finds it finished. One
/// at a time like every action: a long send holds the others back.
async fn import_file(app: &AppHandle, generation: u64, action: &api::Action, guard: &Guard) -> Outcome {
    let (g, p) = (guard.clone(), action.params.clone());
    let prep = match tauri::async_runtime::spawn_blocking(move || actions::prepare_import(&g, &p)).await {
        Ok(Ok(prep)) => prep,
        Ok(Err(e)) => return Outcome::Failed(e),
        Err(_) => return Outcome::Failed("Une erreur inattendue est survenue sur l'ordinateur.".into()),
    };
    let (base, token) = {
        let c = core(app);
        let i = c.inner.lock().unwrap();
        match &i.token {
            Some(t) => (i.config.server_url.clone(), t.clone()),
            None => return Outcome::Failed("Cet ordinateur n'est plus relié.".into()),
        }
    };
    match api::send_file(&base, &token, &action.id, &prep).await {
        Ok(output) => Outcome::Done(output),
        Err(api::SendError::Refused(why)) => Outcome::Failed(why),
        Err(api::SendError::Unauthorized) => {
            AppUi(app.clone()).revoked(generation);
            Outcome::Failed("Cet ordinateur n'est plus relié.".into())
        }
        Err(api::SendError::Failed) => Outcome::Failed("L'envoi du fichier à Portia a échoué.".into()),
    }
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
    let deadline = tokio::time::Instant::now() + APPROVAL_TIMEOUT;
    log(&format!("en attente de la décision dans Portia pour {id}"));
    let answer =
        await_decision(&c, deadline, DECISION_POLL, || read_decision(&c, generation, id, kind, has_conversation)).await;
    answer.unwrap_or_else(|| {
        log(&format!("sans réponse dans Portia pour {id}"));
        Err(MSG_NO_ANSWER.into())
    })
}

/// Waits for an answer read by `read`: on the rings while the session
/// listens (a read that fails then drops the connection, and the
/// reconnection rings), every `poll` otherwise.
async fn await_decision<R, F, FF>(c: &Core, deadline: tokio::time::Instant, poll: Duration, read: F) -> Option<R>
where
    F: FnMut() -> FF,
    FF: Future<Output = Read<R>>,
{
    let mut rings = c.rings.subscribe();
    stream::await_answer(&mut rings, || c.listening(), deadline, poll, read, || c.cut()).await
}

/// The decision given in Portia so far.
async fn read_decision(c: &Core, generation: u64, id: &str, kind: &str, has_conversation: bool) -> Read<Result<Choice, String>> {
    if !c.current(generation) {
        return Read::Answer(Err(MSG_REFUSED.into()));
    }
    let Some((base, token)) = token_of(c) else {
        return Read::Answer(Err(MSG_REFUSED.into()));
    };
    match api::web_decision(&c.http, &base, &token, id).await {
        Ok(Some(decision)) => match choice_for(kind, &decision, has_conversation) {
            Some(Choice::Refuse) => {
                log(&format!("refusé dans Portia : {id}"));
                Read::Answer(Err(MSG_REFUSED.into()))
            }
            Some(choice) => {
                log(&format!("autorisé dans Portia : {id} ({decision})"));
                Read::Answer(Ok(choice))
            }
            None => Read::NotYet,
        },
        Ok(None) => Read::NotYet,
        // The session loop sees the 401 too and unlinks; stop waiting here.
        Err(ApiError::Unauthorized) => Read::Answer(Err(MSG_REFUSED.into())),
        Err(ApiError::Retry(why)) => {
            log(&format!("lecture de la décision impossible : {why}"));
            Read::Failed
        }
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
    deliver_to(&core(app), &AppUi(app.clone()), generation, id, body).await;
}

/// Sends a result, up to 8 tries. A try that fails does not make the app
/// offline while the event server's stream is open.
async fn deliver_to(c: &Core, ui: &impl Ui, generation: u64, id: &str, body: &Value) {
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
            Err(ResultError::Unauthorized) => return ui.revoked(generation),
            Err(ResultError::Gone) => {
                log(&format!("le serveur n'attend plus le résultat de {id}"));
                return;
            }
            Err(ResultError::Retry) => {
                unreachable_to(c, ui);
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
        Err(ApiError::Retry(_)) => unreachable(&app),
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
        .plugin(tauri_plugin_updater::Builder::new().build())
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
                cuts: tokio::sync::watch::Sender::new(0),
                gate: tokio::sync::Mutex::new(()),
            }));
            build_tray(&handle)?;
            emit(&handle);

            // Linked: start silently in the notification area. Not linked:
            // show the window, pairing is the one thing done here.
            if !linked && !std::env::args().any(|a| a == "--minimized") {
                show_main(&handle);
            }
            tauri::async_runtime::spawn(updates(handle.clone()));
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
    use crate::testhttp::within;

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
        assert!(!i.unreachable());
        assert!(i.online, "the stream says Portia reaches this computer");

        i.stream_up = false;
        assert!(i.unreachable());
        assert!(!i.online);
        assert!(!i.unreachable(), "already offline: nothing changes");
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

    // ----------------------------------------- the link, without a window

    use crate::stream::Line;
    use crate::testhttp::{serve_once, serve_once_with, serve_routes};
    use tokio::sync::watch;

    /// The window, as the link sees it: what it was told, in order.
    #[derive(Clone, Default)]
    struct Seen(Arc<Mutex<Vec<String>>>);

    impl Seen {
        fn all(&self) -> Vec<String> {
            self.0.lock().unwrap().clone()
        }
    }

    impl Ui for Seen {
        fn emit(&self) {
            self.0.lock().unwrap().push("emit".into());
        }
        fn revoked(&self, generation: u64) {
            self.0.lock().unwrap().push(format!("revoked {generation}"));
        }
    }

    /// A linked app talking to `server`, its files in `dir`, session 1.
    fn linked(server: &str, dir: &tempfile::TempDir) -> Shared {
        let mut i = inner();
        i.config.server_url = server.into();
        i.token = Some("pc_tok".into());
        Arc::new(Core {
            inner: Mutex::new(i),
            http: api::client(),
            generation: AtomicU64::new(1),
            paths: Paths {
                config: dir.path().join("config.json"),
                activity: dir.path().join("activity.json"),
                backups: dir.path().join("backups"),
            },
            wake: tokio::sync::Notify::new(),
            rings: watch::Sender::new(0),
            cuts: watch::Sender::new(0),
            gate: tokio::sync::Mutex::new(()),
        })
    }

    fn line(c: &Shared, ui: &Seen, generation: u64) -> AppLine<Seen> {
        AppLine { core: c.clone(), ui: ui.clone(), generation, http: api::client() }
    }

    fn json_reply(body: &str) -> String {
        format!("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\n\r\n{body}", body.len())
    }

    /// Hello's reply naming a stream at the test server's own address.
    fn hello_naming_a_stream(base: &str) -> String {
        json_reply(&format!("{{\"stream\":{{\"url\":\"{base}/connection/uni_sse\"}}}}"))
    }

    #[tokio::test]
    async fn hello_sets_the_app_online_only_when_it_does_not_listen() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, _) = serve_once_with(hello_naming_a_stream);
            let c = linked(&base, &dir);
            c.inner.lock().unwrap().online = false;
            let ui = Seen::default();
            assert!(send_hello_to(&c, &ui).await.is_ok());
            let stream = format!("{base}/connection/uni_sse");
            assert_eq!(c.inner.lock().unwrap().stream_url.as_deref(), Some(stream.as_str()), "the session listens there");
            assert!(!c.inner.lock().unwrap().online, "online once its stream admits it, not because hello answered");

            let (base, _) = serve_once_with(|_| json_reply("{}"));
            c.inner.lock().unwrap().config.server_url = base;
            assert!(send_hello_to(&c, &ui).await.is_ok());
            assert_eq!(c.inner.lock().unwrap().stream_url, None);
            assert!(c.inner.lock().unwrap().online, "the long poll: hello answered, the app is online");
        })
        .await
    }

    #[tokio::test]
    async fn the_stream_hello_names_reaches_the_listener() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, _) = serve_once_with(hello_naming_a_stream);
            let c = linked(&base, &dir);
            let ui = Seen::default();
            let named = line(&c, &ui, 1).hello().await;
            assert_eq!(named, Hello::Names(Some(format!("{base}/connection/uni_sse"))));

            let (base, _) = serve_once("HTTP/1.1 401 Unauthorized\r\nContent-Length: 0\r\n\r\n");
            c.inner.lock().unwrap().config.server_url = base;
            assert_eq!(line(&c, &ui, 1).hello().await, Hello::Revoked);
        })
        .await
    }

    #[test]
    fn a_ring_heard_on_the_stream_reaches_the_drain_and_the_approvals() {
        let dir = tempfile::tempdir().unwrap();
        let c = linked("http://127.0.0.1:9", &dir);
        let mut rings = c.rings.subscribe();
        line(&c, &Seen::default(), 1).rung();
        assert!(rings.has_changed().unwrap());
        rings.borrow_and_update();
        assert!(!rings.has_changed().unwrap());
    }

    #[test]
    fn listening_over_wakes_the_approvals_at_once() {
        let dir = tempfile::tempdir().unwrap();
        let c = linked("http://127.0.0.1:9", &dir);
        let ui = Seen::default();
        let rings = c.rings.subscribe();
        {
            let mut i = c.inner.lock().unwrap();
            i.listening = true;
            i.stream_up = true;
        }
        line(&c, &ui, 1).stopped(&Listened::NoStream);
        assert!(!c.listening(), "an approval waiting goes back to asking on its own");
        assert!(!c.inner.lock().unwrap().stream_up);
        assert!(rings.has_changed().unwrap(), "and is woken to see it");
        assert!(ui.all().is_empty(), "the long poll is no unlinking");

        line(&c, &ui, 1).stopped(&Listened::Revoked);
        assert_eq!(ui.all(), vec!["revoked 1"], "a 401 met by the stream unlinks at once");
    }

    #[test]
    fn a_session_over_leaves_the_next_sessions_flags_alone() {
        let dir = tempfile::tempdir().unwrap();
        let c = linked("http://127.0.0.1:9", &dir);
        let ui = Seen::default();
        c.bump(); // session 2 started, and listens
        {
            let mut i = c.inner.lock().unwrap();
            i.listening = true;
            i.stream_up = true;
        }
        let mut old = line(&c, &ui, 1);
        old.stopped(&Listened::Stopped);
        old.down();
        assert!(!c.stop_listening(1));
        assert!(c.listening(), "session 2 still listens");
        assert!(c.inner.lock().unwrap().stream_up, "and its stream is still up");
        assert!(c.inner.lock().unwrap().online);
        assert!(ui.all().is_empty());

        let mut current = line(&c, &ui, 2);
        current.down();
        assert!(!c.inner.lock().unwrap().stream_up);
        assert!(!c.inner.lock().unwrap().online, "its own stream down: offline");
        assert!(c.stop_listening(2));
        assert!(!c.listening());
    }

    #[test]
    fn admitted_by_the_event_server_the_app_is_online() {
        let dir = tempfile::tempdir().unwrap();
        let c = linked("http://127.0.0.1:9", &dir);
        c.inner.lock().unwrap().online = false;
        let ui = Seen::default();
        line(&c, &ui, 1).admitted();
        assert!(c.inner.lock().unwrap().stream_up, "a failed hello no longer makes it offline");
        assert!(c.inner.lock().unwrap().online);
        assert_eq!(ui.all(), vec!["emit"]);
    }

    #[test]
    fn turned_away_once_a_session_keeps_the_long_poll() {
        let url = || Some("https://app.example.com/connection/uni_sse".to_string());
        let mut mode = Mode::new();
        assert_eq!(mode.listen_at(url()), url());
        assert_eq!(mode.listen_at(None), None);
        assert_eq!(mode.after(Listened::NoStream), Next::LongPoll);
        assert_eq!(mode.listen_at(url()), None, "never the same token again in this session");
        assert_eq!(Mode::new().after(Listened::Stopped), Next::Stop);
        assert_eq!(Mode::new().after(Listened::Revoked), Next::Revoke);
        let mut mode = Mode::new();
        mode.after(Listened::Stopped);
        assert_eq!(mode.listen_at(url()), url());
    }

    /// `await_decision` on `c`, reads answering `reads` in order (NotYet
    /// after); when each read came.
    async fn deciding(c: &Core, reads: Vec<Read<&'static str>>, poll: u64, deadline: u64) -> (Option<&'static str>, Vec<Duration>) {
        let started = Instant::now();
        let mut when = Vec::new();
        let mut reads: std::collections::VecDeque<_> = reads.into();
        let answer = await_decision(c, tokio::time::Instant::now() + Duration::from_millis(deadline), Duration::from_millis(poll), || {
            when.push(started.elapsed());
            let next = reads.pop_front().unwrap_or(Read::NotYet);
            async move { next }
        })
        .await;
        (answer, when)
    }

    #[tokio::test]
    async fn an_approval_reads_on_the_rings_while_the_session_listens() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let c = linked("http://127.0.0.1:9", &dir);
            c.inner.lock().unwrap().listening = true;
            let (answer, when) = deciding(&c, vec![], 400, 300).await;
            assert_eq!(answer, None);
            assert_eq!(when.len(), 1, "once at the start, then only when rung");
            assert!(when[0] < Duration::from_millis(100), "at once, not after a poll: {when:?}");

            c.inner.lock().unwrap().listening = false;
            let (_, when) = deciding(&c, vec![], 400, 300).await;
            assert_eq!(when.len(), 1);
            assert!(when[0] >= Duration::from_millis(400), "the long poll waits first: {when:?}");
        })
        .await
    }

    #[tokio::test]
    async fn a_failed_decision_read_drops_the_connection_only_while_listening() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let c = linked("http://127.0.0.1:9", &dir);
            c.inner.lock().unwrap().listening = true;
            let mut cuts = c.cuts.subscribe();
            let (answer, _) = deciding(&c, vec![Read::Failed], 400, 100).await;
            assert_eq!(answer, None);
            assert!(cuts.has_changed().unwrap(), "the reconnection will ring, and the approval reads again");
            cuts.borrow_and_update();

            c.inner.lock().unwrap().listening = false;
            let (answer, _) = deciding(&c, vec![Read::Failed, Read::Answer("approved")], 20, 1000).await;
            assert_eq!(answer, Some("approved"));
            assert!(!cuts.has_changed().unwrap(), "no stream to drop");
        })
        .await
    }

    #[tokio::test]
    async fn a_decision_portia_cannot_give_now_is_a_failed_read() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, _) = serve_once("HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n");
            let c = linked(&base, &dir);
            assert_eq!(read_decision(&c, 1, "a1", "write_file", false).await, Read::Failed);

            let (base, _) = serve_once_with(|_| json_reply("{\"decision\":null}"));
            c.inner.lock().unwrap().config.server_url = base;
            assert_eq!(read_decision(&c, 1, "a1", "write_file", false).await, Read::NotYet);

            let (base, _) = serve_once_with(|_| json_reply("{\"decision\":\"approved\"}"));
            c.inner.lock().unwrap().config.server_url = base;
            assert_eq!(read_decision(&c, 1, "a1", "write_file", false).await, Read::Answer(Ok(Choice::Approve)));
            assert_eq!(read_decision(&c, 2, "a1", "write_file", false).await, Read::Answer(Err(MSG_REFUSED.into())));
        })
        .await
    }

    const ACTION: &str = "{\"id\":\"a1\",\"kind\":\"list_folder\",\"params\":{}}";

    /// Portia on 127.0.0.1: its stream admits the app then closes; hello
    /// answers `{}`; the n-th read of the actions (from 0) answers `take(n)`.
    fn portia(take: impl Fn(usize) -> (u16, &'static str, String) + Send + 'static) -> (String, Arc<Mutex<Vec<String>>>) {
        let takes = std::sync::atomic::AtomicUsize::new(0);
        serve_routes(move |line| {
            if line.starts_with("POST /connection/uni_sse ") {
                (200, "text/event-stream", "data: {\"connect\":{\"client\":\"c1\"}}\n\n".into())
            } else if line.starts_with("GET /api/companion/actions/next?wait=0 ") {
                take(takes.fetch_add(1, Ordering::SeqCst))
            } else if line.starts_with("POST /api/companion/hello ") {
                (200, "application/json", "{}".into())
            } else {
                (404, "text/plain", String::new())
            }
        })
    }

    fn action() -> (u16, &'static str, String) {
        (200, "application/json", ACTION.into())
    }

    fn status(code: u16) -> (u16, &'static str, String) {
        (code, "text/plain", String::new())
    }

    /// What `handle` saw: each action id, and whether the session listened then.
    #[derive(Clone, Default)]
    struct Handled(Arc<Mutex<Vec<(String, bool, u64)>>>);

    #[tokio::test]
    async fn a_listening_session_reads_and_handles_each_action_it_is_rung_for() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, _) = portia(|n| if n == 0 { action() } else { status(401) });
            let c = linked(&base, &dir);
            let handled = Handled::default();
            let handle = |a: api::Action| {
                handled.0.lock().unwrap().push((a.id, c.listening(), *c.rings.borrow()));
                async {}
            };
            let ended = listen_with(&c, Seen::default(), 1, format!("{base}/connection/uni_sse"), &handle).await;
            assert_eq!(ended, Listened::Revoked, "the second read met a 401");
            let seen = handled.0.lock().unwrap().clone();
            assert_eq!(seen.len(), 1, "the connect reply rang a drain, which read the action: {seen:?}");
            let (id, listening, rung) = seen[0].clone();
            assert_eq!(id, "a1");
            assert!(listening, "while it listens, an approval reads on the rings");
            assert!(!c.listening(), "once it is over, on its own again");
            assert!(*c.rings.borrow() > rung, "and woken to see it");
        })
        .await
    }

    #[tokio::test]
    async fn a_failed_read_of_the_actions_drops_the_connection() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, _) = portia(|n| if n == 0 { status(503) } else { status(401) });
            let c = linked(&base, &dir);
            let handle = |_: api::Action| async {};
            let ended = listen_with(&c, Seen::default(), 1, format!("{base}/connection/uni_sse"), &handle).await;
            assert_eq!(ended, Listened::Revoked, "the reconnection rang, and the read again met a 401");
            assert_eq!(*c.cuts.borrow(), 1, "one failed read, one connection dropped");
        })
        .await
    }

    #[tokio::test]
    async fn a_read_portia_cannot_answer_now_is_a_failed_drain() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, _) = portia(|_| status(503));
            let c = linked(&base, &dir);
            let ui = Seen::default();
            assert_eq!(take_one(&c, &ui, 1).await.err(), Some(Drained::Failed("HTTP 503".into())));
            let handle = |_: api::Action| async {};
            assert_eq!(drain(&c, &ui, 1, &handle).await, Drained::Failed("HTTP 503".into()));
            assert_eq!(drain(&c, &ui, 2, &handle).await, Drained::Stopped, "a session no longer current reads nothing");
        })
        .await
    }

    #[tokio::test]
    async fn a_hello_that_fails_ends_the_drain_before_any_action_is_read() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let taken = std::sync::atomic::AtomicBool::new(false);
            let (base, requests) = serve_routes(move |line| {
                if line.starts_with("POST /api/companion/hello ") {
                    (503, "text/plain", String::new())
                } else if !taken.swap(true, Ordering::SeqCst) {
                    (200, "application/json", ACTION.to_string())
                } else {
                    (204, "text/plain", String::new())
                }
            });
            let c = linked(&base, &dir);
            c.inner.lock().unwrap().hello_needed = true;
            let handled = Handled::default();
            let handle = |a: api::Action| {
                handled.0.lock().unwrap().push((a.id, false, 0));
                async {}
            };
            let drained = drain(&c, &Seen::default(), 1, &handle).await;
            assert_eq!(drained, Drained::Failed("HTTP 503".into()), "the connection is dropped, the reconnection tries again");
            assert!(handled.0.lock().unwrap().is_empty(), "no action runs while Portia has not heard of the change");
            assert_eq!(*requests.lock().unwrap(), vec!["POST /api/companion/hello HTTP/1.1"], "and none is taken");
            assert!(c.inner.lock().unwrap().hello_needed, "hello is still owed");
        })
        .await
    }

    #[test]
    fn a_401_unlinks_the_session_it_was_met_in_and_no_other() {
        let dir = tempfile::tempdir().unwrap();
        let app = tauri::test::mock_app();
        let c = linked("http://127.0.0.1:9", &dir);
        c.generation.store(3, Ordering::SeqCst);
        app.manage(c.clone());
        let ui = AppUi(app.handle().clone());
        // The test's own vault entry, emptied at the end even if an assertion fails.
        struct Emptied;
        impl Drop for Emptied {
            fn drop(&mut self) {
                store::delete_token();
            }
        }
        store::save_token("pc_tok").expect("the test's vault entry");
        // Set only once the entry was written: a guard that stops the test before the vault never fires twice.
        let _emptied = Emptied;

        ui.revoked(2); // met by a session already over
        assert_eq!(c.generation.load(Ordering::SeqCst), 3);
        assert!(c.inner.lock().unwrap().token.is_some(), "the current session keeps its link");
        assert_eq!(store::load_token().as_deref(), Some("pc_tok"), "and the vault keeps it");
        assert!(c.inner.lock().unwrap().screen == Screen::Linked);

        ui.revoked(3);
        assert_eq!(c.generation.load(Ordering::SeqCst), 4, "the session that met it is over");
        assert_eq!(store::load_token(), None, "the link is gone from the vault too");
        let i = c.inner.lock().unwrap();
        assert!(i.token.is_none());
        assert!(i.screen == Screen::NotLinked);
        assert!(i.message.as_deref().is_some_and(|m| m.contains("le lien a été retiré depuis Portia")));
    }

    #[tokio::test]
    async fn the_actions_are_read_after_the_hello_portia_must_hear() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, requests) = portia(|_| status(204));
            let c = linked(&base, &dir);
            c.inner.lock().unwrap().hello_needed = true;
            let taken = take_one(&c, &Seen::default(), 1).await;
            assert!(matches!(taken, Ok(None)), "204: nothing waits");
            let requests = requests.lock().unwrap().clone();
            assert_eq!(
                requests,
                vec!["POST /api/companion/hello HTTP/1.1", "GET /api/companion/actions/next?wait=0 HTTP/1.1"],
                "Portia hears of the new folders before it hands out the next action"
            );
            assert!(!c.inner.lock().unwrap().hello_needed);
        })
        .await
    }

    /// A window that notes, when told of a 401, whether the drain was already rung.
    #[derive(Clone)]
    struct RungBeforeUnlink {
        rings: Arc<Mutex<watch::Receiver<u64>>>,
        rung: Arc<Mutex<Vec<bool>>>,
    }

    impl Ui for RungBeforeUnlink {
        fn emit(&self) {}
        fn revoked(&self, _: u64) {
            let rung = self.rings.lock().unwrap().has_changed().unwrap();
            self.rung.lock().unwrap().push(rung);
        }
    }

    #[test]
    fn a_401_met_by_the_stream_unlinks_before_the_drain_is_rung() {
        let dir = tempfile::tempdir().unwrap();
        let c = linked("http://127.0.0.1:9", &dir);
        let ui = RungBeforeUnlink { rings: Arc::new(Mutex::new(c.rings.subscribe())), rung: Arc::default() };
        let mut line = AppLine { core: c.clone(), ui: ui.clone(), generation: 1, http: api::client() };
        line.stopped(&Listened::Revoked);
        assert_eq!(*ui.rung.lock().unwrap(), vec![false], "no drain may run again with the removed link");
        assert!(ui.rings.lock().unwrap().has_changed().unwrap(), "then the approvals are woken");
    }

    /// At most once (PR 8): a result Portia refuses as late (409, the action was given up) is sent once and dropped;
    /// one it could not take now (503) is tried again.
    #[tokio::test]
    async fn a_late_result_is_sent_once_and_a_failed_one_again() {
        within(async move {
            let dir = tempfile::tempdir().unwrap();
            let (base, seen) = serve_routes(|_| (409, "application/json", "{}".to_string()));
            let c = linked(&base, &dir);
            let sent = tokio::time::timeout(Duration::from_millis(1500), deliver_to(&c, &Seen::default(), 1, "a1", &json!({ "status": "done" }))).await;
            assert!(sent.is_ok(), "Gone ends the delivery at once");
            assert_eq!(seen.lock().unwrap().len(), 1, "sent once");

            let (base, seen) = serve_routes(|_| (503, "application/json", "{}".to_string()));
            let c = linked(&base, &dir);
            let sent = tokio::time::timeout(Duration::from_millis(2500), deliver_to(&c, &Seen::default(), 1, "a1", &json!({ "status": "done" }))).await;
            assert!(sent.is_err(), "still trying");
            assert!(seen.lock().unwrap().len() >= 2, "a failed send is tried again");
        })
        .await
    }

    #[tokio::test]
    async fn a_result_that_cannot_be_sent_keeps_the_app_online_while_its_stream_is_open() {
        within(async move {
            for stream_up in [true, false] {
                let dir = tempfile::tempdir().unwrap();
                let (base, served) = serve_once("HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n");
                let c = linked(&base, &dir);
                c.inner.lock().unwrap().stream_up = stream_up;
                let ui = Seen::default();
                let task = tokio::spawn({
                    let (c, ui) = (c.clone(), ui.clone());
                    async move { deliver_to(&c, &ui, 1, "a1", &json!({ "status": "done" })).await }
                });
                tokio::task::spawn_blocking(move || served.recv().unwrap()).await.unwrap();
                tokio::time::sleep(Duration::from_millis(200)).await;
                task.abort();
                assert_eq!(c.inner.lock().unwrap().online, stream_up, "stream up: {stream_up}");
            }
        })
        .await
    }
}
