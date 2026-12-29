import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("A declined PayPal renewal follows User Status During Retry while PayPal retries (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("paypal-failed-renewal", 82);
});
