//! Application state, the link with Portia (pairing, long poll, results),
//! approvals, tray and window behaviour.

use crate::actions;
use crate::api::{self, ApiError, PairingPoll, ResultError};
use crate::guard::{display, Guard};
use crate::store::{self, Activity, Config, Folder, Paths};
use serde::Serialize;
use serde_json::{json, Value};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tauri::menu::{CheckMenuItem, Menu, MenuItem, PredefinedMenuItem};
use tauri::tray::{MouseButton, MouseButtonState, TrayIconBuilder, TrayIconEvent};
use tauri::{AppHandle, Emitter, Manager, WindowEvent};
use tauri_plugin_autostart::{MacosLauncher, ManagerExt as AutostartExt};
use tauri_plugin_dialog::DialogExt;
use tauri_plugin_notification::NotificationExt;
use tauri_plugin_opener::OpenerExt;
use tokio::sync::oneshot;

const APPROVAL_TIMEOUT: Duration = Duration::from_secs(120);
const MSG_REFUSED: &str = "La personne a refusé sur son ordinateur.";
const MSG_NO_ANSWER: &str = "Personne n'a répondu sur l'ordinateur.";
const MSG_UNKNOWN: &str = "Cette action n'est pas connue de cette version de Portia. Mettez l'application à jour.";
const MSG_UNREACHABLE: &str =
    "Impossible de joindre Portia. Vérifiez la connexion à Internet et l'adresse de Portia, puis réessayez.";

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

#[derive(Clone, Serialize)]
struct ApprovalView {
    id: String,
    kind: String,
    title: String,
    conversation: Option<String>,
    path: Option<String>,
    replaces: bool,
    preview: Option<String>,
    preview_truncated: bool,
    command: Option<String>,
    cwd: Option<String>,
    deadline_ms: i64,
    /// One plain sentence from the AI saying what this is for.
    summary: Option<String>,
    /// Third button: « Toujours pour ce dossier » / « Pour cette conversation (1 h) ».
    third: Option<String>,
    /// What the third button applies to (folder name or conversation title).
    third_hint: Option<String>,
}

/// What the person (or the Chat) answered.
enum Choice {
    Allow,
    Always,
    Refuse,
    Chat(bool),
}

/// Commands allowed for one conversation, in memory only.
#[derive(Clone)]
struct Grant {
    conversation_id: String,
    title: String,
    expires_at_ms: i64,
}

const GRANT_MS: i64 = 60 * 60 * 1000;

#[derive(Clone, Serialize)]
struct RuleView {
    /// "write" (key = folder path) or "command" (key = conversation id).
    kind: &'static str,
    key: String,
    label: String,
    detail: String,
    expires_at_ms: Option<i64>,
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
    approval: Option<ApprovalView>,
    hello_needed: bool,
    grants: Vec<Grant>,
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

    fn rules(&self) -> Vec<RuleView> {
        let now = now_ms();
        let mut out: Vec<RuleView> = self
            .config
            .write_rules
            .iter()
            .map(|path| RuleView {
                kind: "write",
                key: path.clone(),
                label: format!(
                    "Écrire dans « {} »",
                    self.config.folders.iter().find(|f| f.path.eq_ignore_ascii_case(path)).map(|f| f.label.as_str()).unwrap_or(path)
                ),
                detail: path.clone(),
                expires_at_ms: None,
            })
            .collect();
        out.extend(self.grants.iter().filter(|g| g.expires_at_ms > now).map(|g| RuleView {
            kind: "command",
            key: g.conversation_id.clone(),
            label: "Lancer des commandes".into(),
            detail: format!("Conversation « {} »", g.title),
            expires_at_ms: Some(g.expires_at_ms),
        }));
        out
    }
}

