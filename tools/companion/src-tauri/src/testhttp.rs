//! Test support: HTTP servers on 127.0.0.1, and a time limit for async tests.

use std::io::{Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::{mpsc, Arc, Mutex};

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
        let seen = read_request(&mut socket);
        socket.write_all(reply.as_bytes()).unwrap();
        let _ = tx.send(seen);
    });
    (base, rx)
}

/// A server on 127.0.0.1 that answers every request, one per connection, with
/// `reply(request line)`: a status, a content type and a body. Hands back its
/// address and the request lines it received, in order.
pub fn serve_routes(
    reply: impl Fn(&str) -> (u16, &'static str, String) + Send + 'static,
) -> (String, Arc<Mutex<Vec<String>>>) {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    let base = format!("http://{}", listener.local_addr().unwrap());
    let seen = Arc::new(Mutex::new(Vec::new()));
    let lines = seen.clone();
    std::thread::spawn(move || {
        for socket in listener.incoming() {
            let Ok(mut socket) = socket else { continue };
            let request = read_request(&mut socket);
            let line = request.lines().next().unwrap_or("").to_string();
            lines.lock().unwrap().push(line.clone());
            let (status, kind, body) = reply(&line);
            let head = format!(
                "HTTP/1.1 {status} X\r\nContent-Type: {kind}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                body.len()
            );
            let _ = socket.write_all(head.as_bytes());
            let _ = socket.write_all(body.as_bytes());
        }
    });
    (base, seen)
}

/// One request, headers and body.
fn read_request(socket: &mut TcpStream) -> String {
    let mut seen = Vec::new();
    let mut buf = [0u8; 4096];
    loop {
        let n = socket.read(&mut buf).unwrap_or(0);
        seen.extend_from_slice(&buf[..n]);
        let text = String::from_utf8_lossy(&seen).to_string();
        if let Some(end) = text.find("\r\n\r\n") {
            let length = text[..end]
                .lines()
                .find_map(|l| l.to_ascii_lowercase().strip_prefix("content-length:").map(|v| v.trim().parse::<usize>().unwrap()))
                .unwrap_or(0);
            if seen.len() >= end + 4 + length {
                break;
            }
        }
        if n == 0 {
            break;
        }
    }
    String::from_utf8_lossy(&seen).to_string()
}

/// How long one async test may take before it fails as hung.
pub const TEST_LIMIT: std::time::Duration = std::time::Duration::from_secs(20);

/// Runs one async test's body with a time limit: a body that keeps waiting
/// fails with "hung" instead of running forever. A body that never yields
/// cannot be timed out from its own task: a watchdog thread then stops the
/// whole run (exit code 101) after twice the limit, so it never hangs.
pub async fn within<F: std::future::Future>(body: F) -> F::Output {
    use std::sync::atomic::{AtomicBool, Ordering};
    use std::sync::Arc;
    let done = Arc::new(AtomicBool::new(false));
    let watched = done.clone();
    let test = std::thread::current().name().unwrap_or("?").to_string();
    std::thread::spawn(move || {
        let started = std::time::Instant::now();
        while started.elapsed() < TEST_LIMIT * 2 {
            if watched.load(Ordering::SeqCst) {
                return;
            }
            std::thread::sleep(std::time::Duration::from_millis(100));
        }
        // Straight to the process's stderr: the test harness captures eprintln!, and this run ends now.
        use std::io::Write;
        let _ = writeln!(std::io::stderr(), "\nthe test {test} hung without ever yielding: the run is stopped");
        std::process::exit(101);
    });
    // Finished, failed or timed out: the watchdog stands down.
    struct StandDown(Arc<AtomicBool>);
    impl Drop for StandDown {
        fn drop(&mut self) {
            self.0.store(true, Ordering::SeqCst);
        }
    }
    let _stand_down = StandDown(done);
    tokio::time::timeout(TEST_LIMIT, body).await.expect("hung: the test did not finish in time")
}
