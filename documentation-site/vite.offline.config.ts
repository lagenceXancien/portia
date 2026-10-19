import react from "@vitejs/plugin-react";
import { defineConfig } from "vite";

export default defineConfig({
  plugins: [react()],
  build: {
    outDir: "offline-build",
    emptyOutDir: true,
    cssCodeSplit: false,
    minify: true,
    rollupOptions: {
      input: "offline/main.tsx",
      output: {
        format: "iife",
        name: "AvataworkDocumentation",
        entryFileNames: "app.js",
        assetFileNames: "[name][extname]",
      },
    },
  },
});
