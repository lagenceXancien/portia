//! A one-request HTTP server on 127.0.0.1, for the tests.

use std::io::{Read, Write};
use std::net::TcpListener;
use std::sync::mpsc;

/// Answers `reply` (status line, headers and body) to one request and hands
/// back the request it received.
pub fn serve_once(reply: &'static str) -> (String, mpsc::Receiver<String>) {
    serve_once_with(move |_| reply.to_string())
}

/// The same, with a reply made from the server's own address
/// (`http://127.0.0.1:port`).
pub fn serve_once_with(reply: impl FnOnce(&str) -> String + Send + 'static) -> (String, mpsc::Receiver<String>) {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    let base = format!("http://{}", listener.local_addr().unwrap());
    let reply = reply(&base);
    let (tx, rx) = mpsc::channel();
    std::thread::spawn(move || {
        let (mut socket, _) = listener.accept().unwrap();
        let mut seen = Vec::new();
        let mut buf = [0u8; 4096];
        loop {
            let n = socket.read(&mut buf).unwrap();
            seen.extend_from_slice(&buf[..n]);
            let text = String::from_utf8_lossy(&seen).to_string();
            if let Some(end) = text.find("\r\n\r\n") {
                let length = text[..end]
                    .lines()
                    .find_map(|l| l.to_ascii_lowercase().strip_prefix("content-length:").map(|v| v.trim().parse::<usize>().unwrap()))
                    .unwrap_or(0);
                if seen.len() >= end + 4 + length || n == 0 {
                    break;
                }
            }
            if n == 0 {
                break;
            }
        }
        socket.write_all(reply.as_bytes()).unwrap();
        let _ = tx.send(String::from_utf8_lossy(&seen).to_string());
    });
    (base, rx)
}
