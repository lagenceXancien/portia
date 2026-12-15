//! New versions of the app. Portia serves them; the app asks at start and then
//! every few hours, downloads one in the background, and installs it only
//! between two actions: the installer closes the app, so it waits for the
//! action gate the loop holds while it asks for and runs an action.

use std::future::Future;
use std::time::Duration;

use tauri::{AppHandle, Runtime, Url};
use tauri_plugin_updater::{Update, UpdaterExt};
use tokio::sync::Mutex;

/// First check, once the app has settled after a start.
pub const FIRST_CHECK: Duration = Duration::from_secs(30);
pub const CHECK_EVERY: Duration = Duration::from_secs(6 * 3600);

/// Where Portia answers « is there a newer version? ». The updater fills in
/// the platform, the architecture and the version running now.
pub fn endpoint(server_url: &str) -> Result<Url, String> {
    let url = format!("{}/api/companion/updates/{{{{target}}}}/{{{{arch}}}}/{{{{current_version}}}}", server_url.trim_end_matches('/'));
    Url::parse(&url).map_err(|e| e.to_string())
}

/// The newer version Portia offers, already downloaded and checked against
/// the public key of `tauri.conf.json` (`pubkey` replaces it, in tests only).
/// `None` when this app is up to date.
pub async fn fetch<R: Runtime>(app: &AppHandle<R>, server_url: &str, pubkey: Option<&str>) -> Result<Option<(Update, Vec<u8>)>, String> {
    let mut builder = app.updater_builder().endpoints(vec![endpoint(server_url)?]).map_err(|e| e.to_string())?;
    if let Some(key) = pubkey {
        builder = builder.pubkey(key);
    }
    let updater = builder.timeout(Duration::from_secs(120)).build().map_err(|e| e.to_string())?;
    let Some(update) = updater.check().await.map_err(|e| e.to_string())? else {
        return Ok(None);
    };
    // Checks the signature: a version signed with another key stops here.
    let bytes = update.download(|_, _| {}, || {}).await.map_err(|e| e.to_string())?;
    Ok(Some((update, bytes)))
}

/// Runs `install` once no action is under way. The gate stays taken: the
/// installer closes the app, so no action starts after it.
pub async fn when_idle<F, Fut>(gate: &Mutex<()>, install: F)
where
    F: FnOnce() -> Fut,
    Fut: Future<Output = ()>,
{
    let held = gate.lock().await;
    install().await;
    drop(held);
}

#[cfg(test)]
mod tests {
    use super::*;
    use base64::Engine;
    use std::io::Cursor;
    use std::sync::atomic::{AtomicBool, Ordering};
    use std::sync::Arc;
    use tokio::io::{AsyncReadExt, AsyncWriteExt};
    use tokio::net::TcpListener;

    const INSTALLER: &[u8] = b"not really an installer";

    fn b64(text: String) -> String {
        base64::engine::general_purpose::STANDARD.encode(text)
    }

    /// A key pair as the Tauri signer writes it (Ed25519): base64 of minisign's boxes.
    fn keypair() -> (String, minisign::SecretKey) {
        let pair = minisign::KeyPair::generate_unencrypted_keypair(minisign::KeyAlgorithm::Ed25519).unwrap();
        (b64(pair.pk.to_box().unwrap().to_string()), pair.sk)
    }

    fn sign(secret: &minisign::SecretKey, version: &str) -> String {
        sign_with_comment(secret, &format!("timestamp:1700000000\tfile:Portia_{version}_x64-setup.exe\tversion:{version}"))
    }

    fn sign_with_comment(secret: &minisign::SecretKey, comment: &str) -> String {
        let signature = minisign::sign(None, secret, Cursor::new(INSTALLER), Some(comment), None).unwrap();
        b64(signature.to_string())
    }

