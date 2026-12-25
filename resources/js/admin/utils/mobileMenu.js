// Keeps Tab out of the links while the collapsed (mobile) menu is disappearing. On desktop the same menu stays visible.
// Not `inert`: it would also swallow a click made right after the screen gets wide in the middle of closing.
export function guardClosingMenu(menu, desktop) {
  const skipOnTab = (skip) =>
    menu.querySelectorAll("a, button").forEach((element) => {
      if (skip) {
        element.setAttribute("tabindex", "-1");
      } else {
        element.removeAttribute("tabindex");
      }
    });
  const update = () => skipOnTab(!desktop.matches);

  update();
  desktop.addEventListener("change", update);
  menu.addEventListener(
    "hidden.bs.collapse",
    () => {
      desktop.removeEventListener("change", update);
      skipOnTab(false);
    },
    { once: true }
  );
}

// Closes the collapsed (mobile) admin menu. Bootstrap keeps aria-expanded of the toggler in sync with the menu.
export function closeMobileMenu(menu, toggler, collapse, desktop) {
  if (!menu || !collapse || toggler?.getAttribute("aria-expanded") !== "true") {
    return;
  }

  // The focused link is about to be hidden: keep keyboard and screen reader users at the menu button.
  if (menu.contains(menu.ownerDocument.activeElement)) {
    toggler.focus();
  }

  // Bootstrap ignores hide() while the menu is still opening.
  if (menu.classList.contains("collapsing")) {
    guardClosingMenu(menu, desktop);
    menu.addEventListener("shown.bs.collapse", () => collapse.hide(), { once: true });
  } else {
    collapse.hide();
  }
}
