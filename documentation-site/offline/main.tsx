import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import DocumentationSite from "../app/page";
import "../app/globals.css";

const root = document.getElementById("documentation-root");

if (!root) {
  throw new Error("La racine de la documentation est introuvable.");
}

createRoot(root).render(
  <StrictMode>
    <DocumentationSite />
  </StrictMode>,
);
