// Run: node --test tests/js/mobileMenu.test.mjs
import assert from "node:assert/strict";
import { test } from "node:test";
import { closeMobileMenu, guardClosingMenu } from "../../resources/js/admin/utils/mobileMenu.js";

function setup({ expanded = true, opening = false, focusInside = false, wide = false } = {}) {
  const menu = new EventTarget();
  const attributes = new Map();
  const link = {
    setAttribute: (name, value) => attributes.set(name, value),
    removeAttribute: (name) => attributes.delete(name),
  };
  const calls = { hide: 0, focus: 0 };
  menu.querySelectorAll = () => [link];
  menu.classList = { contains: (name) => name === "collapsing" && opening };
  menu.contains = (element) => element === link;
  menu.ownerDocument = { activeElement: focusInside ? link : {} };
  const toggler = {
    getAttribute: () => String(expanded),
    focus: () => calls.focus++,
  };
  const desktop = new EventTarget();
  desktop.matches = wide;
  desktop.resize = (matches) => {
    desktop.matches = matches;
    desktop.dispatchEvent(new Event("change"));
  };
  // As in AdminLayout: every hide() is announced by hide.bs.collapse.
  menu.addEventListener("hide.bs.collapse", () => guardClosingMenu(menu, desktop));
  const collapse = {
    hide: () => {
      calls.hide++;
      menu.dispatchEvent(new Event("hide.bs.collapse"));
    },
  };
  const skipped = () => attributes.get("tabindex") === "-1";
  return { menu, toggler, collapse, desktop, calls, skipped };
}

test("an open menu is closed and focus returns to the menu button", () => {
  const { menu, toggler, collapse, desktop, calls } = setup({ focusInside: true });
  closeMobileMenu(menu, toggler, collapse, desktop);
  assert.deepEqual(calls, { hide: 1, focus: 1 });
});

test("focus outside the menu is not moved", () => {
  const { menu, toggler, collapse, desktop, calls } = setup();
  closeMobileMenu(menu, toggler, collapse, desktop);
  assert.deepEqual(calls, { hide: 1, focus: 0 });
});

test("a closed menu (also desktop) is left alone", () => {
  const { menu, toggler, collapse, desktop, calls } = setup({ expanded: false, focusInside: true });
  closeMobileMenu(menu, toggler, collapse, desktop);
  closeMobileMenu(menu, toggler, null, desktop);
  assert.deepEqual(calls, { hide: 0, focus: 0 });
});

test("a menu that is still opening is closed once it has opened", () => {
  const { menu, toggler, collapse, desktop, calls } = setup({ opening: true });
  closeMobileMenu(menu, toggler, collapse, desktop);
  assert.equal(calls.hide, 0);
  menu.dispatchEvent(new Event("shown.bs.collapse"));
  menu.dispatchEvent(new Event("shown.bs.collapse"));
  assert.equal(calls.hide, 1);
});

for (const opening of [false, true]) {
  const name = opening ? "opening" : "open";

  test(`links cannot get focus until the menu is hidden (${name})`, () => {
    const { menu, toggler, collapse, desktop, skipped } = setup({ opening, focusInside: true });
    closeMobileMenu(menu, toggler, collapse, desktop);
    assert.equal(skipped(), true);
    menu.dispatchEvent(new Event("shown.bs.collapse"));
    assert.equal(skipped(), true);
    menu.dispatchEvent(new Event("hidden.bs.collapse"));
    assert.equal(skipped(), false);
  });

  test(`links are back in the Tab order at once when the screen gets wide while closing (${name})`, () => {
    const { menu, toggler, collapse, desktop, skipped } = setup({ opening });
    closeMobileMenu(menu, toggler, collapse, desktop);
    desktop.resize(true);
    assert.equal(skipped(), false);
    menu.dispatchEvent(new Event("shown.bs.collapse"));
    assert.equal(skipped(), false);
    desktop.resize(false);
    assert.equal(skipped(), true, "narrow again and still closing");
    menu.dispatchEvent(new Event("hidden.bs.collapse"));
    assert.equal(skipped(), false);
    desktop.resize(true);
    desktop.resize(false);
    assert.equal(skipped(), false, "resizing after closing changes nothing");
  });
}

test("closing with the menu button itself is guarded too", () => {
  const { menu, collapse, skipped } = setup();
  collapse.hide();
  assert.equal(skipped(), true);
  menu.dispatchEvent(new Event("hidden.bs.collapse"));
  assert.equal(skipped(), false);
});

test("a menu left open on desktop stays usable while it is reset", () => {
  const { menu, toggler, collapse, desktop, calls, skipped } = setup({ wide: true });
  closeMobileMenu(menu, toggler, collapse, desktop);
  assert.equal(skipped(), false);
  assert.equal(calls.hide, 1);
});
