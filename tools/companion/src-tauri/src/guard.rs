//! Path guard: every path Portia sends must land inside a folder the person
//! authorized in the app. Checked before anything touches the disk.
//!
//! Steps, in order:
//! 1. Lexical checks: absolute `C:\...` path only (no UNC, no `\\?\`, no
//!    `\\.\`, no drive-relative `C:foo`), no `..`, no alternate data streams,
//!    no reserved device names, no trailing dots or spaces, no wildcards.
//! 2. The deepest existing ancestor is canonicalized by Windows itself, which
//!    resolves symbolic links, junctions and 8.3 short names. The missing tail
//!    (for a file about to be written) is appended as plain names.
//! 3. The result must equal or sit below one canonical authorized folder,
//!    compared case-insensitively on whole path components.

use std::fs;
use std::path::{Component, Path, PathBuf, Prefix};

pub const NOT_ALLOWED: &str =
    "Ce dossier n'est pas autorisé sur cet ordinateur. Ajoutez-le dans l'application Portia.";

#[derive(Clone)]
pub struct Guard {
    roots: Vec<PathBuf>,
}

impl Guard {
    /// Builds a guard from the authorized folders. Folders that no longer
    /// exist are skipped: nothing can be reached through them.
    pub fn new<S: AsRef<str>>(folders: &[S]) -> Guard {
        let roots = folders
            .iter()
            .filter_map(|f| fs::canonicalize(f.as_ref()).ok())
            .filter(|p| p.is_dir())
            .collect();
        Guard { roots }
    }

    /// Returns the canonical path (in `\\?\C:\...` form) when `raw` is inside
    /// an authorized folder, or the French refusal otherwise.
    pub fn resolve(&self, raw: &str) -> Result<PathBuf, String> {
        let lexical = lexical_check(raw).ok_or_else(|| NOT_ALLOWED.to_string())?;
        let resolved = canonical_with_tail(&lexical).ok_or_else(|| NOT_ALLOWED.to_string())?;
        if self.roots.iter().any(|root| is_within(&resolved, root)) {
            Ok(resolved)
        } else {
            Err(NOT_ALLOWED.to_string())
        }
    }
}

/// True when a standing write rule covers `raw`. A rule is an authorized
/// folder (whole subtree), matched with the same canonicalization as the
/// guard; a rule whose folder is no longer authorized covers nothing.
pub fn rule_covers(rules: &[String], folders: &[String], raw: &str) -> bool {
    let live: Vec<&String> = rules
        .iter()
        .filter(|r| folders.iter().any(|f| f.to_lowercase() == r.to_lowercase()))
        .collect();
    Guard::new(&live).resolve(raw).is_ok()
}

/// The authorized folder holding `raw`: the deepest one when folders nest.
pub fn folder_of<'a>(folders: &'a [String], raw: &str) -> Option<&'a String> {
    folders
        .iter()
        .filter(|f| Guard::new(&[f.as_str()]).resolve(raw).is_ok())
        .max_by_key(|f| f.len())
}

/// Plain `C:\...` form for display and for the working folder of a command.
pub fn display(path: &Path) -> String {
    dunce::simplified(path).to_string_lossy().into_owned()
}

pub(crate) fn lexical_check(raw: &str) -> Option<PathBuf> {
    if raw.is_empty() || raw.contains('\0') || raw.len() > 32_000 {
        return None;
    }
    let path = Path::new(raw);
    let mut components = path.components();
    match components.next() {
        Some(Component::Prefix(p)) => match p.kind() {
            Prefix::Disk(_) => {}
            // UNC, \\?\, \\.\ and friends are all refused.
            _ => return None,
        },
        _ => return None,
    }
    match components.next() {
        Some(Component::RootDir) => {}
        _ => return None, // "C:foo" is relative to the drive's current folder.
    }
    for c in components {
        match c {
            Component::Normal(name) => {
                let name = name.to_str()?;
                if !valid_name(name) {
                    return None;
                }
            }
            Component::CurDir => {}
            _ => return None, // ParentDir, or a second prefix/root.
        }
    }
    Some(path.to_path_buf())
}

fn valid_name(name: &str) -> bool {
    if name.is_empty() || name.ends_with('.') || name.ends_with(' ') {
        return false;
    }
    if name
        .chars()
        .any(|ch| matches!(ch, ':' | '*' | '?' | '"' | '<' | '>' | '|') || (ch as u32) < 32)
    {
        return false;
    }
    let stem = name.split('.').next().unwrap_or("").trim_end().to_ascii_uppercase();
    let reserved = matches!(stem.as_str(), "CON" | "PRN" | "AUX" | "NUL" | "CONIN$" | "CONOUT$")
        || ((stem.starts_with("COM") || stem.starts_with("LPT"))
            && stem.len() == 4
            && stem.as_bytes()[3].is_ascii_digit());
    !reserved
}

