import assert from "node:assert/strict";
import { test } from "node:test";
import { createSSRApp, effectScope, nextTick } from "vue";
import { createMemoryHistory, createRouter } from "vue-router";
import { useQueryFilter } from "../../resources/js/admin/composables/useQueryFilter.js";

const page = { render: () => null };

async function open(address) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: ["list", "other"].map((name) => ({ path: `/${name}`, name, component: page })),
  });
  await router.push(address);
  const app = createSSRApp(page).use(router);
  const loads = [];
  const scope = effectScope();
  const filter = app.runWithContext(() =>
    scope.run(() => useQueryFilter("status", ["NEW", "DONE"], () => loads.push(filter.value.value)))
  );
  const settle = async () => {
    await new Promise((resolve) => setTimeout(resolve, 5));
    await nextTick();
  };
  return { router, filter, loads, settle, url: () => router.currentRoute.value.fullPath, stop: () => scope.stop() };
}

test("the address sets the filter: a link, the menu and back/forward load once each", async () => {
  const { router, filter, loads, settle, stop } = await open("/list?status=NEW");
  assert.equal(filter.value.value, "NEW");
  await router.push("/list");
  router.back();
  await settle();
  router.forward();
  await settle();
  assert.deepEqual(loads, ["", "NEW", ""]);
  stop();
});

test("a filter chosen on the page goes to the address, a reset cleans it, the rest of the query stays", async () => {
  const { filter, loads, settle, url, stop } = await open("/list?x=1");
  filter.set("DONE");
  await settle();
  assert.equal(url(), "/list?x=1&status=DONE");
  filter.set("");
  await settle();
  assert.equal(url(), "/list?x=1");
  assert.deepEqual(loads, ["DONE", ""]);
  stop();
});

test("the last of several fast choices wins", async () => {
  const { filter, loads, settle, url, stop } = await open("/list");
  filter.set("NEW");
  filter.set("DONE");
  filter.set("");
  await settle();
  assert.deepEqual([url(), filter.value.value, loads], ["/list", "", ["NEW", "DONE", ""]]);
  stop();
});

test("an unknown value is no filter and a reset removes it from the address", async () => {
  const { filter, loads, settle, url, stop } = await open("/list?status=BOGUS");
  assert.equal(filter.value.value, "");
  filter.set("");
  await settle();
  assert.deepEqual([url(), loads], ["/list", [""]]);
  stop();
});

test("leaving for another page loads nothing", async () => {
  const { router, filter, loads, settle, stop } = await open("/list?status=NEW");
  await router.push("/other?status=DONE");
  await settle();
  assert.deepEqual([filter.value.value, loads], ["NEW", []]);
  stop();
});

test("the same page with a slash at the end of its address follows the menu, back/forward and a reset", async () => {
  const { router, filter, loads, settle, url, stop } = await open("/list/?status=NEW");
  assert.equal(filter.value.value, "NEW");
  await router.push("/list");
  router.back();
  await settle();
  assert.deepEqual([url(), loads], ["/list/?status=NEW", ["", "NEW"]]);
  filter.set("");
  await settle();
  assert.deepEqual([url(), filter.value.value, loads], ["/list", "", ["", "NEW", ""]]);
  await router.push("/list/?status=DONE");
  await settle();
  assert.deepEqual([filter.value.value, loads.length], ["DONE", 4]);
  await router.push("/other/?status=NEW");
  await settle();
  assert.deepEqual([filter.value.value, loads.length], ["DONE", 4]);
  stop();
});
