//! The PC's folders as Portia sees them when the person chooses one: the
//! known places (Bureau, Documents…), the drives, and a browser of
//! subfolders. A hard local rule (`forbidden`) keeps system folders out,
//! whatever the server asks: they can never be browsed into or added.

use crate::guard::{display, is_within, lexical_check};
use serde_json::{json, Value};
use std::ffi::OsString;
use std::fs;
use std::os::windows::ffi::{OsStrExt, OsStringExt};
use std::os::windows::fs::MetadataExt;
use std::path::{Component, Path, PathBuf};

pub const CANNOT_OPEN: &str = "Ce dossier ne peut pas être ouvert.";
pub const CANNOT_ADD: &str = "Ce dossier ne peut pas être ajouté : c'est un dossier réservé à Windows ou à un autre compte.";
pub const MAX_BROWSE: usize = 300;

const HIDDEN: u32 = 0x2;
const SYSTEM: u32 = 0x4;
const REPARSE: u32 = 0x400;

/// Folders the rule protects, all canonical (`\\?\C:\...`).
#[derive(Default, Clone)]
pub struct SystemDirs {
    /// Root of the system drive, e.g. `\\?\C:\`.
    pub system_drive: Option<PathBuf>,
    /// Windows, Program Files (both), ProgramData, the app data folders.
    pub blocked: Vec<PathBuf>,
    /// `C:\Users`: a listing step only.
    pub users_root: Option<PathBuf>,
    /// This person's own profile.
    pub profile: Option<PathBuf>,
}

fn canon(p: Option<PathBuf>) -> Option<PathBuf> {
    p.and_then(|p| fs::canonicalize(p).ok())
}

impl SystemDirs {
    /// The real folders of this computer, from the Windows known-folder API.
    pub fn detect() -> SystemDirs {
        use windows_sys::Win32::UI::Shell::*;
        let windows = known(&FOLDERID_Windows);
        let system_drive = windows.as_ref().and_then(|w| w.ancestors().last().map(Path::to_path_buf));
        let profile = canon(known(&FOLDERID_Profile));
        let mut blocked: Vec<PathBuf> = [
            windows,
            known(&FOLDERID_ProgramFiles),
            known(&FOLDERID_ProgramFilesX86),
            known(&FOLDERID_ProgramData),
            known(&FOLDERID_LocalAppData),
            known(&FOLDERID_RoamingAppData),
            known(&FOLDERID_LocalAppDataLow),
        ]
        .into_iter()
        .filter_map(|p| canon(p))
        .collect();
        if let Some(p) = &profile {
            blocked.extend(canon(Some(p.join("AppData"))));
        }
        SystemDirs {
            system_drive: canon(system_drive),
            blocked,
            users_root: canon(known(&FOLDERID_UserProfiles)).or_else(|| profile.as_ref().and_then(|p| p.parent().map(Path::to_path_buf))),
            profile,
        }
    }
}

/// True when `path` (canonical) must never be browsed into (`for_add`
/// false) or added (`for_add` true).
pub fn forbidden(path: &Path, sys: &SystemDirs, for_add: bool) -> bool {
    let parts: Vec<Component> = path.components().collect();
    let below_root: Vec<String> = parts
        .iter()
        .filter_map(|c| match c {
            Component::Normal(n) => Some(n.to_string_lossy().to_lowercase()),
            _ => None,
        })
        .collect();
    // Drive roots: never added; the system drive's root is not even listed.
    if below_root.is_empty() {
        return for_add || sys.system_drive.as_deref().map(|d| same(path, d)).unwrap_or(true);
    }
    // Windows' own folders at the root of any drive.
    if matches!(
        below_root[0].as_str(),
        "$recycle.bin" | "system volume information" | "recovery" | "perflogs" | "windows" | "programdata"
    ) || below_root[0].starts_with("program files")
    {
        return true;
    }
    if sys.blocked.iter().any(|b| is_within(path, b)) {
        return true;
    }
    if let Some(users) = &sys.users_root {
        if same(path, users) {
            return for_add; // a listing step only
        }
        if is_within(path, users) {
            match &sys.profile {
                Some(profile) if is_within(path, profile) => {
                    // Inside the person's profile: no hidden or system folder
                    // on the way down (AppData is also blocked above).
                    return path
                        .ancestors()
                        .take_while(|a| !same(a, profile))
                        .any(|a| fs::metadata(a).map(|m| m.file_attributes() & (HIDDEN | SYSTEM) != 0).unwrap_or(true));
                }
                _ => return true, // another person's profile
            }
        }
    }
    false
}