fn canonical_with_tail(path: &Path) -> Option<PathBuf> {
    let mut tail: Vec<&std::ffi::OsStr> = Vec::new();
    let mut current = path;
    loop {
        match fs::canonicalize(current) {
            Ok(base) => {
                let mut out = base;
                for name in tail.iter().rev() {
                    out.push(name);
                }
                return Some(out);
            }
            Err(_) => {
                // Something exists here but cannot be resolved (a dangling
                // link, a locked entry): refuse rather than guess.
                if fs::symlink_metadata(current).is_ok() {
                    return None;
                }
                let name = current.file_name()?;
                tail.push(name);
                current = current.parent()?;
            }
        }
    }
}

pub(crate) fn is_within(path: &Path, root: &Path) -> bool {
    let p = path.to_string_lossy().to_lowercase();
    let r = root.to_string_lossy().to_lowercase();
    let r = r.trim_end_matches('\\');
    p == r || p.starts_with(&format!("{r}\\"))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::process::Command;

    fn setup() -> (tempfile::TempDir, String, String) {
        let tmp = tempfile::tempdir().unwrap();
        let root = tmp.path().join("Clients");
        let outside = tmp.path().join("Secret");
        fs::create_dir_all(root.join("Sub")).unwrap();
        fs::create_dir_all(&outside).unwrap();
        fs::write(root.join("Sub").join("note.txt"), "bonjour").unwrap();
        fs::write(outside.join("key.txt"), "secret").unwrap();
        (
            tmp,
            root.to_string_lossy().into_owned(),
            outside.to_string_lossy().into_owned(),
        )
    }

    #[test]
    fn inside_is_allowed() {
        let (_t, root, _o) = setup();
        let g = Guard::new(&[root.clone()]);
        assert!(g.resolve(&root).is_ok());
        assert!(g.resolve(&format!("{root}\\Sub\\note.txt")).is_ok());
        // Not yet existing file, nested in missing folders.
        let p = g.resolve(&format!("{root}\\Nouveau\\Plus\\a.txt")).unwrap();
        assert!(display(&p).ends_with("Clients\\Nouveau\\Plus\\a.txt"));
        // Forward slashes are plain separators.
        assert!(g.resolve(&format!("{}/Sub/note.txt", root)).is_ok());
    }

    #[test]
    fn outside_is_refused() {
        let (_t, root, outside) = setup();
        let g = Guard::new(&[root]);
        assert_eq!(g.resolve(&format!("{outside}\\key.txt")).unwrap_err(), NOT_ALLOWED);
        assert!(g.resolve("C:\\Windows\\System32\\drivers\\etc\\hosts").is_err());
    }

    #[test]
    fn parent_dir_escape_is_refused() {
        let (_t, root, _o) = setup();
        let g = Guard::new(&[root.clone()]);
        assert!(g.resolve(&format!("{root}\\..\\Secret\\key.txt")).is_err());
        assert!(g.resolve(&format!("{root}\\Sub\\..\\..\\Secret")).is_err());
        // Even a `..` that would stay inside is refused: no ambiguity.
        assert!(g.resolve(&format!("{root}\\Sub\\..\\Sub\\note.txt")).is_err());
    }

    #[test]
    fn sibling_with_same_prefix_is_refused() {
        let (t, root, _o) = setup();
        let twin = t.path().join("ClientsBis");
        fs::create_dir_all(&twin).unwrap();
        let g = Guard::new(&[root]);
        assert!(g.resolve(&format!("{}\\x.txt", twin.display())).is_err());
    }

    #[test]
    fn case_insensitive() {
        let (_t, root, _o) = setup();
        let g = Guard::new(&[root.clone()]);
        assert!(g.resolve(&format!("{}\\SUB\\NOTE.TXT", root.to_uppercase())).is_ok());
        assert!(g.resolve(&format!("{}\\sub\\note.txt", root.to_lowercase())).is_ok());
        let g2 = Guard::new(&[root.to_uppercase()]);
        assert!(g2.resolve(&format!("{root}\\Sub")).is_ok());
    }

    #[test]
    fn unc_and_device_forms_are_refused() {
        let (_t, root, _o) = setup();
        let g = Guard::new(&[root.clone()]);
        assert!(g.resolve("\\\\server\\share\\x.txt").is_err());
        assert!(g.resolve("//server/share/x.txt").is_err());
        assert!(g.resolve(&format!("\\\\?\\{root}\\Sub\\note.txt")).is_err());
        assert!(g.resolve(&format!("\\\\.\\{root}\\Sub\\note.txt")).is_err());
        assert!(g.resolve("\\\\?\\UNC\\localhost\\c$\\Windows").is_err());
        assert!(g.resolve("\\\\localhost\\c$\\Windows").is_err());
    }

    #[test]
    fn odd_names_are_refused() {
        let (_t, root, _o) = setup();
        let g = Guard::new(&[root.clone()]);
        assert!(g.resolve(&format!("{root}\\Sub\\note.txt:hidden")).is_err());
        assert!(g.resolve(&format!("{root}\\NUL")).is_err());
        assert!(g.resolve(&format!("{root}\\con.txt")).is_err());
        assert!(g.resolve(&format!("{root}\\COM1")).is_err());
        assert!(g.resolve(&format!("{root}\\secret.")).is_err());
        assert!(g.resolve(&format!("{root}\\...")).is_err());
        assert!(g.resolve(&format!("{root}\\a*.txt")).is_err());
        assert!(g.resolve("relative\\path.txt").is_err());
        assert!(g.resolve("C:relative.txt").is_err());
        assert!(g.resolve("\\rooted-without-drive.txt").is_err());
        assert!(g.resolve("").is_err());
    }

    #[test]
    fn no_folders_means_nothing_allowed() {
        let (_t, root, _o) = setup();
        let g = Guard::new::<String>(&[]);
        assert!(g.resolve(&root).is_err());
        let missing = Guard::new(&[format!("{root}\\DoesNotExist")]);
        assert!(missing.resolve(&root).is_err());
    }

    #[test]
    fn junction_escape_is_refused() {
        let (_t, root, outside) = setup();
        let link = format!("{root}\\Raccourci");
        let ok = Command::new("cmd")
            .args(["/C", "mklink", "/J", &link, &outside])
            .output()
            .map(|o| o.status.success())
            .unwrap_or(false);
        assert!(ok, "could not create a junction with mklink /J");
        let g = Guard::new(&[root.clone()]);
        assert!(g.resolve(&format!("{link}\\key.txt")).is_err());
        assert!(g.resolve(&link).is_err());
        assert!(g.resolve(&format!("{link}\\nouveau.txt")).is_err());
        // The junction target itself, if authorized, is fine.
        let g2 = Guard::new(&[root, outside]);
        assert!(g2.resolve(&format!("{link}\\key.txt")).is_ok());
    }

    #[test]
    fn rules_cover_the_whole_subtree_and_nothing_else() {
        let (t, root, outside) = setup();
        let other = t.path().join("Devis");
        fs::create_dir_all(&other).unwrap();
        let other = other.to_string_lossy().into_owned();
        let folders = vec![root.clone(), other.clone(), outside.clone()];
        let rules = vec![root.to_uppercase()]; // case differs from the folder
        assert!(rule_covers(&rules, &folders, &format!("{root}\\Sub\\note.txt")));
        assert!(rule_covers(&rules, &folders, &format!("{root}\\Neuf\\Plus\\a.md")));
        assert!(!rule_covers(&rules, &folders, &format!("{other}\\a.md")));
        assert!(!rule_covers(&rules, &folders, &format!("{root}\\..\\Devis\\a.md")));
        // A folder no longer authorized: its rule is dead.
        assert!(!rule_covers(&rules, &[other.clone()], &format!("{root}\\a.md")));
        // A junction from the rule folder to another authorized folder is not covered.
        let link = format!("{root}\\VersSecret");
        let ok = Command::new("cmd").args(["/C", "mklink", "/J", &link, &outside]).output().map(|o| o.status.success()).unwrap_or(false);
        assert!(ok);
        assert!(!rule_covers(&rules, &folders, &format!("{link}\\key.txt")));
        assert!(!rule_covers(&[], &folders, &format!("{root}\\a.md")));
    }

    #[test]
    fn folder_of_picks_the_deepest() {
        let (_t, root, _o) = setup();
        let sub = format!("{root}\\Sub");
        let folders = vec![root.clone(), sub.clone()];
        assert_eq!(folder_of(&folders, &format!("{sub}\\note.txt")), Some(&sub));
        assert_eq!(folder_of(&folders, &format!("{root}\\x.txt")), Some(&root));
        assert_eq!(folder_of(&folders, "C:\\Windows\\win.ini"), None);
    }

    #[test]
    fn symlink_escape_is_refused_when_possible() {
        let (_t, root, outside) = setup();
        let link = PathBuf::from(&root).join("lien.txt");
        // Symbolic links need Developer Mode or admin rights; skip otherwise.
        if std::os::windows::fs::symlink_file(PathBuf::from(&outside).join("key.txt"), &link).is_err() {
            eprintln!("symlink test skipped: no symlink privilege");
            return;
        }
        let g = Guard::new(&[root]);
        assert!(g.resolve(&link.to_string_lossy()).is_err());
    }
}
