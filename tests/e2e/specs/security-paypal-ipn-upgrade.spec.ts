import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("A PayPal upgrade IPN only completes the upgrade the site started (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("paypal-ipn-upgrade", 24);
});
