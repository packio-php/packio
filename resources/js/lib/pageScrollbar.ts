// Starts the page scrollbar below the sticky header (see app.css); returns the reset.
export function insetPageScrollbar(headerHeight: number): () => void {
  const { style } = document.documentElement;
  style.setProperty("--page-header-h", `${headerHeight}px`);

  return () => style.removeProperty("--page-header-h");
}
