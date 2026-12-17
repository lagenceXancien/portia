//! The four things Portia can ask this computer to do. Every path goes through
//! the guard first. Approval is handled by the caller, between `prepare_*` and
//! the execution step.

use crate::guard::{display, Guard};
use serde_json::{json, Value};
use std::fs;
use std::io::Read;
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant, SystemTime};
use tokio::io::AsyncReadExt;

pub const MAX_ENTRIES: usize = 500;
pub const MAX_READ: usize = 256 * 1024;
pub const MAX_STREAM: usize = 64 * 1024;
/// Result bodies stay under 300 KB, counted in decimal to be safe.
pub const MAX_BODY: usize = 300_000;
pub const COMMAND_TIMEOUT: Duration = Duration::from_secs(120);
const BODY_MARGIN: usize = 2 * 1024;

fn str_param(params: &Value, key: &str) -> Result<String, String> {
    params
        .get(key)
        .and_then(Value::as_str)
        .map(str::to_string)
        .ok_or_else(|| format!("La demande est incomplète : le champ « {key} » manque."))
}

fn iso(time: SystemTime) -> String {
    chrono::DateTime::<chrono::Utc>::from(time).to_rfc3339_opts(chrono::SecondsFormat::Secs, true)
}

// ---------------------------------------------------------------- list_folder

pub fn list_folder(guard: &Guard, params: &Value) -> Result<Value, String> {
    let path = guard.resolve(&str_param(params, "path")?)?;
    let meta = fs::metadata(&path).map_err(|_| "Ce dossier n'existe pas.".to_string())?;
    if !meta.is_dir() {
        return Err("Ce chemin n'est pas un dossier.".into());
    }
    let reader = fs::read_dir(&path).map_err(|_| "Impossible d'ouvrir ce dossier.".to_string())?;
    let mut entries: Vec<(bool, String, u64, Option<SystemTime>)> = Vec::new();
    for entry in reader.flatten() {
        let name = entry.file_name().to_string_lossy().into_owned();
        // Follow links for the kind and size; fall back to the link itself.
        let meta = match fs::metadata(entry.path()) {
            Ok(m) => m,
            Err(_) => match entry.metadata() {
                Ok(m) => m,
                Err(_) => continue,
            },
        };
        let is_dir = meta.is_dir();
        let size = if is_dir { 0 } else { meta.len() };
        entries.push((is_dir, name, size, meta.modified().ok()));
    }
    entries.sort_by(|a, b| b.0.cmp(&a.0).then_with(|| a.1.to_lowercase().cmp(&b.1.to_lowercase())));
    let truncated = entries.len() > MAX_ENTRIES;
    entries.truncate(MAX_ENTRIES);
    let list: Vec<Value> = entries
        .into_iter()
        .map(|(is_dir, name, size, modified)| {
            json!({
                "name": name,
                "kind": if is_dir { "folder" } else { "file" },
                "size": size,
                "modified": modified.map(iso),
            })
        })
        .collect();
    Ok(json!({ "path": display(&path), "entries": list, "truncated": truncated }))
}

// ------------------------------------------------------------------ read_file

pub fn read_file(guard: &Guard, params: &Value) -> Result<Value, String> {
    let path = guard.resolve(&str_param(params, "path")?)?;
    let meta = fs::metadata(&path).map_err(|_| "Ce fichier n'existe pas.".to_string())?;
    if !meta.is_file() {
        return Err("Ce chemin n'est pas un fichier.".into());
    }
    let size = meta.len();
    let file = fs::File::open(&path).map_err(|_| "Impossible d'ouvrir ce fichier.".to_string())?;
    let mut bytes = Vec::with_capacity(MAX_READ.min(size as usize));
    file.take(MAX_READ as u64 + 1)
        .read_to_end(&mut bytes)
        .map_err(|_| "Impossible de lire ce fichier.".to_string())?;
    let mut truncated = bytes.len() > MAX_READ;
    bytes.truncate(MAX_READ);
    let not_text = || "Ce fichier n'est pas un texte lisible.".to_string();
    if bytes.contains(&0) {
        return Err(not_text());
    }
    let mut text = match String::from_utf8(bytes) {
        Ok(s) => s,
        Err(e) => {
            // A character cut by the 256 KB limit is fine; anything else is not text.
            let utf8 = e.utf8_error();
            if truncated && utf8.error_len().is_none() {
                let valid = utf8.valid_up_to();
                let mut b = e.into_bytes();
                b.truncate(valid);
                String::from_utf8(b).map_err(|_| not_text())?
            } else {
                return Err(not_text());
            }
        }
    };
    if text.starts_with('\u{feff}') {
        text.remove(0);
    }
    // JSON escaping can grow the text; keep the whole body under the limit.
    let budget = MAX_BODY - BODY_MARGIN - display(&path).len() * 2;
    if json_len(&text) > budget {
        text = fit_json(&text, budget);
        truncated = true;
    }
    Ok(json!({ "path": display(&path), "size": size, "content": text, "truncated": truncated }))
}