fn same(a: &Path, b: &Path) -> bool {
    let a = a.to_string_lossy().to_lowercase();
    let b = b.to_string_lossy().to_lowercase();
    a.trim_end_matches('\\') == b.trim_end_matches('\\')
}

/// Absolute `C:\...` path, existing folder, canonical. None otherwise.
pub fn canonical_folder(raw: &str) -> Option<PathBuf> {
    let p = fs::canonicalize(lexical_check(raw)?).ok()?;
    p.is_dir().then_some(p)
}

// ------------------------------------------------------------- places

fn known(id: &windows_sys::core::GUID) -> Option<PathBuf> {
    use windows_sys::Win32::System::Com::CoTaskMemFree;
    use windows_sys::Win32::UI::Shell::SHGetKnownFolderPath;
    unsafe {
        let mut raw: *mut u16 = std::ptr::null_mut();
        let hr = SHGetKnownFolderPath(id, 0, std::ptr::null_mut(), &mut raw);
        if raw.is_null() {
            return None;
        }
        let len = (0..).take_while(|&i| *raw.add(i) != 0).count();
        let path = OsString::from_wide(std::slice::from_raw_parts(raw, len));
        CoTaskMemFree(raw as *const _);
        (hr == 0 && len > 0).then(|| PathBuf::from(path))
    }
}

/// The person's usual folders, in this order, only those that exist.
pub fn places() -> Vec<(String, String)> {
    use windows_sys::Win32::UI::Shell::*;
    let profile = known(&FOLDERID_Profile);
    let user = profile
        .as_ref()
        .and_then(|p| p.file_name())
        .map(|n| n.to_string_lossy().into_owned())
        .or_else(|| std::env::var("USERNAME").ok())
        .unwrap_or_else(|| "Mon dossier".into());
    let list = [
        ("Bureau".to_string(), known(&FOLDERID_Desktop)),
        ("Documents".to_string(), known(&FOLDERID_Documents)),
        ("Téléchargements".to_string(), known(&FOLDERID_Downloads)),
        ("Images".to_string(), known(&FOLDERID_Pictures)),
        ("Vidéos".to_string(), known(&FOLDERID_Videos)),
        ("Musique".to_string(), known(&FOLDERID_Music)),
        ("OneDrive".to_string(), known(&FOLDERID_SkyDrive)),
        (user, profile),
    ];
    let mut seen: Vec<String> = Vec::new();
    list.into_iter()
        .filter_map(|(label, p)| {
            let c = canon(p)?;
            c.is_dir().then(|| (label, display(&c)))
        })
        .filter(|(_, p)| {
            let fresh = !seen.contains(&p.to_lowercase());
            seen.push(p.to_lowercase());
            fresh
        })
        .collect()
}

/// Fixed and removable drives (no network drives), as `D:\`.
pub fn drives() -> Vec<String> {
    use windows_sys::Win32::Storage::FileSystem::{GetDriveTypeW, GetLogicalDrives};
    const REMOVABLE: u32 = 2;
    const FIXED: u32 = 3;
    let mask = unsafe { GetLogicalDrives() };
    (0..26u8)
        .filter(|i| mask & (1 << i) != 0)
        .map(|i| format!("{}:\\", (b'A' + i) as char))
        .filter(|root| {
            let wide: Vec<u16> = std::ffi::OsStr::new(root).encode_wide().chain(Some(0)).collect();
            matches!(unsafe { GetDriveTypeW(wide.as_ptr()) }, REMOVABLE | FIXED)
        })
        .collect()
}

// ------------------------------------------------------------- browse

