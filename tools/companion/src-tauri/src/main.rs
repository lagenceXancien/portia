// No console window in release builds.
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

mod actions;
mod api;
mod app;
mod guard;
mod places;
mod store;
mod update;

fn main() {
    app::run()
}
