import { test } from "node:test";
import assert from "node:assert/strict";
import {
  availablePublicServices,
  isInternalCode,
  operationalPayload,
} from "../../resources/js/admin/utils/operationalServices.js";

test("public codes linked by active OR inactive services are unavailable", () => {
  const options = [{ id: "laser-epilation" }, { id: "hifu" }];
  assert.deepEqual(availablePublicServices(options, [{ code: "laser-epilation", is_active: false }]), [{ id: "hifu" }]);
  assert.equal(isInternalCode("laser-epilation", options), false);
  assert.equal(isInternalCode("Special", options), false);
  assert.equal(isInternalCode("internal-service", options), true);
});

test("ordinary edits never submit hardware and preserve zero base price and inactive status", () => {
  assert.deepEqual(
    operationalPayload({
      code: "internal-service",
      name: " Test ",
      color: "#123456",
      duration_minutes: 5,
      base_price: 0,
      is_active: false,
      required_device_id: 3,
    }),
    {
      code: "internal-service",
      name: "Test",
      color: "#123456",
      duration_minutes: 5,
      base_price: 0,
      is_active: false,
    }
  );
});
