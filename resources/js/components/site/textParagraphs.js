// Plain text -> paragraphs: blank lines separate them, single line breaks stay inside a paragraph.
// Shared by the service page and the admin preview, so both split a text the same way.
export function textParagraphs(text) {
  return String(text ?? "")
    .replace(/\r\n?/g, "\n")
    .split(/\n\s*\n/)
    .map((paragraph) => paragraph.trim())
    .filter(Boolean);
}
