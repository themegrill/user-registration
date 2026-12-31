import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Membership renew, upgrade and purchase save against the form the checkout page shows (isolated PHP) @fresh @membership", async () => {
  await runSecurityRegression("membership-checkout-form-id", 62);
});
