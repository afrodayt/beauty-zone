import assert from "node:assert/strict";
import test from "node:test";
import { activePromotions, isPlainClick, servicesById } from "../../resources/js/components/site/pageData.js";

const byId = servicesById({ services: [{ id: "a", slug: "a" }, { id: "b", slug: "b" }] });
const promotion = { regularPriceFormatted: "50\u00A0€", endsOn: "2027-03-28" };

test("only items the server marked are listed, with their service", () => {
  const prices = [
    { serviceId: "a", items: [{ id: "a-1" }, { id: "a-2", promotion }] },
    { serviceId: "b", items: [{ id: "b-1", promotion }, { id: "b-2", promotion: null }] },
    { serviceId: "unknown", items: [{ id: "x", promotion }] },
  ];
  assert.deepEqual(
    activePromotions(prices, byId).map(({ service, item }) => [service.id, item.id]),
    [["a", "a-2"], ["b", "b-1"]]
  );
  assert.deepEqual(activePromotions([{ serviceId: "a", items: [{ id: "a-1" }] }], byId), []);
  assert.deepEqual(activePromotions([], byId), []);
});

test("a click for a new tab is left to the browser", () => {
  assert.equal(isPlainClick({ button: 0 }), true);
  for (const event of [{ button: 1 }, { button: 0, ctrlKey: true }, { button: 0, metaKey: true }, { button: 0, defaultPrevented: true }]) {
    assert.equal(isPlainClick(event), false);
  }
});
