//! What the app keeps on disk: settings (server address, folders), the
//! activity log, and the device token in Windows Credential Manager.

use serde::{Deserialize, Serialize};
use std::fs;
use std::path::{Path, PathBuf};

/// The Portia this build talks to, fixed when it is built: the recette one
/// unless `PORTIA_SERVER_URL` names another (the production build). The
/// « Adresse de Portia » field still changes it, for tests.
pub const DEFAULT_SERVER: &str = match option_env!("PORTIA_SERVER_URL") {
    Some(url) => url,
    None => "https://recette.avatawork.com",
};
pub const MAX_ACTIVITY: usize = 50;

#[derive(Clone, Serialize, Deserialize)]
pub struct Folder {
    pub path: String,
    pub label: String,
}

#[derive(Clone, Serialize, Deserialize)]
#[serde(default)]
pub struct Config {
    pub server_url: String,
    pub folders: Vec<Folder>,
    pub account_name: Option<String>,
    /// Folders (authorized ones, whole subtree) where writes need no dialog.
    pub write_rules: Vec<String>,
}

impl Default for Config {
    fn default() -> Self {
        Config { server_url: DEFAULT_SERVER.into(), folders: Vec::new(), account_name: None, write_rules: Vec::new() }
    }
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Activity {
    pub time: String,
    pub kind: String,
    pub target: String,
    /// done | refused | failed
    pub status: String,
    pub detail: Option<String>,
    #[serde(default)]
    pub action_id: Option<String>,
    #[serde(default)]
    pub summary: Option<String>,
    /// How a gated action was allowed: « Autorisé (règle) », « Autorisé depuis le Chat ».
    #[serde(default)]
    pub note: Option<String>,
    /// Canonical path of the file or folder, for « Ouvrir » / « Afficher ».
    #[serde(default)]
    pub path: Option<String>,
    #[serde(default)]
    pub is_folder: bool,
    /// For a write: what undo needs.
    #[serde(default)]
    pub undo: Option<Undo>,
    #[serde(default)]
    pub undone: bool,
}

#[derive(Clone, Serialize, Deserialize)]
pub struct Undo {
    pub created: bool,
    pub hash: String,
}

pub struct Paths {
    pub config: PathBuf,
    pub activity: PathBuf,
    pub backups: PathBuf,
}

fn read_json<T: for<'de> Deserialize<'de>>(path: &Path) -> Option<T> {
    let text = fs::read_to_string(path).ok()?;
    serde_json::from_str(&text).ok()
}

fn write_json<T: Serialize>(path: &Path, value: &T) {
    if let Some(dir) = path.parent() {
        let _ = fs::create_dir_all(dir);
    }
    if let Ok(text) = serde_json::to_string_pretty(value) {
        // Write next to it, then swap: a crash never leaves half a file.
        let tmp = path.with_extension("json.tmp");
        if fs::write(&tmp, text).is_ok() {
            let _ = fs::rename(&tmp, path);
        }
    }
}

pub fn load_config(paths: &Paths) -> Config {
    read_json(&paths.config).unwrap_or_default()
}

pub fn save_config(paths: &Paths, config: &Config) {
    write_json(&paths.config, config);
}

pub fn load_activity(paths: &Paths) -> Vec<Activity> {
    let mut list: Vec<Activity> = read_json(&paths.activity).unwrap_or_default();
    list.truncate(MAX_ACTIVITY);
    list
}

pub fn save_activity(paths: &Paths, list: &[Activity]) {
    write_json(&paths.activity, &list);
}

// ------------------------------------------------------------------- token

fn service() -> &'static str {
    // Tests have an entry of their own: no test can remove a link, not even a debug build's.
    if cfg!(test) {
        "com.avatawork.portia.companion.test"
    } else if cfg!(debug_assertions) {
        // Debug builds use their own entry so a test run never touches the installed app's link.
        "com.avatawork.portia.companion.dev"
    } else {
        "com.avatawork.portia.companion"
    }
}

/// The only way into the vault. Under test, anything but a `.test` entry
/// stops the test before the vault is touched: a test never reads, writes or
/// removes the link of a debug build or of the installed app.
fn entry() -> Option<keyring::Entry> {
    let service = service();
    if cfg!(test) {
        assert!(service.ends_with(".test"), "a test reached the vault entry {service}: only a .test entry may be used");
    }
    keyring::Entry::new(service, "device-token").ok()
}

pub fn load_token() -> Option<String> {
    entry()?.get_password().ok().filter(|t| !t.is_empty())
}

pub fn save_token(token: &str) -> Result<(), String> {
    entry()
        .ok_or_else(|| "Le coffre de Windows est indisponible.".to_string())?
        .set_password(token)
        .map_err(|_| "Impossible d'enregistrer le lien dans le coffre de Windows.".to_string())
}

pub fn delete_token() {
    if let Some(e) = entry() {
        let _ = e.delete_credential();
    }
}

/// Accepts https everywhere, plain http only for this computer (tests).
pub fn normalize_server_url(raw: &str) -> Result<String, String> {
    let url = raw.trim().trim_end_matches('/').to_string();
    let bad = || "Cette adresse n'est pas valable. Exemple : https://recette.avatawork.com".to_string();
    let parsed = reqwest::Url::parse(&url).map_err(|_| bad())?;
    let host = parsed.host_str().ok_or_else(bad)?.to_ascii_lowercase();
    match parsed.scheme() {
        "https" => Ok(url),
        "http" if host == "127.0.0.1" || host == "localhost" || host == "[::1]" => Ok(url),
        "http" => Err("Utilisez une adresse sécurisée, qui commence par https://".into()),
        _ => Err(bad()),
    }
}

#[cfg(test)]
mod tests {
    #[test]
    fn tests_use_a_vault_entry_of_their_own() {
        assert_eq!(super::service(), "com.avatawork.portia.companion.test");
    }
}
