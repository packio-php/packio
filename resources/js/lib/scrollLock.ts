let locks = 0;
let restore = (): void => {};

// Stops the page behind a dialog from scrolling; returns the release function.
// Counted, so a dialog closing above another one does not unlock the page.
export function lockPageScroll(): () => void {
  if (locks++ === 0) {
    const html = document.documentElement;
    const { body } = document;
    const scrollbarWidth = window.innerWidth - html.clientWidth;
    const htmlOverflow = html.style.overflow;
    const bodyOverflow = body.style.overflow;
    const bodyPaddingRight = body.style.paddingRight;

    html.style.overflow = "hidden";
    body.style.overflow = "hidden";
    if (scrollbarWidth > 0) {
      body.style.paddingRight = `${scrollbarWidth}px`;
    }

    restore = () => {
      html.style.overflow = htmlOverflow;
      body.style.overflow = bodyOverflow;
      body.style.paddingRight = bodyPaddingRight;
    };
  }

  let released = false;

  return () => {
    if (released) {
      return;
    }

    released = true;
    if (--locks === 0) {
      restore();
    }
  };
}
