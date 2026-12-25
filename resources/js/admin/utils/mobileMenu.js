// Closes the collapsed (mobile) admin menu. Bootstrap keeps aria-expanded of the toggler in sync with the menu.
export function closeMobileMenu(menu, toggler, collapse) {
  if (!menu || !collapse || toggler?.getAttribute("aria-expanded") !== "true") {
    return;
  }

  // The focused link is about to be hidden: keep keyboard and screen reader users at the menu button.
  if (menu.contains(menu.ownerDocument.activeElement)) {
    toggler.focus();
  }

  // Tab must not enter the links while they are disappearing. On desktop (no toggler) the menu stays visible and usable.
  if (toggler.getClientRects().length) {
    menu.inert = true;
    menu.addEventListener("hidden.bs.collapse", () => (menu.inert = false), { once: true });
  }

  // Bootstrap ignores hide() while the menu is still opening.
  if (menu.classList.contains("collapsing")) {
    menu.addEventListener("shown.bs.collapse", () => collapse.hide(), { once: true });
  } else {
    collapse.hide();
  }
}