// ---------------------------------------------------------------- import_file

/// A file Portia asked for, to import into a project: checked here, sent by
/// `api::send_file` without ever being read whole into memory.
pub struct PreparedImport {
    pub path: PathBuf,
    pub name: String,
    pub size: u64,
}

/// The file must be inside an authorized folder, a file, of the name Portia
/// asked for, and no heavier than the cap Portia gave: a heavier one is
/// refused here, before a single byte is sent.
pub fn prepare_import(guard: &Guard, params: &Value) -> Result<PreparedImport, String> {
    let path = guard.resolve(&str_param(params, "path")?)?;
    let meta = fs::metadata(&path).map_err(|_| "Ce fichier n'existe pas.".to_string())?;
    if !meta.is_file() {
        return Err("Ce chemin n'est pas un fichier.".into());
    }
    let max = params.get("max_bytes").and_then(Value::as_u64).unwrap_or(0);
    if meta.len() > max {
        return Err(format!("Ce fichier est trop volumineux pour être importé ({} au plus).", megabytes(max)));
    }
    // The name Portia asked for, as Portia wrote it: the server checks it.
    let name = str_param(params, "name")?;
    let on_disk = path.file_name().map(|n| n.to_string_lossy().to_lowercase()).unwrap_or_default();
    if on_disk != name.to_lowercase() {
        return Err(NOT_THE_FILE.into());
    }
    Ok(PreparedImport { path, name, size: meta.len() })
}

pub const NOT_THE_FILE: &str = "Ce n'est pas le fichier demandé.";

fn megabytes(bytes: u64) -> String {
    format!("{} Mo", bytes / (1024 * 1024))
}

// ----------------------------------------------------------------- write_file

pub struct PreparedWrite {
    pub path: PathBuf,
    pub raw_path: String,
    pub content: String,
}

pub fn prepare_write(guard: &Guard, params: &Value) -> Result<PreparedWrite, String> {
    let raw_path = str_param(params, "path")?;
    let content = str_param(params, "content")?;
    let overwrite = params.get("overwrite").and_then(Value::as_bool).unwrap_or(false);
    let path = guard.resolve(&raw_path)?;
    let exists = match fs::metadata(&path) {
        Ok(m) if m.is_dir() => return Err("Ce chemin est un dossier, pas un fichier.".into()),
        Ok(_) => true,
        Err(_) => false,
    };
    if exists && !overwrite {
        return Err("Ce fichier existe déjà. Portia ne l'a pas remplacé.".into());
    }
    Ok(PreparedWrite { path, raw_path, content })
}

/// Writes the file. When it already exists, its previous content is first
/// copied to `backup` (if given) so the write can be undone.
pub fn write_file(guard: &Guard, prep: &PreparedWrite, backup: Option<&Path>) -> Result<Value, String> {
    if let Some(parent) = prep.path.parent() {
        fs::create_dir_all(parent).map_err(|_| "Impossible de créer le dossier de ce fichier.".to_string())?;
    }
    // Check again now that the folders exist: nothing may have moved underneath.
    let path = guard.resolve(&prep.raw_path)?;
    if !display(&path).eq_ignore_ascii_case(&display(&prep.path)) {
        return Err(crate::guard::NOT_ALLOWED.into());
    }
    let existed = path.exists();
    if let (true, Some(backup)) = (existed, backup) {
        if let Some(dir) = backup.parent() {
            let _ = fs::create_dir_all(dir);
        }
        fs::copy(&path, backup).map_err(|_| "Impossible de garder une copie de l'ancien fichier : rien n'a été écrit.".to_string())?;
    }
    fs::write(&path, prep.content.as_bytes()).map_err(|_| "Impossible d'écrire ce fichier.".to_string())?;
    Ok(json!({ "path": display(&path), "size": prep.content.len(), "created": !existed }))
}