#[derive(Clone, Serialize)]
struct Snapshot {
    rules: Vec<RuleView>,
    screen: Screen,
    server_url: String,
    default_server: &'static str,
    computer_name: String,
    version: &'static str,
    account_name: Option<String>,
    online: bool,
    message: Option<String>,
    folders: Vec<Folder>,
    activity: Vec<Activity>,
    pairing: Option<PairingView>,
    approval: Option<ApprovalView>,
}

pub struct Core {
    inner: Mutex<Inner>,
    http: reqwest::Client,
    generation: AtomicU64,
    pending: Mutex<Option<(String, oneshot::Sender<Choice>)>>,
    paths: Paths,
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

fn snapshot(core: &Core) -> Snapshot {
    let i = core.inner.lock().unwrap();
    Snapshot {
        rules: i.rules(),
        screen: i.screen,
        server_url: i.config.server_url.clone(),
        default_server: store::DEFAULT_SERVER,
        computer_name: computer_name(),
        version: env!("CARGO_PKG_VERSION"),
        account_name: i.config.account_name.clone(),
        online: i.online,
        message: i.message.clone(),
        folders: i.config.folders.clone(),
        activity: i.activity.clone(),
        pairing: i.pairing.clone(),
        approval: i.approval.clone(),
    }
}

fn emit(app: &AppHandle) {
    let snap = snapshot(&core(app));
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

// ---------------------------------------------------------------- window

fn show_main(app: &AppHandle) {
    if let Some(w) = app.get_webview_window("main") {
        let _ = w.show();
        let _ = w.unminimize();
        let _ = w.set_focus();
    }
}

fn bring_to_front(app: &AppHandle) {
    if let Some(w) = app.get_webview_window("main") {
        let _ = w.show();
        let _ = w.unminimize();
        // Windows refuses focus theft; a brief always-on-top raises it anyway.
        let _ = w.set_always_on_top(true);
        let _ = w.set_focus();
        let _ = w.set_always_on_top(false);
        let _ = w.request_user_attention(Some(tauri::UserAttentionType::Critical));
    }
}

fn notify(app: &AppHandle, title: &str, body: &str) {
    let _ = app.notification().builder().title(title).body(body).show();
}

// ------------------------------------------------------------- unlinking

fn local_unlink(app: &AppHandle, message: Option<&str>) {
    let c = core(app);
    store::delete_token();
    c.pending.lock().unwrap().take();
    {
        let mut i = c.inner.lock().unwrap();
        i.token = None;
        i.screen = Screen::NotLinked;
        i.pairing = None;
        i.online = false;
        i.approval = None;
        i.message = message.map(str::to_string);
        i.config.account_name = None;
        i.grants.clear();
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
    if !(cfg!(debug_assertions) && std::env::var("PORTIA_COMPANION_AUTO_PAIR").as_deref() == Ok("1")) {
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
                show_main(&app);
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

fn open_verify_url(app: &AppHandle) {
    let url = core(app).inner.lock().unwrap().verify_url.clone();
    if let Some(url) = url {
        // Only web pages: never let the server open a local file or program.
        if url.starts_with("https://") || url.starts_with("http://") {
            let _ = app.opener().open_url(url, None::<&str>);
        }
    }
}

// ---------------------------------------------------------------- session

fn hello_body(config: &Config) -> Value {
    json!({
        "name": computer_name(),
        "platform": "windows",
        "version": env!("CARGO_PKG_VERSION"),
        "folders": config.folders,
    })
}

async fn send_hello(app: &AppHandle) -> Result<(), ApiError> {
    let c = core(app);
    let (base, token, body) = {
        let i = c.inner.lock().unwrap();
        let token = i.token.clone().ok_or(ApiError::Unauthorized)?;
        (i.config.server_url.clone(), token, hello_body(&i.config))
    };
    let account = api::hello(&c.http, &base, &token, &body).await?;
    {
        let mut i = c.inner.lock().unwrap();
        i.hello_needed = false;
        if account.is_some() && account != i.config.account_name {
            i.config.account_name = account;
            store::save_config(&c.paths, &i.config);
        }
    }
    log("hello envoyé");
    set_online(app, true);
    emit(app);
    Ok(())
}

fn trigger_hello(app: &AppHandle) {
    let c = core(app);
    {
        let mut i = c.inner.lock().unwrap();
        if i.token.is_none() {
            return;
        }
        i.hello_needed = true;
    }
    let generation = c.generation.load(Ordering::SeqCst);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        match send_hello(&app).await {
            Err(ApiError::Unauthorized) => revoked(&app, generation),
            Err(ApiError::Retry(_)) => set_online(&app, false), // the session loop retries
            Ok(()) => {}
        }
    });
}

async fn session(app: AppHandle, generation: u64) {
    let c = core(&app);
    let mut backoff = 1u64;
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
                    set_online(&app, false);
                    tokio::time::sleep(Duration::from_secs(backoff)).await;
                    backoff = (backoff * 2).min(30);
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

fn preview(content: &str) -> (String, bool) {
    const LIMIT: usize = 4096;
    if content.len() <= LIMIT {
        return (content.to_string(), false);
    }
    let mut cut = LIMIT;
    while !content.is_char_boundary(cut) {
        cut -= 1;
    }
    (content[..cut].to_string(), true)
}

/// Action ids name backup files: only plain uuid-like ids qualify.
fn safe_id(id: &str) -> bool {
    !id.is_empty() && id.len() <= 64 && id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')
}

const NOTE_RULE: &str = "Autorisé (règle)";
const NOTE_CHAT: &str = "Autorisé depuis le Chat";

/// Everything a finished action leaves in the activity list.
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
    let conv_title = action.conversation.as_ref().and_then(|c| c.title.clone()).filter(|t| !t.is_empty());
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
        "write_file" => (param("path"), run_write(app, &action, &guard, &folders, conv_title, summary.clone()).await),
        "run_command" => (param("command"), run_command(app, &action, &guard, conv_id, conv_title, summary.clone()).await),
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

async fn run_write(
    app: &AppHandle,
    action: &api::Action,
    guard: &Guard,
    folders: &[String],
    conversation: Option<String>,
    summary: Option<String>,
) -> Record {
    let prep = match actions::prepare_write(guard, &action.params) {
        Ok(p) => p,
        Err(e) => return Outcome::Failed(e).into(),
    };
    let c = core(app);
    let rules = c.inner.lock().unwrap().config.write_rules.clone();
    let note = if crate::guard::rule_covers(&rules, folders, &prep.raw_path) {
        log(&format!("écriture couverte par une règle : {}", action.id));
        Some(NOTE_RULE)
    } else {
        let folder = crate::guard::folder_of(folders, &prep.raw_path).cloned();
        let label = folder.as_ref().and_then(|f| {
            c.inner.lock().unwrap().config.folders.iter().find(|x| &x.path == f).map(|x| x.label.clone())
        });
        let (text, cut) = preview(&prep.content);
        let view = ApprovalView {
            id: action.id.clone(),
            kind: action.kind.clone(),
            title: "Portia veut écrire un fichier".into(),
            conversation,
            path: Some(display(&prep.path)),
            replaces: prep.exists,
            preview: Some(text),
            preview_truncated: cut,
            command: None,
            cwd: None,
            deadline_ms: 0,
            summary,
            third: folder.as_ref().map(|_| "Toujours pour ce dossier".to_string()),
            third_hint: label,
        };
        match ask_approval(app, view, true).await {
            Err(refusal) => return Outcome::Refused(refusal).into(),
            Ok(Choice::Always) => {
                if let Some(folder) = folder {
                    let mut i = c.inner.lock().unwrap();
                    if !i.config.write_rules.iter().any(|r| r.eq_ignore_ascii_case(&folder)) {
                        i.config.write_rules.push(folder);
                        store::save_config(&c.paths, &i.config);
                    }
                }
                emit(app);
                None
            }
            Ok(Choice::Chat(_)) => Some(NOTE_CHAT),
            Ok(_) => None,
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
            Record { outcome: Outcome::Done(v), note, undo }
        }
        Err(e) => Record { outcome: Outcome::Failed(e), note, undo: None },
    }
}

async fn run_command(
    app: &AppHandle,
    action: &api::Action,
    guard: &Guard,
    conversation_id: Option<String>,
    conversation: Option<String>,
    summary: Option<String>,
) -> Record {
    let prep = match actions::prepare_command(guard, &action.params) {
        Ok(p) => p,
        Err(e) => return Outcome::Failed(e).into(),
    };
    let c = core(app);
    let granted = conversation_id.as_deref().map(|id| c.inner.lock().unwrap().live_grant(id)).unwrap_or(false);
    let note = if granted {
        log(&format!("commande couverte par l'accord de la conversation : {}", action.id));
        Some(NOTE_RULE)
    } else {
        let view = ApprovalView {
            id: action.id.clone(),
            kind: action.kind.clone(),
            title: "Portia veut lancer une commande".into(),
            conversation: conversation.clone(),
            path: None,
            replaces: false,
            preview: None,
            preview_truncated: false,
            command: Some(prep.command.clone()),
            cwd: Some(display(&prep.cwd)),
            deadline_ms: 0,
            summary,
            third: conversation_id.as_ref().map(|_| "Pour cette conversation (1 h)".to_string()),
            third_hint: conversation.clone(),
        };
        // Commands are approved on this computer only: never ask the web.
        match ask_approval(app, view, false).await {
            Err(refusal) => return Outcome::Refused(refusal).into(),
            Ok(Choice::Always) => {
                if let Some(id) = conversation_id {
                    let mut i = c.inner.lock().unwrap();
                    i.grants.retain(|g| g.conversation_id != id);
                    i.grants.push(Grant {
                        conversation_id: id,
                        title: conversation.unwrap_or_else(|| "sans titre".into()),
                        expires_at_ms: now_ms() + GRANT_MS,
                    });
                }
                emit(app);
                None
            }
            Ok(_) => None,
        }
    };
    let mut record: Record = from_result(actions::run_command(&prep).await).into();
    record.note = note;
    record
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
    // Done actions on a file or folder keep its canonical path for Ouvrir / Afficher.
    let path = output.and_then(|v| v.get("path")).and_then(Value::as_str).map(str::to_string);
    let is_folder = action.kind == "list_folder";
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
                note: record.note.map(str::to_string),
                path,
                is_folder,
                undo: record.undo.clone(),
                undone: false,
            },
        );
        i.activity.truncate(store::MAX_ACTIVITY);
        store::save_activity(&c.paths, &i.activity);
    }
    emit(app);
}

/// Shows the approval card and waits for the first answer: a click on this
/// computer, the Chat in the browser (`ask_web`, writes only), or the timeout.
async fn ask_approval(app: &AppHandle, mut view: ApprovalView, ask_web: bool) -> Result<Choice, String> {
    if cfg!(debug_assertions) && std::env::var("PORTIA_COMPANION_AUTO_APPROVE").as_deref() == Ok("1") {
        log(&format!("[test] accord automatique pour {} (build de développement)", view.id));
        return Ok(Choice::Allow);
    }
    let c = core(app);
    let (tx, rx) = oneshot::channel();
    view.deadline_ms = now_ms() + APPROVAL_TIMEOUT.as_millis() as i64;
    let title = view.title.clone();
    let id = view.id.clone();
    *c.pending.lock().unwrap() = Some((id.clone(), tx));
    c.inner.lock().unwrap().approval = Some(view);
    emit(app);
    bring_to_front(app);
    notify(app, "Portia demande votre accord", &format!("{title}. Ouvrez Portia pour autoriser ou refuser."));
    if ask_web {
        tauri::async_runtime::spawn(poll_web_decision(app.clone(), id.clone()));
    }

    let answer = tokio::time::timeout(APPROVAL_TIMEOUT, rx).await;
    {
        let mut p = c.pending.lock().unwrap();
        if p.as_ref().map(|(pid, _)| pid == &id).unwrap_or(false) {
            p.take();
        }
    }
    {
        let mut i = c.inner.lock().unwrap();
        if i.approval.as_ref().map(|a| a.id == id).unwrap_or(false) {
            i.approval = None;
        }
    }
    emit(app);
    match answer {
        Ok(Ok(Choice::Refuse)) | Ok(Ok(Choice::Chat(false))) => {
            log(&format!("refus pour {id}"));
            Err(MSG_REFUSED.into())
        }
        Ok(Ok(choice)) => {
            log(&format!("accord donné pour {id}"));
            Ok(choice)
        }
        Ok(Err(_)) => {
            log(&format!("demande annulée pour {id} (ordinateur délié)"));
            Err(MSG_REFUSED.into())
        }
        Err(_) => {
            log(&format!("sans réponse pour {id}"));
            Err(MSG_NO_ANSWER.into())
        }
    }
}

/// Gives `choice` to the open approval `id`, if it is still open: the first
/// answer wins, later ones find nothing.
fn settle(app: &AppHandle, id: &str, choice: Choice) -> bool {
    let c = core(app);
    let pending = {
        let mut p = c.pending.lock().unwrap();
        if p.as_ref().map(|(pid, _)| pid == id).unwrap_or(false) {
            p.take()
        } else {
            None
        }
    };
    match pending {
        Some((_, tx)) => tx.send(choice).is_ok(),
        None => false,
    }
}

async fn poll_web_decision(app: AppHandle, id: String) {
    let c = core(&app);
    loop {
        tokio::time::sleep(Duration::from_millis(1500)).await;
        let still_open = c.pending.lock().unwrap().as_ref().map(|(pid, _)| pid == &id).unwrap_or(false);
        if !still_open {
            return;
        }
        let (base, token) = {
            let i = c.inner.lock().unwrap();
            match &i.token {
                Some(t) => (i.config.server_url.clone(), t.clone()),
                None => return,
            }
        };
        if let Ok(Some(approved)) = api::web_decision(&c.http, &base, &token, &id).await {
            log(&format!("décision depuis le Chat pour {id} : {}", if approved { "autorisé" } else { "refusé" }));
            settle(&app, &id, Choice::Chat(approved));
            return;
        }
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

#[tauri::command]
async fn add_folder(app: AppHandle) -> Result<(), String> {
    let (tx, rx) = oneshot::channel();
    let mut dialog = app.dialog().file().set_title("Choisir un dossier à autoriser");
    if let Some(w) = app.get_webview_window("main") {
        dialog = dialog.set_parent(&w);
    }
    dialog.pick_folder(move |picked| {
        let _ = tx.send(picked);
    });
    let Some(picked) = rx.await.ok().flatten() else { return Ok(()) };
    let path = picked.into_path().map_err(|_| "Ce dossier ne peut pas être utilisé.".to_string())?;
    let canonical = std::fs::canonicalize(&path).map_err(|_| "Ce dossier est introuvable.".to_string())?;
    if !canonical.is_dir() {
        return Err("Ce chemin n'est pas un dossier.".into());
    }
    let shown = display(&canonical);
    let label = dunce::simplified(&canonical)
        .file_name()
        .map(|n| n.to_string_lossy().into_owned())
        .unwrap_or_else(|| shown.clone());
    let c = core(&app);
    {
        let mut i = c.inner.lock().unwrap();
        if i.config.folders.iter().any(|f| f.path.eq_ignore_ascii_case(&shown) || f.path.to_lowercase() == shown.to_lowercase()) {
            return Err("Ce dossier est déjà autorisé.".into());
        }
        i.config.folders.push(Folder { path: shown, label });
        store::save_config(&c.paths, &i.config);
    }
    emit(&app);
    trigger_hello(&app);
    Ok(())
}

#[tauri::command]
fn remove_folder(app: AppHandle, path: String) {
    let c = core(&app);
    {
        let mut i = c.inner.lock().unwrap();
        i.config.folders.retain(|f| f.path != path);
        // Its standing write rule goes with it.
        i.config.write_rules.retain(|r| !r.eq_ignore_ascii_case(&path));
        store::save_config(&c.paths, &i.config);
    }
    emit(&app);
    trigger_hello(&app);
}

/// `choice`: "allow", "always" or "refuse".
#[tauri::command]
fn answer_approval(app: AppHandle, id: String, choice: String) {
    log(&format!("réponse de la fenêtre pour {id} : {choice}"));
    let choice = match choice.as_str() {
        "allow" => Choice::Allow,
        "always" => Choice::Always,
        _ => Choice::Refuse,
    };
    settle(&app, &id, choice);
}

/// `kind`: "write" (key = folder path) or "command" (key = conversation id).
#[tauri::command]
fn remove_rule(app: AppHandle, kind: String, key: String) {
    let c = core(&app);
    {
        let mut i = c.inner.lock().unwrap();
        if kind == "write" {
            i.config.write_rules.retain(|r| r != &key);
            store::save_config(&c.paths, &i.config);
        } else {
            i.grants.retain(|g| g.conversation_id != key);
        }
    }
    emit(&app);
}

/// The activity row's file or folder, checked again against the guard.
fn activity_path(app: &AppHandle, action_id: &str) -> Result<(Activity, std::path::PathBuf), String> {
    let c = core(app);
    let (row, folders) = {
        let i = c.inner.lock().unwrap();
        let row = i.activity.iter().find(|a| a.action_id.as_deref() == Some(action_id)).cloned();
        (row, i.folder_paths())
    };
    let row = row.ok_or_else(|| "Cette action n'est plus dans l'activité.".to_string())?;
    let raw = row.path.clone().ok_or_else(|| "Cette action ne concerne pas un fichier.".to_string())?;
    let path = Guard::new(&folders).resolve(&raw)?;
    if !path.exists() {
        return Err("Ce fichier n'existe plus.".into());
    }
    Ok((row, path))
}

/// Opens a file with its usual program (`reveal` false), or shows it in the
/// Explorer (`reveal` true; a folder is simply opened).
#[tauri::command]
fn open_item(app: AppHandle, action_id: String, reveal: bool) -> Result<(), String> {
    let (_, path) = activity_path(&app, &action_id)?;
    let shown = display(&path);
    let failed = |_| "Windows n'a pas pu l'ouvrir.".to_string();
    if path.is_dir() {
        return app.opener().open_path(shown, None::<&str>).map_err(failed);
    }
    if reveal {
        return app.opener().reveal_item_in_dir(&shown).map_err(failed);
    }
    // Opening a script or a program would run it: show it instead.
    const RUNS: &[&str] = &[
        "exe", "com", "bat", "cmd", "ps1", "psm1", "vbs", "vbe", "js", "jse", "wsf", "wsh", "msi", "msp",
        "scr", "hta", "cpl", "lnk", "url", "reg", "pif", "py", "pyw", "jar", "appref-ms", "application",
    ];
    let ext = path.extension().map(|e| e.to_string_lossy().to_lowercase()).unwrap_or_default();
    if RUNS.contains(&ext.as_str()) {
        return Err("Ce fichier se lancerait comme un programme : utilisez « Afficher ».".into());
    }
    app.opener().open_path(shown, None::<&str>).map_err(failed)
}

/// Puts the file back as it was before Portia's write.
#[tauri::command]
async fn undo_action(app: AppHandle, action_id: String) -> Result<(), String> {
    let c = core(&app);
    let (row, folders) = {
        let i = c.inner.lock().unwrap();
        let row = i.activity.iter().find(|a| a.action_id.as_deref() == Some(action_id.as_str())).cloned();
        (row, i.folder_paths())
    };
    let row = row.ok_or_else(|| "Cette action n'est plus dans l'activité.".to_string())?;
    if row.undone {
        return Err("Cette écriture a déjà été annulée.".into());
    }
    let (Some(undo), Some(raw)) = (row.undo.clone(), row.path.clone()) else {
        return Err("Cette action ne peut pas être annulée.".into());
    };
    if !safe_id(&action_id) {
        return Err("Cette action ne peut pas être annulée.".into());
    }
    let backup = c.paths.backups.join(&action_id);
    tauri::async_runtime::spawn_blocking(move || {
        actions::undo_write(&Guard::new(&folders), &raw, undo.created, &undo.hash, &backup)
    })
    .await
    .map_err(|_| "Une erreur inattendue est survenue sur l'ordinateur.".to_string())??;
    log(&format!("écriture {action_id} annulée"));
    {
        let mut i = c.inner.lock().unwrap();
        if let Some(a) = i.activity.iter_mut().find(|a| a.action_id.as_deref() == Some(action_id.as_str())) {
            a.undone = true;
        }
        store::save_activity(&c.paths, &i.activity);
    }
    let _ = std::fs::remove_file(c.paths.backups.join(&action_id));
    emit(&app);
    Ok(())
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
    if cfg!(debug_assertions) {
        if let Ok(dir) = std::env::var("PORTIA_COMPANION_DATA_DIR") {
            let dir = std::path::PathBuf::from(dir);
            return Paths { config: dir.join("config.json"), activity: dir.join("activity.json"), backups: dir.join("backups") };
        }
    }
    let config_dir = app.path().app_config_dir().unwrap_or_else(|_| std::env::temp_dir().join("Portia"));
    let data_dir = app.path().app_data_dir().unwrap_or_else(|_| config_dir.clone());
    Paths {
        config: config_dir.join("config.json"),
        activity: data_dir.join("activity.json"),
        backups: data_dir.join("backups"),
    }
}

/// Debug builds get their own identifier: their own single-instance lock,
/// data folders and notifications, so a test run never wakes, blocks or
/// shares anything with an installed Portia on the same computer.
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
        .plugin(tauri_plugin_notification::init())
        .plugin(tauri_plugin_opener::init())
        .setup(|app| {
            let handle = app.handle().clone();
            let paths = data_paths(&handle);
            let config = store::load_config(&paths);
            let activity = store::load_activity(&paths);
            let token = store::load_token();
            let linked = token.is_some();
            log(&format!("démarrage, réglages dans {}", paths.config.display()));
            let core = Arc::new(Core {
                inner: Mutex::new(Inner {
                    config,
                    screen: if linked { Screen::Linked } else { Screen::NotLinked },
                    pairing: None,
                    verify_url: None,
                    token,
                    online: false,
                    message: None,
                    activity,
                    approval: None,
                    hello_needed: true,
                    grants: Vec::new(),
                }),
                http: api::client(),
                generation: AtomicU64::new(1),
                pending: Mutex::new(None),
                paths,
            });
            app.manage(core.clone());
            build_tray(&handle)?;

            if !std::env::args().any(|a| a == "--minimized") {
                show_main(&handle);
            }
            if linked {
                tauri::async_runtime::spawn(session(handle.clone(), 1));
            } else if cfg!(debug_assertions) && std::env::var("PORTIA_COMPANION_AUTO_PAIR").as_deref() == Ok("1") {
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
            add_folder,
            remove_folder,
            answer_approval,
            unlink,
            dismiss_message,
            remove_rule,
            open_item,
            undo_action
        ])
        .run(context())
        .expect("Portia n'a pas pu démarrer");
}