    /// A Portia that offers `version`, signed with `signature`, then serves the installer.
    async fn portia(version: &'static str, signature: String) -> String {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let download = format!("{base}/api/companion/download/windows?version={version}");
        tauri::async_runtime::spawn(async move {
            loop {
                let Ok((mut socket, _)) = listener.accept().await else { return };
                let mut request = vec![0u8; 4096];
                let read = socket.read(&mut request).await.unwrap_or(0);
                let line = String::from_utf8_lossy(&request[..read]).lines().next().unwrap_or("").to_string();
                let (kind, body) = if line.contains("/api/companion/updates/windows/") {
                    let json = serde_json::json!({ "version": version, "url": download, "signature": signature });
                    ("application/json", json.to_string().into_bytes())
                } else {
                    ("application/octet-stream", INSTALLER.to_vec())
                };
                let head = format!("HTTP/1.1 200 OK\r\nContent-Type: {kind}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n", body.len());
                let _ = socket.write_all(head.as_bytes()).await;
                let _ = socket.write_all(&body).await;
            }
        });
        base
    }

    /// A test app carrying the updater settings of `tauri.conf.json`.
    fn app() -> tauri::App<tauri::test::MockRuntime> {
        let shipped: serde_json::Value = serde_json::from_str(include_str!("../tauri.conf.json")).unwrap();
        let mut context = tauri::test::mock_context(tauri::test::noop_assets());
        context.config_mut().plugins.0.insert("updater".into(), shipped["plugins"]["updater"].clone());
        tauri::test::mock_builder().plugin(tauri_plugin_updater::Builder::new().build()).build(context).unwrap()
    }

    #[test]
    fn asks_portia_with_the_platform_architecture_and_version() {
        let url = endpoint("https://recette.avatawork.com/").unwrap();
        assert_eq!(url.path(), "/api/companion/updates/%7B%7Btarget%7D%7D/%7B%7Barch%7D%7D/%7B%7Bcurrent_version%7D%7D");
        assert!(endpoint("pas une adresse").is_err());
    }

    #[tokio::test]
    async fn a_version_signed_with_the_trusted_key_is_downloaded() {
        let (public, secret) = keypair();
        let base = portia("9.0.0", sign(&secret, "9.0.0")).await;

        let (update, bytes) = fetch(app().handle(), &base, Some(&public)).await.unwrap().expect("an update");

        assert_eq!(update.version, "9.0.0");
        assert_eq!(bytes, INSTALLER);
    }

    #[tokio::test]
    async fn a_version_signed_with_another_key_is_refused() {
        let (_, other) = keypair();
        let base = portia("9.0.0", sign(&other, "9.0.0")).await;

        // No override: the key the app ships with in tauri.conf.json.
        let refused = fetch(app().handle(), &base, None).await.err().expect("an update signed with another key is refused");

        assert!(refused.contains("ignature"), "refused for another reason: {refused}");
    }

    #[tokio::test]
    async fn a_signature_for_another_version_is_refused() {
        let (public, secret) = keypair();
        let base = portia("9.0.0", sign(&secret, "0.4.0")).await;

        let refused = fetch(app().handle(), &base, Some(&public)).await.err().expect("a signature for another version is refused");

        assert!(refused.contains("0.4.0"), "refused for another reason: {refused}");
    }

    /// An older signature that names no version could be paired with any
    /// version number: the shipped settings refuse it.
    #[tokio::test]
    async fn a_signature_that_names_no_version_is_refused() {
        let (public, secret) = keypair();
        let base = portia("9.0.0", sign_with_comment(&secret, "timestamp:1700000000\tfile:Portia_9.0.0_x64-setup.exe")).await;

        let refused = fetch(app().handle(), &base, Some(&public)).await.err().expect("a signature without its version is refused");

        assert!(refused.to_lowercase().contains("version"), "refused for another reason: {refused}");
    }

    #[tokio::test]
    async fn an_update_waits_for_the_action_under_way() {
        let gate = Arc::new(Mutex::new(()));
        let installed = Arc::new(AtomicBool::new(false));
        let action = gate.clone().lock_owned().await;

        let (g, flag) = (gate.clone(), installed.clone());
        let waiting = tokio::spawn(async move {
            when_idle(&g, || async move { flag.store(true, Ordering::SeqCst) }).await;
        });
        tokio::time::sleep(Duration::from_millis(200)).await;
        assert!(!installed.load(Ordering::SeqCst), "installed while an action was running");

        drop(action);
        waiting.await.unwrap();
        assert!(installed.load(Ordering::SeqCst));
    }
}