pub fn sha256(bytes: &[u8]) -> String {
    use sha2::Digest;
    sha2::Sha256::digest(bytes).iter().map(|b| format!("{b:02x}")).collect()
}

/// Puts a file back as it was before Portia wrote it: previous content from
/// `backup`, or no file at all when the write created it. Refused when the
/// file changed since the write (its hash no longer matches).
pub fn undo_write(guard: &Guard, raw_path: &str, created: bool, hash: &str, backup: &Path) -> Result<(), String> {
    let path = guard.resolve(raw_path)?;
    let current = fs::read(&path).map_err(|_| "Ce fichier n'existe plus : il n'y a rien à annuler.".to_string())?;
    if sha256(&current) != hash {
        return Err("Ce fichier a été modifié depuis l'écriture de Portia : il n'a pas été rétabli.".into());
    }
    if created {
        fs::remove_file(&path).map_err(|_| "Impossible de supprimer ce fichier.".to_string())
    } else {
        let previous = fs::read(backup).map_err(|_| "La copie de l'ancien fichier n'existe plus : impossible d'annuler.".to_string())?;
        fs::write(&path, previous).map_err(|_| "Impossible de rétablir ce fichier.".to_string())
    }
}

/// Keeps the `keep` most recent backups in `dir`.
pub fn prune_backups(dir: &Path, keep: usize) {
    let Ok(read) = fs::read_dir(dir) else { return };
    let mut files: Vec<(SystemTime, PathBuf)> = read
        .flatten()
        .filter_map(|e| Some((e.metadata().ok()?.modified().ok()?, e.path())))
        .collect();
    files.sort_by(|a, b| b.0.cmp(&a.0));
    for (_, p) in files.into_iter().skip(keep) {
        let _ = fs::remove_file(p);
    }
}

// ---------------------------------------------------------------- run_command

pub struct PreparedCommand {
    pub command: String,
    pub cwd: PathBuf,
}

pub fn prepare_command(guard: &Guard, params: &Value) -> Result<PreparedCommand, String> {
    let command = str_param(params, "command")?;
    if command.trim().is_empty() {
        return Err("La commande est vide.".into());
    }
    let cwd = guard.resolve(&str_param(params, "cwd")?)?;
    if !cwd.is_dir() {
        return Err("Le dossier de travail n'existe pas.".into());
    }
    Ok(PreparedCommand { command, cwd })
}

/// Script handed to PowerShell: console output in UTF-8, then the command.
pub fn powershell_script(command: &str) -> String {
    format!(
        "[Console]::OutputEncoding = [System.Text.Encoding]::UTF8; $OutputEncoding = [System.Text.Encoding]::UTF8; $ProgressPreference = 'SilentlyContinue';\n{command}"
    )
}

pub async fn run_command(prep: &PreparedCommand) -> Result<Value, String> {
    // One argument, quoted by the standard Windows rules, which PowerShell
    // reads back intact (quotes, backslashes, several lines). -EncodedCommand
    // is avoided on purpose: it turns error output into CLIXML.
    let script = powershell_script(&prep.command);
    let mut cmd = tokio::process::Command::new("powershell.exe");
    cmd.args(["-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", &script])
        .current_dir(dunce::simplified(&prep.cwd))
        .stdin(std::process::Stdio::null())
        .stdout(std::process::Stdio::piped())
        .stderr(std::process::Stdio::piped())
        .kill_on_drop(true);
    #[cfg(windows)]
    {
        const CREATE_NO_WINDOW: u32 = 0x0800_0000;
        cmd.creation_flags(CREATE_NO_WINDOW);
    }
    let started = Instant::now();
    let mut child = cmd.spawn().map_err(|_| "Impossible de lancer PowerShell.".to_string())?;
    let pid = child.id();
    let out_task = tokio::spawn(read_capped(child.stdout.take()));
    let err_task = tokio::spawn(read_capped(child.stderr.take()));

    let (exit_code, timed_out) = match tokio::time::timeout(COMMAND_TIMEOUT, child.wait()).await {
        Ok(Ok(status)) => (status.code(), false),
        Ok(Err(_)) => (None, false),
        Err(_) => {
            if let Some(pid) = pid {
                kill_tree(pid).await;
            }
            let _ = child.kill().await;
            (None, true)
        }
    };
    // A leftover grandchild could keep a pipe open: do not wait forever.
    let grace = Duration::from_secs(5);
    let stdout = tokio::time::timeout(grace, out_task).await.ok().and_then(Result::ok).unwrap_or_default();
    let stderr = tokio::time::timeout(grace, err_task).await.ok().and_then(Result::ok).unwrap_or_default();
    let duration_ms = started.elapsed().as_millis() as u64;

    let mut stdout = String::from_utf8_lossy(&stdout).into_owned();
    let mut stderr = String::from_utf8_lossy(&stderr).into_owned();
    let half = (MAX_BODY - BODY_MARGIN) / 2;
    if json_len(&stdout) > half {
        stdout = fit_json(&stdout, half);
    }
    if json_len(&stderr) > half {
        stderr = fit_json(&stderr, half);
    }
    Ok(json!({
        "exit_code": exit_code,
        "stdout": stdout,
        "stderr": stderr,
        "timed_out": timed_out,
        "duration_ms": duration_ms,
    }))
}

