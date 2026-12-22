import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

test("form builder does not print the global PayPal client secret (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("paypal-client-secret-localized", 3);
});
