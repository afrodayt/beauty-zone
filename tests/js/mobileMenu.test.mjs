// Run: node --test tests/js/mobileMenu.test.mjs
import assert from "node:assert/strict";
import { test } from "node:test";
import { closeMobileMenu } from "../../resources/js/admin/utils/mobileMenu.js";

function setup({ expanded = true, opening = false, focusInside = false, desktop = false } = {}) {
  const menu = new EventTarget();
  const link = {};
  const calls = { hide: 0, focus: 0 };
  menu.inert = false;
  menu.classList = { contains: (name) => name === "collapsing" && opening };
  menu.contains = (element) => element === link;
  menu.ownerDocument = { activeElement: focusInside ? link : {} };
  const toggler = {
    getAttribute: () => String(expanded),
    getClientRects: () => (desktop ? [] : [{}]),
    focus: () => {
      assert.equal(menu.inert, false, "focus moves before the menu becomes inert");
      calls.focus++;
    },
  };
  return { menu, toggler, collapse: { hide: () => calls.hide++ }, calls };
}

test("an open menu is closed and focus returns to the menu button", () => {
  const { menu, toggler, collapse, calls } = setup({ focusInside: true });
  closeMobileMenu(menu, toggler, collapse);
  assert.deepEqual(calls, { hide: 1, focus: 1 });
});

test("focus outside the menu is not moved", () => {
  const { menu, toggler, collapse, calls } = setup();
  closeMobileMenu(menu, toggler, collapse);
  assert.deepEqual(calls, { hide: 1, focus: 0 });
});

test("a closed menu (also desktop) is left alone", () => {
  const { menu, toggler, collapse, calls } = setup({ expanded: false, focusInside: true });
  closeMobileMenu(menu, toggler, collapse);
  closeMobileMenu(menu, toggler, null);
  assert.deepEqual(calls, { hide: 0, focus: 0 });
});

test("a menu that is still opening is closed once it has opened", () => {
  const { menu, toggler, collapse, calls } = setup({ opening: true });
  closeMobileMenu(menu, toggler, collapse);
  assert.equal(calls.hide, 0);
  menu.dispatchEvent(new Event("shown.bs.collapse"));
  menu.dispatchEvent(new Event("shown.bs.collapse"));
  assert.equal(calls.hide, 1);
});

for (const opening of [false, true]) {
  test(`links cannot get focus until the menu is hidden (${opening ? "opening" : "open"})`, () => {
    const { menu, toggler, collapse } = setup({ opening, focusInside: true });
    closeMobileMenu(menu, toggler, collapse);
    assert.equal(menu.inert, true);
    menu.dispatchEvent(new Event("shown.bs.collapse"));
    assert.equal(menu.inert, true);
    menu.dispatchEvent(new Event("hidden.bs.collapse"));
    assert.equal(menu.inert, false);
  });
}

test("a menu left open on desktop stays usable while it is reset", () => {
  const { menu, toggler, collapse, calls } = setup({ desktop: true });
  closeMobileMenu(menu, toggler, collapse);
  assert.equal(menu.inert, false);
  assert.equal(calls.hide, 1);
});
