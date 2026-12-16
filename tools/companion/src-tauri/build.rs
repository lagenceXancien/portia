fn main() {
    // The server address is read at build time (store::DEFAULT_SERVER).
    println!("cargo:rerun-if-env-changed=PORTIA_SERVER_URL");
    tauri_build::build()
}
