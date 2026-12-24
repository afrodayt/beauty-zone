import { test } from "node:test";
import assert from "node:assert/strict";
import {
  availablePublicServices,
  deviceDraftAfterOperationalRefresh,
  isInternalCode,
  operationalPayload,
  operationalUpdatePayload,
} from "../../resources/js/admin/utils/operationalServices.js";

test("public codes linked by active OR inactive services are unavailable", () => {
  const options = [{ id: "laser-epilation" }, { id: "hifu" }];
  assert.deepEqual(availablePublicServices(options, [{ code: "laser-epilation", is_active: false }]), [{ id: "hifu" }]);
  assert.deepEqual(availablePublicServices(options, [{ code: "laser-epilation", is_retired: true }]), [{ id: "hifu" }]);
  assert.equal(isInternalCode("laser-epilation", options), false);
  assert.equal(isInternalCode("Special", options), false);
  assert.equal(isInternalCode("internal-service", options), true);
});

test("an ordinary save uses the original revision, not a separate apparatus response", () => {
  const draft = {
    code: "laser-epilation",
    name: "Laser",
    color: "#123456",
    duration_minutes: 75,
    base_price: 25,
    is_active: true,
    required_device_id: 3,
    revision: "newer",
  };
  assert.deepEqual(operationalUpdatePayload(draft, "captured"), {
    code: "laser-epilation",
    name: "Laser",
    color: "#123456",
    duration_minutes: 75,
    base_price: 25,
    is_active: true,
    revision: "captured",
  });
});

test("ordinary response and conflict reload keep a separate unsaved apparatus selection", () => {
  assert.equal(deviceDraftAfterOperationalRefresh(1, 2, 1), 2);
  assert.equal(deviceDraftAfterOperationalRefresh(1, null, 3), null);
  assert.equal(deviceDraftAfterOperationalRefresh(1, 1, 3), 3);
  assert.equal(deviceDraftAfterOperationalRefresh(null, null, 3), 3);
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