/// `browse` without a path: places, then drives. With a path: its
/// subfolders, minus hidden, system, reparse-point and forbidden ones.
pub fn browse(raw: Option<&str>, sys: &SystemDirs) -> Result<Value, String> {
    let Some(raw) = raw.filter(|r| !r.trim().is_empty()) else {
        let mut entries: Vec<Value> = places()
            .into_iter()
            .map(|(label, path)| json!({ "name": label, "path": path, "kind": "place" }))
            .collect();
        for root in drives() {
            // The system drive's root cannot be opened: its useful folders
            // are reachable through the places above.
            let blocked = fs::canonicalize(&root).map(|c| forbidden(&c, sys, false)).unwrap_or(true);
            if !blocked {
                entries.push(json!({ "name": root.trim_end_matches('\\'), "path": root, "kind": "drive" }));
            }
        }
        return Ok(json!({ "path": null, "parent": null, "entries": entries, "truncated": false }));
    };
    let path = canonical_folder(raw).ok_or_else(|| CANNOT_OPEN.to_string())?;
    if forbidden(&path, sys, false) {
        return Err(CANNOT_OPEN.into());
    }
    let mut folders: Vec<(String, PathBuf)> = fs::read_dir(&path)
        .map_err(|_| CANNOT_OPEN.to_string())?
        .flatten()
        .filter_map(|e| {
            let meta = e.metadata().ok()?; // does not follow links
            let attrs = meta.file_attributes();
            if !meta.is_dir() || attrs & (HIDDEN | SYSTEM | REPARSE) != 0 {
                return None;
            }
            let child = e.path();
            (!forbidden(&child, sys, false)).then(|| (e.file_name().to_string_lossy().into_owned(), child))
        })
        .collect();
    folders.sort_by_key(|(name, _)| name.to_lowercase());
    let truncated = folders.len() > MAX_BROWSE;
    folders.truncate(MAX_BROWSE);
    let parent = path
        .parent()
        .filter(|p| p.components().count() > 0 && !forbidden(p, sys, false))
        .map(|p| display(p));
    Ok(json!({
        "path": display(&path),
        "parent": parent,
        "entries": folders.iter().map(|(name, p)| json!({ "name": name, "path": display(p), "kind": "folder" })).collect::<Vec<_>>(),
        "truncated": truncated,
    }))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::process::Command;

    /// A fake system laid out in a temp folder.
    struct Fake {
        _tmp: tempfile::TempDir,
        root: PathBuf,
        sys: SystemDirs,
    }

    fn fake() -> Fake {
        let tmp = tempfile::tempdir().unwrap();
        let root = fs::canonicalize(tmp.path()).unwrap();
        for d in [
            "Win",
            "Prog",
            "Users\\me\\AppData\\Local\\Pkg",
            "Users\\me\\Documents\\Clients",
            "Users\\me\\Cache",
            "Users\\other\\Documents",
        ] {
            fs::create_dir_all(root.join(d)).unwrap();
        }
        // A hidden folder in the profile.
        Command::new("attrib").args(["+h", &display(&root.join("Users\\me\\Cache"))]).status().unwrap();
        let sys = SystemDirs {
            system_drive: Some(PathBuf::from("\\\\?\\Z:\\")),
            blocked: vec![root.join("Win"), root.join("Prog"), root.join("Users\\me\\AppData")],
            users_root: Some(root.join("Users")),
            profile: Some(root.join("Users\\me")),
        };
        Fake { _tmp: tmp, root, sys }
    }

    fn c(p: PathBuf) -> PathBuf {
        fs::canonicalize(p).unwrap()
    }

    #[test]
    fn blocked_folders_and_everything_below() {
        let f = fake();
        for d in ["Win", "Prog", "Users\\me\\AppData", "Users\\me\\AppData\\Local\\Pkg"] {
            assert!(forbidden(&c(f.root.join(d)), &f.sys, false), "{d}");
            assert!(forbidden(&c(f.root.join(d)), &f.sys, true), "{d}");
        }
    }

    #[test]
    fn profile_rules() {
        let f = fake();
        let docs = c(f.root.join("Users\\me\\Documents\\Clients"));
        assert!(!forbidden(&docs, &f.sys, true));
        assert!(!forbidden(&c(f.root.join("Users\\me")), &f.sys, true));
        // Hidden folder inside the profile.
        assert!(forbidden(&c(f.root.join("Users\\me\\Cache")), &f.sys, false));
        // Another person's profile.
        assert!(forbidden(&c(f.root.join("Users\\other")), &f.sys, false));
        assert!(forbidden(&c(f.root.join("Users\\other\\Documents")), &f.sys, true));
        // C:\Users: listing yes, adding no.
        assert!(!forbidden(&c(f.root.join("Users")), &f.sys, false));
        assert!(forbidden(&c(f.root.join("Users")), &f.sys, true));
    }

    #[test]
    fn case_variants_and_junctions() {
        let f = fake();
        let upper = PathBuf::from(display(&f.root.join("USERS\\ME\\APPDATA")).to_uppercase());
        assert!(forbidden(&c(upper), &f.sys, false));
        let lower = PathBuf::from(display(&f.root.join("users\\OTHER")).to_lowercase());
        assert!(forbidden(&c(lower), &f.sys, false));
        // A junction from Documents to the Windows folder resolves to it.
        let link = f.root.join("Users\\me\\Documents\\Raccourci");
        assert!(Command::new("cmd").args(["/C", "mklink", "/J", &display(&link), &display(&f.root.join("Win"))]).output().unwrap().status.success());
        let resolved = canonical_folder(&display(&link)).unwrap();
        assert!(forbidden(&resolved, &f.sys, true));
        // …and browse never lists it (reparse point).
        let listing = browse(Some(&display(&f.root.join("Users\\me\\Documents"))), &f.sys).unwrap();
        let names: Vec<&str> = listing["entries"].as_array().unwrap().iter().map(|e| e["name"].as_str().unwrap()).collect();
        assert_eq!(names, vec!["Clients"]);
    }

    #[test]
    fn drive_roots() {
        let f = fake();
        let c_root = fs::canonicalize("C:\\").unwrap();
        // Not the system drive of the fake: browsable, never addable.
        assert!(!forbidden(&c_root, &f.sys, false));
        assert!(forbidden(&c_root, &f.sys, true));
        let real = SystemDirs { system_drive: Some(c_root.clone()), ..f.sys.clone() };
        assert!(forbidden(&c_root, &real, false));
        // Windows' own folders at a drive root, any case.
        for d in ["C:\\Windows", "C:\\PROGRAM FILES", "C:\\program files (x86)", "C:\\ProgramData"] {
            if let Ok(p) = fs::canonicalize(d) {
                assert!(forbidden(&p, &f.sys, false), "{d}");
            }
        }
    }

    #[test]
    fn browse_listing_and_parent() {
        let f = fake();
        let users = browse(Some(&display(&f.root.join("Users"))), &f.sys).unwrap();
        let names: Vec<&str> = users["entries"].as_array().unwrap().iter().map(|e| e["name"].as_str().unwrap()).collect();
        assert_eq!(names, vec!["me"], "other profiles are not listed");
        let me = browse(Some(&display(&f.root.join("Users\\me"))), &f.sys).unwrap();
        let names: Vec<&str> = me["entries"].as_array().unwrap().iter().map(|e| e["name"].as_str().unwrap()).collect();
        assert_eq!(names, vec!["Documents"], "AppData and hidden folders are not listed");
        assert_eq!(me["parent"].as_str().unwrap().to_lowercase(), display(&f.root.join("Users")).to_lowercase());
        assert_eq!(browse(Some(&display(&f.root.join("Win"))), &f.sys).unwrap_err(), CANNOT_OPEN);
        assert_eq!(browse(Some("\\\\server\\share"), &f.sys).unwrap_err(), CANNOT_OPEN);
        assert_eq!(browse(Some(&format!("{}\\..\\Win", display(&f.root.join("Users")))), &f.sys).unwrap_err(), CANNOT_OPEN);
    }

    #[test]
    fn real_computer() {
        let sys = SystemDirs::detect();
        let profile = sys.profile.clone().expect("profile");
        assert!(!forbidden(&profile, &sys, true));
        for d in ["C:\\Windows", "C:\\Windows\\System32", "C:\\Program Files", "C:\\ProgramData", "C:\\"] {
            assert!(forbidden(&fs::canonicalize(d).unwrap(), &sys, false), "{d}");
        }
        if let Ok(appdata) = fs::canonicalize(profile.join("AppData\\Roaming")) {
            assert!(forbidden(&appdata, &sys, false));
        }
        let root = browse(None, &sys).unwrap();
        let entries = root["entries"].as_array().unwrap();
        assert!(entries.iter().any(|e| e["kind"] == "place"));
        assert!(!entries.iter().any(|e| e["path"].as_str().unwrap().eq_ignore_ascii_case("C:\\")));
        assert!(places().iter().any(|(l, _)| l == "Documents"));
    }
}