async fn read_capped<R: tokio::io::AsyncRead + Unpin>(stream: Option<R>) -> Vec<u8> {
    let Some(mut stream) = stream else { return Vec::new() };
    let mut kept = Vec::new();
    let mut buf = [0u8; 8192];
    loop {
        match stream.read(&mut buf).await {
            Ok(0) | Err(_) => break,
            Ok(n) => {
                // Keep reading past the cap so the process never blocks on a full pipe.
                let room = MAX_STREAM.saturating_sub(kept.len());
                kept.extend_from_slice(&buf[..n.min(room)]);
            }
        }
    }
    kept
}

async fn kill_tree(pid: u32) {
    let mut kill = tokio::process::Command::new("taskkill");
    kill.args(["/T", "/F", "/PID", &pid.to_string()])
        .stdin(std::process::Stdio::null())
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null());
    #[cfg(windows)]
    kill.creation_flags(0x0800_0000);
    let _ = tokio::time::timeout(Duration::from_secs(10), kill.status()).await;
}

// -------------------------------------------------------------- size helpers

pub fn json_len(s: &str) -> usize {
    serde_json::to_string(s).map(|j| j.len()).unwrap_or(usize::MAX)
}

/// Longest prefix of `s` whose JSON form fits in `budget` bytes.
pub fn fit_json(s: &str, budget: usize) -> String {
    let (mut lo, mut hi) = (0usize, s.len());
    while lo < hi {
        let mid = (lo + hi + 1) / 2;
        let mut cut = mid;
        while !s.is_char_boundary(cut) {
            cut -= 1;
        }
        if json_len(&s[..cut]) <= budget {
            lo = mid;
        } else {
            hi = mid - 1;
        }
    }
    let mut cut = lo;
    while !s.is_char_boundary(cut) {
        cut -= 1;
    }
    s[..cut].to_string()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn fit_json_respects_budget_and_chars() {
        let s = "é\"\n".repeat(10_000);
        let out = fit_json(&s, 1000);
        assert!(json_len(&out) <= 1000);
        assert!(json_len(&out) > 900);
    }

    #[test]
    fn undo_restores_deletes_or_refuses() {
        let tmp = tempfile::tempdir().unwrap();
        let root = tmp.path().join("r");
        fs::create_dir_all(&root).unwrap();
        let root_s = root.to_string_lossy().into_owned();
        let g = Guard::new(&[root_s.clone()]);
        let backups = tmp.path().join("backups");
        let file = format!("{root_s}\\a.txt");
        fs::write(&file, "avant").unwrap();
        let w = |content: &str, id: &str| {
            let prep = prepare_write(&g, &json!({"path": file, "content": content, "overwrite": true})).unwrap();
            write_file(&g, &prep, Some(&backups.join(id))).unwrap()
        };
        // Restore previous content.
        let out = w("après", "1");
        assert_eq!(out["created"], false);
        undo_write(&g, &file, false, &sha256("après".as_bytes()), &backups.join("1")).unwrap();
        assert_eq!(fs::read_to_string(&file).unwrap(), "avant");
        // Refused after a change.
        w("v2", "2");
        fs::write(&file, "changé à la main").unwrap();
        assert!(undo_write(&g, &file, false, &sha256(b"v2"), &backups.join("2")).is_err());
        assert_eq!(fs::read_to_string(&file).unwrap(), "changé à la main");
        // Delete a created file.
        let neuf = format!("{root_s}\\neuf.txt");
        let prep = prepare_write(&g, &json!({"path": neuf, "content": "x", "overwrite": false})).unwrap();
        write_file(&g, &prep, Some(&backups.join("3"))).unwrap();
        assert!(!backups.join("3").exists());
        undo_write(&g, &neuf, true, &sha256(b"x"), &backups.join("3")).unwrap();
        assert!(!Path::new(&neuf).exists());
        // Pruning keeps the newest.
        for i in 0..5 {
            fs::write(backups.join(format!("p{i}")), "x").unwrap();
        }
        prune_backups(&backups, 3);
        assert_eq!(fs::read_dir(&backups).unwrap().count(), 3);
    }

    #[test]
    fn read_and_write_inside_root() {
        let tmp = tempfile::tempdir().unwrap();
        let root = tmp.path().to_string_lossy().into_owned();
        let g = Guard::new(&[root.clone()]);
        let p = json!({"path": format!("{root}\\a\\b.txt"), "content": "Bonjour é", "overwrite": false});
        let prep = prepare_write(&g, &p).unwrap();
        let out = write_file(&g, &prep, None).unwrap();
        assert_eq!(out["created"], true);
        assert!(prepare_write(&g, &p).is_err(), "no overwrite without the flag");
        let r = read_file(&g, &json!({"path": format!("{root}\\a\\b.txt")})).unwrap();
        assert_eq!(r["content"], "Bonjour é");
        fs::write(tmp.path().join("bin.dat"), [1u8, 0, 2]).unwrap();
        assert_eq!(
            read_file(&g, &json!({"path": format!("{root}\\bin.dat")})).unwrap_err(),
            "Ce fichier n'est pas un texte lisible."
        );
        let l = list_folder(&g, &json!({"path": root})).unwrap();
        assert_eq!(l["entries"][0]["kind"], "folder");
    }

    #[test]
    fn an_import_is_checked_before_anything_is_sent() {
        let tmp = tempfile::tempdir().unwrap();
        let root = tmp.path().join("r");
        fs::create_dir_all(&root).unwrap();
        let root_s = root.to_string_lossy().into_owned();
        let g = Guard::new(&[root_s.clone()]);
        fs::write(root.join("Devis.pdf"), vec![7u8; 2048]).unwrap();
        fs::write(tmp.path().join("secret.pdf"), "x").unwrap();
        let ask = |path: String, name: &str, max: u64| prepare_import(&g, &json!({"path": path, "name": name, "max_bytes": max}));

        let ok = ask(format!("{root_s}\\Devis.pdf"), "Devis.pdf", 2048).ok().unwrap();
        assert_eq!((ok.name.as_str(), ok.size), ("Devis.pdf", 2048));
        assert_eq!(ask(format!("{root_s}\\DEVIS.PDF"), "Devis.pdf", 4096).ok().unwrap().size, 2048, "Windows names");

        let heavy = ask(format!("{root_s}\\Devis.pdf"), "Devis.pdf", 2047).err().unwrap();
        assert!(heavy.starts_with("Ce fichier est trop volumineux"), "{heavy}");
        assert!(ask(format!("{root_s}\\Devis.pdf"), "Devis.pdf", 0).is_err(), "a cap of nothing: nothing goes");
        let uncapped = json!({"path": format!("{root_s}\\Devis.pdf"), "name": "Devis.pdf"});
        assert!(prepare_import(&g, &uncapped).is_err(), "no cap given: nothing goes");
        assert_eq!(ask(format!("{root_s}\\..\\secret.pdf"), "secret.pdf", 4096).err().unwrap(), crate::guard::NOT_ALLOWED);
        assert_eq!(ask(format!("{root_s}\\Devis.pdf"), "autre.pdf", 4096).err().unwrap(), NOT_THE_FILE);
        assert_eq!(ask(root_s.clone(), "r", 4096).err().unwrap(), "Ce chemin n'est pas un fichier.");
    }
}
